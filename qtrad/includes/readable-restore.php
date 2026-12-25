<?php
/**
 * Brings the languages back into posts made readable, with the edits made since, and
 * keeps what somebody has to decide. Nothing here can be started yet; the tests call it.
 *
 * A post is restored in this order: the current texts, the result and the questions
 * are saved with the originals (restoring), the post is written in one statement if it
 * is still what was read, and is read back. Then the copies go, or wait for the
 * answers (review). An answer is saved first (answering) and written afterwards.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Restore a batch of posts, or go on after an interruption.
 *
 * @return array|false next; written: posts done; review: IDs of posts with open questions; skipped:
 *                     list of array( ID, field, reason ): 'damaged' copies, which stay as they are,
 *                     and 'edited' posts that somebody keeps saving. False on a database error.
 */
function qtrad_readable_restore( $after = 0, $limit = 50 ) {
	$ids = qtrad_originals_posts( array( 'saved', 'writing', 'written', 'restoring', 'answering' ), $after, $limit );
	if ( false === $ids ) {
		return false;
	}
	$report = array( 'next' => 0, 'written' => 0, 'review' => array(), 'skipped' => array() );
	foreach ( $ids as $id ) {
		$result = qtrad_readable_restore_post( $id );
		if ( false === $result ) {
			return false;
		}
		$report['written'] += in_array( $result['state'], array( 'done', 'review' ), true ) ? 1 : 0;
		if ( 'review' === $result['state'] ) {
			$report['review'][] = $id;
		} elseif ( 'done' !== $result['state'] && 'damaged' !== $result['state'] ) {
			$report['skipped'][] = array( $id, '', $result['state'] );
		}
		foreach ( $result['damaged'] as $field ) {
			$report['skipped'][] = array( $id, $field, 'damaged' );
		}
	}
	$report['next'] = count( $ids ) === $limit ? $id : 0;
	return $report;
}

/**
 * Restore one post.
 *
 * @return array|false state: 'done', 'review', 'edited', 'unmarked' or, with nothing but damaged copies,
 *                     'damaged'; damaged: fields whose copies are. False on a database error.
 */
function qtrad_readable_restore_post( $id ) {
	for ( $try = 0; $try < 3; $try++ ) {
		$all = qtrad_originals_rows( 'post', $id );
		if ( false === $all ) {
			return false;
		}
		$rows    = array_filter( $all, 'qtrad_original_is_intact' );
		$damaged = array_keys( array_diff_key( $all, $rows ) );
		if ( ! $rows ) {
			return array( 'state' => $all ? 'damaged' : 'unmarked', 'damaged' => $damaged );
		}
		$states = array_unique( array_column( $rows, 'state' ) );
		$post   = qtrad_readable_stored_post( $id );
		if ( null === $post && '' !== $GLOBALS['wpdb']->last_error ) {
			return false;
		}
		if ( ! $post || array( 'saved' ) === $states ) {
			// The post is gone, or was never changed.
			return qtrad_originals_delete_rows( $rows ) ? array( 'state' => 'done', 'damaged' => $damaged ) : false;
		}
		if ( in_array( 'answering', $states, true ) ) {
			$state = qtrad_readable_write_answers( $id, $rows );
			return false === $state ? false : array( 'state' => $state, 'damaged' => $damaged );
		}
		if ( array( 'review' ) === array_values( $states ) ) {
			return array( 'state' => 'review', 'damaged' => $damaged );
		}
		$current = array_intersect_key( $post, $rows );
		if ( in_array( 'review', $states, true ) ) {
			// Stopped while the questions were being opened, which only happens after the post was written.
			$same = qtrad_same_texts( $current, array_column( $rows, 'restored', 'field' ) );
			return qtrad_readable_restored( $id, $rows, $damaged, $same ? null : $current );
		}
		if ( empty( $lost ) && array( 'restoring' ) === array_values( $states ) ) {
			// Stopped before or after the post was written.
			$restored = array_column( $rows, 'restored', 'field' );
			if ( qtrad_same_texts( $current, $restored ) ) {
				return qtrad_readable_restored( $id, $rows, $damaged );
			}
			foreach ( $rows as $field => $row ) {
				if ( $row['restored'] !== $row['edited'] && ( $current[ $field ] === $row['restored'] || ( qtrad_has_lang_tags( $row['restored'] ) && qtrad_has_lang_tags( $current[ $field ] ) ) ) ) {
					// Written, and edited since.
					return qtrad_readable_restored( $id, $rows, $damaged, $current );
				}
			}
		}
		$merged = qtrad_readable_merge( qtrad_originals_read_maps( $rows ), $current );
		foreach ( $rows as $field => $row ) {
			$rows[ $field ] = array( 'edited' => $current[ $field ], 'restored' => $merged['fields'][ $field ], 'questions' => qtrad_originals_questions( $merged['questions'], $field, $rows ), 'state' => 'restoring' ) + $row;
			if ( ! qtrad_originals_save_review( $rows[ $field ] ) ) {
				return false;
			}
		}
		if ( qtrad_same_texts( $current, $merged['fields'] ) ) {
			return qtrad_readable_restored( $id, $rows, $damaged );
		}
		$written = qtrad_readable_replace( $id, $current, $merged['fields'] );
		if ( false === $written ) {
			return false;
		}
		// Somebody saved the post at this moment. That text is merged instead.
		$lost = ! $written;
		if ( $written ) {
			$post = qtrad_readable_stored_post( $id );
			if ( ! $post ) {
				return '' === $GLOBALS['wpdb']->last_error ? array( 'state' => 'edited', 'damaged' => $damaged ) : false;
			}
			$stored = array_intersect_key( $post, $rows );
			return qtrad_readable_restored( $id, $rows, $damaged, qtrad_same_texts( $stored, $merged['fields'] ) ? null : $stored );
		}
	}
	return array( 'state' => 'edited', 'damaged' => $damaged );
}

