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
 * @return array|false next; written: posts done; review: IDs of posts with open questions, older ones included; skipped:
 *                     list of array( ID, field, reason ): 'damaged' copies, which stay as they are, 'edited'
 *                     posts that somebody keeps saving, 'deleted' ones, whose copies stay too, 'other' ones, which
 *                     only have the ID of the post the copies are from, and 'large',
 *                     'busy' and 'database' as in qtrad_readable_save(). False when the database is not working.
 */
function qtrad_readable_restore( $after = 0, $limit = 50 ) {
	$ids = qtrad_originals_posts( false, $after, $limit );
	return false === $ids ? false : qtrad_readable_restore_batch( $ids, $limit, 'qtrad_readable_restore_post' );
}

function qtrad_readable_restore_batch( $ids, $limit, $callback ) {
	$report = array( 'next' => 0, 'written' => 0, 'review' => array(), 'skipped' => array() );
	$allowed = (int) ini_get( 'max_execution_time' );
	$started = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
	foreach ( $ids as $n => $id ) {
		if ( $n && $allowed > 0 && microtime( true ) - $started > $allowed / 2 ) {
			// Half of the time this request may take is gone. The next post begins in a new request, so that the time
			// limit does not fall into a post that is merged quickly by itself.
			$report['next'] = $ids[ $n - 1 ];
			return $report;
		}
		$result = call_user_func( $callback, $id );
		if ( false === $result ) {
			if ( ! qtrad_readable_goes_on() ) {
				return false;
			}
			$result = array( 'state' => 'database', 'damaged' => array() );
		}
		$report['written'] += in_array( $result['state'], array( 'done', 'review' ), true ) && empty( $result['waiting'] ) ? 1 : 0;
		if ( 'review' === $result['state'] ) {
			$report['review'][] = $id;
		} elseif ( 'done' !== $result['state'] && 'damaged' !== $result['state'] ) {
			$report['skipped'][] = array( $id, '', $result['state'] );
		}
		foreach ( $result['damaged'] as $field ) {
			$report['skipped'][] = array( $id, $field, 'damaged' );
		}
	}
	$report['next'] = count( $ids ) === (int) $limit ? $id : 0;
	return $report;
}

/**
 * Restore one post.
 *
 * @return array|false state: 'done', 'review', 'edited', 'deleted', 'other', 'large', 'busy', 'unmarked' or, with nothing but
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
			qtrad_originals_delete_rows( $rows, $current );
			return array( 'state' => 'done', 'damaged' => $damaged );
		}
		if ( qtrad_readable_is_other( $rows, $post ) ) {
			return array( 'state' => 'other', 'damaged' => $damaged );
		}
		if ( qtrad_readable_is_outdated( $rows, $current ) ) {
			// No answer is in the post yet. Everything is asked again about the text as it is now.
			$states = array();
		}
		if ( in_array( 'answering', $states, true ) ) {
			return array( 'state' => qtrad_readable_write_answers( $id, $rows, true ), 'damaged' => $damaged );
		}
		if ( array( 'review' ) === $states ) {
			// Nothing to do but for a post that has lost its languages again, or whose last question went with a damaged copy.
			return array( 'waiting' => true ) + qtrad_readable_restored( $id, $rows, $damaged, $current, false );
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
		// A post whose merge once ended the whole request, by the time limit or the memory limit, is not merged again:
		// it keeps its original, and one entry holds the edited version. Every post after it would wait forever else.
		$long  = strlen( implode( '', $current ) ) > 4000;
		$tried = $long ? (array) get_option( 'qtrad_readable_slow', array() ) : array();
		$asked = array();
		if ( isset( $tried[ $id ] ) ) {
			$asked[] = array( 'key' => substr( hash( 'sha256', 'slow' . $id ), 0, 16 ), 'field' => 'post_content', 'reason' => 'slow', 'language' => '', 'old' => '', 'new' => '', 'answers' => array( 'discard' ), 'answer' => '', 'site' => qtrad_readable_site_now(), 'fields' => array_values( array_intersect( array( 'post_content', 'post_excerpt' ), array_keys( $rows ) ) ), 'lines' => array() );
		} elseif ( $long ) {
			update_option( 'qtrad_readable_slow', $tried + array( $id => time() ), false );
		}
		$merged = qtrad_readable_merge( qtrad_originals_read_maps( $rows ), $current, array(), $asked, array_diff_key( array_intersect_key( $post, array( 'post_excerpt' => true ) ), $rows ) );
		if ( $long ) {
			$tried = (array) get_option( 'qtrad_readable_slow', array() );
			unset( $tried[ $id ] );
			if ( $tried ) {
				update_option( 'qtrad_readable_slow', $tried, false );
			} else {
				delete_option( 'qtrad_readable_slow' );
			}
		}
		if ( qtrad_readable_too_long( $merged['fields'] ) ) {
			return array( 'state' => 'large', 'damaged' => $damaged );
		}
		if ( array_intersect( array( 'dragged', 'slow' ), array_column( $merged['questions'], 'reason' ) ) ) {
			// Nothing of this edit is merged. Where the post type keeps revisions, one has it after the entry is closed too.
			qtrad_readable_keep_edited( $id );
		}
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
 * Whether these are the copies of a post that is gone, and another one has got its ID: another type or
 * date, no accordion, and none of the texts qTrad wrote or saved. Drafts without a fixed date all count as having the same one. If it is the same post after all, somebody
 * has to say so, see qtrad_readable_same_post().
 */
function qtrad_readable_is_other( $rows, $post ) {
	$map = json_decode( reset( $rows )['map'], true );
	if ( empty( $map['post_type'] ) || ( $map['post_type'] === $post['post_type'] && $map['post_date'] === $post['post_date'] ) || false !== strpos( $post['post_content'], 'qtrad-lang-' ) ) {
		return false;
	}
	foreach ( $rows as $field => $row ) {
		if ( '' !== $post[ $field ] && in_array( $post[ $field ], array( $row['written'], $row['original'], $row['edited'], $row['restored'] ), true ) ) {
			return false;
		}
		// Edited in one language since it was restored.
		$now = qtrad_language_blocks( $post[ $field ] );
		$old = qtrad_language_blocks( $row['restored'] );
		foreach ( qtrad_has_lang_tags( $post[ $field ] ) ? array_filter( qtrad_readable_languages( $row['restored'] ) ) : array() as $lang => $yes ) {
			$text = trim( qtrad_readable_text( $now, $lang )['text'] );
			if ( '' !== $text && trim( qtrad_readable_text( $old, $lang )['text'] ) === $text ) {
				return false;
			}
		}
	}
	return true;
}

/**
 * Somebody says that a post listed as 'other' is the one the copies are from. The next run restores it.
 *
 * @return bool|null Null on a database error.
 */
function qtrad_readable_same_post( $id ) {
	global $wpdb;
	try {
		$rows = array_filter( qtrad_originals_claim( 'post', $id ), 'qtrad_original_is_intact' );
		$post = qtrad_readable_stored_post( $id );
		if ( ! $rows || ! $post ) {
			return false;
		}
		foreach ( $rows as $row ) {
			$row['map'] = (string) wp_json_encode( array( 'post_type' => $post['post_type'], 'post_date' => $post['post_date'] ) + (array) json_decode( $row['map'], true ) );
			if ( ! qtrad_originals_query( $wpdb->prepare( "UPDATE {$wpdb->prefix}qtrad_originals SET map = UNHEX(%s), map_hash = %s WHERE id = %d AND token = %s", bin2hex( $row['map'] ), qtrad_originals_map_hash( $row ), $row['id'], $row['token'] ) ) && ! qtrad_originals_check( array( $row ) ) ) {
				return false;
			}
		}
	} catch ( Qtrad_Readable_Stop $stop ) {
		return 'database' === $stop->getMessage() ? null : false;
	}
	return true;
}

/**
 * Somebody says that a post listed as 'other' is indeed another one. The copies of the one that is gone are removed.
 *
 * @return bool|null Null on a database error.
 */
function qtrad_readable_not_same_post( $id ) {
	try {
		$rows = qtrad_originals_claim( 'post', $id );
		$post = qtrad_readable_stored_post( $id );
		$good = array_filter( $rows, 'qtrad_original_is_intact' );
		if ( ! $post || ! $good || ! qtrad_readable_is_other( $good, $post ) ) {
			return false;
		}
		qtrad_originals_delete_rows( $rows, array_intersect_key( $post, $rows ) );
	} catch ( Qtrad_Readable_Stop $stop ) {
		return 'database' === $stop->getMessage() ? null : false;
	}
	return true;
}

/** Whether a post made from its accordions still waits for the first answer, and has been edited since. */
function qtrad_readable_is_outdated( $rows, $current ) {
	$map = isset( $rows['post_content'] ) ? json_decode( $rows['post_content']['map'], true ) : array();
	if ( empty( $map['rebuild'] ) || array( 'review' ) !== array_values( array_unique( array_column( $rows, 'state' ) ) ) || qtrad_has_lang_tags( $current['post_content'] ) ) {
		return false;
	}
	$edited = array_column( $rows, 'edited', 'field' );
	if ( qtrad_same_texts( $current, $edited ) || ! qtrad_same_texts( $edited, array_column( $rows, 'restored', 'field' ) ) || 1 !== preg_match( '//u', $current['post_content'] ) ) {
		return false;
	}
	return null !== qtrad_readable_parse( $current['post_content'] );
}

/** Whether a field that should have its languages does not have them, and nobody has decided that. */
function qtrad_readable_is_bare( $row, $text ) {
	return qtrad_has_lang_tags( $row['restored'] ) && ! qtrad_has_lang_tags( $text ) && ! qtrad_readable_is_kept( $row );
}

/**
 * How often a text has each of its words.
 *
 * @param int $kind 0: words and addresses, 1: opening tags and block settings, each with the word behind it, 2: words with the one before, which tells their order.
 */
function qtrad_readable_word_counts( $text, $kind = 0 ) {
	$counts = array();
	$last   = '';
	$tags   = array();
	$add    = function ( $word ) use ( &$counts ) {
		// Long ones as hashes, so that the questions stay small.
		$word            = strlen( $word ) > 32 ? md5( $word ) : $word;
		$counts[ $word ] = ( isset( $counts[ $word ] ) ? $counts[ $word ] : 0 ) + 1;
	};
	// One after the other, as in qtrad_readable_words().
	preg_replace_callback(
		'~<!--.*?-->|<[^<>]*>|[\p{L}\p{M}\p{N}_]+~us',
		function ( $match ) use ( $kind, $add, &$last, &$tags ) {
			$word = $match[0];
			if ( '<' !== $word[0] ) {
				if ( 1 !== $kind ) {
					$add( $kind ? $last . ' ' . $word : $word );
				}
				foreach ( $tags as $tag ) {
					$add( $tag . ' ' . $word );
				}
				$tags = array();
				$last = $word;
			} elseif ( 1 === $kind ) {
				// Without the word another paragraph somewhere else would count as this one.
				if ( ! preg_match( '~^<(?:/|!--\s+/wp:)~', $word ) ) {
					$tags[] = $word;
				}
			} elseif ( ! $kind && preg_match_all( '~\b(?:src|href)\s*=\s*(?:"[^"]+"|\'[^\']+\')~i', $word, $found ) ) {
				array_map( $add, $found[0] );
			}
			return '';
		},
		$text
	);
	array_map( $add, $tags );
	return $counts;
}

