<?php
/**
 * Index of translated slugs: one row per slug, language and post or term, because
 * post meta has no index on its values. It only names candidates for a requested
 * address; qtrad_slugs_best_match() checks them against the stored slugs, so a row
 * left behind does no harm. A slug missing from the index is found and added when
 * its address would be a 404, once the site is known to have translated slugs. It holds derived data only. Until it is built, the
 * meta tables are searched instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function qtrad_register_slug_index_hooks() {
	foreach ( array( 'added', 'updated', 'deleted' ) as $change ) {
		add_action( $change . '_post_meta', 'qtrad_slug_index_post_meta', 10, 3 );
		add_action( $change . '_term_meta', 'qtrad_slug_index_term_meta', 10, 3 );
	}
	add_action( 'init', 'qtrad_slug_index_schedule', 99 );
	add_action( 'admin_init', 'qtrad_slug_index_overdue' );
	add_action( 'qtrad_build_slug_index', 'qtrad_slug_index_cron' );
	add_action( 'template_redirect', 'qtrad_slug_index_repair', 0 );
	// For imports that write slugs straight to the database: do_action( 'qtrad_refresh_slugs' ).
	add_action( 'qtrad_refresh_slugs', 'qtrad_slug_index_refresh' );
}

/** Once a day: the first translated slugs of a site may have been written straight to the database. */
function qtrad_slugs_look_again() {
	if ( ! qtrad_slugs_active() && qtrad_slugs_active( 'refresh' ) ) {
		qtrad_slug_index_schedule();
	}
}

/** Look again whether this site has translated slugs, and build their index anew. */
function qtrad_slug_index_refresh() {
	delete_option( 'qtrad_slug_index' );
	qtrad_slugs_active( 'refresh' );
	qtrad_slug_index_schedule();
}

/**
 * State of the index, empty when there is none.
 *
 * type: meta table being read, 'post' or 'term'; next: last meta ID read; ready;
 * errors; failed: when building was given up.
 */
function qtrad_slug_index_state() {
	$state = get_option( 'qtrad_slug_index' );
	return is_array( $state ) && isset( $state['type'] ) ? $state : array();
}

/**
 * Posts and terms that may have one of these slugs in a language.
 *
 * @param string[] $values Slugs.
 * @param bool     $search Search the meta tables even if there is an index.
 * @return array[] Post IDs and term IDs.
 */
function qtrad_slug_index_candidates( $values, $lang, $search = false ) {
	$state = $search ? array() : qtrad_slug_index_state();
	$found = array();
	foreach ( array( 'post', 'term' ) as $type ) {
		$ids = empty( $state['ready'] ) ? null : qtrad_slug_index_lookup( $type, $values, $lang );
		// One candidate is checked by the caller. Several are put in the order of the search.
		$found[] = null === $ids || count( $ids ) > 1 ? qtrad_slug_index_search( $type, $values, $lang, $ids ) : $ids;
	}
	return $found;
}

/**
 * IDs from the index, null when it could not be read or has too many.
 *
 * @return int[]|null
 */
function qtrad_slug_index_lookup( $type, $values, $lang ) {
	global $wpdb;
	$in         = implode( ',', array_fill( 0, count( $values ), '%s' ) );
	$suppressed = $wpdb->suppress_errors( true );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The plugin's own table. $in holds one %s per value.
	$ids    = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT object_id FROM {$wpdb->prefix}qtrad_slugs WHERE slug IN ($in) AND language = %s AND object_type = %s ORDER BY object_id LIMIT 50", array_merge( array_map( 'qtrad_slug_index_value', $values ), array( $lang, $type ) ) ) );
	$failed = '' !== $wpdb->last_error;
	$wpdb->suppress_errors( $suppressed );
	if ( ! $failed ) {
		// A full list may have been cut off, and the search picks by another order.
		return count( $ids ) < 50 ? array_map( 'intval', $ids ) : null;
	}
	// An address with characters the database refuses fails too; only a missing table ends the index.
	if ( ! qtrad_slug_index_table_exists() ) {
		delete_option( 'qtrad_slug_index' );
	}
	return null;
}

