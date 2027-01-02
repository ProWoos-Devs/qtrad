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
 *
 * Two runs can meet at the same post, and a run can be stopped at any point. Whoever
 * works on a post first puts a token of its own into the rows, and only then reads them
 * and the post. Every later write and delete, that of the post included, is bound to
 * this token. So a run that has been overtaken cannot change anything any more.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Ends the work on one post: 'busy' (another run has taken over), 'edited' (the post is not what was read), 'large' or 'database'. */
class Qtrad_Readable_Stop extends Exception {}

function qtrad_originals_create_table() {
	global $wpdb;
	$collate = $wpdb->get_charset_collate();
	// The texts are binary, so that no change of the character set can alter them.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
	return false !== $wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}qtrad_originals (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, object_type varchar(20) NOT NULL, object_id bigint(20) unsigned NOT NULL, field varchar(64) NOT NULL, language varchar(10) NOT NULL, original longblob NOT NULL, original_hash char(64) NOT NULL, written longblob NOT NULL, written_hash char(64) NOT NULL, map longblob NOT NULL, map_hash char(64) NOT NULL, edited longblob NOT NULL, restored longblob NOT NULL, questions longblob NOT NULL, review_hash char(64) NOT NULL, state varchar(10) NOT NULL, token char(32) NOT NULL, PRIMARY KEY  (id), UNIQUE KEY object_field (object_type, object_id, field), KEY state (state, id)) {$collate}" );
}

/** Whether a row still holds what was saved. */
function qtrad_original_is_intact( $row ) {
	return hash( 'sha256', $row['original'] ) === $row['original_hash'] && hash( 'sha256', $row['written'] ) === $row['written_hash']
		&& qtrad_originals_map_hash( $row ) === $row['map_hash'] && qtrad_originals_review_hash( $row ) === $row['review_hash'];
}

function qtrad_originals_map_hash( $row ) {
	return hash( 'sha256', implode( ',', array( $row['object_type'], (int) $row['object_id'], $row['field'], $row['language'], $row['map'] ) ) );
}

function qtrad_originals_review_hash( $row ) {
	return hash( 'sha256', implode( ',', array( $row['state'], strlen( $row['edited'] ), strlen( $row['restored'] ), $row['edited'] . $row['restored'] . $row['questions'] ) ) );
}

/**
 * Run a statement that changes something.
 *
 * @throws Qtrad_Readable_Stop When the server would not take it, or reports an error.
 */
