<?php
/**
 * Keeps the originals of texts made readable, and writes and undoes the readable
 * versions. Only the preview can be started so far (WP-CLI); the rest is called by
 * the tests.
 *
 * A row goes through these states: saved (nothing written yet), writing, written,
 * and on the way back (readable-restore.php) restoring, review and answering.
 * Only saved rows are ever replaced, because the others may hold the only copy of
 * a translation.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function qtrad_originals_create_table() {
	global $wpdb;
	$collate = $wpdb->get_charset_collate();
	// The texts are binary, so that no change of the character set can alter them.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
	return false !== $wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}qtrad_originals (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, object_type varchar(20) NOT NULL, object_id bigint(20) unsigned NOT NULL, field varchar(64) NOT NULL, language varchar(10) NOT NULL, original longblob NOT NULL, original_hash char(64) NOT NULL, written longblob NOT NULL, written_hash char(64) NOT NULL, map longblob NOT NULL, map_hash char(64) NOT NULL, edited longblob NOT NULL, restored longblob NOT NULL, questions longblob NOT NULL, review_hash char(64) NOT NULL, state varchar(10) NOT NULL, PRIMARY KEY  (id), UNIQUE KEY object_field (object_type, object_id, field), KEY state (state, id)) {$collate}" );
}

/** Whether a row still holds what was saved. */
function qtrad_original_is_intact( $row ) {
	return hash( 'sha256', $row['original'] ) === $row['original_hash'] && hash( 'sha256', $row['written'] ) === $row['written_hash'] && hash( 'sha256', $row['map'] ) === $row['map_hash']
		&& qtrad_originals_review_hash( $row['edited'], $row['restored'], $row['questions'] ) === $row['review_hash'];
}

function qtrad_originals_review_hash( $edited, $restored, $questions ) {
	return hash( 'sha256', strlen( $edited ) . ',' . strlen( $restored ) . ',' . $edited . $restored . $questions );
}

/**
 * Posts with language markers, in ID order.
 *
 * @return array[]|false
 */
function qtrad_readable_candidates( $after, $limit ) {
	global $wpdb;
	$types = qtrad_readable_post_types();
	$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Reads the stored, unfiltered texts. $in holds one %s per type.
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type, post_title, post_content, post_excerpt FROM {$wpdb->posts} WHERE ID > %d AND post_type IN ($in) AND post_status <> 'auto-draft' AND ( INSTR(post_title, '[:') OR INSTR(post_title, '{:') OR INSTR(post_title, '<!--:') OR INSTR(post_content, '[:') OR INSTR(post_content, '{:') OR INSTR(post_content, '<!--:') OR INSTR(post_excerpt, '[:') OR INSTR(post_excerpt, '{:') OR INSTR(post_excerpt, '<!--:') ) ORDER BY ID LIMIT %d", array_merge( array( $after ), $types, array( $limit ) ) ), ARRAY_A );
	return '' === $wpdb->last_error ? $rows : false;
}

/** The stored, unfiltered texts of a post. */
function qtrad_readable_stored_post( $id ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Past every cache and filter.
	return $wpdb->get_row( $wpdb->prepare( "SELECT ID, post_type, post_title, post_content, post_excerpt FROM {$wpdb->posts} WHERE ID = %d", $id ), ARRAY_A );
}

/**
 * What a conversion would do. Changes nothing.
 *
 * @return array|false next: ID to go on after, 0 at the end; posts, fields; accordions and
 *                     disabled: posts per language; skipped: list of array( ID, field, reason ).
 */
function qtrad_readable_preview( $after = 0, $limit = 50 ) {
	$rows = qtrad_readable_candidates( $after, $limit );
	if ( false === $rows ) {
		return false;
	}
	$report = array( 'next' => 0, 'posts' => 0, 'fields' => 0, 'accordions' => array(), 'disabled' => array(), 'skipped' => array() );
	foreach ( $rows as $row ) {
		$result            = qtrad_readable_post( $row );
		$report['posts']  += $result['fields'] ? 1 : 0;
		$report['fields'] += count( $result['fields'] );
		foreach ( array( 'accordions', 'disabled' ) as $list ) {
			foreach ( $result[ $list ] as $lang ) {
				$report[ $list ][ $lang ] = isset( $report[ $list ][ $lang ] ) ? $report[ $list ][ $lang ] + 1 : 1;
			}
		}
		foreach ( $result['skipped'] as $field => $reason ) {
			$report['skipped'][] = array( (int) $row['ID'], $field, $reason );
		}
	}
	$report['next'] = count( $rows ) === $limit ? (int) $row['ID'] : 0;
	return $report;
}