/**
 * IDs from post or term meta, the slug stored first in front.
 *
 * @param int[]|null $ids Only these posts or terms, null for all.
 * @return int[]
 */
function qtrad_slug_index_search( $type, $values, $lang, $ids = null ) {
	global $wpdb;
	$in   = implode( ',', array_fill( 0, count( $values ), '%s' ) );
	$all  = $ids ? 0 : 1;
	$ids  = $ids ? $ids : array( 0 );
	$only = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
	$args = array_merge( array( $all ), $ids, qtrad_slugs_meta_keys( $lang ), $values );
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Slugs are looked up by value across objects. $only holds one %d per ID and $in one %s per value; the first %d turns the ID condition off.
	if ( 'post' === $type ) {
		$found = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE (%d = 1 OR post_id IN ($only)) AND meta_key IN (%s, %s) AND meta_value IN ($in) GROUP BY post_id ORDER BY MIN(meta_id) LIMIT 50", $args ) );
	} else {
		$found = $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->termmeta} WHERE (%d = 1 OR term_id IN ($only)) AND meta_key IN (%s, %s) AND meta_value IN ($in) GROUP BY term_id ORDER BY MIN(meta_id) LIMIT 50", $args ) );
	}
	// phpcs:enable
	return array_map( 'intval', $found );
}

function qtrad_slug_index_table_exists() {
	global $wpdb;
	$suppressed = $wpdb->suppress_errors( true );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
	$exists = false !== $wpdb->query( "SELECT object_id FROM {$wpdb->prefix}qtrad_slugs LIMIT 1" );
	$wpdb->suppress_errors( $suppressed );
	return $exists;
}

/** The part of a slug the index holds. */
function qtrad_slug_index_value( $slug ) {
	return mb_substr( $slug, 0, 191 );
}

function qtrad_slug_index_post_meta( $meta_id, $object_id, $meta_key ) {
	qtrad_slug_index_meta( 'post', $object_id, $meta_key );
}

function qtrad_slug_index_term_meta( $meta_id, $object_id, $meta_key ) {
	qtrad_slug_index_meta( 'term', $object_id, $meta_key );
}

function qtrad_slug_index_meta( $type, $object_id, $meta_key ) {
	if ( is_string( $meta_key ) && preg_match( '/^(?:qtranslate|_qts)_slug_(.+)$/', $meta_key, $match ) ) {
		qtrad_slug_index_store( $type, (int) $object_id, $match[1] );
	}
}

/** Record the slugs a post or term has in a language, also while the index is being built. */
function qtrad_slug_index_store( $type, $object_id, $lang ) {
	global $wpdb;
	if ( $object_id < 1 ) {
		return;
	}
	// A long process, such as an import, may have cached the options before the index was started.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deliberately past the options cache.
	if ( ! qtrad_slug_index_state() && ! $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", 'qtrad_slug_index' ) ) ) {
		return;
	}
	$slugs = array();
	foreach ( qtrad_slugs_meta_keys( $lang ) as $key ) {
		$slug = get_metadata( $type, $object_id, $key, true );
		if ( is_string( $slug ) && '' !== $slug ) {
			$slugs[] = qtrad_slug_index_value( $slug );
		}
	}
	// A second try for a lock another process held.
	if ( ! qtrad_slug_index_write( $type, $object_id, $lang, $slugs ) && ! qtrad_slug_index_write( $type, $object_id, $lang, $slugs ) ) {
		// Given up for a new one.
		delete_option( 'qtrad_slug_index' );
	}
}