/**
 * The post is written: remove the copies, or keep them while something is open.
 *
 * @param array|null $other The stored texts if they are not the result.
 */
function qtrad_readable_restored( $id, $rows, $damaged, $other = null ) {
	$open = false;
	foreach ( $rows as $field => $row ) {
		$questions = json_decode( $row['questions'], true );
		$questions = is_array( $questions ) ? $questions : array();
		if ( $other && $other[ $field ] !== $row['restored'] && ! in_array( 'changed', array_column( $questions, 'reason' ), true ) ) {
			// Edited right after it was written, or not stored as sent. The original stays until somebody has looked.
			$questions[] = array( 'key' => 'changed-' . $field, 'field' => $field, 'reason' => 'changed', 'language' => '', 'old' => $row['restored'], 'new' => $other[ $field ], 'answers' => array( 'discard' ), 'answer' => '' );
			$rows[ $field ]['questions'] = (string) wp_json_encode( $questions, JSON_INVALID_UTF8_SUBSTITUTE );
		}
		$open = $open || $questions;
	}
	if ( ! $open ) {
		if ( ! qtrad_originals_delete_rows( $rows ) ) {
			return false;
		}
	} else {
		foreach ( $rows as $row ) {
			if ( ! qtrad_originals_save_review( array( 'state' => 'review' ) + $row ) ) {
				return false;
			}
		}
	}
	$post = get_post( $id );
	if ( $post ) {
		qtrad_index_languages( $id, $post );
	}
	return array( 'state' => $open ? 'review' : 'done', 'damaged' => $damaged );
}

/** Rows with their maps as arrays. */
function qtrad_originals_read_maps( $rows ) {
	foreach ( $rows as $field => $row ) {
		$map                   = json_decode( $row['map'], true );
		$rows[ $field ]['map'] = is_array( $map ) ? $map : array();
	}
	return $rows;
}

/** The questions of one field as stored. One about a field without a copy goes to the first row. */
function qtrad_originals_questions( $questions, $field, $rows ) {
	$first = (string) key( $rows );
	$mine  = array_values( array_filter( $questions, function ( $question ) use ( $field, $rows, $first ) {
		return ( isset( $rows[ $question['field'] ] ) ? $question['field'] : $first ) === $field;
	} ) );
	return $mine ? (string) wp_json_encode( $mine, JSON_INVALID_UTF8_SUBSTITUTE ) : '';
}

