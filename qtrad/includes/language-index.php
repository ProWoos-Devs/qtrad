<?php
/**
 * Index of missing translations: one row per post and enabled language the post
 * has no text in. Listings, archives, sitemaps and the translation overview read
 * it instead of searching post meta. It holds derived data only. It is built in
 * the background; until it covers every post, and whenever the enabled languages
 * change, qtrad_available_language_where() reads post meta and content instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function qtrad_register_language_index_hooks() {
	add_action( 'init', 'qtrad_language_index_schedule', 99 );
	add_action( 'admin_init', 'qtrad_language_index_overdue' );
	add_action( 'qtrad_build_language_index', 'qtrad_language_index_cron' );
	add_action( 'deleted_post', 'qtrad_language_index_delete' );
	// wp_after_insert_post does not run for attachments saved outside the REST API.
	add_action( 'add_attachment', 'qtrad_language_index_attachment' );
	add_action( 'attachment_updated', 'qtrad_language_index_attachment' );
	add_filter( 'wpmu_drop_tables', 'qtrad_language_index_drop_tables', 10, 2 );
}

function qtrad_language_index_table() {
	global $wpdb;
	return $wpdb->prefix . 'qtrad_missing_translations';
}

/** The languages an index covers; another set needs a new one. */
function qtrad_language_index_signature() {
	$languages = qtrad_enabled_languages();
	sort( $languages );
	return implode( ',', $languages );
}

/**
 * State of the index for the enabled languages, empty when there is none.
 *
 * languages: the set it covers; build: number of the build; pass: 'all' posts or
 * those 'changed' since; next: last post ID of the pass; since: time the pass looks
 * back to; top: highest post ID known; started: start of the pass; ready; checked:
 * end of the last pass; errors; failed: when building was given up.
 *
 * @param bool $fresh Read the database, for a long process whose options are older than the index.
 */
function qtrad_language_index_state( $fresh = false ) {
	global $wpdb;
	if ( $fresh ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deliberately past the options cache.
		$state = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'qtrad_language_index' ) ) );
	} else {
		$state = get_option( 'qtrad_language_index' );
	}
	if ( ! is_array( $state ) || ! isset( $state['languages'] ) ) {
		return array();
	}
	if ( qtrad_language_index_signature() === $state['languages'] ) {
		return $state;
	}
	if ( $fresh ) {
		// Saving under another set of languages: neither index can be trusted from here on.
		delete_option( 'qtrad_language_index' );
	}
	return array();
}

/** Whether the table is there. A database copied without it must not break every listing. */
function qtrad_language_index_table_exists() {
	global $wpdb;
	static $found = array();
	$table = qtrad_language_index_table();
	if ( empty( $found[ $table ] ) ) {
		$suppressed = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table, asked once per request.
		$found[ $table ] = false !== $wpdb->query( "SELECT post_id FROM {$wpdb->prefix}qtrad_missing_translations LIMIT 1" );
		$wpdb->suppress_errors( $suppressed );
	}
	return $found[ $table ];
}

/** Whether saved posts are recorded in the index, also while it is being built. */
function qtrad_language_index_writable() {
	$state = qtrad_language_index_state( true );
	return $state && empty( $state['failed'] ) && qtrad_language_index_table_found();
}

/** Whether the table is there; forgets the index when it is not. */
function qtrad_language_index_table_found() {
	if ( qtrad_language_index_table_exists() ) {
		return true;
	}
	delete_option( 'qtrad_language_index' );
	return false;
}

/** Whether queries can rely on the index. */
function qtrad_language_index_ready() {
	$state = qtrad_language_index_state();
	return ! empty( $state['ready'] ) && empty( $state['failed'] ) && qtrad_language_index_table_found();
}

/** Enabled languages missing in a post, from the value of qtrad_language_index_value(). */
function qtrad_language_index_missing( $value ) {
	return '*' === $value ? array() : array_values( array_diff( qtrad_enabled_languages(), explode( '|', trim( $value, '|' ) ) ) );
}