/**
 * First pass: save the originals of a batch of posts. The site does not change.
 *
 * @return array|false next; saved: number of posts; skipped as in the preview, with the
 *                     further reasons 'pending' (an older original waits to be restored)
 *                     and 'damaged' (the saved copy is not what was sent).
 */
function qtrad_readable_save( $after = 0, $limit = 50, $label = '' ) {
	$rows = qtrad_readable_candidates( $after, $limit );
	if ( false === $rows ) {
		return false;
	}
	$report = array( 'next' => 0, 'saved' => 0, 'skipped' => array() );
	foreach ( $rows as $row ) {
		$result = qtrad_readable_post( $row, $label );
		foreach ( $result['skipped'] as $field => $reason ) {
			$report['skipped'][] = array( (int) $row['ID'], $field, $reason );
		}
		$reason = qtrad_originals_save( 'post', (int) $row['ID'], $row, $result['fields'], array( 'post_content' => $result['map'] ) );
		if ( false === $reason ) {
			return false;
		}
		if ( '' !== $reason ) {
			$report['skipped'][] = array( (int) $row['ID'], '', $reason );
		} elseif ( $result['fields'] ) {
			++$report['saved'];
		}
	}
	$report['next'] = count( $rows ) === $limit ? (int) $row['ID'] : 0;
	return $report;
}

/**
 * Save the originals of an object and read them back.
 *
 * @param array $current Stored values by field.
 * @param array $fields  'fields' of qtrad_readable_post().
 * @param array $maps    'map' of qtrad_readable_post() by field.
 * @return string|false Empty when done, a reason when the object must stay as it is, false on a database error.
 */
function qtrad_originals_save( $type, $id, $current, $fields, $maps = array() ) {
	global $wpdb;
	$rows = qtrad_originals_rows( $type, $id );
	if ( false === $rows ) {
		return false;
	}
	if ( in_array( 'restoring', array_column( $rows, 'state' ), true ) ) {
		// Restored, but stopped before the copies were removed.
		if ( false === qtrad_readable_restore_post( $id ) ) {
			return false;
		}
		$rows = qtrad_originals_rows( $type, $id );
		$post = qtrad_readable_stored_post( $id );
		if ( ! $post || array_intersect_key( $post, $current ) !== array_intersect_key( $current, $post ) ) {
			return 'pending';
		}
	}
	foreach ( $rows as $row ) {
		if ( 'saved' !== $row['state'] ) {
			return 'pending';
		}
	}
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
	if ( $rows && false === $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}qtrad_originals WHERE object_type = %s AND object_id = %d AND state = 'saved'", $type, $id ) ) ) {
		return false;
	}
	// phpcs:enable
	foreach ( $fields as $field => $new ) {
		if ( ! qtrad_originals_insert( $type, $id, $field, $current[ $field ], $new, isset( $maps[ $field ] ) ? $maps[ $field ] : array(), 'saved' ) ) {
			return false;
		}
	}
	$rows = qtrad_originals_rows( $type, $id );
	if ( false === $rows ) {
		return false;
	}
	$intact = count( $rows ) === count( $fields );
	foreach ( $rows as $row ) {
		$intact = $intact && isset( $fields[ $row['field'] ] ) && $row['original'] === $current[ $row['field'] ] && $row['written'] === $fields[ $row['field'] ]['value'] && qtrad_original_is_intact( $row );
	}
	return $intact ? '' : 'damaged';
}

/**
 * Save one original with its readable version.
 *
 * @param array $new 'value' and 'language', as in qtrad_readable_post().
 */