function qtrad_originals_save_review( $row ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
	return false !== $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}qtrad_originals SET edited = UNHEX(%s), restored = UNHEX(%s), questions = UNHEX(%s), review_hash = %s, state = %s WHERE id = %d", bin2hex( $row['edited'] ), bin2hex( $row['restored'] ), bin2hex( $row['questions'] ), qtrad_originals_review_hash( $row['edited'], $row['restored'], $row['questions'] ), $row['state'], $row['id'] ) );
}

/** Remove these copies, all in one statement. */
function qtrad_originals_delete_rows( $rows ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table; the list holds integers.
	return ! $rows || false !== $wpdb->query( "DELETE FROM {$wpdb->prefix}qtrad_originals WHERE id IN (" . implode( ',', array_map( 'intval', array_column( $rows, 'id' ) ) ) . ')' );
}

/** @return array[]|false Questions of a post, answered ones included. */
function qtrad_readable_questions( $id ) {
	$rows = qtrad_originals_rows( 'post', $id );
	if ( false === $rows ) {
		return false;
	}
	$list = array();
	foreach ( $rows as $row ) {
		$questions = 'saved' === $row['state'] ? null : json_decode( $row['questions'], true );
		$list      = array_merge( $list, is_array( $questions ) ? $questions : array() );
	}
	return $list;
}

/**
 * Answer a question.
 *
 * @param int    $id     Post ID.
 * @param string $key    Key of the question.
 * @param string $answer One of its answers.
 * @return string|false 'review' while others are open, 'done' after the last one; 'invalid', 'damaged', or 'edited'
 *                      when the text in question has been changed since, which leaves the question open. False on a database error.
 */
function qtrad_readable_answer( $id, $key, $answer ) {
	$rows = qtrad_originals_rows( 'post', $id );
	if ( false === $rows ) {
		return false;
	}
	if ( count( array_filter( $rows, 'qtrad_original_is_intact' ) ) !== count( $rows ) ) {
		return 'damaged';
	}
	foreach ( $rows as $field => $row ) {
		$questions = 'review' === $row['state'] ? json_decode( $row['questions'], true ) : null;
		foreach ( is_array( $questions ) ? $questions : array() as $i => $question ) {
			if ( $question['key'] !== $key || '' !== $question['answer'] || ! in_array( $answer, $question['answers'], true ) ) {
				continue;
			}
			$questions[ $i ]['answer'] = $answer;
			$rows[ $field ]            = array( 'questions' => (string) wp_json_encode( $questions, JSON_INVALID_UTF8_SUBSTITUTE ), 'state' => 'answering' ) + $row;
			return qtrad_originals_save_review( $rows[ $field ] ) ? qtrad_readable_write_answers( $id, $rows, $key ) : false;
		}
	}
	return 'invalid';
}

/** Write what the saved answers give, also after an interruption. */
function qtrad_readable_write_answers( $id, $rows, $last = '' ) {
	$answers = array();
	$notes   = array();
	foreach ( $rows as $field => $row ) {
		$questions = json_decode( $row['questions'], true );
		foreach ( is_array( $questions ) ? $questions : array() as $question ) {
			$answers[ $question['key'] ] = $question['answer'];
			if ( 'changed' === $question['reason'] ) {
				$notes[] = $question;
			}
		}
	}
	$edited   = array_column( $rows, 'edited', 'field' );
	$restored = array_column( $rows, 'restored', 'field' );
	$merged   = qtrad_readable_merge( qtrad_originals_read_maps( $rows ), $edited, $answers );
	$ready    = false;
	for ( $try = 0; $try < 3 && ! $ready; $try++ ) {
		$post = qtrad_readable_stored_post( $id );
		if ( ! $post ) {
			return '' === $GLOBALS['wpdb']->last_error && qtrad_originals_delete_rows( $rows ) ? 'done' : false;
		}
		$current = array_intersect_key( $post, $rows );
		$new     = array();
		foreach ( $rows as $field => $row ) {
			$new[ $field ] = qtrad_readable_later( $field, $current[ $field ], $restored[ $field ], $merged['fields'][ $field ] );
		}
		if ( in_array( null, $new, true ) ) {
			// Changed since in the same language. The question stays open.
			foreach ( $rows as $field => $row ) {
				$questions = json_decode( $row['questions'], true );
				foreach ( is_array( $questions ) ? $questions : array() as $i => $question ) {
					$questions[ $i ]['answer'] = '' === $last || $question['key'] === $last ? '' : $question['answer'];
				}
				if ( ! qtrad_originals_save_review( array( 'questions' => $questions ? (string) wp_json_encode( $questions, JSON_INVALID_UTF8_SUBSTITUTE ) : '', 'state' => 'review' ) + $row ) ) {
					return false;
				}
			}
			return 'edited';
		}
		$ready = qtrad_same_texts( $current, $new );
		if ( ! $ready ) {
			$written = qtrad_readable_replace( $id, $current, $new );
			if ( false === $written ) {
				return false;
			}
		}
	}
	if ( ! $ready ) {
		return 'edited';
	}
	$post = get_post( $id );
	if ( $post ) {
		qtrad_index_languages( $id, $post );
	}
	$questions = array_merge( $merged['questions'], $notes );
	$open      = array_filter( $questions, function ( $question ) use ( $answers ) { return '' === ( isset( $answers[ $question['key'] ] ) ? $answers[ $question['key'] ] : '' ); } );
	if ( ! $open ) {
		return qtrad_originals_delete_rows( $rows ) ? 'done' : false;
	}
	foreach ( $rows as $field => $row ) {
		if ( ! qtrad_originals_save_review( array( 'restored' => $merged['fields'][ $field ], 'questions' => qtrad_originals_questions( $questions, $field, $rows ), 'state' => 'review' ) + $row ) ) {
			return false;
		}
	}
	return 'review';
}