/** Languages a post has text in, as |de|en|, or * for a post without language markers. */
function qtrad_language_index_value( $post ) {
	$text = qtrad_has_lang_tags( $post->post_content ) ? $post->post_content : $post->post_title;
	if ( ! qtrad_has_lang_tags( $text ) ) {
		return '*';
	}
	$found = array();
	qtrad_split_blocks( qtrad_language_blocks( $text ), qtrad_enabled_languages(), $found );
	return '|' . implode( '|', array_keys( array_filter( $found ) ) ) . '|';
}

/**
 * Make the rows of these posts match their missing languages; writes only differences.
 *
 * @param array<int,string[]> $missing Missing languages by post ID.
 * @return bool Whether everything was written.
 */
function qtrad_language_index_store( $missing ) {
	global $wpdb;
	if ( ! $missing ) {
		return true;
	}
	$ids  = implode( ',', array_map( 'intval', array_keys( $missing ) ) );
	$rows = array();
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table; the lists hold integers and prepared pairs.
	foreach ( (array) $wpdb->get_results( "SELECT post_id, language FROM {$wpdb->prefix}qtrad_missing_translations WHERE post_id IN ({$ids})" ) as $row ) {
		$rows[ (int) $row->post_id ][] = $row->language;
	}
	$written = '' === $wpdb->last_error;
	$insert = array();
	$delete = array();
	foreach ( $missing as $post_id => $languages ) {
		$stored = isset( $rows[ $post_id ] ) ? $rows[ $post_id ] : array();
		foreach ( array_diff( $languages, $stored ) as $language ) {
			$insert[] = $wpdb->prepare( '(%s,%d)', $language, $post_id );
		}
		foreach ( array_diff( $stored, $languages ) as $language ) {
			$delete[] = $wpdb->prepare( '(language = %s AND post_id = %d)', $language, $post_id );
		}
	}
	if ( $delete ) {
		$written = false !== $wpdb->query( "DELETE FROM {$wpdb->prefix}qtrad_missing_translations WHERE " . implode( ' OR ', $delete ) ) && $written;
	}
	if ( $insert ) {
		$written = false !== $wpdb->query( "INSERT IGNORE INTO {$wpdb->prefix}qtrad_missing_translations (language, post_id) VALUES " . implode( ',', $insert ) ) && $written;
	}
	// phpcs:enable
	if ( $insert || $delete ) {
		// A listing cached while the rows were being written is out of date.
		wp_cache_set_posts_last_changed();
	}
	return $written;
}

/** Record a saved post. An index that could not be written is given up for a new one. */
function qtrad_language_index_save( $post_id, $missing ) {
	if ( qtrad_language_index_writable() && ! qtrad_language_index_store( array( (int) $post_id => $missing ) ) ) {
		delete_option( 'qtrad_language_index' );
	}
}

function qtrad_language_index_delete( $post_id ) {
	qtrad_language_index_save( $post_id, array() );
}

function qtrad_language_index_attachment( $post_id ) {
	$post = get_post( $post_id );
	if ( $post ) {
		qtrad_index_languages( $post->ID, $post );
	}
}

function qtrad_language_index_drop_tables( $tables, $blog_id ) {
	global $wpdb;
	$tables[] = $wpdb->get_blog_prefix( $blog_id ) . 'qtrad_missing_translations';
	$tables[] = $wpdb->get_blog_prefix( $blog_id ) . 'qtrad_slugs';
	$tables[] = $wpdb->get_blog_prefix( $blog_id ) . 'qtrad_originals';
	return $tables;
}

/**
 * Plan a build when the enabled languages have no finished index, and once a day a
 * pass over the posts changed since, for those saved while qTrad was not loaded.
 */