function qtrad_originals_insert( $type, $id, $field, $old, $new, $map, $state ) {
	global $wpdb;
	// The address, because these copies are not reached by a search and replace when the site moves.
	$map = (string) wp_json_encode( array( 'home' => get_option( 'home' ), 'siteurl' => get_option( 'siteurl' ) ) + $map );
	// In hexadecimal, so that neither the connection nor wpdb can change a character.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
	return false !== $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->prefix}qtrad_originals (object_type, object_id, field, language, original, original_hash, written, written_hash, map, map_hash, edited, restored, questions, review_hash, state) VALUES (%s, %d, %s, %s, UNHEX(%s), %s, UNHEX(%s), %s, UNHEX(%s), %s, '', '', '', %s, %s)", $type, $id, $field, $new['language'], bin2hex( $old ), hash( 'sha256', $old ), bin2hex( $new['value'] ), hash( 'sha256', $new['value'] ), bin2hex( $map ), hash( 'sha256', $map ), qtrad_originals_review_hash( '', '', '' ), $state ) );
}

/** @return array[]|false Rows of an object by field. */
function qtrad_originals_rows( $type, $id ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}qtrad_originals WHERE object_type = %s AND object_id = %d ORDER BY id", $type, $id ), ARRAY_A );
	return '' === $wpdb->last_error ? array_column( $rows, null, 'field' ) : false;
}

