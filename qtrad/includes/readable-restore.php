<?php
/**
 * Brings the languages back into posts made readable, with the edits made since, and
 * keeps what somebody has to decide. Nothing here can be started yet; the tests call it.
 *
 * A post is restored in this order: the current texts, the result and the questions
 * are saved with the originals (restoring), the post is written in one statement if it
 * is still what was read, and is read back. Then the copies go, or wait for the
 * answers (review). An answer is saved first (answering) and written afterwards.
 * Before all that the run takes over the rows, see readable-store.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Restore a batch of posts, or go on after an interruption.
 *
 * @return array|false next; written: posts done; review: IDs of posts with open questions; skipped:
 *                     list of array( ID, field, reason ): 'damaged' copies, which stay as they are, 'edited'
 *                     posts that somebody keeps saving, 'deleted' ones, whose copies stay too, and 'large',
 *                     'busy' and 'database' as in qtrad_readable_save(). False when the database is not working.
 */
function qtrad_readable_restore( $after = 0, $limit = 50 ) {
	$ids = qtrad_originals_posts( null, $after, $limit );
	return false === $ids ? false : qtrad_readable_restore_batch( $ids, $limit, 'qtrad_readable_restore_post' );
}

function qtrad_readable_restore_batch( $ids, $limit, $callback ) {
	$report = array( 'next' => 0, 'written' => 0, 'review' => array(), 'skipped' => array() );
	$errors = 0;
	foreach ( $ids as $id ) {
		$result = call_user_func( $callback, $id );
		$errors = false === $result ? $errors : 0;
		if ( false === $result ) {
			if ( ! qtrad_readable_goes_on( $errors ) ) {
				return false;
			}
			$result = array( 'state' => 'database', 'damaged' => array() );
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
 * @return array|false state: 'done', 'review', 'edited', 'deleted', 'large', 'busy', 'unmarked' or, with nothing but
 *                     damaged copies, 'damaged'; damaged: fields whose copies are. False on a database error.
 */
function qtrad_readable_restore_post( $id ) {
	try {
		return qtrad_readable_try_restore( $id );
	} catch ( Qtrad_Readable_Stop $stop ) {
		return 'database' === $stop->getMessage() ? false : array( 'state' => $stop->getMessage(), 'damaged' => array() );
	}
}

function qtrad_readable_try_restore( $id ) {
	for ( $try = 0; $try < 3; $try++ ) {
		$all     = qtrad_originals_claim( 'post', $id );
		$rows    = array_filter( $all, 'qtrad_original_is_intact' );
		$damaged = array_keys( array_diff_key( $all, $rows ) );
		if ( ! $rows ) {
			return array( 'state' => $all ? 'damaged' : 'unmarked', 'damaged' => $damaged );
		}
		$states = array_values( array_unique( array_column( $rows, 'state' ) ) );
		$post   = qtrad_readable_stored_post( $id );
		if ( ! $post ) {
			// Perhaps the posts are only being imported. The copies go with "Delete originals".
			return array( 'state' => 'deleted', 'damaged' => $damaged );
		}
		$current = array_intersect_key( $post, $rows );
		if ( array( 'saved' ) === $states && ! qtrad_originals_were_written( $rows, $current ) ) {
			// The post was never changed.
			qtrad_originals_delete_rows( $rows );
			return array( 'state' => 'done', 'damaged' => $damaged );
		}
		if ( in_array( 'answering', $states, true ) ) {
			return array( 'state' => qtrad_readable_write_answers( $id, $rows ), 'damaged' => $damaged );
		}
		if ( array( 'review' ) === $states ) {
			return array( 'state' => 'review', 'damaged' => $damaged );
		}
		if ( in_array( 'review', $states, true ) ) {
			// Stopped while the questions were being opened, which only happens after the post was written.
			$same = qtrad_same_texts( $current, array_column( $rows, 'restored', 'field' ) );
			return qtrad_readable_restored( $id, $rows, $damaged, $same ? null : $current );
		}
		if ( array( 'restoring' ) === $states ) {
			// Stopped before or after the post was written, or the answer to that got lost.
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
		if ( ! qtrad_readable_fits( array_merge( array_column( $rows, 'original' ), array_column( $rows, 'written' ), array_values( $current ) ) ) ) {
			return array( 'state' => 'large', 'damaged' => $damaged );
		}
		$merged = qtrad_readable_merge( qtrad_originals_read_maps( $rows ), $current );
		foreach ( $rows as $field => $row ) {
			$rows[ $field ] = array( 'edited' => $current[ $field ], 'restored' => $merged['fields'][ $field ], 'questions' => qtrad_originals_questions( $merged['questions'], $field, $rows ), 'state' => 'restoring' ) + $row;
			qtrad_originals_save_review( $rows[ $field ] );
		}
		if ( qtrad_same_texts( $current, $merged['fields'] ) ) {
			return qtrad_readable_restored( $id, $rows, $damaged );
		}
		if ( qtrad_readable_replace( $id, $current, $merged['fields'], reset( $rows )['token'] ) ) {
			$post = qtrad_readable_stored_post( $id );
			if ( ! $post ) {
				return array( 'state' => 'deleted', 'damaged' => $damaged );
			}
			$stored = array_intersect_key( $post, $rows );
			return qtrad_readable_restored( $id, $rows, $damaged, qtrad_same_texts( $stored, $merged['fields'] ) ? null : $stored );
		}
		// Somebody saved the post at this moment, and that text is merged instead. Or it was written before the connection was lost.
	}
	return array( 'state' => 'edited', 'damaged' => $damaged );
}

/**
 * The post is written: remove the copies, or keep them while something is open.
 *
 * @param array|null $other The stored texts if they are not the result.
 */
function qtrad_readable_restored( $id, $rows, $damaged, $other = null ) {
	// Also after a run that was stopped between writing the post and this.
	clean_post_cache( $id );
	$open = false;
	foreach ( $rows as $field => $row ) {
		$questions = json_decode( $row['questions'], true );
		$questions = is_array( $questions ) ? $questions : array();
		if ( $other && $other[ $field ] !== $row['restored'] && ! in_array( 'changed', array_column( $questions, 'reason' ), true ) ) {
			// Edited right after it was written, or not stored as sent. The original stays until somebody has looked.
			$questions[] = array( 'key' => 'changed-' . $field, 'field' => $field, 'reason' => 'changed', 'language' => '', 'old' => $row['restored'], 'new' => $other[ $field ], 'answers' => array( 'discard' ), 'answer' => '' );
			$rows[ $field ]['questions'] = qtrad_readable_json( $questions );
		}
		$open = $open || $questions;
	}
	if ( ! $open ) {
		qtrad_originals_delete_rows( $rows );
	} else {
		foreach ( $rows as $row ) {
			qtrad_originals_save_review( array( 'state' => 'review' ) + $row );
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
	return qtrad_readable_json( $mine );
}

/** Save the review data of a row, as long as it belongs to this run. */
function qtrad_originals_save_review( $row ) {
	global $wpdb;
	if ( ! qtrad_originals_query( $wpdb->prepare( "UPDATE {$wpdb->prefix}qtrad_originals SET edited = UNHEX(%s), restored = UNHEX(%s), questions = UNHEX(%s), review_hash = %s, state = %s WHERE id = %d AND token = %s", bin2hex( $row['edited'] ), bin2hex( $row['restored'] ), bin2hex( $row['questions'] ), qtrad_originals_review_hash( $row ), $row['state'], $row['id'], $row['token'] ) ) && ! qtrad_originals_check( array( $row ) ) ) {
		throw new Qtrad_Readable_Stop( 'busy' );
	}
}

/** Remove these copies of one object, all in one statement, as long as they belong to this run. */
function qtrad_originals_delete_rows( $rows ) {
	global $wpdb;
	if ( $rows && ! qtrad_originals_query( "DELETE FROM {$wpdb->prefix}qtrad_originals WHERE id IN (" . implode( ',', array_map( 'intval', array_column( $rows, 'id' ) ) ) . ')' . $wpdb->prepare( ' AND token = %s', reset( $rows )['token'] ) ) ) {
		qtrad_originals_check( $rows );
	}
}

/** @return array[]|false Questions of a post, answered ones included. */
function qtrad_readable_questions( $id ) {
	try {
		$rows = qtrad_originals_rows( 'post', $id );
	} catch ( Qtrad_Readable_Stop $stop ) {
		return false;
	}
	$list = array();
	foreach ( array_filter( $rows, 'qtrad_original_is_intact' ) as $row ) {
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
 * @return string|false 'review' while others are open, 'done' after the last one; 'invalid', 'damaged', 'busy', or 'edited'
 *                      when the text in question has been changed since, which leaves the question open. False on a database error.
 */
function qtrad_readable_answer( $id, $key, $answer ) {
	try {
		return qtrad_readable_try_answer( $id, $key, $answer );
	} catch ( Qtrad_Readable_Stop $stop ) {
		return 'database' === $stop->getMessage() ? false : $stop->getMessage();
	}
}

function qtrad_readable_try_answer( $id, $key, $answer ) {
	$all = qtrad_originals_claim( 'post', $id );
	if ( array_diff( array_column( array_filter( $all, 'qtrad_original_is_intact' ), 'state' ), array( 'review' ) ) ) {
		// A run was stopped while it opened the questions, or wrote another answer.
		qtrad_readable_try_restore( $id );
		$all = qtrad_originals_claim( 'post', $id );
	}
	$rows = array_filter( $all, 'qtrad_original_is_intact' );
	foreach ( $rows as $field => $row ) {
		$questions = 'review' === $row['state'] ? json_decode( $row['questions'], true ) : null;
		foreach ( is_array( $questions ) ? $questions : array() as $i => $question ) {
			if ( $question['key'] !== $key || '' !== $question['answer'] || ! in_array( $answer, $question['answers'], true ) ) {
				continue;
			}
			$questions[ $i ]['answer'] = $answer;
			$rows[ $field ]            = array( 'questions' => qtrad_readable_json( $questions ), 'state' => 'answering' ) + $row;
			qtrad_originals_save_review( $rows[ $field ] );
			return qtrad_readable_write_answers( $id, $rows, $key );
		}
	}
	return count( $rows ) < count( $all ) ? 'damaged' : 'invalid';
}

/** Questions as text, never empty by mistake. */
function qtrad_readable_json( $questions ) {
	return $questions ? (string) wp_json_encode( $questions, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : '';
}

/**
 * Write what the saved answers give, also after an interruption.
 *
 * @return string 'review', 'done' or 'edited'.
 */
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
			return 'deleted';
		}
		$current = array_intersect_key( $post, $rows );
		$new     = array();
		foreach ( $rows as $field => $row ) {
			$move          = qtrad_readable_move( $row, $current[ $field ] );
			$new[ $field ] = qtrad_readable_later( $current[ $field ], $move( $restored[ $field ] ), $move( $merged['fields'][ $field ] ) );
		}
		if ( in_array( null, $new, true ) ) {
			// Changed since in the same language. The question stays open.
			foreach ( $rows as $field => $row ) {
				$questions = json_decode( $row['questions'], true );
				foreach ( is_array( $questions ) ? $questions : array() as $i => $question ) {
					$questions[ $i ]['answer'] = '' === $last || $question['key'] === $last ? '' : $question['answer'];
				}
				qtrad_originals_save_review( array( 'questions' => qtrad_readable_json( $questions ), 'state' => 'review' ) + $row );
			}
			return 'edited';
		}
		$ready = qtrad_same_texts( $current, $new );
		if ( ! $ready ) {
			qtrad_readable_replace( $id, $current, $new, reset( $rows )['token'] );
		}
	}
	if ( ! $ready ) {
		return 'edited';
	}
	clean_post_cache( $id );
	$post = get_post( $id );
	if ( $post ) {
		qtrad_index_languages( $id, $post );
	}
	$questions = array_merge( $merged['questions'], $notes );
	$open      = array_filter( $questions, function ( $question ) use ( $answers ) { return '' === ( isset( $answers[ $question['key'] ] ) ? $answers[ $question['key'] ] : '' ); } );
	if ( ! $open ) {
		qtrad_originals_delete_rows( $rows );
		return 'done';
	}
	foreach ( $rows as $field => $row ) {
		qtrad_originals_save_review( array( 'restored' => $merged['fields'][ $field ], 'questions' => qtrad_originals_questions( $questions, $field, $rows ), 'state' => 'review' ) + $row );
	}
	return 'review';
}

/**
 * A stored text after an answer. The post may have been edited since it was restored; then only the
 * languages the answer is about change, if they are still as restored.
 *
 * @return string|null Null when they are not.
 */
function qtrad_readable_later( $current, $restored, $new ) {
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
	return false === $ids ? false : qtrad_readable_restore_batch( $ids, $limit, function ( $id ) {
		$state = qtrad_readable_rebuild_post( $id );
		return false === $state ? false : array( 'state' => 'damaged' === $state ? 'pending' : $state, 'damaged' => array() );
	} );
}

/**
 * Make a post from its accordions.
 *
 * @param bool $replace Somebody chose this for a post with damaged originals, which are given up.
 * @return string|false State as in qtrad_readable_restore_post(); 'unmarked' without accordions; 'pending' with an original
 *                      of the content, or while there are questions about the title or the excerpt.
 */
function qtrad_readable_rebuild_post( $id, $replace = false ) {
	try {
		return qtrad_readable_try_rebuild( $id, $replace );
	} catch ( Qtrad_Readable_Stop $stop ) {
		return 'database' === $stop->getMessage() ? false : $stop->getMessage();
	}
}

function qtrad_readable_try_rebuild( $id, $replace ) {
	$rows    = qtrad_originals_claim( 'post', $id );
	$intact  = array_filter( $rows, 'qtrad_original_is_intact' );
	$damaged = array_diff_key( $rows, $intact );
	if ( isset( $intact['post_content'] ) || ( isset( $rows['post_content'] ) && ! $replace ) ) {
		return 'pending';
	}
	if ( $intact ) {
		// Title and excerpt have originals, and come from them.
		qtrad_readable_try_restore( $id );
		$rows = qtrad_originals_claim( 'post', $id );
		if ( array_filter( $rows, 'qtrad_original_is_intact' ) ) {
			return 'pending';
		}
	}
	if ( $replace && $damaged ) {
		qtrad_originals_delete_rows( array_intersect_key( $rows, $damaged ) );
		$rows = array();
	}
	$post   = qtrad_readable_stored_post( $id );
	$parsed = $post && ! qtrad_has_lang_tags( $post['post_content'] ) && 1 === preg_match( '//u', $post['post_content'] . $post['post_title'] ) ? qtrad_readable_parse( $post['post_content'] ) : null;
	if ( ! $parsed || ! $parsed['sections'] ) {
		return $replace && $damaged ? 'done' : 'unmarked';
	}
	// The post as it is counts as the original, so that an interruption or an open question loses nothing.
	// The content last: only with it is the post taken for one of these.
	$token = bin2hex( random_bytes( 16 ) );
	foreach ( array( 'post_title', 'post_content' ) as $field ) {
		if ( ! isset( $rows[ $field ] ) ) {
			qtrad_originals_insert( 'post', $id, $field, $post[ $field ], array( 'value' => $post[ $field ], 'language' => '' ), array( 'rebuild' => true ), 'written', $token );
		}
	}
	return qtrad_readable_try_restore( $id )['state'];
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
	try {
		do {
			$ids = qtrad_originals_posts( false, $after, 50 );
			if ( false === $ids ) {
				return false;
			}
			foreach ( $ids as $after ) {
				$rows   = $delete ? qtrad_originals_claim( 'post', $after ) : qtrad_originals_rows( 'post', $after );
				$intact = array_filter( $rows, 'qtrad_original_is_intact' );
				$post   = qtrad_readable_stored_post( $after );
				$saved  = array_filter( $intact, function ( $row ) { return 'saved' === $row['state']; } );
				// Nobody needs the copies of a post that is gone or was never written.
				$other             = ! $post ? $intact : ( qtrad_originals_were_written( $saved, $post ) ? array() : $saved );
				$count['damaged'] += count( $rows ) - count( $intact );
				$count['other']   += count( $other );
				foreach ( array_diff_key( $intact, $other ) as $row ) {
					$questions = json_decode( $row['questions'], true );
					if ( in_array( $row['state'], array( 'review', 'answering' ), true ) ) {
						$count['questions'] += is_array( $questions ) ? count( array_filter( $questions, function ( $question ) { return '' === $question['answer']; } ) ) : 0;
					} else {
						++$count['waiting'];
					}
				}
				if ( $delete ) {
					qtrad_originals_delete_rows( $other );
				}
			}
		} while ( $ids );
	} catch ( Qtrad_Readable_Stop $stop ) {
		return false;
	}
	return $count;
}