function qtrad_language_index_schedule() {
	$options = wp_load_alloptions();
	if ( isset( $options['qtrad_language_index'] ) && ! qtrad_language_index_state() ) {
		// Of another set of languages. It must not come back when that set does: posts were saved since.
		delete_option( 'qtrad_language_index' );
	}
	if ( count( qtrad_enabled_languages() ) > 1 && qtrad_language_index_due() && ! wp_next_scheduled( 'qtrad_build_language_index' ) ) {
		wp_schedule_single_event( time(), 'qtrad_build_language_index' );
	}
}

/** Whether there is work: an unfinished build, or a day has gone by since the last pass or failure. */
function qtrad_language_index_due() {
	if ( qtrad_readable_is_restoring() ) {
		// Content made readable is getting its languages back. The index is built from them afterwards.
		return false;
	}
	$state = qtrad_language_index_state();
	$last  = 0;
	if ( ! empty( $state['failed'] ) ) {
		$last = $state['failed'];
	} elseif ( ! empty( $state['ready'] ) && 'done' === $state['pass'] ) {
		$last = $state['checked'];
	}
	return $last < time() - DAY_IN_SECONDS;
}

/** Where WP-Cron does not run, admin pages build the index in short steps. */
function qtrad_language_index_overdue() {
	$next = wp_doing_ajax() ? false : wp_next_scheduled( 'qtrad_build_language_index' );
	if ( ! $next || $next > time() - HOUR_IN_SECONDS ) {
		return;
	}
	if ( qtrad_language_index_due() ) {
		qtrad_language_index_build( 1 );
	}
	if ( ! qtrad_language_index_due() ) {
		wp_clear_scheduled_hook( 'qtrad_build_language_index' );
		qtrad_slugs_look_again();
	}
}

function qtrad_language_index_cron() {
	// An event planned while another run was finishing the work has nothing left to do.
	if ( ! qtrad_language_index_due() ) {
		return;
	}
	if ( ! qtrad_language_index_build( 20 ) ) {
		qtrad_language_index_schedule();
	} else {
		qtrad_slugs_look_again();
	}
}

/**
 * Build the index, or go on where the last run stopped, for about this many seconds:
 * first all posts, then those changed meanwhile. A finished index only gets the second pass.
 *
 * @return bool Whether the work is done.
 */