/** Make the rows of a post or term in a language match these slugs. */
function qtrad_slug_index_write( $type, $object_id, $lang, $slugs ) {
	global $wpdb;
	$suppressed = $wpdb->suppress_errors( true );
	$written    = true;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The plugin's own table. $in holds one %s per slug.
	foreach ( $slugs as $slug ) {
		$written = false !== $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->prefix}qtrad_slugs (slug, language, object_type, object_id) VALUES (%s, %s, %s, %d)", $slug, $lang, $type, $object_id ) ) && $written;
	}
	$slugs[] = '';
	$in      = implode( ',', array_fill( 0, count( $slugs ), '%s' ) );
	$written = false !== $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}qtrad_slugs WHERE object_id = %d AND object_type = %s AND language = %s AND slug NOT IN ($in)", array_merge( array( $object_id, $type, $lang ), $slugs ) ) ) && $written;
	// phpcs:enable
	$wpdb->suppress_errors( $suppressed );
	return $written;
}

/** Whether there is work: slugs without a finished index, or a day has gone by since building failed. */
function qtrad_slug_index_due() {
	if ( ! qtrad_slugs_active() ) {
		return false;
	}
	$state = qtrad_slug_index_state();
	return empty( $state['ready'] ) && ( empty( $state['failed'] ) || $state['failed'] < time() - DAY_IN_SECONDS );
}

function qtrad_slug_index_schedule() {
	if ( qtrad_slug_index_due() && ! wp_next_scheduled( 'qtrad_build_slug_index' ) ) {
		wp_schedule_single_event( time(), 'qtrad_build_slug_index' );
	}
}

/** Where WP-Cron does not run, admin pages build the index in short steps. */
function qtrad_slug_index_overdue() {
	$next = wp_doing_ajax() ? false : wp_next_scheduled( 'qtrad_build_slug_index' );
	if ( ! $next || $next > time() - HOUR_IN_SECONDS ) {
		return;
	}
	if ( qtrad_slug_index_due() ) {
		qtrad_slug_index_build( 1 );
	}
	if ( ! qtrad_slug_index_due() ) {
		wp_clear_scheduled_hook( 'qtrad_build_slug_index' );
	}
}

function qtrad_slug_index_cron() {
	if ( qtrad_slug_index_due() && ! qtrad_slug_index_build( 20 ) ) {
		qtrad_slug_index_schedule();
	}
}

/**
 * Build the index, or go on where the last run stopped, for about this many seconds.
 * Slugs saved meanwhile are recorded as they are saved. Two runs at once only repeat work.
 *
 * @return bool Whether the index is complete.
 */