/**
 * A stored text after an answer. The post may have been edited since it was restored; then only the
 * languages the answer is about change, if they are still as restored.
 *
 * @return string|null Null when they are not.
 */
function qtrad_readable_later( $field, $current, $restored, $new ) {
	if ( $new === $restored || $current === $new ) {
		return $current;
	}
	if ( $current === $restored ) {
		return $new;
	}
	$now   = qtrad_language_blocks( $current );
	$old   = qtrad_language_blocks( $restored );
	$later = qtrad_language_blocks( $new );
	$langs = array_filter( qtrad_readable_languages( $restored ) ) + array_filter( qtrad_readable_languages( $new ) );
	if ( ! $langs || ! qtrad_has_lang_tags( $current ) ) {
		return null;
	}
	$changes = array();
	$done    = true;
	foreach ( $langs as $lang => $yes ) {
		$from = qtrad_readable_text( $old, $lang )['text'];
		$to   = qtrad_readable_text( $later, $lang )['text'];
		$is   = qtrad_readable_text( $now, $lang )['text'];
		if ( $from === $to || $is === $to ) {
			continue;
		}
		$done = false;
		if ( rtrim( $is ) !== rtrim( $from ) ) {
			return null;
		}
		$changes[] = qtrad_readable_change( (string) $lang, 0, strlen( $is ), $to, array( 'region' => array( 0, strlen( $is ) ) ) );
	}
	return $done ? $current : qtrad_readable_apply( $current, $changes );
}

/* Posts with accordions but without copies: duplicates, imports, or a lost table. */

/** @return int[]|false */
function qtrad_readable_unrecorded( $after = 0, $limit = 50 ) {
	global $wpdb;
	$types = qtrad_readable_accordion_types();
	$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Reads the stored texts. $in holds one %s per type.
	$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_type IN ($in) AND post_status <> 'auto-draft' AND INSTR(post_content, 'qtrad-lang-') AND INSTR(post_content, '<details') AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}qtrad_originals copies WHERE copies.object_type = 'post' AND copies.object_id = {$wpdb->posts}.ID AND copies.field = 'post_content') ORDER BY ID LIMIT %d", array_merge( array( $after ), $types, array( $limit ) ) ) );
	return '' === $wpdb->last_error ? array_map( 'intval', $ids ) : false;
}