/** @return int[]|false IDs of posts with rows in one of these states. */
function qtrad_originals_posts( $states, $after, $limit ) {
	global $wpdb;
	$in = implode( ',', array_fill( 0, count( $states ), '%s' ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The plugin's own table. $in holds one %s per state.
	$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT object_id FROM {$wpdb->prefix}qtrad_originals WHERE object_type = 'post' AND object_id > %d AND state IN ($in) ORDER BY object_id LIMIT %d", array_merge( array( $after ), $states, array( $limit ) ) ) );
	return '' === $wpdb->last_error ? array_map( 'intval', $ids ) : false;
}

function qtrad_originals_set_state( $type, $id, $state ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
	return false !== $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}qtrad_originals SET state = %s WHERE object_type = %s AND object_id = %d", $state, $type, $id ) );
}

/**
 * Second pass: write the readable versions of a batch of posts, or go on after an interruption.
 *
 * @return array|false next; written: number of posts; skipped: list of array( ID, field, reason ),
 *                     the reasons being those of qtrad_readable_save() and 'edited'.
 */
function qtrad_readable_write( $after = 0, $limit = 50, $label = '' ) {
	return qtrad_readable_batch( array( 'saved', 'writing' ), 'qtrad_readable_write_post', $after, $limit, $label );
}

/** Put the originals back where nothing was edited since. */
function qtrad_readable_undo( $after = 0, $limit = 50 ) {
	return qtrad_readable_batch( array( 'saved', 'writing', 'written' ), 'qtrad_readable_undo_post', $after, $limit );
}

function qtrad_readable_batch( $states, $callback, $after, $limit, $label = '' ) {
	$ids = qtrad_originals_posts( $states, $after, $limit );
	if ( false === $ids ) {
		return false;
	}
	$report = array( 'next' => 0, 'written' => 0, 'skipped' => array() );
	foreach ( $ids as $id ) {
		$reason = call_user_func( $callback, $id, $label );
		if ( false === $reason ) {
			return false;
		}
		if ( '' === $reason ) {
			++$report['written'];
		} else {
			$report['skipped'][] = array( $id, '', $reason );
		}
	}
	$report['next'] = count( $ids ) === $limit ? $id : 0;
	return $report;
}

/** @return string|false Empty when written, the reason when not, false on a database error. */
function qtrad_readable_write_post( $id, $label = '' ) {
	// A second round for a post saved by somebody in between.
	for ( $try = 0; $try < 3; $try++ ) {
		$rows = qtrad_originals_rows( 'post', $id );
		if ( ! $rows ) {
			return false === $rows ? false : 'unmarked';
		}
		if ( count( array_filter( $rows, 'qtrad_original_is_intact' ) ) !== count( $rows ) ) {
			return 'damaged';
		}
		$old  = array_column( $rows, 'original', 'field' );
		$new  = array_column( $rows, 'written', 'field' );
		$post = qtrad_readable_stored_post( $id );
		if ( ! $post ) {
			return 'deleted';
		}
		$current = array_intersect_key( $post, $old );
		if ( qtrad_same_texts( $current, $new ) ) {
			// Interrupted after writing.
			return qtrad_originals_set_state( 'post', $id, 'written' ) ? '' : false;
		}
		$writing = in_array( 'writing', array_column( $rows, 'state' ), true );
		if ( qtrad_same_texts( $current, $old ) ) {
			if ( ! qtrad_originals_set_state( 'post', $id, 'writing' ) ) {
				return false;
			}
			$written = qtrad_readable_replace( $id, $old, $new );
			if ( false === $written ) {
				return false;
			}
			if ( $written ) {
				return qtrad_originals_set_state( 'post', $id, 'written' ) ? '' : false;
			}
			// Somebody was faster. Only if that was an edit, and no other run may have written before it, can the row be replaced.
			$post = qtrad_readable_stored_post( $id );
			if ( ! $writing && $post && ! qtrad_same_texts( array_intersect_key( $post, $new ), $new ) && ! qtrad_originals_set_state( 'post', $id, 'saved' ) ) {
				return false;
			}
			continue;
		}
		if ( $writing ) {
			// It may have been written before the interruption and edited after it.
			return 'edited';
		}
		$result = qtrad_readable_post( $post, $label );
		$reason = qtrad_originals_save( 'post', $id, $post, $result['fields'], array( 'post_content' => $result['map'] ) );
		if ( '' !== $reason ) {
			return $reason;
		}
	}
	return 'edited';
}

/** @return string|false As qtrad_readable_write_post(). */
function qtrad_readable_undo_post( $id ) {
	$rows = qtrad_originals_rows( 'post', $id );
	if ( ! $rows ) {
		return false === $rows ? false : 'unmarked';
	}
	if ( count( array_filter( $rows, 'qtrad_original_is_intact' ) ) !== count( $rows ) ) {
		return 'damaged';
	}
	$old     = array_column( $rows, 'original', 'field' );
	$new     = array_column( $rows, 'written', 'field' );
	$post    = qtrad_readable_stored_post( $id );
	$current = $post ? array_intersect_key( $post, $old ) : array();
	if ( ! $post ) {
		return 'deleted';
	}
	if ( qtrad_same_texts( $current, $new ) ) {
		$written = qtrad_readable_replace( $id, $new, $old );
		if ( ! $written ) {
			return false === $written ? false : 'edited';
		}
		$post    = qtrad_readable_stored_post( $id );
		$current = $post ? array_intersect_key( $post, $old ) : array();
		if ( ! qtrad_same_texts( $current, $old ) ) {
			return 'edited';
		}
	} elseif ( ! qtrad_same_texts( $current, $old ) && in_array( 'saved', array_column( $rows, 'state' ), true ) ) {
		// Never written, only edited since. The post has its languages.
		$old = $current;
	}
	if ( ! qtrad_same_texts( $current, $old ) ) {
		return 'edited';
	}
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table. The originals are back in the post.
	return false !== $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}qtrad_originals WHERE object_type = 'post' AND object_id = %d", $id ) ) ? '' : false;
}

function qtrad_same_texts( $one, $two ) {
	ksort( $one );
	ksort( $two );
	return $one === $two;
}

/**
 * Replace texts of a post in one statement, only if all of them are still what they
 * were. No save hooks, no new modified date.
 *
 * @return int|false Number of posts changed, 0 or 1.
 */
function qtrad_readable_replace( $id, $old, $new ) {
	global $wpdb;
	$set   = array();
	$where = array();
	foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $column ) {
		if ( isset( $old[ $column ], $new[ $column ] ) ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One of the three names above.
			$set[]   = $wpdb->prepare( "$column = %s", $new[ $column ] );
			$where[] = $wpdb->prepare( "CAST($column AS BINARY) = %s", $old[ $column ] );
			// phpcs:enable
		}
	}
	if ( ! $set ) {
		return 0;
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above, caches cleared below.
	$changed = $wpdb->query( "UPDATE {$wpdb->posts} SET " . implode( ', ', $set ) . $wpdb->prepare( ' WHERE ID = %d AND ', $id ) . implode( ' AND ', $where ) );
	if ( $changed ) {
		clean_post_cache( $id );
	}
	return $changed;
}