/**
 * What an answer has changed in each language: to see when somebody puts a text from before back.
 *
 * @return array[] By language: hash of the text before, and words with how often they were there before and after.
 *                 Tags only if no word is different: a paragraph more somewhere else has the same ones.
 */
function qtrad_readable_was( $before, $after ) {
	$was = array();
	$old = qtrad_language_blocks( $before );
	$new = qtrad_language_blocks( $after );
	$langs = array_filter( qtrad_readable_languages( $before ) ) + array_filter( qtrad_readable_languages( $after ) );
	// The others have what is common to all, and an answer can be about that.
	$langs += $langs ? array_fill_keys( qtrad_readable_site_now()['languages'], true ) : array();
	// A text without any language is the same for all.
	foreach ( $langs ? $langs : array( '' => true ) as $lang => $yes ) {
		$one = qtrad_readable_text( $old, $lang )['text'];
		$two = qtrad_readable_text( $new, $lang )['text'];
		if ( qtrad_readable_text_hash( $one ) === qtrad_readable_text_hash( $two ) ) {
			continue;
		}
		$words = array();
		for ( $kind = 0; $kind < 3 && ! $words; $kind++ ) {
			$one_counts = qtrad_readable_word_counts( $one, $kind );
			$two_counts = qtrad_readable_word_counts( $two, $kind );
			foreach ( $one_counts + $two_counts as $word => $count ) {
				$pair = array( isset( $one_counts[ $word ] ) ? $one_counts[ $word ] : 0, isset( $two_counts[ $word ] ) ? $two_counts[ $word ] : 0 );
				if ( $pair[0] !== $pair[1] && count( $words ) < 60 ) {
					$words[] = array( (string) $word, $pair[0], $pair[1] );
				}
			}
		}
		$was[ $lang ] = array( 'hash' => qtrad_readable_text_hash( $one ), 'kind' => $kind - 1, 'words' => $words );
	}
	return $was;
}

/** Without the line ends, which forms change. */
function qtrad_readable_text_hash( $text ) {
	return md5( rtrim( str_replace( "\r\n", "\n", $text ) ) );
}

/**
 * Whether a text is at least as much like it was before an answer as after it.
 *
 * @param string|null $goal The text with all answers. Another one can have the same words.
 * @param bool        $less Only whether it lacks, compared with that text, what the answer has changed.
 */
function qtrad_readable_is_before( $was, $text, $goal = null, $less = false ) {
	if ( ! $was['words'] ) {
		return ! $less && qtrad_readable_text_hash( $text ) === $was['hash'];
	}
	$counts = qtrad_readable_word_counts( $text, $was['kind'] );
	$all    = null === $goal ? array() : qtrad_readable_word_counts( $goal, $was['kind'] );
	$back   = 0;
	foreach ( $was['words'] as $word ) {
		$count = isset( $counts[ $word[0] ] ) ? $counts[ $word[0] ] : 0;
		$there = isset( $all[ $word[0] ] ) ? $all[ $word[0] ] : 0;
		$lacks = null !== $goal && ( $word[2] > $word[1] ? $there - $count >= $word[2] - $word[1] : $count - $there >= $word[1] - $word[2] );
		$back += $lacks || ( ! $less && ( $word[2] > $word[1] ? $count <= $word[1] : $count >= $word[1] ) );
	}
	return 2 * $back >= count( $was['words'] );
}

/**
 * The languages of a field that do not have a written answer any more.
 *
 * @param array[] $rows All fields: an answer about the content can have changed the title or the excerpt too.
 * @return string[] By key of the question and language.
 */
function qtrad_readable_lost_languages( $rows, $field, $text ) {
	$lost     = array();
	$restored = $rows[ $field ]['restored'];
	$bare     = ! qtrad_has_lang_tags( $text ) && qtrad_has_lang_tags( $restored );
	if ( $text === $restored || ( $bare && ! qtrad_readable_is_kept( $rows[ $field ] ) ) ) {
		return $lost;
	}
	$parts = array( qtrad_language_blocks( $text ), qtrad_language_blocks( $restored ) );
	$langs = array( array_filter( qtrad_readable_languages( $text ) ), array_filter( qtrad_readable_languages( $restored ) ) );
	$is    = function ( $which, $was, $lang, $less = false ) use ( $parts, $langs ) {
		// A text that had no languages can have been translated since. Then it is enough in one of them.
		foreach ( '' === (string) $lang && $langs[ $which ] ? $langs[ $which ] : array( $lang => true ) as $one => $yes ) {
			if ( ! qtrad_readable_is_before( $was, qtrad_readable_text( $parts[ $which ], $one )['text'], $which ? null : qtrad_readable_text( $parts[1], $one )['text'], $less ) ) {
				return false;
			}
		}
		return true;
	};
	// Without a text of its own a language that the site no longer has, or that was removed, has nothing that could be missing.
	$gone  = array();
	foreach ( $rows as $row ) {
		foreach ( (array) json_decode( $row['questions'], true ) as $question ) {
			$gone += empty( $question['was'][ $field ] ) ? array() : array_diff_key( $question['was'][ $field ], array_flip( qtrad_readable_site_now()['languages'] ), $langs[0], array( '' => true ) );
		}
	}
	$gone += array_diff_key( array_flip( qtrad_readable_removed( $rows[ $field ] ) ), $langs[0] );
	foreach ( $rows as $row ) {
		$questions = json_decode( $row['questions'], true );
		foreach ( is_array( $questions ) ? $questions : array() as $question ) {
			// Left without languages: only an answer that was written into that text can be missing.
			foreach ( empty( $question['written'] ) || empty( $question['was'][ $field ] ) || ( $bare && empty( $question['plain'] ) ) ? array() : $question['was'][ $field ] as $lang => $was ) {
				// Not when a later answer has taken it away. With two answers about one paragraph the result can have as many of its words as before.
				if ( ! isset( $gone[ $lang ] ) && $is( 0, $was, $lang ) && ( ! $is( 1, $was, $lang ) || $is( 0, $was, $lang, true ) ) ) {
					$lost[ $question['key'] . ' ' . $lang ] = (string) $lang;
				}
			}
		}
	}
	return $lost;
}

/** @return string[] The languages of a field that somebody has decided to remove. */
function qtrad_readable_removed( $row ) {
	$langs     = array();
	$questions = json_decode( $row['questions'], true );
	foreach ( is_array( $questions ) ? $questions : array() as $question ) {
		if ( isset( $question['reason'], $question['answer'], $question['language'] ) && 'removed' === $question['reason'] && 'remove' === $question['answer'] ) {
			$langs = array_merge( $langs, explode( ' ', $question['language'] ) );
		}
	}
	return $langs;
}

/** Whether somebody has decided to go on without the languages of a field. */
function qtrad_readable_is_kept( $row ) {
	$kept      = false;
	$questions = json_decode( $row['questions'], true );
	foreach ( is_array( $questions ) ? $questions : array() as $question ) {
		if ( isset( $question['reason'], $question['field'] ) && 'changed' === $question['reason'] && $question['field'] === $row['field'] && '' !== $question['answer'] && ! empty( $question['bare'] ) ) {
			$kept = 'discard' === $question['answer'];
		}
	}
	return $kept;
}

/** Whether a text without languages of its own is the readable version again, with the accordions. */
function qtrad_readable_is_top_again( $row, $text ) {
	return ! qtrad_has_lang_tags( $row['restored'] ) && ! qtrad_has_lang_tags( $text ) && false !== strpos( $text, 'qtrad-translations' ) && false !== strpos( $row['edited'], 'qtrad-translations' ) && false === strpos( $row['restored'], 'qtrad-translations' );
}

/**
 * The same text without the accordions, with what somebody has changed in it and with the answers so far.
 *
 * @return string|null Null when something in the accordions was changed too, or it cannot be told apart.
 */
function qtrad_readable_without_accordions( $row, $text ) {
	if ( $text === $row['edited'] ) {
		return $row['restored'];
	}
	$now = 1 === preg_match( '//u', $text ) ? qtrad_readable_parse( qtrad_readable_line_ends( $row['edited'], $text ) ) : null;
	$old = qtrad_readable_parse( $row['edited'] );
	if ( ! $now || ! $old || qtrad_readable_accordion_texts( $now ) !== qtrad_readable_accordion_texts( $old ) ) {
		return null;
	}
	$main = qtrad_readable_later( rtrim( $now['main'] ), rtrim( $old['main'] ), rtrim( $row['restored'] ) );
	$more = qtrad_readable_not_there( "\n\n" . trim( implode( "\n\n", array_map( 'trim', $now['loose'] ) ) ), implode( "\n\n", $old['loose'] ), '' );
	return null === $main ? null : rtrim( $main ) . $more;
}

/** The words in the accordions, in their order. */
function qtrad_readable_accordion_texts( $parsed ) {
	return array( preg_replace( '~\s+~', ' ', $parsed['label'] ), array_map( function ( $section ) { return preg_replace( '~\s+~', ' ', array( (string) $section['title'], (string) $section['body'] ) ); }, $parsed['sections'] ) );
}

/**
 * The post is written: remove the copies, or keep them while something is open.
 *
 * @param array|null $other The stored texts if they are not the result.
 * @param bool       $new   Whether it has just been written. Not so for one that waits for answers, where
 *                          edits are normal, but a text without its languages is not.
 */