function qtrad_slug_index_build( $seconds = 20 ) {
	global $wpdb;
	$until = microtime( true ) + $seconds;
	$state = qtrad_slug_index_state();
	if ( ! empty( $state['ready'] ) ) {
		return true;
	}
	if ( ! $state || ! empty( $state['failed'] ) ) {
		$state = array( 'type' => 'post', 'next' => 0, 'ready' => false, 'errors' => 0 );
		if ( ! qtrad_slug_index_create_table() ) {
			$state['failed'] = time();
		}
		update_option( 'qtrad_slug_index', $state, true );
		if ( ! empty( $state['failed'] ) ) {
			return false;
		}
	}
	$like       = array( $wpdb->esc_like( 'qtranslate_slug_' ) . '%', $wpdb->esc_like( '_qts_slug_' ) . '%' );
	$suppressed = $wpdb->suppress_errors( true );
	do {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Copies slugs in ranges of meta IDs into the plugin's own table.
		$first   = 'post' === $state['type']
			? $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_id > %d ORDER BY meta_id LIMIT 1", $state['next'] ) )
			: $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->termmeta} WHERE meta_id > %d ORDER BY meta_id LIMIT 1", $state['next'] ) );
		$written = '' === $wpdb->last_error;
		$last    = (int) $first + 19999;
		if ( $written && $first ) {
			$written = false !== ( 'post' === $state['type']
				? $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->prefix}qtrad_slugs (slug, language, object_type, object_id) SELECT LEFT(meta_value, 191), IF(LEFT(meta_key, 1) = '_', SUBSTRING(meta_key, 11), SUBSTRING(meta_key, 17)), 'post', post_id FROM {$wpdb->postmeta} FORCE INDEX (PRIMARY) WHERE meta_id BETWEEN %d AND %d AND (meta_key LIKE %s OR meta_key LIKE %s) AND meta_value <> ''", $first, $last, $like[0], $like[1] ) )
				: $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->prefix}qtrad_slugs (slug, language, object_type, object_id) SELECT LEFT(meta_value, 191), IF(LEFT(meta_key, 1) = '_', SUBSTRING(meta_key, 11), SUBSTRING(meta_key, 17)), 'term', term_id FROM {$wpdb->termmeta} FORCE INDEX (PRIMARY) WHERE meta_id BETWEEN %d AND %d AND (meta_key LIKE %s OR meta_key LIKE %s) AND meta_value <> ''", $first, $last, $like[0], $like[1] ) ) );
		}
		// phpcs:enable
		if ( ! $written ) {
			++$state['errors'];
			if ( $state['errors'] >= 5 ) {
				$state['failed'] = time();
			}
		} elseif ( $first ) {
			$state['next'] = $last;
		} elseif ( 'post' === $state['type'] ) {
			$state = array_merge( $state, array( 'type' => 'term', 'next' => 0 ) );
		} else {
			$state = array_merge( $state, array( 'ready' => true, 'errors' => 0 ) );
		}
		update_option( 'qtrad_slug_index', $state, true );
	} while ( $written && ! $state['ready'] && microtime( true ) < $until );
	$wpdb->suppress_errors( $suppressed );
	return $state['ready'];
}

function qtrad_slug_index_create_table() {
	global $wpdb;
	$collate    = $wpdb->get_charset_collate();
	$suppressed = $wpdb->suppress_errors( true );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
	$wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}qtrad_slugs (slug varchar(191) NOT NULL, language varchar(10) NOT NULL, object_type varchar(4) NOT NULL, object_id bigint(20) unsigned NOT NULL, PRIMARY KEY  (slug, language, object_type, object_id), KEY object_id (object_id)) {$collate}" );
	$wpdb->suppress_errors( $suppressed );
	return qtrad_slug_index_table_exists();
}

/**
 * Before a 404, look in the meta tables for slugs the index does not know, such as
 * those written straight to the database. If they answer the request, add them and
 * ask for the same address again.
 */
function qtrad_slug_index_repair() {
	if ( empty( $GLOBALS['qtrad_slug_lookup'] ) || ! is_404() || ! isset( $_SERVER['REQUEST_METHOD'] ) || ! in_array( $_SERVER['REQUEST_METHOD'], array( 'GET', 'HEAD' ), true ) ) {
		return;
	}
	list( $segments, $lang, $match ) = $GLOBALS['qtrad_slug_lookup'];
	$values = qtrad_slugs_lookup_values( $segments );
	$known  = qtrad_slug_index_candidates( $values, $lang );
	$added  = false;
	foreach ( qtrad_slug_index_candidates( $values, $lang, true ) as $kind => $ids ) {
		foreach ( array_diff( $ids, $known[ $kind ] ) as $id ) {
			qtrad_slug_index_store( $kind ? 'term' : 'post', (int) $id, $lang );
			$added = true;
		}
	}
	// Unless the index now gives another answer, asking again would not help.
	if ( ! $added || qtrad_slugs_find_object( $segments, $lang ) === $match ) {
		return;
	}
	nocache_headers();
	add_filter( 'allowed_redirect_hosts', 'qtrad_allowed_redirect_hosts' );
	wp_safe_redirect( qtrad_slugs_requested_url(), 302, 'qTrad' );
	exit;
}