function qtrad_language_index_build( $seconds = 20 ) {
	global $wpdb;
	$until = microtime( true ) + $seconds;
	$state = qtrad_language_index_state( true );
	if ( ! $state || ! empty( $state['failed'] ) || ! qtrad_language_index_table_exists() ) {
		$state = array( 'languages' => qtrad_language_index_signature(), 'build' => wp_rand(), 'pass' => 'all', 'next' => 0, 'since' => 0, 'top' => 0, 'started' => time(), 'ready' => false, 'checked' => 0, 'errors' => 0 );
		delete_option( 'qtrad_language_index' );
		if ( ! qtrad_language_index_create_table() ) {
			$state['failed'] = time();
		}
		update_option( 'qtrad_language_index', $state, true );
		if ( ! empty( $state['failed'] ) ) {
			return false;
		}
	} elseif ( 'done' === $state['pass'] ) {
		$state = array_merge( $state, array( 'pass' => 'changed', 'next' => 0, 'since' => $state['started'], 'started' => time() ) );
	}
	do {
		$changed = 'changed' === $state['pass'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads posts in batches; %d turns the second condition off for a pass over all posts.
		$posts   = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title, post_content, post_modified_gmt FROM {$wpdb->posts} WHERE ID > %d AND post_type <> 'revision' AND (%d = 0 OR post_modified_gmt >= %s OR ID > %d) ORDER BY ID LIMIT 200", $state['next'], (int) $changed, gmdate( 'Y-m-d H:i:s', max( 0, $state['since'] - MINUTE_IN_SECONDS ) ), $state['top'] ) );
		$written = '' === $wpdb->last_error;
		$current = qtrad_language_index_state( true );
		if ( ! $current || $current['build'] !== $state['build'] ) {
			// Another build took over.
			return false;
		}
		if ( $written && $posts ) {
			$written = qtrad_language_index_posts( $posts );
		}
		if ( ! $written ) {
			++$state['errors'];
			if ( $state['errors'] >= 5 ) {
				$state['failed'] = time();
			}
			update_option( 'qtrad_language_index', $state, true );
			return false;
		}
		if ( $posts ) {
			$state['next'] = (int) end( $posts )->ID;
		} elseif ( $changed ) {
			$state = array_merge( $state, array( 'pass' => 'done', 'top' => max( $state['top'], $state['next'] ), 'ready' => true, 'checked' => time(), 'errors' => 0 ) );
		} else {
			// Next, the posts saved since this pass began.
			$state = array_merge( $state, array( 'pass' => 'changed', 'top' => $state['next'], 'next' => 0, 'since' => $state['started'], 'started' => time() ) );
		}
		update_option( 'qtrad_language_index', $state, true );
	} while ( 'done' !== $state['pass'] && microtime( true ) < $until );
	return 'done' === $state['pass'];
}

/**
 * Index a batch from the posts themselves, and correct a stored language list that no longer matches.
 *
 * @return bool Whether everything was written.
 */
function qtrad_language_index_posts( $posts ) {
	global $wpdb;
	for ( $round = 0; $posts && $round < 5; $round++ ) {
		$missing  = array();
		$values   = array();
		$modified = array();
		foreach ( $posts as $post ) {
			$id              = (int) $post->ID;
			$values[ $id ]   = qtrad_language_index_value( $post );
			$missing[ $id ]  = qtrad_language_index_missing( $values[ $id ] );
			$modified[ $id ] = $post->post_modified_gmt;
		}
		if ( ! qtrad_language_index_store( $missing ) ) {
			return false;
		}
		$ids = implode( ',', array_keys( $values ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A list of integers.
		foreach ( (array) $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_qtrad_available_languages' AND post_id IN ({$ids})" ) as $row ) {
			if ( $row->meta_value !== $values[ (int) $row->post_id ] ) {
				update_post_meta( (int) $row->post_id, '_qtrad_available_languages', $values[ (int) $row->post_id ] );
			}
		}
		// A post saved after it was read is read again.
		$again = array();
		foreach ( (array) $wpdb->get_results( "SELECT ID, post_modified_gmt FROM {$wpdb->posts} WHERE ID IN ({$ids})" ) as $row ) {
			if ( $row->post_modified_gmt !== $modified[ (int) $row->ID ] ) {
				$again[] = (int) $row->ID;
			}
		}
		$again = implode( ',', $again );
		$posts = $again ? (array) $wpdb->get_results( "SELECT ID, post_title, post_content, post_modified_gmt FROM {$wpdb->posts} WHERE ID IN ({$again})" ) : array();
		// phpcs:enable
	}
	return true;
}

function qtrad_language_index_create_table() {
	global $wpdb;
	$collate    = $wpdb->get_charset_collate();
	$suppressed = $wpdb->suppress_errors( true );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
	$wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}qtrad_missing_translations (language varchar(10) NOT NULL, post_id bigint(20) unsigned NOT NULL, PRIMARY KEY  (language, post_id), KEY post_id (post_id)) {$collate}" );
	$wpdb->suppress_errors( $suppressed );
	return qtrad_language_index_table_exists();
}

/** Posts and slugs may have changed while the plugin was off, so activation starts new indexes. */
function qtrad_language_index_reset( $network_wide ) {
	$sites = $network_wide && is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( get_current_blog_id() );
	foreach ( $sites as $site ) {
		if ( is_multisite() ) {
			switch_to_blog( $site );
		}
		delete_option( 'qtrad_language_index' );
		wp_clear_scheduled_hook( 'qtrad_build_language_index' );
		delete_option( 'qtrad_slug_index' );
		wp_clear_scheduled_hook( 'qtrad_build_slug_index' );
		if ( is_multisite() ) {
			restore_current_blog();
		}
	}
}