function qtrad_readable_restored( $id, $rows, $damaged, $other = null, $new = true ) {
	$other = $other ? $other : array_column( $rows, 'restored', 'field' );
	// An editor that was open all the time, or a revision, has put a text back that is already in the result, or that somebody has decided about.
	$back = array();
	foreach ( $rows as $field => $row ) {
		if ( qtrad_readable_is_top_again( $row, $other[ $field ] ) ) {
			$without = qtrad_readable_without_accordions( $row, $other[ $field ] );
			if ( null !== $without ) {
				$back[ $field ] = $without;
			}
			continue;
		}
		$again = array_filter( (array) json_decode( $row['questions'], true ), function ( $question ) use ( $other, $field ) { return 'changed' === $question['reason'] && 'restored' === $question['answer'] && qtrad_readable_changed_key( $field, $other[ $field ] ) === $question['key']; } );
		if ( qtrad_readable_is_bare( $row, $other[ $field ] ) && ( $again || $other[ $field ] === $row['edited'] ) ) {
			// The old text has the old addresses. After a move an answer has already brought the new ones.
			$then           = array_filter( (array) json_decode( $row['questions'], true ), function ( $question ) { return ! empty( $question['moved'] ) && get_option( 'home' ) === $question['moved']; } );
			$then           = reset( $then );
			$move           = qtrad_readable_move( $row, $then ? '' : $other[ $field ], $then && isset( $then['site'] ) ? $then['site'] : null );
			$back[ $field ] = $move( $row['restored'] );
		}
	}
	if ( $back ) {
		$old = array_intersect_key( $other, $back );
		qtrad_readable_replace( $id, $old, $back, reset( $rows )['token'] );
		$post = qtrad_readable_stored_post( $id );
		if ( ! $post ) {
			return array( 'state' => 'deleted', 'damaged' => $damaged );
		}
		$other = array_intersect_key( $post, $rows );
	}
	// Also after a run that was stopped between writing the post and this.
	clean_post_cache( $id );
	$open   = false;
	// Null: to be saved, but only what is missing is asked about.
	$change = false !== $new;
	foreach ( $rows as $field => $row ) {
		$questions = json_decode( $row['questions'], true );
		$questions = is_array( $questions ) ? $questions : array();
		if ( qtrad_has_lang_tags( $other[ $field ] ) && qtrad_readable_is_kept( $row ) ) {
			// The languages are back, so the decision to go on without them has ended.
			$questions = array_values( array_filter( $questions, function ( $question ) { return 'changed' !== $question['reason'] || 'discard' !== $question['answer'] || empty( $question['bare'] ); } ) );
			$row['questions']            = qtrad_readable_json( $questions );
			$rows[ $field ]['questions'] = $row['questions'];
			$change                      = true;
		}
		$top       = qtrad_readable_is_top_again( $row, $other[ $field ] );
		$bare      = $top || qtrad_readable_is_bare( $row, $other[ $field ] );
		$lost      = qtrad_readable_lost_languages( $rows, $field, $other[ $field ] );
		$asked     = array_filter( $questions, function ( $question ) use ( $other, $field, $lost ) { return 'changed' === $question['reason'] && ( '' === $question['answer'] || ( ! $lost && 'discard' === $question['answer'] && qtrad_readable_changed_key( $field, $other[ $field ] ) === $question['key'] ) ); } );
		$kept      = ! $bare && qtrad_has_lang_tags( $row['restored'] ) && ! qtrad_has_lang_tags( $other[ $field ] );
		if ( $other[ $field ] !== ( isset( $back[ $field ] ) ? $back[ $field ] : $row['restored'] ) && ( $new || $bare || $lost ) && ( ! $kept || $lost ) && ! $asked ) {
			// Edited right after it was written, not stored as sent, without its languages, or as it was before an answer. The original stays until somebody has looked.
			$key         = qtrad_readable_changed_key( $field, $other[ $field ] );
			$questions   = array_values( array_filter( $questions, function ( $question ) use ( $key ) { return $question['key'] !== $key; } ) );
			$questions[] = array( 'key' => $key, 'field' => $field, 'reason' => 'changed', 'language' => '', 'old' => $row['restored'], 'new' => $other[ $field ], 'answers' => $top || qtrad_has_lang_tags( $row['restored'] ) || ( $lost && ! qtrad_has_lang_tags( $other[ $field ] ) ) ? array( 'restored', 'discard' ) : array( 'discard' ), 'answer' => '', 'site' => qtrad_readable_site_now(), 'lost' => (bool) $lost, 'bare' => qtrad_has_lang_tags( $row['restored'] ) && ! qtrad_has_lang_tags( $other[ $field ] ) );
			$rows[ $field ]['questions'] = qtrad_readable_json( $questions );
			$change = true;
		}
		$open = $open || array_filter( $questions, function ( $question ) { return '' === $question['answer']; } );
	}
	if ( ! $open ) {
		qtrad_originals_delete_rows( $rows, $other );
		// Before the revision, where another plugin can stop the run.
		qtrad_readable_index( $id );
		qtrad_readable_save_revision( $id );
	} elseif ( $change ) {
		foreach ( $rows as $row ) {
			qtrad_originals_save_review( array( 'state' => 'review' ) + $row );
		}
	}
	qtrad_readable_index( $id );
	return array( 'state' => $open ? 'review' : 'done', 'damaged' => $damaged );
}

/** A revision of the post as it is stored now, if WordPress keeps revisions of it and the newest one is another text. */
function qtrad_readable_keep_edited( $id ) {
	$post = get_post( $id );
	if ( ! $post || ! wp_revisions_enabled( $post ) ) {
		return;
	}
	clean_post_cache( $id );
	// The text is the stored one already, and a revision without what this user may not write would be another text.
	$filtered = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
	if ( $filtered ) {
		kses_remove_filters();
	}
	try {
		wp_save_post_revision( $id );
	} finally {
		if ( $filtered ) {
			kses_init_filters();
		}
	}
}

/**
 * After the copies are gone: a revision of the restored text, if there is one of the readable version that
 * somebody could go back to. Without it nothing in WordPress would have the translations any more.
 */
function qtrad_readable_save_revision( $id ) {
	global $wpdb;
	$post  = qtrad_readable_stored_post( $id );
	$where = array();
	foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $column ) {
		if ( $post && qtrad_has_lang_tags( $post[ $column ] ) ) {
			// One of the names above.
			$where[] = "( $column <> '' AND NOT INSTR($column, '[:') AND NOT INSTR($column, '{:') AND NOT INSTR($column, '<!--:') )";
		}
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Reads the stored revisions. $where holds column names only.
	if ( ! $where || ! $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision'", $id ) . ' AND ( ' . implode( ' OR ', $where ) . ' ) LIMIT 1' ) ) {
		return;
	}
	clean_post_cache( $id );
	// The text is the stored one already, and a revision without what this user may not write would be another text.
	$filtered = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
	if ( $filtered ) {
		kses_remove_filters();
	}
	try {
		wp_save_post_revision( $id );
	} finally {
		if ( $filtered ) {
			kses_init_filters();
		}
	}
}

/**
 * Whether an answer would leave a text, or one of its languages, empty although another question holds a text for it
 * that is not in the post: one that is still open, or was not taken.
 */
function qtrad_readable_empties( $field, $current, $new, $asked, $answers, $main ) {
	$open  = array();
	$loose = false;
	// Somebody has decided that these go, and that these stay or nothing yet.
	$gone  = array();
	$stay  = array();
	foreach ( $asked as $question ) {
		$answer = isset( $answers[ $question['key'] ] ) ? $answers[ $question['key'] ] : '';
		if ( in_array( $question['reason'], array( 'loose', 'unknown', 'new', 'twice' ), true ) && in_array( $answer, array( '', 'discard' ), true ) && '' !== trim( qtrad_readable_plain( $question['new'] ) ) ) {
			$open[] = $question['new'];
			$loose  = $loose || ( 'loose' === $question['reason'] && $question['field'] === $field );
		}
		if ( 'removed' === $question['reason'] && 'remove' === $answer ) {
			$gone += array_flip( explode( ' ', $question['language'] ) );
		} elseif ( 'removed' === $question['reason'] ) {
			$stay += array_flip( explode( ' ', $question['language'] ) );
		}
	}
	if ( '' === trim( (string) $current ) || $current === $new ) {
		return false;
	}
	$has = array_filter( qtrad_readable_languages( $current ) );
	if ( ! array_filter( qtrad_readable_languages( $new ) ) && '' === trim( qtrad_readable_text( qtrad_language_blocks( $new ), qtrad_default_language() )['text'] ) && ( $open || ( 'post_content' === $field && array_diff_key( $has, $gone, array( $main => true ) ) ) ) ) {
		// Never the whole post, unless each of the other languages was given up by name.
		return true;
	}
	foreach ( 'post_content' === $field ? array_keys( array_intersect_key( $has, $stay ) ) : array() as $lang ) {
		// The text of all languages is to go, and one of them is to stay.
		$words = qtrad_readable_own_words( $current, (string) $lang );
		if ( $words && 2 * count( array_intersect_key( $words, qtrad_readable_words( qtrad_readable_text( qtrad_language_blocks( $new ), (string) $lang )['text'] ) ) ) < count( $words ) ) {
			return true;
		}
	}
	if ( ! $open ) {
		return false;
	}
	$there = qtrad_readable_words( implode( ' ', $open ) );
	foreach ( array_keys( array_diff_key( array_filter( qtrad_readable_languages( $current ) ), $gone ) ) as $lang ) {
		$words = qtrad_readable_words( qtrad_readable_text( qtrad_language_blocks( $current ), (string) $lang )['text'] );
		if ( $words && '' === trim( qtrad_readable_text( qtrad_language_blocks( $new ), (string) $lang )['text'] ) && ( $loose || 2 * count( array_intersect_key( $words, $there ) ) >= count( $words ) ) ) {
			return true;
		}
	}
	return false;
}

/** The words only this language has. */
function qtrad_readable_own_words( $value, $lang ) {
	$text   = qtrad_readable_text( qtrad_language_blocks( $value ), $lang );
	$own    = implode( ' ', array_map( function ( $piece ) use ( $text ) { return substr( $text['text'], $piece[0], $piece[1] - $piece[0] ); }, $text['own'] ) );
	$common = array_filter( qtrad_readable_items( $value ), function ( $item ) { return '' === $item['lang']; } );
	return array_diff_key( qtrad_readable_words( $own ), qtrad_readable_words( implode( ' ', array_column( $common, 'text' ) ) ) );
}

function qtrad_readable_changed_key( $field, $text ) {
	return 'changed-' . $field . '-' . substr( md5( $text ), 0, 8 );
}

/**
 * Languages somebody wants to keep although their accordion was removed. The post can have lost them since.
 *
 * @param string $current The stored text.
 * @param string $goal    What it would be if nobody had edited it since.
 * @param bool   $must    Whether null is returned when a language cannot be put back.
 * @return string|null
 */
function qtrad_readable_bring_back( $current, $goal, $langs, $must ) {
	$there  = qtrad_readable_languages( $goal );
	$has    = qtrad_readable_languages( $current );
	$shared = array_filter( qtrad_readable_items( $goal ), function ( $item ) { return '' === $item['lang'] && '' !== trim( $item['text'] ); } );
	foreach ( $langs as $lang ) {
		if ( null === $current || empty( $there[ $lang ] ) || ! empty( $has[ $lang ] ) ) {
			$is = null === $current || empty( $there[ $lang ] ) ? array() : qtrad_readable_text( qtrad_language_blocks( $goal ), $lang );
			if ( $is && $must ) {
				$own   = implode( ' ', array_map( function ( $piece ) use ( $is ) { return substr( $is['text'], $piece[0], $piece[1] - $piece[0] ); }, $is['own'] ) );
				$words = array_diff_key( qtrad_readable_words( $own ), qtrad_readable_words( implode( ' ', array_column( $shared, 'text' ) ) ) );
				$then  = qtrad_readable_text( qtrad_language_blocks( $current ), $lang );
				$now   = qtrad_readable_words( $then['text'] );
				if ( ! $words ) {
					// All of them are in the text for all languages too: only what is its own now counts.
					$words = qtrad_readable_words( $own );
					$now   = qtrad_readable_words( implode( ' ', array_map( function ( $piece ) use ( $then ) { return substr( $then['text'], $piece[0], $piece[1] - $piece[0] ); }, $then['own'] ) ) );
				}
				// The language is there, but with next to nothing of what is to be brought back.
				$current = $words && 2 * count( array_intersect_key( $words, $now ) ) < count( $words ) ? null : $current;
			}
			continue;
		}
		$text    = qtrad_readable_text( qtrad_language_blocks( $goal ), $lang )['text'];
		$back    = $has && ! $shared ? qtrad_readable_apply( $current, array( qtrad_readable_change( $lang, PHP_INT_MAX, PHP_INT_MAX, $text ) ) ) : null;
		$current = null === $back && ! $must ? $current : $back;
	}
	return $current;
}