function qtrad_originals_query( $sql ) {
	global $wpdb;
	// wpdb keeps a long placeholder for every percent sign until it sends the statement.
	if ( strlen( $wpdb->remove_placeholder_escape( $sql ) ) > qtrad_originals_packet() ) {
		throw new Qtrad_Readable_Stop( 'large' );
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared by the callers.
	$changed = $wpdb->query( $sql );
	if ( false === $changed ) {
		throw new Qtrad_Readable_Stop( 'database' );
	}
	return (int) $changed;
}

/** The longest statement the server takes. */
function qtrad_originals_packet() {
	global $wpdb;
	static $size = 0;
	if ( ! $size ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A setting of the server.
		$size = (int) $wpdb->get_var( 'SELECT @@max_allowed_packet' );
	}
	return $size > 0 ? $size - 1024 : 1000000;
}

/**
 * Whether these texts can be merged and saved here.
 *
 * Measured with PHP 7.4, which needs the most: see the factors.
 *
 * @param string[] $texts Original, readable version and current text.
 * @param float    $spare Factor for what may be added later.
 */
function qtrad_readable_fits( $texts, $spare = 1 ) {
	wp_raise_memory_limit( 'admin' );
	$limit = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
	$need  = 0;
	$size  = 0;
	foreach ( $texts as $text ) {
		$need += 45 * strlen( $text ) + 1100 * substr_count( $text, '<' ) + 3300 * substr_count( $text, "\n\n" );
		$size  = max( $size, strlen( $text ) );
	}
	// One statement holds the edited text and the result in hexadecimal, and there can be a question with both of them.
	return ( $limit <= 0 || $need * $spare < $limit - memory_get_usage() ) && ( $spare > 1 ? 6 : 4 ) * $size * $spare + 65536 < qtrad_originals_packet();
}

/** Whether there is room to convert a post, before anything is parsed: the readable version is about as long as the original. */
function qtrad_readable_fits_converted( $row ) {
	$texts = array( $row['post_title'], $row['post_content'], $row['post_excerpt'] );
	return qtrad_readable_fits( array_merge( $texts, $texts ), 1.5 );
}

/**
 * After an error with one post: whether the database still answers, so that the others can be tried.
 */
function qtrad_readable_goes_on() {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Is there anybody?
	return '1' === (string) $wpdb->get_var( 'SELECT 1' );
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
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type, IF(LEFT(post_date_gmt, 4) = '0000', '', post_date) AS post_date, post_title, post_content, post_excerpt FROM {$wpdb->posts} WHERE ID > %d AND post_type IN ($in) AND post_status <> 'auto-draft' AND ( INSTR(post_title, '[:') OR INSTR(post_title, '{:') OR INSTR(post_title, '<!--:') OR INSTR(post_content, '[:') OR INSTR(post_content, '{:') OR INSTR(post_content, '<!--:') OR INSTR(post_excerpt, '[:') OR INSTR(post_excerpt, '{:') OR INSTR(post_excerpt, '<!--:') ) ORDER BY ID LIMIT %d", array_merge( array( $after ), $types, array( $limit ) ) ), ARRAY_A );
	return '' === $wpdb->last_error ? $rows : false;
}

/**
 * The stored, unfiltered texts of a post, null without one. Without a date for a draft that has no fixed one,
 * as WordPress gives it a new one with every save.
 *
 * @throws Qtrad_Readable_Stop When it cannot be read.
 */
function qtrad_readable_stored_post( $id ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Past every cache and filter.
	$post = $wpdb->get_row( $wpdb->prepare( "SELECT ID, post_type, IF(LEFT(post_date_gmt, 4) = '0000', '', post_date) AS post_date, post_title, post_content, post_excerpt FROM {$wpdb->posts} WHERE ID = %d", $id ), ARRAY_A );
	if ( '' !== $wpdb->last_error ) {
		throw new Qtrad_Readable_Stop( 'database' );
	}
	return $post;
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
		if ( ! qtrad_readable_fits_converted( $row ) || qtrad_readable_too_long( $row ) ) {
			$report['skipped'][] = array( (int) $row['ID'], '', 'large' );
			continue;
		}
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
	$report['next'] = count( $rows ) === (int) $limit ? (int) $row['ID'] : 0;
	return $report;
}

/**
 * First pass: save the originals of a batch of posts. The site does not change.
 *
 * @return array|false next; saved: number of posts; skipped as in the preview, with the
 *                     further reasons 'pending' (an older original waits to be restored),
 *                     'damaged' (the saved copy is not what was sent), 'large' (too long to be
 *                     brought back safely), 'charset' (the posts table cannot hold the readable
 *                     version, or the connection cannot carry the original), 'busy' (another run is
 *                     at it), 'edited' (at this moment) and 'database'.
 */
function qtrad_readable_save( $after = 0, $limit = 50, $label = '' ) {
	$rows = qtrad_readable_candidates( $after, $limit );
	if ( false === $rows ) {
		return false;
	}
	$report = array( 'next' => 0, 'saved' => 0, 'skipped' => array() );
	foreach ( $rows as $row ) {
		if ( ! qtrad_readable_fits_converted( $row ) || qtrad_readable_too_long( $row ) ) {
			$report['skipped'][] = array( (int) $row['ID'], '', 'large' );
			continue;
		}
		$result = qtrad_readable_post( $row, $label );
		foreach ( $result['skipped'] as $field => $reason ) {
			$report['skipped'][] = array( (int) $row['ID'], $field, $reason );
		}
		$reason = qtrad_originals_save( 'post', (int) $row['ID'], $row, $result['fields'], array( 'post_content' => $result['map'] ) );
		if ( false === $reason ) {
			if ( ! qtrad_readable_goes_on() ) {
				return false;
			}
			$reason = 'database';
		}
		if ( '' !== $reason ) {
			$report['skipped'][] = array( (int) $row['ID'], '', $reason );
		} elseif ( $result['fields'] ) {
			++$report['saved'];
		}
	}
	$report['next'] = count( $rows ) === (int) $limit ? (int) $row['ID'] : 0;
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
	try {
		return qtrad_originals_try_save( $type, $id, $current, $fields, $maps );
	} catch ( Qtrad_Readable_Stop $stop ) {
		return 'database' === $stop->getMessage() ? false : $stop->getMessage();
	}
}

function qtrad_originals_try_save( $type, $id, $current, $fields, $maps ) {
	global $wpdb;
	$rows = qtrad_originals_claim( $type, $id );
	if ( in_array( 'restoring', array_column( $rows, 'state' ), true ) ) {
		// Restored, but stopped before the copies were removed.
		if ( false === qtrad_readable_restore_post( $id ) ) {
			return false;
		}
		$rows = qtrad_originals_claim( $type, $id );
		$post = qtrad_readable_stored_post( $id );
		if ( ! $post || array_intersect_key( $post, $current ) !== array_intersect_key( $current, $post ) ) {
			return 'pending';
		}
	}
	if ( array_diff( array_column( $rows, 'state' ), array( 'saved' ) ) || qtrad_originals_were_written( $rows, $current ) ) {
		return 'pending';
	}
	$texts = array();
	foreach ( $fields as $field => $new ) {
		array_push( $texts, $current[ $field ], $new['value'], $new['value'] );
		if ( 'post' === $type && ! qtrad_readable_can_store( $field, $new['value'] ) ) {
			return 'charset';
		}
	}
	if ( 'post' === $type && $fields && ! qtrad_readable_can_read( $id ) ) {
		return 'charset';
	}
	// What could fail on the way back is not converted.
	if ( ! qtrad_readable_fits( $texts, 1.5 ) || ( 'post' === $type && qtrad_readable_too_long( $current ) ) ) {
		return 'large';
	}
	qtrad_originals_delete_rows( $rows, $current );
	$token = $rows ? reset( $rows )['token'] : bin2hex( random_bytes( 16 ) );
	qtrad_originals_insert( $type, $id, $current, $fields, $maps, 'saved', $token );
	$rows   = qtrad_originals_rows( $type, $id );
	$intact = count( $rows ) === count( $fields );
	foreach ( $rows as $row ) {
		if ( $row['token'] !== $token ) {
			return 'busy';
		}
		$intact = $intact && isset( $fields[ $row['field'] ] ) && $row['original'] === $current[ $row['field'] ] && $row['written'] === $fields[ $row['field'] ]['value'] && qtrad_original_is_intact( $row );
	}
	return $intact ? '' : 'damaged';
}

/** Whether a column of the posts table can hold a text. An old one in latin1 has no place for the name of every language. */
function qtrad_readable_can_store( $column, $text ) {
	global $wpdb;
	if ( ! preg_match( '/[\x80-\xff]/', $text ) ) {
		return true;
	}
	$charset = $wpdb->get_col_charset( $wpdb->posts, $column );
	if ( ! is_string( $charset ) || 'utf8mb4' === $charset || $charset === $wpdb->charset || ! preg_match( '/^[a-z0-9]+$/D', $charset ) ) {
		return true;
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The name of a character set.
	$same = $wpdb->get_var( $wpdb->prepare( "SELECT CONVERT(CONVERT(CONVERT(UNHEX(%s) USING utf8mb4) USING $charset) USING utf8mb4) = CAST(UNHEX(%s) AS BINARY)", bin2hex( $text ), bin2hex( $text ) ) );
	if ( null === $same || '' !== $wpdb->last_error ) {
		throw new Qtrad_Readable_Stop( 'database' );
	}
	return '1' === (string) $same;
}

/** Whether every character of a post gets through the connection, which can have a smaller character set than the table. */
function qtrad_readable_can_read( $id ) {
	global $wpdb;
	$charset = (string) $wpdb->charset;
	if ( 'utf8mb4' === $charset || ! preg_match( '/^[a-z0-9]+$/D', $charset ) ) {
		return true;
	}
	$same = array();
	foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $column ) {
		$same[] = "CAST(CONVERT(CONVERT($column USING $charset) USING utf8mb4) AS BINARY) = CAST(CONVERT($column USING utf8mb4) AS BINARY)";
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Column names and the name of a character set.
	$same = $wpdb->get_var( 'SELECT ' . implode( ' AND ', $same ) . $wpdb->prepare( " FROM {$wpdb->posts} WHERE ID = %d", $id ) );
	if ( '' !== $wpdb->last_error ) {
		throw new Qtrad_Readable_Stop( 'database' );
	}
	return '1' === (string) $same;
}

/** Whether a post has its readable version although its rows say that nothing was written. Then they are needed. */
function qtrad_originals_were_written( $rows, $current ) {
	foreach ( $rows as $field => $row ) {
		if ( isset( $current[ $field ] ) && $row['original'] !== $row['written'] && ! qtrad_has_lang_tags( $current[ $field ] ) && ( $current[ $field ] === $row['written'] || false !== strpos( $current[ $field ], 'qtrad-lang-' ) || qtrad_has_lang_tags( $row['original'] ) ) ) {
			// The readable version, or something else without the languages this copy still has.
			return true;
		}
	}
	return false;
}

/**
 * Save the originals of an object with their readable versions, all in one statement: with only
 * some of them, the object would be converted by halves.
 *
 * @param array $current Stored values by field.
 * @param array $fields  'value' and 'language' by field, as in qtrad_readable_post().
 * @param array $maps    More about a field, by field.
 */
function qtrad_originals_insert( $type, $id, $current, $fields, $maps, $state, $token ) {
	global $wpdb;
	$values = array();
	foreach ( $fields as $field => $new ) {
		$old = $current[ $field ];
		// The address, because these copies are not reached by a search and replace when the site moves. Type and date, because another post can get the ID.
		$map = (string) wp_json_encode( array( 'home' => get_option( 'home' ), 'siteurl' => get_option( 'siteurl' ), 'post_type' => isset( $current['post_type'] ) ? $current['post_type'] : '', 'post_date' => isset( $current['post_date'] ) ? $current['post_date'] : '' ) + ( 'post_content' === $field && ! isset( $fields['post_excerpt'] ) && isset( $current['post_excerpt'] ) ? array( 'plain_short' => md5( $current['post_excerpt'] ) ) : array() ) + ( isset( $maps[ $field ] ) ? $maps[ $field ] : array() ) );
		$row = array( 'object_type' => $type, 'object_id' => $id, 'field' => $field, 'language' => $new['language'], 'map' => $map, 'state' => $state, 'edited' => '', 'restored' => '', 'questions' => '' );
		// In hexadecimal, so that neither the connection nor wpdb can change a character.
		$values[] = $wpdb->prepare( "(%s, %d, %s, %s, UNHEX(%s), %s, UNHEX(%s), %s, UNHEX(%s), %s, '', '', '', %s, %s, %s)", $type, $id, $field, $new['language'], bin2hex( $old ), hash( 'sha256', $old ), bin2hex( $new['value'] ), hash( 'sha256', $new['value'] ), bin2hex( $map ), qtrad_originals_map_hash( $row ), qtrad_originals_review_hash( $row ), $state, $token );
	}
	if ( $values ) {
		qtrad_originals_query( "INSERT IGNORE INTO {$wpdb->prefix}qtrad_originals (object_type, object_id, field, language, original, original_hash, written, written_hash, map, map_hash, edited, restored, questions, review_hash, state, token) VALUES " . implode( ', ', $values ) );
	}
}

/**
 * Rows of an object by field.
 *
 * @throws Qtrad_Readable_Stop When they cannot be read.
 */
function qtrad_originals_rows( $type, $id ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}qtrad_originals WHERE object_type = %s AND object_id = %d ORDER BY id", $type, $id ), ARRAY_A );
	if ( '' !== $wpdb->last_error ) {
		throw new Qtrad_Readable_Stop( 'database' );
	}
	return array_column( $rows, null, 'field' );
}

/** Take over the rows of an object, and read them afterwards. The post is to be read after this too. */
function qtrad_originals_claim( $type, $id ) {
	global $wpdb;
	$token = bin2hex( random_bytes( 16 ) );
	qtrad_originals_query( $wpdb->prepare( "UPDATE {$wpdb->prefix}qtrad_originals SET token = %s WHERE object_type = %s AND object_id = %d", $token, $type, $id ) );
	$rows = qtrad_originals_rows( $type, $id );
	if ( array_diff( array_column( $rows, 'token' ), array( $token ) ) ) {
		throw new Qtrad_Readable_Stop( 'busy' );
	}
	return $rows;
}

/** After a statement that changed fewer rows than it should: stop if one of them belongs to another run now. */
function qtrad_originals_check( $rows ) {
	global $wpdb;
	$ids = implode( ',', array_map( 'intval', array_column( $rows, 'id' ) ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table; the list holds integers.
	$tokens = $wpdb->get_col( "SELECT token FROM {$wpdb->prefix}qtrad_originals WHERE id IN ($ids)" );
	if ( '' !== $wpdb->last_error ) {
		throw new Qtrad_Readable_Stop( 'database' );
	}
	if ( array_diff( $tokens, array( reset( $rows )['token'] ) ) ) {
		throw new Qtrad_Readable_Stop( 'busy' );
	}
	return count( $tokens );
}

/** Give all rows of an object another state, in one statement. */
function qtrad_originals_set_state( $rows, $state ) {
	global $wpdb;
	$hashes = '';
	foreach ( $rows as $field => $row ) {
		$rows[ $field ]['state'] = $state;
		$hashes                 .= $wpdb->prepare( ' WHEN %d THEN %s', $row['id'], qtrad_originals_review_hash( $rows[ $field ] ) );
	}
	$ids = implode( ',', array_map( 'intval', array_column( $rows, 'id' ) ) );
	if ( qtrad_originals_query( $wpdb->prepare( "UPDATE {$wpdb->prefix}qtrad_originals SET state = %s, review_hash = CASE id", $state ) . $hashes . " ELSE review_hash END WHERE id IN ($ids)" . $wpdb->prepare( ' AND token = %s', reset( $rows )['token'] ) ) < count( $rows ) && qtrad_originals_check( $rows ) < count( $rows ) ) {
		throw new Qtrad_Readable_Stop( 'busy' );
	}
	return $rows;
}

/**
 * IDs of posts with rows.
 *
 * @param string[]|false $states In one of these states; false: all.
 * @return int[]|false
 */
function qtrad_originals_posts( $states, $after, $limit ) {
	global $wpdb;
	$in = ' AND state IN (' . implode( ',', array_map( function ( $state ) use ( $wpdb ) { return $wpdb->prepare( '%s', $state ); }, $states ? $states : array() ) ) . ')';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table. The states are prepared above.
	$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT object_id FROM {$wpdb->prefix}qtrad_originals WHERE object_type = 'post' AND object_id > %d", $after ) . ( false === $states ? '' : $in ) . $wpdb->prepare( ' ORDER BY object_id LIMIT %d', $limit ) );
	return '' === $wpdb->last_error ? array_map( 'intval', $ids ) : false;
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
		try {
			$reason = call_user_func( $callback, $id, $label );
		} catch ( Qtrad_Readable_Stop $stop ) {
			$reason = $stop->getMessage();
		}
		if ( 'database' === $reason && ! qtrad_readable_goes_on() ) {
			return false;
		}
		if ( '' === $reason ) {
			++$report['written'];
		} else {
			$report['skipped'][] = array( $id, '', $reason );
		}
	}
	$report['next'] = count( $ids ) === (int) $limit ? $id : 0;
	return $report;
}

/**
 * Write the readable version of a post.
 *
 * @return string Empty when written, the reason when not.
 * @throws Qtrad_Readable_Stop When another run takes over, or on a database error.
 */
function qtrad_readable_write_post( $id, $label = '' ) {
	// Another round for a post saved by somebody in between.
	for ( $try = 0; $try < 3; $try++ ) {
		$rows = qtrad_originals_claim( 'post', $id );
		if ( ! $rows ) {
			return 'unmarked';
		}
		if ( count( array_filter( $rows, 'qtrad_original_is_intact' ) ) !== count( $rows ) ) {
			return 'damaged';
		}
		$states = array_column( $rows, 'state' );
		if ( array_diff( $states, array( 'saved', 'writing', 'written' ) ) ) {
			return 'pending';
		}
		$old  = array_column( $rows, 'original', 'field' );
		$new  = array_column( $rows, 'written', 'field' );
		$post = qtrad_readable_stored_post( $id );
		if ( ! $post ) {
			return 'deleted';
		}
		$current = array_intersect_key( $post, $old );
		if ( qtrad_same_texts( $current, $new ) ) {
			// Written by a run that was stopped, perhaps before it could clear the cache.
			clean_post_cache( $id );
			qtrad_originals_set_state( $rows, 'written' );
			return '';
		}
		if ( in_array( 'written', $states, true ) ) {
			return 'pending';
		}
		$writing = in_array( 'writing', $states, true );
		$more    = qtrad_same_texts( $current, $old ) && qtrad_readable_has_more( $post, $old, $label );
		if ( $writing && $more ) {
			// The post has its originals, so the rows can be replaced.
			$rows    = qtrad_originals_set_state( $rows, 'saved' );
			$writing = false;
		}
		if ( qtrad_same_texts( $current, $old ) && ! $more ) {
			$rows = qtrad_originals_set_state( $rows, 'writing' );
			if ( qtrad_readable_replace( $id, $old, $new, reset( $rows )['token'] ) ) {
				qtrad_originals_set_state( $rows, 'written' );
				return '';
			}
			// Somebody was faster. Only if that was an edit of the post with its languages, and nothing may have been written before it, can the rows be replaced.
			$post = qtrad_readable_stored_post( $id );
			$kept = (bool) $post;
			foreach ( $old as $field => $text ) {
				$kept = $kept && ( ! qtrad_has_lang_tags( $text ) || qtrad_has_lang_tags( $post[ $field ] ) );
			}
			if ( ! $writing && $kept ) {
				qtrad_originals_set_state( $rows, 'saved' );
			}
			continue;
		}
		if ( $writing || qtrad_originals_were_written( $rows, $current ) ) {
			// It may have been written before the interruption and edited after it.
			return 'edited';
		}
		if ( ! qtrad_readable_fits_converted( $post ) ) {
			// Grown since it was saved.
			return 'large';
		}
		$result = qtrad_readable_post( $post, $label );
		$reason = qtrad_originals_try_save( 'post', $id, $post, $result['fields'], array( 'post_content' => $result['map'] ) );
		if ( '' !== $reason ) {
			return false === $reason ? 'database' : $reason;
		}
	}
	return 'edited';
}

/** Whether a post has got languages since in a field that has no copy, for example the excerpt. */
function qtrad_readable_has_more( $post, $old, $label ) {
	foreach ( array_diff_key( array_intersect_key( $post, array( 'post_title' => 1, 'post_content' => 1, 'post_excerpt' => 1 ) ), $old ) as $text ) {
		if ( qtrad_has_lang_tags( $text ) ) {
			return ! qtrad_readable_fits_converted( $post ) || array_diff_key( qtrad_readable_post( $post, $label )['fields'], $old );
		}
	}
	return false;
}

/** Put the originals of a post back. Returns and throws as qtrad_readable_write_post(). */
function qtrad_readable_undo_post( $id ) {
	$rows = qtrad_originals_claim( 'post', $id );
	if ( ! $rows ) {
		return 'unmarked';
	}
	if ( count( array_filter( $rows, 'qtrad_original_is_intact' ) ) !== count( $rows ) ) {
		return 'damaged';
	}
	if ( array_diff( array_column( $rows, 'state' ), array( 'saved', 'writing', 'written' ) ) ) {
		return 'pending';
	}
	$old  = array_column( $rows, 'original', 'field' );
	$new  = array_column( $rows, 'written', 'field' );
	$post = qtrad_readable_stored_post( $id );
	if ( ! $post ) {
		return 'deleted';
	}
	$current = array_intersect_key( $post, $old );
	if ( qtrad_same_texts( $current, $new ) ) {
		qtrad_readable_replace( $id, $new, $old, reset( $rows )['token'] );
		$post    = qtrad_readable_stored_post( $id );
		$current = $post ? array_intersect_key( $post, $old ) : array();
	} elseif ( in_array( 'saved', array_column( $rows, 'state' ), true ) && ! qtrad_originals_were_written( $rows, $current ) ) {
		// Never written, only edited since. The post has its languages.
		$old = $current;
	}
	if ( ! qtrad_same_texts( $current, $old ) ) {
		return 'edited';
	}
	clean_post_cache( $id );
	qtrad_originals_delete_rows( $rows, $current );
	return '';
}

function qtrad_same_texts( $one, $two ) {
	ksort( $one );
	ksort( $two );
	return $one === $two;
}

/** Whether a title or excerpt is too long for its column, where the database would cut it. */
function qtrad_readable_too_long( $texts ) {
	return strlen( isset( $texts['post_title'] ) ? $texts['post_title'] : '' ) > 65535 || strlen( isset( $texts['post_excerpt'] ) ? $texts['post_excerpt'] : '' ) > 65535;
}

/**
 * Replace texts of a post in one statement, only if all of them are still what they
 * were and the rows with the originals still belong to this run. No save hooks, no
 * new modified date.
 *
 * @return int Number of posts changed, 0 or 1. After a lost connection it can be 0 although the post was written.
 */
function qtrad_readable_replace( $id, $old, $new, $token ) {
	global $wpdb;
	$set = array();
	foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $column ) {
		if ( isset( $old[ $column ], $new[ $column ] ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One of the three names above.
			$set[] = $wpdb->prepare( "$column = %s", $new[ $column ] );
		}
	}
	if ( ! $set ) {
		return 0;
	}
	// The lock makes a run that takes over wait for this statement.
	$changed = qtrad_originals_query( "UPDATE {$wpdb->posts} SET " . implode( ', ', $set ) . $wpdb->prepare( ' WHERE ID = %d', $id ) . qtrad_readable_where( array_intersect_key( $old, $new ) ) . $wpdb->prepare( " AND EXISTS (SELECT 1 FROM {$wpdb->prefix}qtrad_originals copies WHERE copies.object_type = 'post' AND copies.object_id = %d AND copies.token = %s LOCK IN SHARE MODE)", $id, $token ) );
	if ( $changed ) {
		clean_post_cache( $id );
	}
	return $changed;
}

/** Condition that a post still has exactly these texts. */
function qtrad_readable_where( $texts ) {
	global $wpdb;
	$charset = preg_match( '/^[a-z0-9]+$/D', (string) $wpdb->charset ) ? $wpdb->charset : 'utf8mb4';
	$where   = '';
	foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $column ) {
		if ( isset( $texts[ $column ] ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One of the three names above, and the name of a character set.
			$where .= $wpdb->prepare( " AND CAST(CONVERT($column USING $charset) AS BINARY) = CAST(%s AS BINARY)", $texts[ $column ] );
		}
	}
	return $where;
}