/** Restore a batch of them. Report as qtrad_readable_restore(). */
function qtrad_readable_rebuild_posts( $after = 0, $limit = 50 ) {
	$ids = qtrad_readable_unrecorded( $after, $limit );
	if ( false === $ids ) {
		return false;
	}
	$report = array( 'next' => 0, 'written' => 0, 'review' => array(), 'skipped' => array() );
	foreach ( $ids as $id ) {
		$state = qtrad_readable_rebuild_post( $id );
		if ( false === $state ) {
			return false;
		}
		$report['written'] += in_array( $state, array( 'done', 'review' ), true ) ? 1 : 0;
		if ( 'review' === $state ) {
			$report['review'][] = $id;
		} elseif ( 'done' !== $state ) {
			$report['skipped'][] = array( $id, 'post_content', $state );
		}
	}
	$report['next'] = count( $ids ) === $limit ? $id : 0;
	return $report;
}

/**
 * Make a post from its accordions.
 *
 * @param bool $replace Somebody chose this for a post with a damaged original, which is given up.
 * @return string|false State as in qtrad_readable_restore_post(); 'unmarked' without accordions; 'pending' with an original.
 */
function qtrad_readable_rebuild_post( $id, $replace = false ) {
	$post = qtrad_readable_stored_post( $id );
	$rows = qtrad_originals_rows( 'post', $id );
	if ( false === $rows || ( ! $post && '' !== $GLOBALS['wpdb']->last_error ) ) {
		return false;
	}
	$parsed = $post && ! qtrad_has_lang_tags( $post['post_content'] ) && 1 === preg_match( '//u', $post['post_content'] . $post['post_title'] ) ? qtrad_readable_parse( $post['post_content'] ) : null;
	if ( ! $parsed || ! $parsed['sections'] ) {
		return 'unmarked';
	}
	if ( isset( $rows['post_content'] ) ) {
		if ( ! $replace || qtrad_original_is_intact( $rows['post_content'] ) ) {
			return 'pending';
		}
		if ( ! qtrad_originals_delete_rows( array( $rows['post_content'] ) ) ) {
			return false;
		}
		unset( $rows['post_content'] );
	}
	// The post as it is counts as the original, so that an interruption or an open question loses nothing.
	// The content last: only with it is the post taken for one of these.
	foreach ( array( 'post_title', 'post_content' ) as $field ) {
		if ( ! isset( $rows[ $field ] ) && false === qtrad_originals_insert( 'post', $id, $field, $post[ $field ], array( 'value' => $post[ $field ], 'language' => '' ), array( 'rebuild' => true ), 'written' ) ) {
			return false;
		}
	}
	$result = qtrad_readable_restore_post( $id );
	return $result ? $result['state'] : false;
}

/* Removing the copies. */

/**
 * What would be lost with the copies.
 *
 * @return array|false waiting: fields not restored yet; questions: open ones; damaged: fields; other: copies nobody needs any more.
 */
function qtrad_originals_count() {
	return qtrad_originals_sweep( false );
}

/**
 * Remove the copies nobody needs, or, after a second confirmation, all of them.
 *
 * @return array|false What was there before, as qtrad_originals_count().
 */
function qtrad_originals_delete( $everything = false ) {
	$count = qtrad_originals_sweep( ! $everything );
	if ( $count && $everything ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		return false === $wpdb->query( "DELETE FROM {$wpdb->prefix}qtrad_originals" ) ? false : $count;
	}
	return $count;
}

function qtrad_originals_sweep( $delete ) {
	global $wpdb;
	$count = array( 'waiting' => 0, 'questions' => 0, 'damaged' => 0, 'other' => 0 );
	$after = 0;
	do {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}qtrad_originals WHERE id > %d ORDER BY id LIMIT 20", $after ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			return false;
		}
		$other = array();
		foreach ( $rows as $row ) {
			$after = (int) $row['id'];
			if ( ! qtrad_original_is_intact( $row ) ) {
				++$count['damaged'];
				continue;
			}
			$questions = json_decode( $row['questions'], true );
			$open      = is_array( $questions ) ? count( array_filter( $questions, function ( $question ) { return '' === $question['answer']; } ) ) : 0;
			if ( 'saved' === $row['state'] ) {
				++$count['other'];
				$other[] = $row;
			} elseif ( in_array( $row['state'], array( 'review', 'answering' ), true ) ) {
				$count['questions'] += $open;
			} else {
				++$count['waiting'];
			}
		}
		if ( $delete && ! qtrad_originals_delete_rows( $other ) ) {
			return false;
		}
	} while ( $rows );
	return $count;
}