/** Record the languages of a post, and do not keep it in memory: a run may go over thousands. */
function qtrad_readable_index( $id ) {
	$post = get_post( $id );
	if ( $post ) {
		qtrad_index_languages( $id, $post );
	}
	wp_cache_delete( $id, 'posts' );
	wp_cache_delete( $id, 'post_meta' );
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

/**
 * Remove these copies of one object, all in one statement, as long as they belong to this run.
 *
 * @param array|false|null $texts What the post must have at this moment, whatever was read before, perhaps from
 *                                another server or an older state; false: the post must be gone; null: no condition.
 * @throws Qtrad_Readable_Stop 'edited' when the post is not so.
 */
function qtrad_originals_delete_rows( $rows, $texts ) {
	global $wpdb;
	if ( ! $rows ) {
		return;
	}
	$id   = reset( $rows )['object_id'];
	$only = null === $texts ? '' : ' AND ' . ( $texts ? '' : 'NOT ' ) . 'EXISTS (SELECT 1 FROM ' . $wpdb->posts . $wpdb->prepare( ' WHERE ID = %d', $id ) . ( $texts ? qtrad_readable_where( $texts ) : '' ) . ' LOCK IN SHARE MODE)';
	if ( ! qtrad_originals_query( "DELETE FROM {$wpdb->prefix}qtrad_originals WHERE id IN (" . implode( ',', array_map( 'intval', array_column( $rows, 'id' ) ) ) . ')' . $wpdb->prepare( ' AND token = %s', reset( $rows )['token'] ) . $only ) && qtrad_originals_check( $rows ) ) {
		throw new Qtrad_Readable_Stop( 'edited' );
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

/** How much longer an answer can make the copies, at most, for each language. */
function qtrad_readable_answer_adds( $question, $answer ) {
	if ( 'discard' === $answer || 'changed' === $question['reason'] ) {
		// Nothing goes in, or the text is there already.
		return 0;
	}
	return strlen( $question['new'] ) + min( 9000, 2000 + 3 * strlen( qtrad_readable_json( array( $question['old'], $question['new'] ) ) ) );
}

/**
 * Answer a question.
 *
 * @param int    $id     Post ID.
 * @param string $key    Key of the question.
 * @param string $answer One of its answers.
 * @return string|false 'review' while others are open, 'done' after the last one; 'invalid', 'damaged', 'busy', 'other', 'large', or 'edited'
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
		// A run was stopped while it opened the questions, or wrote another answer. Or this one.
		$mine = false;
		foreach ( $all as $row ) {
			$mine = $mine || array_filter( (array) json_decode( $row['questions'], true ), function ( $question ) use ( $key, $answer ) { return $question['key'] === $key && $question['answer'] === $answer; } );
		}
		$state = qtrad_readable_try_restore( $id )['state'];
		if ( $mine && in_array( $state, array( 'done', 'review' ), true ) ) {
			return $state;
		}
		if ( 'large' === $state ) {
			return $state;
		}
		$all = qtrad_originals_claim( 'post', $id );
	}
	$rows = array_filter( $all, 'qtrad_original_is_intact' );
	$post = $rows ? qtrad_readable_stored_post( $id ) : null;
	if ( $post && qtrad_readable_is_other( $rows, $post ) ) {
		return 'other';
	}
	if ( $post && qtrad_readable_is_outdated( $rows, array_intersect_key( $post, $rows ) ) ) {
		// The question is asked again about the text as it is now.
		qtrad_readable_try_restore( $id );
		return 'edited';
	}
	foreach ( $post ? $rows : array() as $field => $row ) {
		$asked = array_filter( (array) json_decode( $row['questions'], true ), function ( $question ) { return 'changed' === $question['reason'] && '' === $question['answer']; } );
		if ( 'review' === $row['state'] && ! $asked && ( qtrad_readable_is_top_again( $row, $post[ $field ] ) || qtrad_readable_is_bare( $row, $post[ $field ] ) || qtrad_readable_lost_languages( $rows, $field, $post[ $field ] ) ) ) {
			// Somebody has saved the post without its languages, or as it was before an answer. That comes first.
			qtrad_readable_try_restore( $id );
			$all  = qtrad_originals_claim( 'post', $id );
			$rows = array_filter( $all, 'qtrad_original_is_intact' );
			break;
		}
	}
	foreach ( $rows as $field => $row ) {
		$questions = 'review' === $row['state'] ? json_decode( $row['questions'], true ) : null;
		foreach ( is_array( $questions ) ? $questions : array() as $i => $question ) {
			if ( $question['key'] !== $key || '' !== $question['answer'] || ! in_array( $answer, $question['answers'], true ) ) {
				continue;
			}
			if ( ! qtrad_readable_answer_fits( $rows, $post ? $post : array() ) ) {
				return 'large';
			}
			$questions[ $i ]['answer'] = $answer;
			$rows[ $field ]            = array( 'questions' => qtrad_readable_json( $questions ), 'state' => 'answering' ) + $row;
			// All in hexadecimal, and with what the answer changes: 60 words for each language and field.
			$langs = count( array_filter( qtrad_readable_languages( $row['original'] ) ) + array_filter( qtrad_readable_languages( $row['restored'] ) ) ) + 1;
			if ( 2 * ( strlen( $row['edited'] ) + strlen( $row['restored'] ) + strlen( $rows[ $field ]['questions'] ) + $langs * qtrad_readable_answer_adds( $question, $answer ) ) + 65536 > qtrad_originals_packet() ) {
				return 'large';
			}
			return qtrad_readable_write_answers( $id, $rows );
		}
	}
	return count( $rows ) < count( $all ) ? 'damaged' : 'invalid';
}

/** Questions as text, never empty by mistake. */
function qtrad_readable_json( $questions ) {
	return $questions ? (string) wp_json_encode( $questions, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : '';
}

/** Before an answer is stored: one that needs too much memory would stop every later run at this post. */
function qtrad_readable_answer_fits( $rows, $post = array() ) {
	foreach ( $rows as $field => $row ) {
		// It can have grown since.
		$rows[ $field ]['edited'] = isset( $post[ $field ] ) && strlen( $post[ $field ] ) > strlen( $row['edited'] ) ? $post[ $field ] : $row['edited'];
	}
	return qtrad_readable_fits( array_merge( array_column( $rows, 'original' ), array_column( $rows, 'written' ), array_column( $rows, 'edited' ) ) );
}

/**
 * Write what the saved answers give, also after an interruption.
 *
 * @param bool $again After an interruption: they can be in the post already.
 * @return string 'review', 'done', 'large', 'deleted', 'edited', or 'empties' when another question has to be answered first.
 */
function qtrad_readable_write_answers( $id, $rows, $again = false ) {
	if ( $again && ! qtrad_readable_answer_fits( $rows ) ) {
		return 'large';
	}
	$answers = array();
	$written = array();
	$kept    = array();
	$flat    = array();
	$notes   = array();
	$asked   = array();
	$open    = array();
	foreach ( $rows as $field => $row ) {
		$questions = json_decode( $row['questions'], true );
		foreach ( is_array( $questions ) ? $questions : array() as $question ) {
			$answers[ $question['key'] ] = $question['answer'];
			$written[ $question['key'] ] = empty( $question['written'] ) ? '' : $question['answer'];
			if ( ! empty( $question['written'] ) && isset( $question['was'] ) ) {
				$kept[ $question['key'] ] = $question['was'];
				$flat[ $question['key'] ] = ! empty( $question['plain'] );
			}
			if ( '' !== $question['answer'] && empty( $question['written'] ) ) {
				$open[] = $question;
			}
			if ( 'changed' === $question['reason'] ) {
				$notes[] = $question;
			} else {
				$asked[] = $question;
			}
		}
	}
	$sites    = array_column( array_merge( $asked, $notes ), 'site' );
	$edited   = array_column( $rows, 'edited', 'field' );
	$restored = array_column( $rows, 'restored', 'field' );
	$before   = $restored;
	$merged   = array( 'fields' => $restored, 'questions' => array() );
	if ( $asked ) {
		// An answer changes what is different with it and without it, and nothing else.
		$maps   = qtrad_originals_read_maps( $rows );
		$before = qtrad_readable_merge( $maps, $edited, $written, $asked )['fields'];
		$merged = qtrad_readable_merge( $maps, $edited, $answers, $asked );
	}
	$goal = array();
	foreach ( $rows as $field => $row ) {
		$goal[ $field ] = qtrad_readable_later( $restored[ $field ], $before[ $field ], $merged['fields'][ $field ] );
		$goal[ $field ] = null === $goal[ $field ] ? $merged['fields'][ $field ] : $goal[ $field ];
	}
	foreach ( $again ? array() : $rows as $row ) {
		if ( 'answering' === $row['state'] ) {
			// Only now: a time limit reached before this leaves an open question, and no answer that stops every later run.
			qtrad_originals_save_review( $row );
		}
	}
	$refuse = function ( $other ) use ( $rows ) {
		// The questions stay open.
		foreach ( $rows as $field => $row ) {
			$questions = json_decode( $row['questions'], true );
			foreach ( is_array( $questions ) ? $questions : array() as $i => $question ) {
				$questions[ $i ]['answer'] = empty( $question['written'] ) ? '' : $question['answer'];
				if ( isset( $other[ $question['key'] ] ) ) {
					$questions[ $i ]['new'] = $other[ $question['key'] ];
					$questions[ $i ]['key'] = qtrad_readable_changed_key( $field, $other[ $question['key'] ] );
				}
			}
			qtrad_originals_save_review( array( 'questions' => qtrad_readable_json( $questions ), 'state' => 'review' ) + $row );
		}
		return 'edited';
	};
	$ready  = false;
	$sent   = array();
	$moved  = '';
	for ( $try = 0; $try < 4 && ! $ready; $try++ ) {
		$post = qtrad_readable_stored_post( $id );
		if ( ! $post ) {
			return 'deleted';
		}
		$current = array_intersect_key( $post, $rows );
		$new     = array();
		$other   = array();
		foreach ( $rows as $field => $row ) {
			$move          = qtrad_readable_move( $row, $current[ $field ], $sites ? $sites[0] : null );
			$target        = $move( $goal[ $field ] );
			$moved         = $target !== $goal[ $field ] ? get_option( 'home' ) : $moved;
			$new[ $field ] = $current[ $field ] === $move( $restored[ $field ] ) ? $target : qtrad_readable_later( $current[ $field ], $move( $before[ $field ] ), $move( $merged['fields'][ $field ] ), $again || $try );
			// An answer that leaves something never empties a text.
			$new[ $field ] = '' === trim( (string) $new[ $field ] ) && '' !== trim( $merged['fields'][ $field ] ) && '' !== trim( $current[ $field ] ) ? null : $new[ $field ];
			$adds          = array_filter( $open, function ( $question ) { return ! in_array( $question['answer'], array( 'remove', 'discard' ), true ); } );
			$about         = in_array( $field, array_column( $open, 'field' ), true );
			if ( null === $new[ $field ] && ! $adds && ( ! $about || ! array_filter( qtrad_readable_languages( $current[ $field ] ) ) ) ) {
				// Nothing is left that this could take away, or it is in a title edited since, which the question did not show.
				$new[ $field ] = $current[ $field ];
			}
			foreach ( $open as $question ) {
				if ( $question['field'] === $field && 'changed' === $question['reason'] && 'restored' === $question['answer'] && $current[ $field ] !== $target ) {
					if ( $question['new'] === $current[ $field ] ) {
						$new[ $field ] = qtrad_readable_answers_back( $current[ $field ], $target, qtrad_readable_lost_languages( $rows, $field, $current[ $field ] ), ! empty( $question['lost'] ), qtrad_readable_removed( $rows[ $field ] ) );
					} else {
						// Not the text any more that the question was about.
						$other[ $question['key'] ] = $current[ $field ];
					}
				} elseif ( 'removed' === $question['reason'] && 'keep' === $question['answer'] && null !== $new[ $field ] ) {
					$new[ $field ] = qtrad_readable_bring_back( $new[ $field ], $target, explode( ' ', $question['language'] ), 'post_content' === $field );
				}
			}
		}
		foreach ( $other || in_array( null, $new, true ) || $sent ? array() : $rows as $field => $row ) {
			if ( qtrad_readable_empties( $field, $current[ $field ], $new[ $field ], $asked, $answers, $row['language'] ) ) {
				// What would go now is only in the text of another question. That one has to be answered first, or both alike.
				$refuse( array() );
				return 'empties';
			}
		}
		if ( $other || in_array( null, $new, true ) ) {
			// Changed since in the same place.
			return $refuse( $other );
		}
		$ready = qtrad_same_texts( $current, $new );
		if ( ! $ready && qtrad_readable_too_long( $new ) ) {
			$refuse( array() );
			return 'large';
		}
		if ( ! $ready && $try < 3 && qtrad_readable_replace( $id, $current, $new, reset( $rows )['token'] ) ) {
			// It is in the post. Whatever is different now was changed after that.
			foreach ( $new as $field => $text ) {
				$sent[ $field ] = array( $current[ $field ], $text );
			}
			$post = qtrad_readable_stored_post( $id );
			if ( ! $post ) {
				return 'deleted';
			}
			$new   = array_intersect_key( $post, $rows );
			$ready = true;
		}
	}
	if ( ! $ready ) {
		return $refuse( array() );
	}
	clean_post_cache( $id );
	qtrad_readable_index( $id );
	foreach ( $open as $question ) {
		if ( 'changed' === $question['reason'] && 'discard' === $question['answer'] ) {
			// Decided for the answers that are missing now, not for later ones.
			$field = $question['field'];
			$gone  = qtrad_readable_lost_languages( $rows, $field, $new[ $field ] );
			// A text without any language had none of the answers.
			foreach ( qtrad_has_lang_tags( $question['new'] ) ? array_intersect_key( qtrad_readable_lost_languages( $rows, $field, $question['new'] ), $gone ) : $gone as $name => $lang ) {
				unset( $kept[ substr( $name, 0, strrpos( $name, ' ' ) ) ][ $field ][ $lang ] );
			}
		}
	}
	$questions = array_merge( $merged['questions'], $notes );
	$just      = array_column( $open, 'key' );
	$questions = array_values( array_filter( $questions, function ( $question ) use ( $just, $new ) {
		// An earlier "leave it" was about the text of that time. With an answer in a language since then the same text is asked about again.
		return 'changed' !== $question['reason'] || 'discard' !== $question['answer'] || in_array( $question['key'], $just, true ) || ! isset( $new[ $question['field'] ] ) || ! qtrad_has_lang_tags( $new[ $question['field'] ] );
	} ) );
	$was       = array();
	foreach ( $rows as $field => $row ) {
		$move          = qtrad_readable_move( $row, $new[ $field ], $sites ? $sites[0] : null );
		$was[ $field ] = isset( $sent[ $field ] ) ? qtrad_readable_was( ...$sent[ $field ] ) : qtrad_readable_was( $move( $before[ $field ] ), $move( $merged['fields'][ $field ] ) );
	}
	foreach ( $questions as $i => $question ) {
		if ( ! empty( $answers[ $question['key'] ] ) ) {
			// This one is in the post now, and stays if another answer cannot be written.
			$small           = 'changed' === $question['reason'] ? array( 'old' => '', 'new' => '', 'bare' => ! empty( $question['bare'] ) && ! qtrad_has_lang_tags( $new[ $question['field'] ] ) ) : array();
			$questions[ $i ] = $small + array( 'answer' => $answers[ $question['key'] ], 'written' => true, 'moved' => $moved, 'was' => isset( $kept[ $question['key'] ] ) ? $kept[ $question['key'] ] : $was, 'plain' => isset( $flat[ $question['key'] ] ) ? $flat[ $question['key'] ] : ! qtrad_has_lang_tags( $new[ $question['field'] ] ) && qtrad_has_lang_tags( $goal[ $question['field'] ] ) ) + $question;
		}
	}
	foreach ( $rows as $field => $row ) {
		$rows[ $field ] = array( 'restored' => $goal[ $field ], 'questions' => qtrad_originals_questions( $questions, $field, $rows ), 'state' => 'review' ) + $row;
	}
	foreach ( $rows as $field => $row ) {
		if ( qtrad_readable_is_bare( $row, $new[ $field ] ) || qtrad_readable_lost_languages( $rows, $field, $new[ $field ] ) ) {
			// The copies must not go while the post is without its languages, or without an answer that was written.
			return qtrad_readable_restored( $id, $rows, array(), $new, null )['state'];
		}
	}
	if ( ! array_filter( $questions, function ( $question ) { return empty( $question['written'] ); } ) ) {
		try {
			qtrad_originals_delete_rows( $rows, $new );
			qtrad_readable_save_revision( $id );
			return 'done';
		} catch ( Qtrad_Readable_Stop $stop ) {
			if ( 'edited' !== $stop->getMessage() ) {
				throw $stop;
			}
		}
		// Saved by somebody in this moment. The answers are in the post, and what is there now is looked at once more.
		foreach ( $rows as $row ) {
			qtrad_originals_save_review( $row );
		}
		$post = qtrad_readable_stored_post( $id );
		try {
			$lost = false;
			foreach ( $post ? $rows : array() as $field => $row ) {
				// An editor that was open since before the answer can have saved the text without it.
				$move = qtrad_readable_move( $row, $post[ $field ], $sites ? $sites[0] : null );
				$lost = $lost || $post[ $field ] !== qtrad_readable_later( $post[ $field ], $move( $before[ $field ] ), $move( $merged['fields'][ $field ] ), true );
			}
			return $post ? qtrad_readable_restored( $id, $rows, array(), array_intersect_key( $post, $rows ), $lost )['state'] : 'deleted';
		} catch ( Qtrad_Readable_Stop $stop ) {
			if ( 'edited' !== $stop->getMessage() ) {
				throw $stop;
			}
			// The next run deletes the copies.
			return 'done';
		}
	}
	foreach ( $rows as $row ) {
		qtrad_originals_save_review( $row );
	}
	return 'review';
}

/**
 * The result again in the languages that have lost an answer. The others keep what somebody has written since.
 *
 * @param string[] $removed Languages that somebody has decided to remove.
 */
function qtrad_readable_answers_back( $current, $target, $langs, $was_lost = false, $removed = array() ) {
	if ( ! $langs && $was_lost ) {
		// It has come back by itself, and what was written since stays.
		return $current;
	}
	if ( in_array( '', $langs, true ) ) {
		// It was for all languages.
		return $target;
	}
	foreach ( array_diff_key( array_intersect_key( array_flip( $langs ), array_flip( $removed ) ), array_filter( qtrad_readable_languages( $target ) ) ) as $lang => $yes ) {
		if ( qtrad_has_lang_tags( $target ) && isset( array_filter( qtrad_readable_languages( $current ) )[ $lang ] ) && array_diff( array_keys( array_filter( qtrad_readable_languages( $current ) ) ), array( $lang ) ) ) {
			// It was removed, and goes completely.
			$current = qtrad_readable_without_language( $current, (string) $lang );
			$langs   = array_values( array_diff( $langs, array( (string) $lang ) ) );
			$gone    = true;
		}
	}
	if ( ! $langs && ! empty( $gone ) ) {
		return $current;
	}
	$now     = qtrad_language_blocks( $current );
	$goal    = qtrad_language_blocks( $target );
	$changes = array();
	$edited  = false;
	foreach ( array_filter( qtrad_readable_languages( $current ) ) + array_filter( qtrad_readable_languages( $target ) ) as $lang => $yes ) {
		$is = qtrad_readable_text( $now, $lang )['text'];
		$to = qtrad_readable_text( $goal, $lang )['text'];
		if ( in_array( (string) $lang, $langs, true ) ) {
			$changes[ $lang ] = $to;
		} elseif ( qtrad_readable_text_hash( $is ) !== qtrad_readable_text_hash( $to ) ) {
			$edited = true;
		}
	}
	$back = $langs && $edited ? qtrad_readable_give( $current, $changes ) : null;
	return null === $back ? $target : $back;
}

/**
 * Give languages another text, while every other language keeps what it has.
 *
 * @param string   $current The stored text.
 * @param string[] $texts   Language => its whole text.
 * @return string|null Null when that is not possible.
 */
function qtrad_readable_give( $current, $texts ) {
	$now   = qtrad_language_blocks( $current );
	$whole = array();
	$parts = array();
	foreach ( $texts as $lang => $to ) {
		$is      = qtrad_readable_text( $now, $lang )['text'];
		$whole[] = qtrad_readable_change( (string) $lang, 0, strlen( $is ), $to, array( 'region' => array( 0, strlen( $is ) ) ) );
		// Only the paragraphs that differ, so what is common to all languages beside them stays common.
		$one   = qtrad_readable_paragraphs( $is );
		$two   = qtrad_readable_paragraphs( $to );
		$size  = min( count( $one ), count( $two ) );
		$first = 0;
		while ( $first < $size && $one[ $first ] === $two[ $first ] ) {
			++$first;
		}
		$last = 0;
		while ( $last < $size - $first && $one[ count( $one ) - 1 - $last ] === $two[ count( $two ) - 1 - $last ] ) {
			++$last;
		}
		$from    = strlen( implode( '', array_slice( $one, 0, $first ) ) );
		$end     = strlen( $is ) - strlen( implode( '', array_slice( $one, count( $one ) - $last ) ) );
		$parts[] = qtrad_readable_change( (string) $lang, $from, $end, implode( '', array_slice( $two, $first, count( $two ) - $first - $last ) ), array( 'region' => array( $from, $end ) ) );
	}
	$langs = array_unique( array_merge( qtrad_readable_site_now()['languages'], array_map( 'strval', array_keys( array_filter( qtrad_readable_languages( $current ) ) + $texts ) ) ) );
	$has   = array_filter( qtrad_readable_languages( $current ) ) + $texts;
	foreach ( array( array( $parts, $langs ), array( $whole, $langs ), array( $parts, null ), array( $whole, null ) ) as $try ) {
		// A language without any text of its own is shown in another one, so only if nothing else is possible it does not keep what is common to all.
		$changes = $try[0];
		$langs   = null === $try[1] ? array_map( 'strval', array_keys( $has ) ) : $try[1];
		$new     = qtrad_readable_apply( $current, $changes );
		$later   = null === $new ? array() : qtrad_language_blocks( $new );
		$wrong   = null === $new ? $langs : array_filter( $langs, function ( $lang ) use ( $now, $later, $texts ) {
			$is = isset( $texts[ $lang ] ) ? $texts[ $lang ] : qtrad_readable_text( $now, $lang )['text'];
			return qtrad_readable_text_hash( $is ) !== qtrad_readable_text_hash( qtrad_readable_text( $later, $lang )['text'] );
		} );
		if ( ! $wrong ) {
			return $new;
		}
	}
	return null;
}

/** @return string[] The paragraphs and blocks of a text, each with the blank lines before it. */
function qtrad_readable_paragraphs( $text ) {
	$list = array();
	$part = '';
	foreach ( preg_split( '~(?=\n[ \t\r]*\n)~', $text ) as $piece ) {
		$part .= $piece;
		// Blank lines in a block do not divide it.
		if ( '' !== trim( $part ) && substr_count( $part, '<!-- wp:' ) === substr_count( $part, '<!-- /wp:' ) + substr_count( $part, '/-->' ) ) {
			$list[] = $part;
			$part   = '';
		}
	}
	return '' === trim( $part ) ? $list : array_merge( $list, array( $part ) );
}

/**
 * Put new paragraphs into a text that has been edited at the same place.
 *
 * @param string $from The text before the edit.
 * @param string $to   The same with the new paragraphs.
 * @param string $is   The text as it is now.
 * @param bool   $end  Whether they may go to the end if nothing beside them is as it was.
 * @return string|null Null when it is more than new paragraphs, or their place is not certain.
 */
function qtrad_readable_put_in( $from, $to, $is, $end ) {
	$old   = array_map( 'trim', qtrad_readable_paragraphs( $from ) );
	$parts = qtrad_readable_paragraphs( $to );
	$new   = array_map( 'trim', $parts );
	$size  = count( $old );
	$added = count( $new ) - $size;
	$first = 0;
	while ( $first < $size && isset( $new[ $first ] ) && $old[ $first ] === $new[ $first ] ) {
		++$first;
	}
	if ( $added < 1 || array_slice( $old, $first ) !== array_slice( $new, $first + $added ) ) {
		return null;
	}
	$list = qtrad_readable_paragraphs( $is );
	$now  = array_map( 'trim', $list );
	$last = $size - $first;
	if ( $first && array_slice( $now, 0, $first ) === array_slice( $old, 0, $first ) ) {
		$at = $first;
	} elseif ( $last && count( $now ) >= $last && array_slice( $now, -$last ) === array_slice( $old, $first ) ) {
		$at = count( $now ) - $last;
	} elseif ( $end || ! $last ) {
		$at = count( $now );
	} else {
		return null;
	}
	$more = trim( qtrad_readable_not_there( implode( '', array_slice( $parts, $first, $added ) ), $is, $from ) );
	if ( '' === $more ) {
		return $is;
	}
	$line = false !== strpos( $is, "\r\n" ) ? "\r\n\r\n" : "\n\n";
	return implode( $line, array_filter( array( rtrim( implode( '', array_slice( $list, 0, $at ) ) ), $more, ltrim( implode( '', array_slice( $list, $at ) ), "\r\n" ) ), 'strlen' ) );
}

/** A text without one of its languages. */
function qtrad_readable_without_language( $text, $lang ) {
	$result = '';
	$is     = '';
	$now    = '';
	$mark   = '';
	$close  = '';
	foreach ( qtrad_language_blocks( $text ) as $block ) {
		if ( preg_match( '/^(<!--:|\[:|\{:)([a-z]{2,3})?(-->|\]|\})$/iD', $block, $match ) ) {
			$is    = strtolower( $match[2] );
			$mark  = $block;
			$close = $match[1] . $match[3];
			continue;
		}
		if ( $is === $lang ) {
			continue;
		}
		$result .= $is === $now ? '' : $mark;
		$now     = $is;
		$result .= $block;
	}
	return $result . ( '' === $now ? '' : $close );
}

/**
 * What is to be added at the end of a text, without the paragraphs that somebody has already put there.
 *
 * @param string $before The text as it was. A paragraph it had already has not been put there.
 */
function qtrad_readable_not_there( $more, $text, $before ) {
	$parts = qtrad_readable_paragraphs( $more );
	$count = function ( $text, $part ) {
		// Whole lines only: a few words can be part of any sentence.
		$text = str_replace( "\r\n", "\n", $text );
		$part = trim( str_replace( "\r\n", "\n", $part ) );
		$at   = 0;
		$all  = 0;
		while ( false !== ( $at = strpos( $text, $part, $at ) ) ) {
			$end  = $at + strlen( $part );
			$all += preg_match( '~(?:^|\n|-->)[ \t]*$~D', substr( $text, 0, $at ) ) && preg_match( '~^[ \t]*(?:$|\n|<!--)~D', substr( $text, $end ) ) ? 1 : 0;
			$at   = $end;
		}
		return $all;
	};
	$words = array_filter( $parts, function ( $part ) { return (bool) qtrad_readable_words( $part ); } );
	$used  = array();
	$left  = array();
	foreach ( $words ? $words : $parts as $i => $part ) {
		$key          = trim( $part );
		$used[ $key ] = isset( $used[ $key ] ) ? $used[ $key ] + 1 : 1;
		if ( $count( $text, $part ) - $count( $before, $part ) < $used[ $key ] ) {
			$left[ $i ] = $part;
		}
	}
	// A separator or the like goes with the paragraphs beside it.
	return $left ? implode( '', $words ? array_intersect_key( $parts, $left + array_diff_key( $parts, $words ) ) : $left ) : '';
}

/**
 * A stored text after an answer. The post may have been edited since it was restored; then only the
 * places the answer is about change, or its languages if they are still as restored.
 *
 * @param bool $again The new text can have been written before.
 * @return string|null Null when they are not.
 */
function qtrad_readable_later( $current, $restored, $new, $again = false ) {
	$later = qtrad_readable_later_as_is( $current, $restored, $new, $again );
	if ( null !== $later || ! qtrad_has_lang_tags( $current ) || false !== strpos( $current . $restored, '<!-- wp:' ) ) {
		return $later;
	}
	// Perhaps it only seems to be edited in more places because the visual editor has taken blank lines away.
	$old   = qtrad_language_blocks( $restored );
	$now   = qtrad_language_blocks( $current );
	$texts = array();
	foreach ( array_intersect_key( array_filter( qtrad_readable_languages( $current ) ), array_filter( qtrad_readable_languages( $restored ) ) ) as $lang => $yes ) {
		$is   = str_replace( "\r\n", "\n", qtrad_readable_text( $now, $lang )['text'] );
		$text = qtrad_readable_editor_space( str_replace( "\r\n", "\n", qtrad_readable_text( $old, $lang )['text'] ), $is );
		if ( $text !== $is ) {
			$texts[ $lang ] = $text;
		}
	}
	$calm = $texts ? qtrad_readable_give( $current, $texts ) : null;
	return null === $calm || $calm === $current ? null : qtrad_readable_later_as_is( $calm, $restored, $new, $again );
}

/** The same for the text exactly as it is stored. */
function qtrad_readable_later_as_is( $current, $restored, $new, $again ) {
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
	$has   = array_filter( qtrad_readable_languages( $current ) );
	$plain = ! qtrad_has_lang_tags( $restored );
	$keep  = array_filter( qtrad_readable_languages( $new ) );
	// When only what all have in common is left, no language was removed.
	$keep  = $keep || '' === trim( $new ) ? $keep : $langs;
	$own   = function ( $blocks, $lang ) {
		$text = qtrad_readable_text( $blocks, $lang );
		return array_map( function ( $piece ) use ( $text ) { return str_replace( "\r\n", "\n", substr( $text['text'], $piece[0], $piece[1] - $piece[0] ) ); }, $text['own'] );
	};
	foreach ( array_diff_key( array_intersect_key( $langs, $has ), $keep ) as $lang => $yes ) {
		$less = qtrad_readable_without_language( $restored, (string) $lang );
		$mine = $own( $now, (string) $lang ) === $own( $old, (string) $lang ) || qtrad_readable_text_hash( qtrad_readable_text( $now, $lang )['text'] ) === qtrad_readable_text_hash( qtrad_readable_text( $old, $lang )['text'] ) || qtrad_readable_looks_same( qtrad_readable_text( $old, $lang )['text'], qtrad_readable_text( $now, $lang )['text'] );
		if ( ! $mine && $again ) {
			// Perhaps it was removed, and the editor has written it again.
			continue;
		}
		if ( ! $mine ) {
			// To be removed, but somebody has worked on it since.
			return null;
		}
		if ( $less !== $restored && ! isset( array_filter( qtrad_readable_languages( $less ) )[ $lang ] ) ) {
			// Only the others or what all have in common has been edited, and that stays.
			return qtrad_readable_later( qtrad_readable_without_language( $current, (string) $lang ), $less, $new, $again );
		}
	}
	$paras = function ( $blocks, $lang ) { return array_filter( array_map( function ( $part ) { return trim( str_replace( "\r\n", "\n", $part ) ); }, qtrad_readable_paragraphs( qtrad_readable_text( $blocks, $lang )['text'] ) ), 'strlen' ); };
	if ( $again && ( $has || ! $plain ) ) {
		// Not a second time, when it is there already. One statement writes all languages, and what it wrote can have been edited since in some of them.
		$found = 0;
		$left  = 0;
		$total = 0;
		foreach ( $langs + $has ? $langs + $has : array( '' => true ) as $lang => $yes ) {
			$from = qtrad_readable_text( $old, $lang )['text'];
			$to   = qtrad_readable_text( $later, $lang )['text'];
			$is   = qtrad_readable_text( $now, $lang )['text'];
			if ( $from !== $to ) {
				++$total;
				$found += qtrad_readable_was_written( $from, $to, $is ) ? 1 : 0;
				$left  += qtrad_readable_text_hash( $is ) === qtrad_readable_text_hash( $from ) ? 1 : 0;
			}
		}
		if ( $found && $found < $total && $found < 2 && $left ) {
			// Written and taken out again, or typed by somebody: nobody knows.
			return null;
		}
		if ( $found ) {
			return $current;
		}
	}
	$twice = $has || ! $plain;
	foreach ( $twice ? $langs : array() as $lang => $yes ) {
		if ( qtrad_readable_looks_same( qtrad_readable_text( $old, $lang )['text'], qtrad_readable_text( $now, $lang )['text'] ) ) {
			// Only saved again. The visual editor puts other blank lines between the paragraphs.
			continue;
		}
		$parts = array( $paras( $old, $lang ), $paras( $later, $lang ), $paras( $now, $lang ) );
		foreach ( array_diff( $parts[1], $parts[0] ) as $add ) {
			foreach ( $parts[0] as $part ) {
				if ( qtrad_readable_alike( $part, $add ) ) {
					// A changed paragraph, and not a new one.
					continue 2;
				}
			}
			foreach ( array_diff( $parts[2], $parts[0] ) as $part ) {
				if ( $part !== $add && qtrad_readable_alike( $part, $add ) ) {
					// Written, and edited since. Else it would stand there twice.
					return null;
				}
			}
		}
	}
	$both = qtrad_readable_both( $current, $restored, $new, ! $again );
	foreach ( null === $both ? array() : array_diff_key( $has, $langs ) as $lang => $yes ) {
		// A language that was not there takes nothing from an answer that was for another one only.
		foreach ( array_diff( $paras( $now, $lang ), $paras( qtrad_language_blocks( $both ), $lang ) ) as $gone ) {
			foreach ( $keep as $one => $is ) {
				$both = in_array( $gone, $paras( $later, $one ), true ) ? null : $both;
			}
			if ( null === $both ) {
				break 2;
			}
		}
	}
	if ( null !== $both ) {
		return $both;
	}
	if ( $plain && ! $has ) {
		// One text for all languages, before and now.
		$ends  = array( substr_count( $current, "\r\n" ), substr_count( $current, "\n" ) );
		$lines = function ( $text ) use ( $ends ) {
			$text = $ends[0] && $ends[0] !== $ends[1] ? $text : str_replace( "\r\n", "\n", $text );
			return $ends[0] && $ends[0] === $ends[1] ? str_replace( "\n", "\r\n", $text ) : $text;
		};
		if ( $again ) {
			return qtrad_readable_was_written( $lines( $restored ), $lines( $new ), $current ) ? $current : null;
		}
		$from = $lines( $restored );
		$both = function ( $to ) use ( $from, $current ) {
			$end = rtrim( $from );
			if ( '' !== $end && 0 !== strpos( $to, $end ) ) {
				$apart = qtrad_readable_edits_apart( $from, $current, $to );
				return null === $apart ? qtrad_readable_put_in( $from, $to, $current, true ) : $apart;
			}
			// Behind the text, unless somebody has already put it there.
			$more = qtrad_readable_not_there( substr( $to, strlen( $end ) ), $current, $from );
			return '' === $more ? $current : rtrim( $current ) . $more;
		};
		if ( ! $langs ) {
			return $both( $lines( $new ) );
		}
		// The answer is for one language, so each has a text of its own from now on.
		$later   = qtrad_language_blocks( $new );
		$changes = array();
		if ( '' !== trim( $current ) && array_diff( qtrad_readable_site_now()['languages'], array_map( 'strval', array_keys( $langs ) ) ) ) {
			// What was written for all since would be gone from those that have no text there.
			return null;
		}
		foreach ( $langs as $lang => $yes ) {
			$text = qtrad_readable_text( $later, $lang )['text'];
			$to   = $both( $lines( $text ) );
			if ( null === $to ) {
				return null;
			}
			$changes[] = qtrad_readable_change( (string) $lang, 0, strlen( $text ), $to, array( 'region' => array( 0, strlen( $text ) ) ) );
		}
		return qtrad_readable_apply( $new, $changes );
	}
	$langs = $langs ? $langs : $has;
	if ( ! $langs ) {
		return null;
	}
	// One that has a text of its own only since then has the answers for all in it as well.
	$since = $langs ? array_diff_key( $has, $langs ) : array();
	foreach ( $since as $lang => $yes ) {
		foreach ( $langs as $one => $is ) {
			if ( array_diff( $paras( $later, $one ), $paras( $old, $one ), $paras( $later, $lang ) ) ) {
				// The answer has put something into another language alone.
				unset( $since[ $lang ] );
			}
		}
		foreach ( array_diff( $paras( $old, $lang ), $paras( $later, $lang ) ) as $gone ) {
			foreach ( $langs as $one => $is ) {
				if ( in_array( $gone, $paras( $later, $one ), true ) ) {
					// The answer was for another language, and the others keep it.
					unset( $since[ $lang ] );
				}
			}
		}
	}
	$langs += $since;
	$changes = array();
	$done    = true;
	$same    = true;
	$there   = $again;
	$one     = array();
	foreach ( $langs as $lang => $yes ) {
		$from = qtrad_readable_text( $old, $lang )['text'];
		$to   = qtrad_readable_text( $later, $lang )['text'];
		$is   = qtrad_readable_text( $now, $lang )['text'];
		if ( $from === $to || $is === $to || ( ! isset( $keep[ $lang ] ) && ! isset( $has[ $lang ] ) ) ) {
			// Nothing to do, or to be removed and not there any more.
			continue;
		}
		$ends = array( substr_count( $is, "\r\n" ), substr_count( $is, "\n" ) );
		if ( 0 === $ends[0] || $ends[0] === $ends[1] ) {
			// The line ends it has now: a form can have changed all of them.
			$from = str_replace( "\r\n", "\n", $from );
			$to   = str_replace( "\r\n", "\n", $to );
			$from = $ends[0] ? str_replace( "\n", "\r\n", $from ) : $from;
			$to   = $ends[0] ? str_replace( "\n", "\r\n", $to ) : $to;
		}
		if ( $is === $to ) {
			continue;
		}
		if ( ! $has ) {
			// One text for all languages now. Only an answer for all of them fits.
			$one[] = $again ? null : qtrad_readable_put_in( $from, $to, $is, true );
			continue;
		}
		$there = $there && qtrad_readable_was_written( $from, $to, $is );
		$done = false;
		if ( rtrim( $is ) !== rtrim( $from ) && $again ) {
			// Perhaps it was written, and what it wrote has been edited too.
			$same = false;
		} elseif ( rtrim( $is ) !== rtrim( $from ) ) {
			// A paragraph for the end goes behind whatever is there now.
			$more = '' === rtrim( $from ) || 0 === strpos( $to, rtrim( $from ) ) ? substr( $to, strlen( rtrim( $from ) ) ) : '';
			$more = $plain || preg_match( '~^[ \t\r]*\n[ \t\r]*\n|^\s*<!-- wp:~', $more ) ? $more : '';
			$put  = '' === $more ? qtrad_readable_paragraphs_apart( $from, $is, $to ) : rtrim( $is ) . qtrad_readable_not_there( $more, $is, $from );
			$put  = null === $put ? qtrad_readable_put_in( $from, $to, $is, $plain ) : $put;
			$to   = null === $put && qtrad_readable_looks_same( $from, $is ) ? $to : $put;
			$same = $same && null !== $to;
		}
		$changes[ $lang ] = $to;
	}
	if ( $one ) {
		return count( $one ) === count( $langs ) && 1 === count( array_unique( $one ) ) ? $one[0] : null;
	}
	if ( $done || $there ) {
		// One statement writes all languages, so it was all of them or none.
		return $current;
	}
	return $same ? qtrad_readable_give( $current, $changes ) : null;
}

/**
 * Is the page the same with both texts? The visual tab of the classic editor writes other line ends and blank
 * lines around headings and lists on every save, and WordPress makes the same paragraphs of them.
 */
function qtrad_readable_looks_same( $one, $two ) {
	if ( has_blocks( $one . $two ) ) {
		return false;
	}
	$page = function ( $text ) {
		$text = preg_replace( '~\s+~', ' ', wpautop( str_replace( "\r\n", "\n", $text ) ) );
		return trim( preg_replace( '~ ?(</?(?:p|br|h[1-6]|ul|ol|li|table|thead|tbody|tr|td|th|blockquote|div)\b[^>]*>) ?~i', '$1', $text ) );
	};
	// In code, in a shortcode and in an element itself white space is not only for the eye.
	$exact = function ( $text ) {
		preg_match_all( '~<(pre|textarea|script|style)\b.*?</\1>|\[([\w-]+)[^\]]*\].*?\[/\2\]|\[[^\]]*\]|<(?!/?(?:p|br)\b)[^>]*>~is', str_replace( "\r\n", "\n", $text ), $list );
		return $list[0];
	};
	return $page( $one ) === $page( $two ) && $exact( $one ) === $exact( $two );
}

/**
 * Two edits of one text put together: at places that do not touch, or in different paragraphs.
 *
 * @return string|null Null when that is not possible.
 */
function qtrad_readable_paragraphs_apart( $old, $one, $two ) {
	$apart = qtrad_readable_edits_apart( $old, $one, $two );
	if ( null !== $apart ) {
		return $apart;
	}
	$list  = qtrad_readable_paragraphs( $old );
	$mine  = qtrad_readable_steps( $list, qtrad_readable_paragraphs( $one ) );
	$yours = qtrad_readable_steps( $list, qtrad_readable_paragraphs( $two ) );
	if ( null === $mine || null === $yours || qtrad_readable_steps_meet( $mine, $yours ) ) {
		return null;
	}
	return implode( '', qtrad_readable_take_steps( $list, array_merge( $mine, $yours ) ) );
}

/**
 * Two edits of one text at places that do not touch.
 *
 * @return string|null Null when they do.
 */
function qtrad_readable_edits_apart( $old, $one, $two ) {
	$gaps = array();
	foreach ( array( $one, $two ) as $text ) {
		$size  = min( strlen( $old ), strlen( $text ) );
		$start = strspn( $old ^ $text, "\0" );
		$end   = 0;
		while ( $end < $size - $start && $old[ strlen( $old ) - 1 - $end ] === $text[ strlen( $text ) - 1 - $end ] ) {
			$end++;
		}
		$gaps[] = array( $start, strlen( $old ) - $end, substr( $text, $start, strlen( $text ) - $end - $start ) );
	}
	usort( $gaps, function ( $a, $b ) { return $a[0] === $b[0] ? $a[1] - $b[1] : $a[0] - $b[0]; } );
	$from = $gaps[0][1];
	$to   = $gaps[1][0];
	// A space beside something added between two words is still there.
	$from -= $gaps[0][0] === $from && preg_match( '~[\s>]$~', substr( $old, 0, $from ) ) && preg_match( '~[\s>]$~', $gaps[0][2] ) ? 1 : 0;
	$to   += $gaps[1][1] === $to && preg_match( '~^[\s<]~', substr( $old, $to, 1 ) ) && preg_match( '~^[\s<]~', $gaps[1][2] ) ? 1 : 0;
	// At least a word between them that both have left alone.
	if ( $gaps[1][0] < $gaps[0][1] || ! preg_match( '~[\s>][^\s<>]+[\s<]~', preg_replace( '~<!--.*?-->|<[^<>]*>~s', '<>', substr( $old, $from, max( 0, $to - $from ) ) ) ) ) {
		return null;
	}
	return substr_replace( substr_replace( $old, $gaps[1][2], $gaps[1][0], $gaps[1][1] - $gaps[1][0] ), $gaps[0][2], $gaps[0][0], $gaps[0][1] - $gaps[0][0] );
}

/** Whether a text that has been edited since had become the new one before: what is new is there, and what it replaced is gone. */
function qtrad_readable_was_written( $old, $new, $now ) {
	$added   = qtrad_readable_new_piece( $old, $new );
	$removed = qtrad_readable_new_piece( $new, $old );
	$count   = function ( $text, $piece ) { return '' === trim( $piece ) ? 0 : substr_count( $text, $piece ); };
	$has     = function ( $piece ) use ( $count, $now, $new, $old ) { return $count( $new, $piece ) > $count( $old, $piece ) && $count( $now, $piece ) >= $count( $new, $piece ); };
	$gone    = function ( $piece ) use ( $count, $now, $new, $old ) { return $count( $old, $piece ) > $count( $new, $piece ) && $count( $now, $piece ) <= $count( $new, $piece ); };
	if ( '' === $added[0] ) {
		// Not when somebody has only edited it: then most of its words are still there.
		$words = array_diff_key( qtrad_readable_words( $removed[0] ), qtrad_readable_words( $new ) );
		return ( $gone( $removed[0] ) || $gone( $removed[1] ) ) && ! array_intersect_key( $words, qtrad_readable_words( $now ) );
	}
	return ( ( strlen( $added[0] ) >= 20 && $has( $added[0] ) ) || $has( $added[1] ) ) && ( '' === $removed[0] || $gone( $removed[0] ) || $gone( $removed[1] ) );
}

/** What is new in a text between what it has in common with the old one, alone and with some of the text around it. */
function qtrad_readable_new_piece( $old, $new ) {
	$size  = min( strlen( $old ), strlen( $new ) );
	$start = strspn( $old ^ $new, "\0" );
	$end   = 0;
	while ( $end < $size - $start && $old[ strlen( $old ) - 1 - $end ] === $new[ strlen( $new ) - 1 - $end ] ) {
		$end++;
	}
	$first = max( 0, $start - 12 );
	$last  = min( strlen( $new ), strlen( $new ) - $end + 12 );
	return array( trim( substr( $new, $start, strlen( $new ) - $start - $end ) ), substr( $new, $first, $last - $first ) );
}

/**
 * Two versions of a stored text put together, if they differ from it at other markers and texts between markers.
 *
 * @param bool $fine Also paragraph by paragraph. Not when the second one can have been written before.
 * @return string|null Null when they do not.
 */
function qtrad_readable_both( $one, $old, $two, $fine = true ) {
	$split = function ( $text ) use ( $fine ) {
		if ( ! $fine ) {
			return qtrad_language_blocks( $text );
		}
		$list = array();
		foreach ( qtrad_language_blocks( $text ) as $block ) {
			$parts = qtrad_readable_paragraphs( $block );
			// With the blank lines at its end.
			$rest = substr( $block, strlen( implode( '', $parts ) ) );
			$list = array_merge( $list, $parts, '' === (string) $rest ? array() : array( $rest ) );
		}
		return $list;
	};
	$from  = $split( $old );
	$mine  = qtrad_readable_steps( $from, $split( $one ) );
	$yours = qtrad_readable_steps( $from, $split( $two ) );
	if ( null === $mine || null === $yours ) {
		return null;
	}
	if ( qtrad_readable_steps_meet( $mine, $yours ) ) {
		return null;
	}
	$text  = implode( '', qtrad_readable_take_steps( $from, array_merge( $mine, $yours ) ) );
	$parts = array_map( 'qtrad_language_blocks', array( $old, $one, $two, $text ) );
	$has   = array_map( function ( $value ) { return array_filter( qtrad_readable_languages( $value ) ); }, array( $old, $one, $two, $text ) );
	foreach ( $has[0] + $has[1] + $has[2] + $has[3] as $lang => $yes ) {
		$texts = array_map( function ( $blocks ) use ( $lang ) { return qtrad_readable_text( $blocks, $lang )['text']; }, $parts );
		if ( $texts[0] !== $texts[1] && $texts[0] !== $texts[2] ) {
			if ( isset( $has[0][ $lang ] ) && ( ! isset( $has[1][ $lang ] ) || ! isset( $has[2][ $lang ] ) ) ) {
				// Removed in one, edited in the other.
				return null;
			}
			if ( $texts[1] !== $texts[2] && ! qtrad_readable_has_both( $texts[0], $texts[1], $texts[2], $texts[3] ) ) {
				// One of them went into the text of another language only.
				return null;
			}
		} elseif ( $texts[3] !== ( $texts[0] === $texts[1] ? $texts[2] : $texts[1] ) ) {
			return null;
		}
	}
	return $text;
}

/** Whether a text has what two others have changed in it. */
function qtrad_readable_has_both( $old, $one, $two, $is ) {
	$apart = qtrad_readable_paragraphs_apart( $old, $one, $two );
	if ( null !== $apart ) {
		// Also at the same place.
		return qtrad_readable_text_hash( $apart ) === qtrad_readable_text_hash( $is );
	}
	$count = function ( $text ) { return qtrad_readable_word_counts( $text ) + qtrad_readable_word_counts( $text, 1 ); };
	list( $old, $one, $two, $is ) = array( $count( $old ), $count( $one ), $count( $two ), $count( $is ) );
	foreach ( $old + $one + $two + $is as $word => $yes ) {
		$has = array_map( function ( $counts ) use ( $word ) { return isset( $counts[ $word ] ) ? $counts[ $word ] : 0; }, array( $old, $one, $two, $is ) );
		if ( $has[3] !== $has[1] + $has[2] - $has[0] ) {
			return false;
		}
	}
	return true;
}

/** Whether two lists of steps change the same place, or it is not clear which comes first. */
function qtrad_readable_steps_meet( $mine, $yours ) {
	foreach ( $mine as $a ) {
		foreach ( $yours as $b ) {
			$points = array( $a[0] === $a[1], $b[0] === $b[1] );
			// Something put in directly before or behind a replaced part has a clear place, but not beside a removed one, or where more was put in.
			$beside = $points[0] !== $points[1] && ( $points[0] || count( $a[2] ) === $a[1] - $a[0] ) && ( $points[1] || count( $b[2] ) === $b[1] - $b[0] );
			if ( ( $points[0] || $points[1] ) && ! $beside ? $a[0] <= $b[1] && $b[0] <= $a[1] : $a[0] < $b[1] && $b[0] < $a[1] ) {
				return true;
			}
		}
	}
	return false;
}

/** The list after these steps. */
function qtrad_readable_take_steps( $list, $steps ) {
	usort( $steps, function ( $a, $b ) { return $b[0] === $a[0] ? $b[1] - $a[1] : $b[0] - $a[0]; } );
	foreach ( $steps as $step ) {
		array_splice( $list, $step[0], $step[1] - $step[0], $step[2] );
	}
	return $list;
}

/**
 * How one list becomes another.
 *
 * @return array[]|null list of array( start, end in the old one, what stands there now ); null when there is too much to compare.
 */
function qtrad_readable_steps( $old, $new ) {
	$start = 0;
	$end   = 0;
	$least = min( count( $old ), count( $new ) );
	while ( $start < $least && $old[ $start ] === $new[ $start ] ) {
		$start++;
	}
	while ( $end < $least - $start && $old[ count( $old ) - 1 - $end ] === $new[ count( $new ) - 1 - $end ] ) {
		$end++;
	}
	$a = array_slice( $old, $start, count( $old ) - $start - $end );
	$b = array_slice( $new, $start, count( $new ) - $start - $end );
	$m = count( $a );
	$n = count( $b );
	if ( $m * $n > 90000 ) {
		return null;
	}
	$size = array_fill( 0, $m + 1, array_fill( 0, $n + 1, 0 ) );
	for ( $i = $m - 1; $i >= 0; $i-- ) {
		for ( $j = $n - 1; $j >= 0; $j-- ) {
			$size[ $i ][ $j ] = $a[ $i ] === $b[ $j ] ? $size[ $i + 1 ][ $j + 1 ] + 1 : max( $size[ $i + 1 ][ $j ], $size[ $i ][ $j + 1 ] );
		}
	}
	$steps = array();
	$open  = null;
	$i     = 0;
	$j     = 0;
	while ( $i < $m || $j < $n ) {
		if ( $i < $m && $j < $n && $a[ $i ] === $b[ $j ] ) {
			$steps = null === $open ? $steps : array_merge( $steps, array( $open ) );
			$open  = null;
			$i++;
			$j++;
			continue;
		}
		$open = null === $open ? array( $start + $i, $start + $i, array() ) : $open;
		if ( $j < $n && ( $i === $m || $size[ $i ][ $j + 1 ] >= $size[ $i + 1 ][ $j ] ) ) {
			$open[2][] = $b[ $j++ ];
		} else {
			$i++;
			$open[1] = $start + $i;
		}
	}
	return null === $open ? $steps : array_merge( $steps, array( $open ) );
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
		qtrad_originals_delete_rows( array_intersect_key( $rows, $damaged ), null );
		$rows = array();
	}
	$post   = qtrad_readable_stored_post( $id );
	$parsed = $post && ! qtrad_has_lang_tags( $post['post_content'] ) && 1 === preg_match( '//u', $post['post_content'] . $post['post_title'] ) ? qtrad_readable_parse( $post['post_content'] ) : null;
	if ( ! $parsed || ! $parsed['sections'] ) {
		return $replace && $damaged ? 'done' : 'unmarked';
	}
	// The post as it is counts as the original, so that an interruption or an open question loses nothing.
	$token = bin2hex( random_bytes( 16 ) );
	$fields = array();
	$short  = '' !== $post['post_excerpt'] && ! qtrad_has_lang_tags( $post['post_excerpt'] ) && 1 === preg_match( '//u', $post['post_excerpt'] ) && array_filter( array_column( $parsed['sections'], 'short' ) );
	foreach ( $short ? array( 'post_title', 'post_excerpt', 'post_content' ) : array( 'post_title', 'post_content' ) as $field ) {
		if ( ! isset( $rows[ $field ] ) ) {
			$fields[ $field ] = array( 'value' => $post[ $field ], 'language' => '' );
		}
	}
	qtrad_originals_insert( 'post', $id, $post, $fields, array_fill_keys( array_keys( $fields ), array( 'rebuild' => true ) ), 'written', $token );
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
	$count = array( 'waiting' => 0, 'questions' => 0, 'damaged' => 0, 'other' => 0 );
	$after = 0;
	do {
		$ids = qtrad_originals_posts( false, $after, 50 );
		if ( false === $ids ) {
			return false;
		}
		foreach ( $ids as $after ) {
			try {
				foreach ( qtrad_originals_sweep_post( $after, $delete ) as $what => $number ) {
					$count[ $what ] += $number;
				}
			} catch ( Qtrad_Readable_Stop $stop ) {
				if ( 'database' === $stop->getMessage() ) {
					return false;
				}
				// Edited, imported or taken over at this moment: the copies stay.
				++$count['waiting'];
			}
		}
	} while ( $ids );
	$values = qtrad_readable_values_count( $delete );
	if ( false === $values ) {
		return false;
	}
	foreach ( $values as $what => $number ) {
		$count[ $what ] += $number;
	}
	return $count;
}

function qtrad_originals_sweep_post( $id, $delete ) {
	$rows   = $delete ? qtrad_originals_claim( 'post', $id ) : qtrad_originals_rows( 'post', $id );
	$intact = array_filter( $rows, 'qtrad_original_is_intact' );
	$post   = qtrad_readable_stored_post( $id );
	$saved  = array_filter( $intact, function ( $row ) { return 'saved' === $row['state']; } );
	// Nobody needs the copies of a post that is gone or was never written.
	$other = ! $post ? $intact : ( qtrad_originals_were_written( $saved, $post ) ? array() : $saved );
	$count = array( 'waiting' => 0, 'questions' => 0, 'damaged' => count( $rows ) - count( $intact ), 'other' => count( $other ) );
	foreach ( array_diff_key( $intact, $other ) as $row ) {
		$questions = json_decode( $row['questions'], true );
		if ( in_array( $row['state'], array( 'review', 'answering' ), true ) ) {
			$count['questions'] += is_array( $questions ) ? count( array_filter( $questions, function ( $question ) { return '' === $question['answer']; } ) ) : 0;
		}
		if ( 'review' !== $row['state'] ) {
			// Also an answer that is not in the post yet.
			++$count['waiting'];
		}
	}
	if ( $delete ) {
		qtrad_originals_delete_rows( $other, $post ? array_intersect_key( $post, $other ) : false );
	}
	return $count;
}
