<?php
/**
 * Brings a post made readable back to its languages, with the edits made without
 * qTrad. This file only computes; readable-restore.php reads and writes.
 *
 * original: the stored text before it was made readable. written: the readable
 * version. current: what is stored now. An edit is only merged by itself when the
 * place it was made in belongs to exactly one language, or to all of them. Anything
 * else becomes a question, and the original stays until somebody answers it.
 *
 * Changes are described by the text of one language (qtrad_readable_text()): from
 * and to are byte offsets in it. All other languages keep their bytes.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Merge one post.
 *
 * @param array[] $rows    By column: original, written, language (the one on top) and map.
 * @param array   $current Stored texts by column.
 * @param array   $answers Answers by question key.
 * @param array[] $asked   The questions as they were asked. The languages and the address of the site at that time
 *                         count, not those of today, because an answer would no longer fit its question.
 * @return array fields: new text by column. questions: list of array( key, field, reason,
 *               language, old, new, answers ), the last one being the possible answers.
 */
function qtrad_readable_merge( $rows, $current, $answers = array(), $asked = array() ) {
	$merge = array( 'texts' => array(), 'changes' => array(), 'questions' => array(), 'answers' => $answers, 'asked' => array_column( $asked, 'answers', 'key' ) );
	$then  = array_column( $asked, 'site' );
	qtrad_readable_site( $then ? $then[0] : qtrad_readable_site_now() );
	$done  = array();
	if ( isset( $rows['post_content'] ) && ! empty( $rows['post_content']['map']['rebuild'] ) ) {
		return qtrad_readable_rebuild( $merge, $rows, $current );
	}
	foreach ( array( 'post_title', 'post_excerpt', 'post_content' ) as $column ) {
		if ( ! isset( $rows[ $column ] ) ) {
			continue;
		}
		$row = qtrad_readable_moved_site( $rows[ $column ], $current[ $column ] );
		$now = qtrad_readable_line_ends( $row['written'], $current[ $column ] );
		$merge['texts'][ $column ]   = $row['original'];
		$merge['top'][ $column ]     = $now === $row['written'] ? null : array( $row['language'], $now );
		$merge['changes'][ $column ] = array();
		$lost = 'post_content' === $column && ! empty( $row['map']['sections'] ) && ! isset( $merge['texts']['post_title'], $merge['texts']['post_excerpt'] );
		if ( ( $now === $row['written'] && ! $lost ) || $now === $row['original'] ) {
			continue;
		}
		if ( 1 !== preg_match( '//u', $now ) ) {
			// Not readable as text: the edited version is kept as a whole.
			qtrad_readable_ask( $merge, $column, 'encoding', '', '', '', array( 'discard' ) );
			continue;
		}
		if ( qtrad_has_lang_tags( $now ) ) {
			// An old revision or an import brought the languages back.
			if ( 'original' !== qtrad_readable_ask( $merge, $column, 'markers', '', $row['original'], $now, array( 'current', 'original' ) ) ) {
				$done[ $column ] = $now;
			}
			continue;
		}
		if ( 'post_content' === $column && ! empty( $row['map']['sections'] ) ) {
			qtrad_readable_merge_content( $merge, $row, $now );
		} else {
			$text = qtrad_readable_text( qtrad_language_blocks( $row['original'] ), $row['language'] );
			qtrad_readable_merge_main( $merge, $column, $row, $text['text'], $row['written'], $now );
		}
	}
	$all = qtrad_readable_apply_all( $merge, $rows, $current, $done );
	if ( qtrad_readable_in_neither( $merge, $all, $done ) ) {
		// It should have gone into the short description, and that was not possible there.
		$merge['alone'] = true;
		$all            = qtrad_readable_apply_all( $merge, $rows, $current, $done );
	}
	$over = qtrad_readable_moved_over( $merge, $all, $rows );
	if ( $over ) {
		foreach ( $over as $lang => $lines ) {
			$merge['dragged'][ $lang ] = array_fill_keys( array_keys( $lines ), false ) + ( isset( $merge['dragged'][ $lang ] ) ? $merge['dragged'][ $lang ] : array() );
			$merge['often'][ $lang ]   = $lines + ( isset( $merge['often'][ $lang ] ) ? $merge['often'][ $lang ] : array() );
		}
		$all = qtrad_readable_apply_all( $merge, $rows, $current, $done );
		if ( empty( $merge['alone'] ) && qtrad_readable_in_neither( $merge, $all, $done ) ) {
			$merge['alone'] = true;
			$all            = qtrad_readable_apply_all( $merge, $rows, $current, $done );
		}
	}
	$back = array();
	foreach ( isset( $merge['texts']['post_content'], $merge['texts']['post_excerpt'] ) && ! isset( $done['post_content'] ) && ! isset( $done['post_excerpt'] ) ? array_keys( array_filter( qtrad_readable_languages( $merge['texts']['post_content'] ) + qtrad_readable_languages( $merge['texts']['post_excerpt'] ) ) ) : array() as $lang ) {
		$lang = (string) $lang;
		$get  = function ( $texts, $column ) use ( $lang ) { return qtrad_readable_text( qtrad_language_blocks( $texts[ $column ] ), $lang )['text']; };
		foreach ( array( 'post_content' => 'post_excerpt', 'post_excerpt' => 'post_content' ) as $one => $two ) {
			$had = qtrad_readable_line_counts( $get( $merge['texts'], $one ) );
			// A line that is now on top for all languages only counts as moved for all when the main language had it in the same place.
			$top = array_intersect_key( qtrad_readable_line_counts( qtrad_readable_text( qtrad_language_blocks( $all['texts'][ $two ] ), $rows['post_content']['language'] )['text'] ), qtrad_readable_line_counts( qtrad_readable_text( qtrad_language_blocks( $merge['texts'][ $one ] ), $rows['post_content']['language'] )['text'] ) );
			if ( $had && $lang !== (string) $rows['post_content']['language'] && ! isset( $all['without'][ $lang ] ) && '' === trim( wp_strip_all_tags( $get( $all['texts'], $one ) ) ) && array_intersect_key( array_diff_key( $had, qtrad_readable_line_counts( $get( $merge['texts'], $two ) ), $top ), qtrad_readable_line_counts( $get( $all['texts'], $two ) ) ) && ! array_intersect( array( 'post_excerpt', 'post_content' ), $merge['answers'] ) ) {
				$back[ $lang ] = array( $get( $merge['texts'], 'post_excerpt' ) . "\n\n" . $get( $merge['texts'], 'post_content' ), $get( $all['texts'], 'post_excerpt' ) . "\n\n" . $get( $all['texts'], 'post_content' ) );
			}
		}
	}
	if ( $back ) {
		// Nobody has said that the border between the two is somewhere else now.
		foreach ( array( 'post_content', 'post_excerpt' ) as $column ) {
			$merge['changes'][ $column ] = array_values( array_filter( $merge['changes'][ $column ], function ( $change ) use ( $back ) { return $change['all'] || ! isset( $back[ $change['lang'] ] ); } ) );
		}
		foreach ( $back as $lang => $texts ) {
			qtrad_readable_ask( $merge, 'post_content', 'missed', (string) $lang, trim( $texts[0] ), trim( $texts[1] ), array( 'discard' ) );
		}
		$all = qtrad_readable_apply_all( $merge, $rows, $current, $done );
	}
	// What is held back is decided without the answers, so that a question does not change once it has been asked.
	if ( $merge['answers'] ) {
		$first = qtrad_readable_merge( $rows, $current, array(), $asked );
		$held  = isset( $first['held'] ) ? $first['held'] : array();
	} else {
		$held = qtrad_readable_held_lines( $merge, $all, $rows, $done, $current );
	}
	if ( $held ) {
		foreach ( array( 'post_content', 'post_excerpt' ) as $column ) {
			if ( isset( $merge['changes'][ $column ] ) ) {
				$merge['changes'][ $column ] = array_values( array_filter( $merge['changes'][ $column ], function ( $change ) use ( $held ) { return $change['all'] || ! isset( $held[ $change['lang'] ] ); } ) );
			}
		}
		foreach ( $held as $lang => $columns ) {
			foreach ( $columns as $column => $lines ) {
				qtrad_readable_ask( $merge, $column, 'missed', (string) $lang, $lines[0], $lines[1], array( 'discard' ) );
			}
		}
		$all = qtrad_readable_apply_all( $merge, $rows, $current, $done );
	}
	// Last of all, with the answers: no language gets an element without its end. The text stays as it was then.
	foreach ( qtrad_readable_unsound( $merge, $all, $rows, $done ) as $column ) {
		// The answers given stay in the list, or the next run would ask their questions again.
		$all['questions'] = array_values( array_filter( $all['questions'], function ( $question ) use ( $column ) { return $question['field'] !== $column || '' !== $question['answer']; } ) );
		qtrad_readable_ask( $all, $column, 'markup', '', $merge['texts'][ $column ], $current[ $column ], array( 'discard' ) );
		$all['texts'][ $column ] = $merge['texts'][ $column ];
	}
	// And no language is left without its short description while a line of it has gone somewhere else.
	foreach ( qtrad_readable_emptied( $merge, $all, $rows, $done ) as $lang => $was ) {
		$kept = qtrad_readable_value_put( $all['texts']['post_excerpt'], (string) $lang, $was );
		if ( null === $kept ) {
			$all['texts']['post_excerpt'] = $merge['texts']['post_excerpt'];
		} else {
			$all['texts']['post_excerpt'] = $kept;
		}
		qtrad_readable_ask( $all, 'post_excerpt', 'missed', null === $kept ? '' : (string) $lang, trim( $was ), '', array( 'discard' ) );
	}
	return array( 'fields' => $all['texts'], 'questions' => $all['questions'], 'held' => $held );
}

/**
 * Languages other than the one on top that had a short description and have none now, while a line of it is in a
 * text where it was not, or more often than it was: moved, not deleted.
 *
 * @return string[] By language: the short description it had.
 */
function qtrad_readable_emptied( $merge, $all, $rows, $done ) {
	if ( ! isset( $merge['texts']['post_excerpt'], $all['texts']['post_excerpt'], $rows['post_excerpt'] ) || isset( $done['post_excerpt'] ) || $all['texts']['post_excerpt'] === $merge['texts']['post_excerpt'] ) {
		return array();
	}
	$main    = (string) $rows['post_excerpt']['language'];
	$columns = array_diff( array_intersect( array( 'post_content', 'post_excerpt' ), array_keys( $all['texts'] ) ), array_keys( $done ) );
	$langs   = array_filter( qtrad_readable_languages( $merge['texts']['post_excerpt'] ) );
	$count   = function ( $texts ) use ( $columns, $langs, $main ) {
		$lines = array();
		foreach ( $columns as $column ) {
			foreach ( array_keys( $langs + array( $main => true ) ) as $lang ) {
				foreach ( qtrad_readable_line_counts( qtrad_readable_text( qtrad_language_blocks( $texts[ $column ] ), (string) $lang )['text'] ) as $line => $times ) {
					$lines[ $line ] = max( $times, isset( $lines[ $line ] ) ? $lines[ $line ] : 0 );
				}
			}
		}
		return $lines;
	};
	$emptied = array();
	foreach ( array_map( 'strval', array_keys( $langs ) ) as $lang ) {
		$was = qtrad_readable_text( qtrad_language_blocks( $merge['texts']['post_excerpt'] ), $lang )['text'];
		if ( $lang === $main || isset( $all['without'][ $lang ] ) || '' === trim( wp_strip_all_tags( $was ) ) || '' !== trim( wp_strip_all_tags( qtrad_readable_text( qtrad_language_blocks( $all['texts']['post_excerpt'] ), $lang )['text'] ) ) ) {
			continue;
		}
		// Without this language's short description, which is the one that is gone.
		$before = $count( array( 'post_excerpt' => qtrad_readable_text( qtrad_language_blocks( $merge['texts']['post_excerpt'] ), $main )['text'] ) + $merge['texts'] );
		$after  = $count( $all['texts'] );
		foreach ( qtrad_readable_line_counts( $was ) as $line => $times ) {
			if ( isset( $after[ $line ] ) && $after[ $line ] > ( isset( $before[ $line ] ) ? $before[ $line ] : 0 ) ) {
				$emptied[ $lang ] = $was;
			}
		}
	}
	return $emptied;
}

/**
 * Texts in which a language would have an element or a block without its end that it did not have, that nobody typed
 * on top and that is not in what was typed in its own accordion. Also languages that only have the common text.
 *
 * @return string[] Columns.
 */
function qtrad_readable_unsound( $merge, $all, $rows, $done ) {
	$unsound = array();
	foreach ( array( 'post_content', 'post_excerpt' ) as $column ) {
		if ( ! isset( $merge['texts'][ $column ], $all['texts'][ $column ] ) || isset( $done[ $column ] ) || $all['texts'][ $column ] === $merge['texts'][ $column ] || ! qtrad_has_lang_tags( $merge['texts'][ $column ] ) ) {
			continue;
		}
		$main  = (string) $rows[ $column ]['language'];
		$was   = qtrad_language_blocks( $merge['texts'][ $column ] );
		$is    = qtrad_language_blocks( $all['texts'][ $column ] );
		$typed = qtrad_readable_new_ends( qtrad_readable_text( $was, $main )['text'], qtrad_readable_text( $is, $main )['text'] );
		$langs = array_fill_keys( qtrad_readable_site_languages(), true ) + array_filter( qtrad_readable_languages( $merge['texts'][ $column ] ) );
		foreach ( array_map( 'strval', array_keys( $langs ) ) as $lang ) {
			if ( $lang === $main || isset( $all['without'][ $lang ] ) ) {
				continue;
			}
			$then = qtrad_readable_text( $was, $lang )['text'];
			$new  = array_diff_key( qtrad_readable_new_ends( $then, qtrad_readable_text( $is, $lang )['text'] ), $typed );
			if ( ! $new ) {
				continue;
			}
			$own   = array_values( array_filter( isset( $all['changes'][ $column ] ) ? $all['changes'][ $column ] : array(), function ( $change ) use ( $lang ) { return ! $change['all'] && (string) $change['lang'] === $lang; } ) );
			$alone = $own ? qtrad_readable_apply( $merge['texts'][ $column ], $own, $main ) : null;
			if ( array_diff_key( $new, null === $alone ? array() : qtrad_readable_new_ends( $then, qtrad_readable_text( qtrad_language_blocks( $alone ), $lang )['text'] ) ) ) {
				$unsound[] = $column;
				break;
			}
		}
	}
	return $unsound;
}

/**
 * Lines that are gone from their language while words of them have come up in another language: moved out of the
 * accordion and changed on the way, joined to one line, or typed into another paragraph. Nobody can tell that from
 * a line deleted on purpose, so the language keeps everything it had and its edits are asked about.
 *
 * @return array[] By language and column: the lines as they were and as they would be.
 */
function qtrad_readable_held_lines( $merge, $all, $rows, $done, $current ) {
	if ( ! isset( $rows['post_content'] ) || empty( $rows['post_content']['map']['sections'] ) || isset( $done['post_content'] ) ) {
		return array();
	}
	$columns = array_values( array_diff( array_intersect( array( 'post_content', 'post_excerpt' ), array_keys( $merge['texts'] ) ), array_keys( $done ) ) );
	$main    = (string) $rows['post_content']['language'];
	$langs   = array( $main => true );
	foreach ( $columns as $column ) {
		$langs += array_filter( qtrad_readable_languages( $merge['texts'][ $column ] ) );
	}
	$was   = array();
	$now   = array();
	$added = array();
	foreach ( array_map( 'strval', array_keys( $langs ) ) as $lang ) {
		foreach ( $columns as $column ) {
			$was[ $lang ][ $column ] = qtrad_readable_text( qtrad_language_blocks( $merge['texts'][ $column ] ), $lang )['text'];
			$now[ $lang ][ $column ] = qtrad_readable_text( qtrad_language_blocks( $all['texts'][ $column ] ), $lang )['text'];
		}
		$added[ $lang ] = $was[ $lang ] === $now[ $lang ] ? array() : array_diff_key( qtrad_readable_words( implode( "\n", $now[ $lang ] ) ), qtrad_readable_words( implode( "\n", $was[ $lang ] ) ) );
	}
	// Also where the line waits for an answer and is in no language yet: its words are still in the text as it was saved.
	$saved = array( '', '' );
	foreach ( $columns as $column ) {
		$saved[0] .= "\n" . qtrad_readable_plain( $rows[ $column ]['written'] );
		$saved[1] .= "\n" . qtrad_readable_plain( $current[ $column ] );
	}
	// New lines, by language, and in the text as it is stored now, where a line can wait for an answer.
	$fresh = array( '' => array() );
	foreach ( $columns as $column ) {
		$fresh[''] += array_diff_key( qtrad_readable_line_counts( $current[ $column ] ), qtrad_readable_line_counts( $rows[ $column ]['written'] ) );
	}
	foreach ( array_keys( $was ) as $lang ) {
		$fresh[ $lang ] = array_diff_key( qtrad_readable_line_counts( implode( "\n", $now[ $lang ] ) ), qtrad_readable_line_counts( implode( "\n", $was[ $lang ] ) ) );
	}
	$held = array();
	foreach ( array_keys( $was ) as $lang ) {
		$lang = (string) $lang;
		if ( $lang === $main || isset( $all['without'][ $lang ] ) || $was[ $lang ] === $now[ $lang ] ) {
			continue;
		}
		// Only a language with edits of its own: what was changed on top for all of them is not held back.
		$own = false;
		foreach ( $columns as $column ) {
			foreach ( $merge['changes'][ $column ] as $change ) {
				$own = $own || ( ! $change['all'] && (string) $change['lang'] === $lang );
			}
		}
		if ( ! $own ) {
			continue;
		}
		$has   = qtrad_readable_line_counts( implode( "\n", $now[ $lang ] ) );
		$other = array();
		foreach ( $added as $code => $words ) {
			$other += (string) $code === $lang ? array() : $words;
		}
		$moved = false;
		$plain = array( qtrad_readable_plain( implode( "\n", $was[ $lang ] ) ), qtrad_readable_plain( implode( "\n", $now[ $lang ] ) ) );
		foreach ( qtrad_readable_line_counts( implode( "\n", $was[ $lang ] ) ) as $line => $count ) {
			if ( $count > ( isset( $has[ $line ] ) ? $has[ $line ] : 0 ) ) {
				// A new line somewhere else that is much like it: "25 €" that is "30 €" now has no word of its own.
				$like = function ( $lines ) use ( $line ) {
					foreach ( array_keys( $lines ) as $new ) {
						$percent = 0;
						similar_text( (string) $line, (string) $new, $percent );
						if ( $percent >= 60 ) {
							return true;
						}
					}
					return false;
				};
				// Only when the language has no new line itself: with one, the line was edited where it stands. Not the address of a picture.
				foreach ( $fresh[ $lang ] || preg_match( '~^\S*[/.]\S*$~D', (string) $line ) ? array() : $fresh as $code => $lines ) {
					$moved = $moved || ( (string) $code !== $lang && $like( array_diff_key( $lines, $fresh[ $lang ] ) ) );
				}
				foreach ( qtrad_readable_words( (string) $line ) as $word => $true ) {
					$word = (string) $word;
					if ( ! preg_match( '~\p{L}{3}~u', $word ) ) {
						continue;
					}
					// The language has it less often, and the text as it was saved has not lost it as often.
					$less  = substr_count( $plain[0], $word ) - substr_count( $plain[1], $word );
					$moved = $moved || isset( $other[ $word ] ) || ( $less > 0 && substr_count( $saved[1], $word ) - substr_count( $saved[0], $word ) > -$less );
				}
			}
		}
		foreach ( $moved ? $columns : array() as $column ) {
			if ( $was[ $lang ][ $column ] !== $now[ $lang ][ $column ] ) {
				$held[ $lang ][ $column ] = qtrad_readable_lines_changed( $was[ $lang ][ $column ], $now[ $lang ][ $column ] );
			}
		}
	}
	return $held;
}

/** Whether a dragged line of a product would be neither in the text nor in the short description of its language. */
function qtrad_readable_in_neither( $merge, $all, $done ) {
	if ( ! isset( $merge['texts']['post_content'], $merge['texts']['post_excerpt'] ) || empty( $merge['dragged'] ) || isset( $done['post_content'] ) || isset( $done['post_excerpt'] ) ) {
		return false;
	}
	$get = function ( $texts, $lang ) {
		$count = array();
		foreach ( array( 'post_content', 'post_excerpt' ) as $column ) {
			$count += qtrad_readable_line_counts( qtrad_readable_text( qtrad_language_blocks( $texts[ $column ] ), $lang )['text'] );
		}
		return $count;
	};
	foreach ( $merge['dragged'] as $lang => $lines ) {
		$had = $get( $merge['texts'], (string) $lang );
		$has = $get( $all['texts'], (string) $lang );
		foreach ( isset( $all['without'][ $lang ] ) ? array() : $lines as $line => $top ) {
			if ( qtrad_readable_has_line( $had, (string) $line ) && ! qtrad_readable_has_line( $has, (string) $line ) ) {
				return true;
			}
		}
	}
	return false;
}

/**
 * Lines for all languages that somebody has moved from the short description to the text, or back, for the main
 * language: taken away from all, but put back for one. The others keep theirs where it was.
 */
function qtrad_readable_moved_over( $merge, $all, $rows ) {
	$fields = array( 'post_content', 'post_excerpt' );
	if ( ! isset( $merge['texts']['post_content'], $merge['texts']['post_excerpt'], $merge['top']['post_content'], $merge['top']['post_excerpt'] ) ) {
		return array();
	}
	$main  = $rows['post_content']['language'];
	$lines = function ( $value, $lang ) { return qtrad_readable_line_counts( qtrad_readable_text( qtrad_language_blocks( $value ), $lang )['text'] ); };
	$over  = array();
	$count = function ( $lines, $line ) { return isset( $lines[ $line ] ) ? $lines[ $line ] : 0; };
	foreach ( $fields as $i => $field ) {
		$other = $fields[ 1 - $i ];
		$then  = array( $lines( $merge['texts'][ $field ], $main ), $lines( $merge['texts'][ $other ], $main ) );
		$now   = array( $lines( $all['texts'][ $field ], $main ), $lines( $all['texts'][ $other ], $main ) );
		// It can stand there on top only, with a question about it.
		$parsed = qtrad_readable_parse( $merge['top'][ $other ][1] );
		$top    = null === $parsed ? array() : qtrad_readable_line_counts( $parsed['main'] );
		foreach ( array_keys( $then[0] ) as $line ) {
			if ( $count( $now[0], $line ) >= $then[0][ $line ] || max( $count( $now[1], $line ), $count( $top, $line ) ) <= $count( $then[1], $line ) ) {
				continue;
			}
			foreach ( array_keys( array_filter( qtrad_readable_languages( $merge['texts']['post_content'] ) + qtrad_readable_languages( $merge['texts']['post_excerpt'] ) ) ) as $lang ) {
				$had  = array( $count( $lines( $merge['texts'][ $field ], $lang ), $line ), $count( $lines( $merge['texts'][ $other ], $lang ), $line ) );
				$have = $count( $lines( $all['texts']['post_content'], $lang ), $line ) + $count( $lines( $all['texts']['post_excerpt'], $lang ), $line );
				if ( (string) $lang !== (string) $main && ! isset( $all['without'][ $lang ] ) && $had[0] && $have < array_sum( $had ) ) {
					$over[ $lang ][ $line ] = array_sum( $had );
				}
			}
		}
	}
	return $over;
}

/** The changes made in the three texts. $done has those that are finished. */
function qtrad_readable_apply_all( $merge, $rows, $current, $done ) {
	// The content first: the short description can have been moved into it.
	foreach ( array_intersect_key( array( 'post_content' => '' ), $merge['texts'] ) + $merge['texts'] as $column => $nothing ) {
		$original = $merge['texts'][ $column ];
		if ( isset( $done[ $column ] ) ) {
			$merge['texts'][ $column ] = $done[ $column ];
			continue;
		}
		$merge['changes'][ $column ] = qtrad_readable_blank_ends( $merge['changes'][ $column ], $original, $rows[ $column ]['language'] );
		$merge['changes'][ $column ] = qtrad_readable_settle( $merge['changes'][ $column ], $original );
		qtrad_readable_deleted_for_all( $merge, $column, $original );
		qtrad_readable_check_markup( $merge, $column, $original, $rows[ $column ]['language'] );
		$value = qtrad_readable_check_places( $merge, $column, $original, $rows[ $column ]['language'] );
		$value = null !== $value ? $value : qtrad_readable_apply( $original, $merge['changes'][ $column ], $rows[ $column ]['language'] );
		if ( null !== $value && qtrad_readable_check_lines( $merge, $column, $original, $rows[ $column ]['language'], $value ) ) {
			$value = qtrad_readable_apply( $original, $merge['changes'][ $column ], $rows[ $column ]['language'] );
		}
		$value = qtrad_readable_keep_dragged( $merge, $column, $original, $rows[ $column ]['language'], $value );
		if ( null === $value ) {
			// The languages could not be told apart afterwards. Nothing of this text is merged.
			$merge['questions'] = array_values( array_filter( $merge['questions'], function ( $question ) use ( $column ) { return $question['field'] !== $column; } ) );
			qtrad_readable_ask( $merge, $column, 'markup', '', $original, $current[ $column ], array( 'discard' ) );
			$value = $original;
		}
		foreach ( array_keys( empty( $merge['without'] ) ? array() : $merge['without'] ) as $lang ) {
			if ( ! array_filter( $merge['changes'][ $column ], function ( $change ) use ( $lang ) { return (string) $lang === (string) $change['lang'] && '' !== $change['text']; } ) ) {
				// Also what another answer has left to it, such as the old text of a paragraph that is now for one language.
				$value = qtrad_readable_without_language( $value, (string) $lang );
			}
		}
		$has  = array_filter( qtrad_readable_languages( $value ) );
		$less = array_diff_key( array_filter( qtrad_readable_languages( $original ) ), $has, empty( $merge['without'] ) ? array() : $merge['without'] );
		if ( $value !== $original && $has && $less ) {
			// Languages with only common text left. Without a text of their own the page would show another language there.
			$marks = qtrad_readable_markers( $value );
			$all   = '';
			foreach ( array_filter( qtrad_readable_languages( $original ) ) + $has as $lang => $yes ) {
				$text = isset( $has[ $lang ] ) || isset( $less[ $lang ] ) ? qtrad_readable_text( qtrad_language_blocks( $value ), $lang )['text'] : '';
				$all .= '' === trim( $text ) ? '' : sprintf( $marks[0], $lang ) . $text . ( '<' === $marks[0][0] ? $marks[1] : '' );
			}
			$value = '' === trim( qtrad_readable_text( qtrad_language_blocks( $value ), key( $less ) )['text'] ) ? $value : $all . ( '<' === $marks[0][0] ? '' : $marks[1] );
		}
		if ( $value !== $original && ! $has && qtrad_has_lang_tags( $value ) ) {
			// No language has a text of its own any more. With empty markers left, qTrad would show nothing at all.
			$value = qtrad_readable_text( qtrad_language_blocks( $value ), $rows[ $column ]['language'] )['text'];
		}
		$merge['texts'][ $column ] = $value;
	}
	return $merge;
}

/**
 * An accordion does not show a common line, so nobody can see there that a paragraph ends above it. The visual editor
 * takes the blank line away when a heading or a list comes next in the accordion.
 */
function qtrad_readable_blank_beside_common( $changes, $original, $main ) {
	$items  = null;
	$blocks = null;
	$blank  = '~\n[ \t\r]*\n~';
	foreach ( $changes as $n => $change ) {
		if ( $change['all'] || (string) $change['lang'] === (string) $main || $change['from'] >= $change['to'] || PHP_INT_MAX === $change['to'] || preg_match( '~(?:\n[ \t\r]*\n|>)\s*$~D', $change['text'] ) ) {
			continue;
		}
		$items  = null === $items ? qtrad_readable_items( $original ) : $items;
		$blocks = null === $blocks ? qtrad_language_blocks( $original ) : $blocks;
		$text   = qtrad_readable_text( $blocks, $change['lang'] )['text'];
		$gone   = substr( $text, $change['from'], $change['to'] - $change['from'] );
		$space  = substr( $gone, strlen( rtrim( $gone ) ) );
		$below  = substr( $text, $change['to'], strspn( $text, " \t\r\n", $change['to'] ) );
		$from   = $change['to'] + strlen( $below );
		$next   = substr( $text, $from, strcspn( $text, "\n", $from ) );
		$line   = '' !== trim( $change['text'] ) ? $change['text'] : substr( $text, 0, $change['from'] );
		if ( '' === trim( $gone . $change['text'] ) || ! preg_match( '~[^\s>][ \t]*$~D', rtrim( $line, '' === trim( $change['text'] ) ? ' ' : " \t\r\n" ) ) || ! preg_match( $blank, $space . $below ) || preg_match( $blank, substr( $change['text'], strlen( rtrim( $change['text'] ) ) ) . $below ) || '' === $next || preg_match( '~^</?(?:h[1-6]|ul|ol|dl|table|blockquote|div|p|figure|pre)\b~i', $next ) ) {
			continue;
		}
		$at = 0;
		foreach ( $items as $item ) {
			if ( '' !== $item['lang'] && $item['lang'] !== (string) $change['lang'] ) {
				continue;
			}
			if ( '' === $item['lang'] && $at <= $from && $at + strlen( $item['text'] ) >= $from + strlen( $next ) ) {
				$changes[ $n ]['text'] = rtrim( $change['text'] ) . $space;
			}
			$at += strlen( $item['text'] );
		}
	}
	return $changes;
}

/** Edits that say the same as before, with other blank lines around it: only the blank lines are an edit. */
function qtrad_readable_blank_ends( $changes, $original, $main ) {
	$blocks = array_filter( $changes, function ( $change ) { return $change['all']; } ) ? qtrad_language_blocks( $original ) : array();
	$texts  = array();
	$result = array();
	$changes = qtrad_readable_blank_beside_common( $changes, $original, $main );
	foreach ( $changes as $change ) {
		$lang = (string) ( $change['all'] ? $change['by'] : $change['lang'] );
		$same = false;
		$old  = '';
		if ( $blocks && ( $change['all'] || $lang !== (string) $main ) && $change['from'] < $change['to'] && '' !== trim( $change['text'] ) ) {
			$texts[ $lang ] = isset( $texts[ $lang ] ) ? $texts[ $lang ] : qtrad_readable_text( $blocks, $lang )['text'];
			$old            = substr( $texts[ $lang ], $change['from'], $change['to'] - $change['from'] );
			$same           = trim( $old ) === trim( $change['text'] );
		}
		if ( ! $same ) {
			$lead = array( strspn( $old, " \t\r\n" ), strspn( $change['text'], " \t\r\n" ) );
			if ( $blocks && $change['all'] && empty( $change['everything'] ) && ! $change['region'] && $change['from'] < $change['to'] && '' !== trim( $change['text'] ) && '' !== trim( $old ) && $lead[0] && '<' !== $old[ $lead[0] ] && '<' !== $change['text'][ $lead[1] ] && substr( $old, 0, $lead[0] ) !== substr( $change['text'], 0, $lead[1] ) ) {
				// Another blank line and other words: the blank line is looked at alone.
				$result[] = array( 'to' => $change['from'] + $lead[0], 'text' => substr( $change['text'], 0, $lead[1] ), 'wide' => null ) + $change;
				$change   = array( 'from' => $change['from'] + $lead[0], 'text' => substr( $change['text'], $lead[1] ) ) + $change;
			}
			$result[] = $change;
			continue;
		}
		$ends = array( strlen( $old ) - strlen( ltrim( $old ) ), strlen( rtrim( $old ) ) );
		$new  = array( substr( $change['text'], 0, strlen( $change['text'] ) - strlen( ltrim( $change['text'] ) ) ), substr( $change['text'], strlen( rtrim( $change['text'] ) ) ) );
		if ( substr( $old, 0, $ends[0] ) !== $new[0] ) {
			$result[] = array( 'to' => $change['from'] + $ends[0], 'text' => $new[0], 'wide' => null ) + $change;
		}
		if ( substr( $old, $ends[1] ) !== $new[1] ) {
			$result[] = array( 'from' => $change['from'] + $ends[1], 'text' => $new[1], 'wide' => null ) + $change;
		}
	}
	return $result;
}

/**
 * What was deleted for all languages, where a language has edited its own version of it: only other
 * white space there does not keep it, and anything else does, which is said.
 */
function qtrad_readable_deleted_for_all( &$merge, $column, $original ) {
	$changes = array_values( $merge['changes'][ $column ] );
	$merge['changes'][ $column ] = $changes;
	foreach ( $changes as $n => $change ) {
		$next = isset( $changes[ $n + 1 ] ) ? $changes[ $n + 1 ] : null;
		if ( ! $next || ! $change['all'] || ! $next['all'] || $change['by'] !== $next['by'] || $change['to'] !== $next['from'] || '' !== $next['text'] || empty( $next['everything'] ) || '' === $change['text'] || '' !== trim( $change['text'] ) ) {
			continue;
		}
		$text = qtrad_readable_text( qtrad_language_blocks( $original ), $change['by'] )['text'];
		$gone = substr( $text, $next['from'], $next['to'] - $next['from'] );
		if ( '' === trim( substr( $text, $change['from'], $change['to'] - $change['from'] ) ) && strlen( $gone ) > strlen( $change['text'] ) && substr( $gone, -strlen( $change['text'] ) ) === $change['text'] ) {
			// The last line of a paragraph: it goes with the line break above it, and the blank line below it stays.
			$changes[ $n + 1 ] = array( 'from' => $change['from'], 'to' => $next['to'] - strlen( $change['text'] ) ) + $next;
			unset( $changes[ $n ] );
		}
	}
	$changes = array_values( $changes );
	$merge['changes'][ $column ] = $changes;
	$deleted = array_filter( $changes, function ( $change ) { return $change['all'] && ! empty( $change['everything'] ) && '' === trim( $change['text'] ) && $change['from'] < $change['to']; } );
	if ( ! $deleted || count( $deleted ) === count( $changes ) ) {
		return;
	}
	$items = qtrad_readable_items( $original );
	$total = 0;
	foreach ( $items as $i => $item ) {
		$items[ $i ]['at'] = $total;
		$total            += strlen( $item['text'] );
	}
	$blocks = qtrad_language_blocks( $original );
	$texts  = array();
	$kept   = array();
	$alone  = null;
	foreach ( $deleted as $at => $change ) {
		$was = trim( substr( qtrad_readable_text( $blocks, $change['by'] )['text'], $change['from'], $change['to'] - $change['from'] ) );
		if ( '' === $was || array_filter( $changes, function ( $other ) use ( $was ) { return $other['all'] && false !== strpos( $other['text'], $was ); } ) ) {
			// Moved, and an edited version stays where it is.
			continue;
		}
		$list = qtrad_readable_ranges( $items, $change['by'], $change['from'], $change['to'] );
		$span = $list ? array( $list[0][0], $list[ count( $list ) - 1 ][1] ) : array( 0, 0 );
		foreach ( qtrad_readable_slots( $items, $change['by'], $list ) as $slot ) {
			$span = array( min( $span[0], $slot[0] ), max( $span[1], $slot[1] ) );
		}
		$inside = array();
		foreach ( $changes as $n => $own ) {
			if ( $own['all'] || $own['by'] === $change['by'] ) {
				continue;
			}
			$here = qtrad_readable_ranges( $items, $own['lang'], $own['from'], $own['to'] );
			$here = $here ? array( $here[0][0], $here[ count( $here ) - 1 ][1] ) : array_fill( 0, 2, PHP_INT_MAX === $own['from'] ? $total : qtrad_readable_place( $items, $own['lang'], $own['from'], $total )[0] );
			if ( $here[0] < $here[1] ? $here[0] < $span[1] && $here[1] > $span[0] : $here[0] > $span[0] && $here[0] < $span[1] ) {
				$inside[ $own['lang'] ][ $n ] = $here[0] >= $span[0] && $here[1] <= $span[1];
			}
		}
		foreach ( $inside as $lang => $list ) {
			if ( ! isset( $texts[ $lang ] ) ) {
				$texts[ $lang ] = qtrad_readable_text( $blocks, $lang )['text'];
			}
			$blank = true;
			foreach ( $list as $n => $whole ) {
				$blank = $blank && $whole && '' === trim( $changes[ $n ]['text'] ) && '' === trim( substr( $texts[ $lang ], $changes[ $n ]['from'], $changes[ $n ]['to'] - $changes[ $n ]['from'] ) );
			}
			if ( $blank ) {
				// It goes there as well, see qtrad_readable_conflicts().
				continue;
			}
			$old = '';
			foreach ( $items as $item ) {
				if ( ( '' === $item['lang'] || $item['lang'] === (string) $lang ) && $item['at'] < $span[1] && $item['at'] + strlen( $item['text'] ) > $span[0] ) {
					$old .= substr( $item['text'], max( 0, $span[0] - $item['at'] ), min( $span[1], $item['at'] + strlen( $item['text'] ) ) - max( $span[0], $item['at'] ) );
				}
			}
			if ( null === $alone ) {
				$alone = qtrad_readable_apply( $original, array_values( array_filter( $changes, function ( $change ) { return ! $change['all']; } ) ), $change['by'] );
				$alone = null === $alone ? $blocks : qtrad_language_blocks( $alone );
			}
			if ( ! isset( $merge['without'][ $lang ] ) && '' !== trim( $old ) && ! qtrad_readable_has_already( $old, '', $texts[ $lang ], qtrad_readable_text( $alone, $lang )['text'] ) ) {
				$kept[ $lang ][] = trim( $old );
			}
			// As a whole, or half of a paragraph would be left.
			$merge['changes'][ $column ][ $at ]['not'][ $lang ] = true;
		}
	}
	foreach ( $kept as $lang => $old ) {
		qtrad_readable_ask( $merge, $column, 'missed', (string) $lang, implode( "\n", array_unique( $old ) ), '', array( 'discard' ) );
	}
}

/**
 * A change of elements for all languages, such as a paragraph that is a heading now, can meet an edit that one
 * language has made in the same place, or a text that has its paragraphs in other places. If the page of a language
 * would have elements without an end then, the change is not made in that language, and that is said.
 */
function qtrad_readable_check_markup( &$merge, $column, $original, $main ) {
	$changes = array_values( $merge['changes'][ $column ] );
	$own     = array_filter( $changes, function ( $change ) { return ! $change['all']; } );
	if ( count( $own ) === count( $changes ) || ! qtrad_has_lang_tags( $original ) ) {
		return;
	}
	$apply = function ( $changes ) use ( $original, $main ) {
		$value = qtrad_readable_apply( $original, array_values( $changes ), $main );
		return null === $value ? null : qtrad_language_blocks( $value );
	};
	$merged = $apply( $changes );
	$alone  = null === $merged ? null : $apply( $own );
	if ( null === $alone ) {
		return;
	}
	$blocks = qtrad_language_blocks( $original );
	$langs  = array_keys( array_filter( qtrad_readable_languages( $original ) ) + array_flip( array_column( $own, 'lang' ) ) );
	// An element without an end that somebody has typed on top is for all languages, too.
	$typed = qtrad_readable_new_ends( qtrad_readable_text( $blocks, $main )['text'], qtrad_readable_text( $merged, $main )['text'] );
	foreach ( array_map( 'strval', $langs ) as $lang ) {
		if ( $lang === (string) $main || isset( $merge['without'][ $lang ] ) ) {
			continue;
		}
		$mine  = qtrad_readable_text( $alone, $lang )['text'];
		$whole = function ( $blocks ) use ( $mine, $typed, $lang ) { return null !== $blocks && ! array_diff_key( qtrad_readable_new_ends( $mine, qtrad_readable_text( $blocks, $lang )['text'] ), $typed ); };
		if ( $whole( $merged ) ) {
			continue;
		}
		$was = qtrad_readable_text( $blocks, $lang )['text'];
		$old = array();
		$new = array();
		foreach ( qtrad_readable_hold_markup( $changes, $lang, $apply, $original, $mine, $typed ) as $group ) {
			$then = $apply( array_map( function ( $change ) { return array_diff_key( $change, array( 'not' => true ) ); }, array_intersect_key( $changes, $group ) ) );
			list( $one, $two ) = qtrad_readable_lines_changed( $was, null === $then ? $was : qtrad_readable_text( $then, $lang )['text'] );
			$changes = qtrad_readable_without_change( $changes, $group, $lang );
			$merged  = null;
			if ( $one !== $two && ! qtrad_readable_has_already( $one, $two, $was, $mine ) && ! qtrad_readable_is_told( $merge['questions'], $column, $lang, $one, $two ) ) {
				$old[] = $one;
				$new[] = $two;
			}
		}
		if ( $old ) {
			qtrad_readable_ask( $merge, $column, 'missed', $lang, implode( "\n", $old ), implode( "\n", $new ), array( 'discard' ) );
		}
		$merged = null === $merged ? $apply( $changes ) : $merged;
	}
	$merge['changes'][ $column ] = $changes;
}

/** The lines of a text as a visitor sees them, with pictures and shortcodes. Returns how often each is there. */
function qtrad_readable_line_counts( $text ) {
	$count = array();
	foreach ( preg_split( '~\n|<br\b[^>]*>|(?=</?(?:p|h[1-6]|li|tr|div|ul|ol|table|blockquote|figure|figcaption)\b)|(?=<!--)|(?<=-->)~i', $text ) as $line ) {
		$words = preg_replace( '~\s+~u', ' ', trim( qtrad_readable_plain( preg_replace( '~<!--.*?-->~s', '', $line ) ) ) );
		preg_match_all( '~<(?:img|iframe|video|audio|source)\b[^>]*?\bsrc="([^"]+)"~i', $line, $media );
		foreach ( array_merge( array( $words ), $media[1] ) as $one ) {
			if ( preg_match( '~[\p{L}\p{N}]~u', $one ) ) {
				$count[ $one ] = ( isset( $count[ $one ] ) ? $count[ $one ] : 0 ) + 1;
			}
		}
	}
	return $count;
}

/** How many items and rows of a text are not in a list or a table, and how many elements hold what they cannot hold? */
function qtrad_readable_strays( $text ) {
	$open  = array();
	$found = 0;
	preg_match_all( '~<(/?)(ul|ol|menu|table|li|tr)\b[^>]*>~i', $text, $tags, PREG_SET_ORDER );
	foreach ( $tags as $tag ) {
		$name = strtolower( $tag[2] );
		if ( 'li' === $name || 'tr' === $name ) {
			$in     = end( $open );
			$found += '' === $tag[1] && ( false === $in || ( 'table' === $in ) !== ( 'tr' === $name ) ) ? 1 : 0;
		} elseif ( '' === $tag[1] ) {
			$open[] = $name;
		} else {
			array_pop( $open );
		}
	}
	// Nor can a paragraph, a heading or bold words hold other paragraphs.
	preg_match_all( '~<(p|h[1-6]|strong|b|em|i)\b[^>]*>(?:(?!</\1>).)*?(?:\n[ \t\r]*\n|<(?:p|h[1-6]|ul|ol|table|div|blockquote|figure)\b)~is', $text, $wide );
	return $found + ( empty( $wide[0] ) ? 0 : count( $wide[0] ) );
}

/**
 * The last look at each language that did not make the change: is a line there twice, or one of another language,
 * or is one missing that all languages have? Then what was changed for all is left out there, and it is said.
 *
 * @return bool Whether the changes are not the same any more.
 */
function qtrad_readable_check_lines( &$merge, $column, $original, $main, $value ) {
	$changes = array_values( $merge['changes'][ $column ] );
	$shared  = array_filter( $changes, function ( $change ) { return $change['all'] || ! empty( $change['copy'] ); } );
	if ( ! $shared || ! qtrad_has_lang_tags( $original ) ) {
		return false;
	}
	$apply = function ( $changes ) use ( $original, $main ) {
		$value = qtrad_readable_apply( $original, array_values( $changes ), $main );
		return null === $value ? null : qtrad_language_blocks( $value );
	};
	$blocks = qtrad_language_blocks( $original );
	$merged = qtrad_language_blocks( $value );
	$alone  = $apply( array_diff_key( $changes, $shared ) );
	if ( null === $alone ) {
		return false;
	}
	$get   = function ( $list, $line ) { return isset( $list[ $line ] ) ? $list[ $line ] : 0; };
	$top   = array( qtrad_readable_line_counts( qtrad_readable_text( $blocks, $main )['text'] ), qtrad_readable_line_counts( qtrad_readable_text( $merged, $main )['text'] ) );
	$all   = null;
	$other = false;
	foreach ( array_map( 'strval', array_keys( array_filter( qtrad_readable_languages( $original ) ) + array_flip( array_filter( array_column( $changes, 'lang' ) ) ) ) ) as $lang ) {
		if ( $lang === (string) $main || isset( $merge['without'][ $lang ] ) ) {
			continue;
		}
		$was  = qtrad_readable_text( $blocks, $lang )['text'];
		$mine = qtrad_readable_text( $alone, $lang )['text'];
		$had  = array( qtrad_readable_line_counts( $was ), qtrad_readable_line_counts( $mine ), qtrad_readable_strays( $mine ) );
		$fine = function ( $blocks ) use ( $lang, $had, $top, $get ) {
			$text = null === $blocks ? null : qtrad_readable_text( $blocks, $lang )['text'];
			$now  = null === $text ? array() : qtrad_readable_line_counts( $text );
			if ( null === $text || qtrad_readable_strays( $text ) > $had[2] ) {
				return false;
			}
			foreach ( $now as $line => $times ) {
				if ( $times > $get( $had[1], $line ) + max( 0, $get( $top[1], $line ) - $get( $top[0], $line ) ) && ( isset( $had[0][ $line ] ) || isset( $top[0][ $line ] ) ) ) {
					return false;
				}
			}
			foreach ( array_intersect_key( $had[0], $top[0] ) as $line => $times ) {
				if ( $get( $now, $line ) < $get( $had[1], $line ) + min( 0, $get( $top[1], $line ) - $get( $top[0], $line ) ) ) {
					return false;
				}
			}
			return true;
		};
		if ( ! $fine( $merged ) ) {
			$held = array();
			foreach ( qtrad_readable_hold_markup( $changes, $lang, $apply, $original, $mine, $fine ) as $group ) {
				$held += $group;
			}
			if ( $held ) {
				$then = $apply( array_map( function ( $change ) { return array_diff_key( $change, array( 'not' => true ) ); }, array_intersect_key( $changes, $held ) ) );
				list( $one, $two ) = qtrad_readable_lines_changed( $was, null === $then ? $was : qtrad_readable_text( $then, $lang )['text'] );
				$changes = qtrad_readable_without_change( $changes, $held, $lang );
				$merged  = $apply( $changes );
				$other   = true;
				$told = $one === $two || qtrad_readable_is_told( $merge['questions'], $column, $lang, $one, $two );
				foreach ( $merge['questions'] as $question ) {
					// Or said already with more lines around it.
					$told = $told || ( 'missed' === $question['reason'] && $question['field'] === $column && (string) $question['language'] === $lang && '' !== trim( qtrad_readable_plain( $two ) ) && ! array_diff_key( qtrad_readable_line_counts( $two ), qtrad_readable_line_counts( $question['new'] ) ) && ! array_diff_key( qtrad_readable_line_counts( $one ), qtrad_readable_line_counts( $question['old'] ) ) );
				}
				if ( ! $told ) {
					qtrad_readable_ask( $merge, $column, 'missed', $lang, $one, $two, array( 'discard' ) );
				}
				if ( null === $merged ) {
					break;
				}
			}
		}
		// A new line for all that did not come here, for example because the language has changed the place.
		$new = array_diff_key( $top[1], $top[0], $had[0], $had[1], qtrad_readable_line_counts( qtrad_readable_text( $merged, $lang )['text'] ) );
		foreach ( $new as $line => $times ) {
			// Only what was put in. Where a line was changed for all, the own edit of the language is meant to win.
			$put = false;
			foreach ( $shared as $change ) {
				$put = $put || ( $change['all'] && isset( qtrad_readable_line_counts( $change['text'] )[ $line ] ) && '' === trim( qtrad_readable_plain( substr( qtrad_readable_text( $blocks, $change['by'] )['text'], $change['from'], $change['to'] - $change['from'] ) ) ) );
			}
			if ( ! $put ) {
				unset( $new[ $line ] );
			}
		}
		$all = $new && null === $all ? $apply( $shared ) : $all;
		$new = $new && null !== $all ? array_intersect_key( $new, qtrad_readable_line_counts( qtrad_readable_text( $all, $lang )['text'] ) ) : array();
		foreach ( $merge['questions'] as $question ) {
			foreach ( $question['field'] === $column && (string) $question['language'] === $lang ? $new : array() as $line => $times ) {
				if ( isset( qtrad_readable_line_counts( $question['new'] )[ $line ] ) ) {
					unset( $new[ $line ] );
				}
			}
		}
		if ( $new ) {
			qtrad_readable_ask( $merge, $column, 'missed', $lang, '', implode( "\n", array_keys( $new ) ), array( 'discard' ) );
		}
	}
	$merge['changes'][ $column ] = $changes;
	return $other;
}

/** The lines that are not the same in both texts, without the comments around the blocks. */
function qtrad_readable_lines_changed( $was, $is ) {
	$from = 0;
	$end  = 0;
	$less = min( strlen( $was ), strlen( $is ) );
	while ( $from < $less && $was[ $from ] === $is[ $from ] ) {
		$from++;
	}
	while ( $end < $less - $from && $was[ strlen( $was ) - 1 - $end ] === $is[ strlen( $is ) - 1 - $end ] ) {
		$end++;
	}
	$start = strrpos( substr( $was, 0, $from ), "\n" );
	$start = false === $start ? 0 : $start + 1;
	$stop  = strpos( $was, "\n", strlen( $was ) - $end );
	$end   = false === $stop ? 0 : strlen( $was ) - $stop;
	$show  = function ( $text ) { return trim( preg_replace( '~<!--.*?-->~s', '', $text ) ); };
	return array( $show( substr( $was, $start, strlen( $was ) - $end - $start ) ), $show( substr( $is, $start, max( 0, strlen( $is ) - $end - $start ) ) ) );
}

/**
 * Has a language made this change itself, or taken out what it is about? Then there is nothing to tell.
 *
 * @param string $old  Lines of the text it had.
 * @param string $new  The same lines with the change.
 * @param string $was  The whole text it had.
 * @param string $mine The whole text it has now, by its own edits.
 */
function qtrad_readable_has_already( $old, $new, $was, $mine ) {
	$words = function ( $text ) { return array_count_values( preg_split( '~[^\p{L}\p{M}\p{N}]+~u', qtrad_readable_plain( $text ), -1, PREG_SPLIT_NO_EMPTY ) ); };
	$tags  = function ( $text ) { return preg_match_all( '~<([a-z][a-z0-9]*)\b~i', $text, $names ) ? array_count_values( array_map( 'strtolower', $names[1] ) ) : array(); };
	$links = function ( $text ) { return preg_match_all( '~\b(?:src|href|id)"?[=:]\s*(?:"[^"]*"|\d+)~i', $text, $names ) ? array_count_values( $names[0] ) : array(); };
	$less  = function ( $one, $two ) {
		$less = array();
		foreach ( $one as $name => $count ) {
			$less[ $name ] = $count - ( isset( $two[ $name ] ) ? $two[ $name ] : 0 );
		}
		return array_filter( $less, function ( $count ) { return $count > 0; } );
	};
	if ( $less( $less( $links( $new ), $links( $old ) ), $less( $links( $mine ), $links( $was ) ) ) ) {
		// Another picture or address.
		return false;
	}
	$there = array( $words( $was ), $words( $mine ) );
	if ( $words( $old ) && ! array_diff_key( $words( $old ), $less( $there[0], $there[1] ) ) && ! $less( $words( $old ), $less( $there[0], $there[1] ) ) ) {
		// All of it is gone.
		return true;
	}
	foreach ( array( $words, $tags ) as $list ) {
		$gone = $less( $list( $old ), $list( $new ) );
		$put  = $less( $list( $new ), $list( $old ) );
		if ( $gone || $put ) {
			if ( $gone && $list === $tags ) {
				// Another element than this one is the choice of the language, but not whether it is bold.
				$put = array_diff_key( $put, array_flip( array( 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'div', 'blockquote', 'pre' ) ) );
			}
			return ! $less( $gone, $less( $list( $was ), $list( $mine ) ) ) && ! $less( $put, $less( $list( $mine ), $list( $was ) ) );
		}
	}
	return false;
}

/** Is there a question already that names the lines a language keeps? */
function qtrad_readable_is_told( $questions, $column, $lang, $was, $is ) {
	$lines = function ( $text ) { return array_filter( array_map( 'trim', explode( "\n", qtrad_readable_plain( str_replace( '<', "\n<", $text ) ) ) ), 'strlen' ); };
	$was   = $lines( $was );
	$is    = $lines( $is );
	foreach ( array_diff( $is, $was ) ? array() : $questions as $question ) {
		if ( 'missed' === $question['reason'] && $column === $question['field'] && (string) $question['language'] === (string) $lang && ! array_diff( array_diff( $was, $is ) ? array_diff( $was, $is ) : $was, $lines( $question['old'] ) ) ) {
			return true;
		}
	}
	return false;
}

/** Changes that are not made in one language. */
function qtrad_readable_without_change( $changes, $held, $lang ) {
	foreach ( $held as $n => $yes ) {
		$changes[ $n ]['not'][ $lang ] = true;
		if ( ! empty( $changes[ $n ]['copy'] ) ) {
			// The same change in the copy this language has.
			$changes[ $n ] = array( 'to' => $changes[ $n ]['from'], 'text' => '' ) + $changes[ $n ];
		}
	}
	return $changes;
}

/** Has a language put the same element around these words, or the same new words? Another value can be that of another row. */
function qtrad_readable_has_added( $old, $new, $was, $mine ) {
	$words = function ( $text ) { return preg_split( '~[^\p{L}\p{M}\p{N}]+~u', qtrad_readable_plain( $text ), -1, PREG_SPLIT_NO_EMPTY ); };
	$put   = array_diff( $words( $new ), $words( $old ) );
	return $new !== $old && ! array_diff( $words( $old ), $words( $new ) ) && ( ! $put || preg_grep( '~\p{L}~u', $put ) ) && qtrad_readable_has_already( $old, $new, $was, $mine );
}

/**
 * Which changes for all have to be left out in a language, so that all its elements are closed again?
 *
 * @param string $mine  The text of the language with its own edits alone.
 * @param array|callable $typed What may be open, or another test of the whole text.
 * @return array[] Groups of changes that belong together, such as the start and the end of an element.
 */
function qtrad_readable_hold_markup( $changes, $lang, $apply, $original, $mine, $typed ) {
	$blocks = qtrad_language_blocks( $original );
	$items  = qtrad_readable_items( $original );
	$total  = 0;
	$texts  = array();
	foreach ( $items as $i => $item ) {
		$items[ $i ]['at'] = $total;
		$total            += strlen( $item['text'] );
	}
	$test   = is_callable( $typed ) ? $typed : null;
	$whole  = $test ? $test : function ( $blocks, $mine ) use ( $typed, $lang ) { return null !== $blocks && ! array_diff_key( qtrad_readable_new_ends( $mine, qtrad_readable_text( $blocks, $lang )['text'] ), $typed ); };
	$groups = array();
	$last   = array();
	$order  = array_filter( $changes, function ( $change ) use ( $lang ) { return ( $change['all'] && $change['by'] !== $lang && empty( $change['not'][ $lang ] ) ) || ( ! empty( $change['copy'] ) && (string) $change['lang'] === (string) $lang ); } );
	uasort( $order, function ( $one, $two ) { return $one['from'] === $two['from'] ? $one['to'] - $two['to'] : ( $one['from'] < $two['from'] ? -1 : 1 ); } );
	foreach ( $order as $n => $change ) {
		$texts[ $change['by'] ] = isset( $texts[ $change['by'] ] ) ? $texts[ $change['by'] ] : qtrad_readable_text( $blocks, $change['by'] )['text'];
		$text = $texts[ $change['by'] ];
		$from = min( $change['from'], strlen( $text ) );
		$to   = min( $change['to'], strlen( $text ) );
		$kept = $last ? substr( $text, $last['to'], max( 0, $from - $last['to'] ) ) : '';
		$near = $last ? $kept . '|' . substr( $text, $from, $to - $from ) . '|' . $change['text'] : '';
		if ( $last && ( $last['by'] !== $change['by'] || ( qtrad_readable_same_ends( $last['old'], $last['new'] ) && preg_match( '~^[^|]*(?:<!--\s+/?wp:|\n\s*\n|</(?:p|h[1-6]|li|tr|ul|ol|table|div|figure|blockquote)>|<(?:p|h[1-6]|li|tr|br)\b)|^\|\s*(?:<!--\s+wp:|<(?:p|h[1-6]|li|tr|ul|ol|table|div|figure|blockquote)\b)~i', $near ) ) ) ) {
			$last = array();
		}
		if ( ! $last ) {
			$groups[] = array();
			$last     = array( 'by' => $change['by'], 'old' => '', 'new' => '' );
			$kept     = '';
		}
		$last['old'] .= $kept . substr( $text, $from, $to - $from );
		$last['new'] .= $kept . $change['text'];
		$last['to']   = $to;
		$groups[ count( $groups ) - 1 ][ $n ] = true;
	}
	// First each of them alone, with what the language has changed at the same place.
	$place = function ( $change ) use ( $items, $total ) {
		$list = qtrad_readable_ranges( $items, $change['by'], $change['from'], $change['to'] );
		$spot = $list ? array() : qtrad_readable_place( $items, $change['by'], $change['from'], $total );
		$at   = $list ? array( $list[0][2], $list[ count( $list ) - 1 ][2] ) : array( $spot[1], $spot[1] );
		// The others have their words beside those of this language.
		while ( $at[0] > 0 && isset( $items[ $at[0] ] ) && '' !== $items[ $at[0] ]['lang'] ) {
			$at[0]--;
		}
		while ( isset( $items[ $at[1] + 1 ] ) && '' !== $items[ $at[1] ]['lang'] ) {
			$at[1]++;
		}
		return $at;
	};
	$mines = array();
	foreach ( $changes as $n => $change ) {
		if ( ! $change['all'] && (string) $change['lang'] === (string) $lang ) {
			$mines[ $n ] = $place( $change );
		}
	}
	$held = array();
	foreach ( $groups as $g => $group ) {
		$near = array();
		foreach ( array_map( $place, array_intersect_key( $changes, $group ) ) as $at ) {
			$near += array_filter( $mines, function ( $own ) use ( $at ) { return $own[0] <= $at[1] && $own[1] >= $at[0]; } );
		}
		$base = $near ? $apply( array_intersect_key( $changes, $near ) ) : null;
		if ( null !== $base && ! $whole( $apply( array_intersect_key( $changes, $near + $group ) ), qtrad_readable_text( $base, $lang )['text'] ) ) {
			$held[ $g ] = $group;
		}
	}
	$sound = function ( $held ) use ( $changes, $lang, $apply, $whole, $mine ) {
		$some = array();
		foreach ( $held as $group ) {
			$some += $group;
		}
		return $whole( $apply( qtrad_readable_without_change( $changes, $some, $lang ) ), $mine );
	};
	if ( $held && $sound( $held ) ) {
		return array_values( $held );
	}
	if ( ! $groups || ! $sound( $groups ) ) {
		return array();
	}
	// All of them would do. Those that do no harm are made: half of them at a time.
	$tries = array( array_keys( $groups ) );
	for ( $n = 0; $tries && $n < 60; $n++ ) {
		$try = array_shift( $tries );
		if ( $sound( array_diff_key( $groups, array_flip( $try ) ) ) ) {
			$groups = array_diff_key( $groups, array_flip( $try ) );
		} elseif ( count( $try ) > 1 ) {
			$tries = array_merge( array_chunk( $try, (int) ceil( count( $try ) / 2 ) ), $tries );
		}
	}
	return array_values( $groups );
}

/** Elements and blocks without an end, and ends without a start. Returns array( ends, starts ), each in the order of the text. */
function qtrad_readable_open_ends( $text ) {
	$open = array();
	$ends = array();
	$lost = array();
	preg_match_all( '~<!--\s+(/?)wp:([a-z0-9/_-]+)(?:\s(?:(?!-->).)*?)?(/?)-->|<!--(?:(?!-->).)*-->|<(/?)([a-z][a-z0-9-]*)\b(?:[^<>"\']|"[^"]*"|\'[^\']*\')*>~is', $text, $tags, PREG_SET_ORDER );
	foreach ( $tags as $tag ) {
		if ( ! isset( $tag[2] ) || ( ! isset( $tag[5] ) && '' !== $tag[3] ) ) {
			continue;
		}
		$name = isset( $tag[5] ) ? strtolower( $tag[5] ) : 'wp:' . $tag[2];
		if ( isset( $tag[5] ) && ( '/>' === substr( $tag[0], -2 ) || in_array( $name, array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr' ), true ) ) ) {
			continue;
		}
		if ( '' === $tag[ isset( $tag[5] ) ? 4 : 1 ] ) {
			$open[] = $name;
		} elseif ( ! in_array( $name, $open, true ) ) {
			$ends[] = $name;
		} else {
			for ( $last = array_pop( $open ); $last !== $name; $last = array_pop( $open ) ) {
				$lost[] = $last;
			}
		}
	}
	return array( $ends, array_merge( $lost, $open ) );
}

/** Is every element and every block closed once, in the right order? */
function qtrad_readable_is_sound( $text ) {
	return array( array(), array() ) === qtrad_readable_open_ends( $text );
}

/** What is open in a text that was not open before. A text can have had an element without an end already. */
function qtrad_readable_new_ends( $was, $is ) {
	$count = array();
	foreach ( array( $was, $is ) as $n => $text ) {
		foreach ( qtrad_readable_open_ends( $text ) as $side => $names ) {
			foreach ( $names as $name ) {
				$name           = ( $side ? '' : '/' ) . $name;
				$count[ $name ] = ( isset( $count[ $name ] ) ? $count[ $name ] : 0 ) + ( $n ? 1 : -1 );
			}
		}
	}
	return array_filter( $count, function ( $times ) { return $times > 0; } );
}

/** Do two pieces of a text open and close the same elements? A new row can be put in between the start and the text of another. */
function qtrad_readable_same_ends( $one, $two ) {
	$ends = array();
	foreach ( array( $one, $two ) as $text ) {
		list( $close, $open ) = qtrad_readable_open_ends( $text );
		while ( $close && $open && end( $close ) === $open[0] ) {
			array_pop( $close );
			array_shift( $open );
		}
		$ends[] = array( $close, $open );
	}
	return $ends[0] === $ends[1];
}

/** Is this place between the "<" and the ">" of an element? */
function qtrad_readable_inside_tag( $text, $at ) {
	$start = strrpos( substr( $text, 0, $at ), '<' );
	return false !== $start && 1 === preg_match( '~^<[!/a-z][^>]*$~i', substr( $text, $start, $at - $start ) );
}

/**
 * An element that a language has put around its own words begins at these words, and not above a paragraph
 * for all languages in front of them, which its accordion does not show.
 */
function qtrad_readable_start_below( $changes, $original ) {
	$items = qtrad_readable_items( $original );
	$total = 0;
	foreach ( $items as $i => $item ) {
		$items[ $i ]['at'] = $total;
		$total            += strlen( $item['text'] );
	}
	$blocks = qtrad_language_blocks( $original );
	foreach ( $changes as $n => $change ) {
		if ( ! $change['all'] && $change['from'] > 0 && preg_match( '~^[a-z][^<>]*$~iD', $change['text'] ) ) {
			// One element in the place of another: both begin and end with the same characters.
			$text = qtrad_readable_text( $blocks, $change['lang'] )['text'];
			if ( '<' === substr( $text, $change['from'] - 1, 1 ) && '>' === substr( $text, $change['to'], 1 ) ) {
				$change = array( 'from' => $change['from'] - 1, 'to' => $change['to'] + 1, 'text' => '<' . $change['text'] . '>' ) + $change;
			}
		}
		if ( $change['all'] || ! preg_match( '~<([a-z][a-z0-9]*)\b[^<>]*>\s*$~iD', $change['text'], $start, PREG_OFFSET_CAPTURE ) ) {
			continue;
		}
		$next = null;
		foreach ( $changes as $other ) {
			if ( ! $other['all'] && $other['lang'] === $change['lang'] && $other['from'] >= $change['to'] && $other !== $change && ( null === $next || $other['from'] < $next['from'] ) ) {
				$next = $other;
			}
		}
		if ( ! $next || ! preg_match( '~^\s*</' . $start[1][0] . '>~i', $next['text'] ) ) {
			continue;
		}
		$between = '';
		$at      = $change['to'];
		foreach ( qtrad_readable_ranges( $items, $change['lang'], $change['to'], $next['from'] ) as $range ) {
			if ( '' !== $items[ $range[2] ]['lang'] ) {
				break;
			}
			$between .= substr( $items[ $range[2] ]['text'], $range[0] - $items[ $range[2] ]['at'], $range[1] - $range[0] );
			$at      += $range[1] - $range[0];
		}
		if ( $at < $next['from'] && preg_match( '~\n\s*\n\s*$~D', $between ) ) {
			$changes[]             = qtrad_readable_change( $change['lang'], $at, $at, substr( $change['text'], $start[0][1] ) );
			$changes[ $n ]         = array( 'text' => substr( $change['text'], 0, $start[0][1] ) ) + $change;
			if ( $change['from'] === $change['to'] && '' === $changes[ $n ]['text'] ) {
				unset( $changes[ $n ] );
			}
		}
	}
	return array_values( $changes );
}

/** The paragraphs of a text: where each begins. */
function qtrad_readable_paragraph_starts( $text ) {
	$starts = array();
	if ( has_blocks( $text ) ) {
		$starts = array_column( qtrad_readable_units( $text ), 0 );
	} else {
		preg_match_all( '~(?:^|\n\s*\n|</(?:p|h[1-6]|ul|ol|table|blockquote|figure|div)>)\s*\K(?=[^\s]|$)~i', $text, $found, PREG_OFFSET_CAPTURE );
		$starts = array_column( $found[0], 1 );
	}
	return array_values( array_unique( array_filter( $starts, function ( $at ) use ( $text ) { return '' !== trim( substr( $text, $at ) ); } ) ) );
}

/** The place in the text of another language with as many paragraphs in front of it. Null when they do not have the same number, or it is in the middle of one. */
function qtrad_readable_same_paragraph( $text, $at, $other ) {
	$starts = array( qtrad_readable_paragraph_starts( $text ), qtrad_readable_paragraph_starts( $other ) );
	if ( count( $starts[0] ) !== count( $starts[1] ) ) {
		return null;
	}
	foreach ( $starts[0] as $n => $start ) {
		if ( $start >= $at ) {
			return '' === trim( substr( $text, $at, $start - $at ) ) && ( 0 === $at || ! $n || preg_match( '~(?:\s|>)$~D', substr( $text, 0, $at ) ) || '' !== substr( $text, $at, $start - $at ) ) ? $starts[1][ $n ] : null;
		}
	}
	return null;
}

/**
 * Changes at the place where they are easiest to understand.
 *
 * Two neighboring ones can be one new or one deleted line. And a new line of one side can stand in the middle of a
 * line that the other side deletes, because both begin or end in the same way: it can as well stand in front of
 * that line or behind it, and then both changes can be made.
 */
function qtrad_readable_settle( $changes, $original ) {
	$changes = array_values( $changes );
	if ( ! $changes || ! qtrad_has_lang_tags( $original ) ) {
		return $changes;
	}
	$changes = qtrad_readable_start_below( $changes, $original );
	$blocks  = qtrad_language_blocks( $original );
	$changes = qtrad_readable_blank_kept( $changes, $original, $blocks );
	foreach ( $changes as $n => $change ) {
		if ( $change['all'] && '' === trim( $change['text'] ) && PHP_INT_MAX !== $change['to'] && strlen( $change['text'] ) < $change['to'] - $change['from'] ) {
			// White space at the start or the end of the text on top can be between two paragraphs of another language.
			$text = qtrad_readable_text( $blocks, $change['by'] )['text'];
			if ( '' === trim( substr( $text, 0, $change['to'] ) ) || '' === trim( substr( $text, $change['from'] ) ) ) {
				unset( $changes[ $n ] );
			}
		}
	}
	$changes = array_values( $changes );
	if ( count( $changes ) < 2 ) {
		return $changes;
	}
	$plain  = function ( $change ) { return PHP_INT_MAX !== $change['from'] && ! $change['wide'] && empty( $change['follows'] ) && empty( $change['not'] ); };
	foreach ( $changes as $n => $one ) {
		foreach ( $plain( $one ) && empty( $one['everything'] ) && ! $one['region'] ? $changes : array() as $m => $two ) {
			if ( ! isset( $changes[ $m ], $changes[ $n ] ) || $m === $n || $one['to'] !== $two['from'] || $one['by'] !== $two['by'] || $one['lang'] !== $two['lang'] || $one['all'] !== $two['all'] || ! $plain( $two ) || $two['region'] || ! empty( $two['everything'] ) || $one['from'] === $two['to'] ) {
				continue;
			}
			$text = qtrad_readable_text( $blocks, $one['by'] )['text'];
			$old  = substr( $text, $one['from'], $two['to'] - $one['from'] );
			$new  = $one['text'] . $two['text'];
			$less = min( strlen( $old ), strlen( $new ) );
			for ( $from = 0; $from < $less && $old[ $from ] === $new[ $from ]; ) {
				$from++;
			}
			for ( $end = 0; $end < $less - $from && $old[ strlen( $old ) - 1 - $end ] === $new[ strlen( $new ) - 1 - $end ]; ) {
				$end++;
			}
			if ( $from + $end === $less && strlen( $old ) !== strlen( $new ) && ! qtrad_readable_inside_character( $text, $one['from'] + $from ) && ! qtrad_readable_inside_character( $text, $two['to'] - $end ) ) {
				$from  = $one['from'] + $from;
				$size  = strlen( $old ) - $less;
				$put   = substr( $new, $from - $one['from'], strlen( $new ) - $less );
				$there = $from;
				foreach ( (array) qtrad_readable_slides( $text, $from, $from + $size, '' === $put ? substr( $text, $from, $size ) : $put ) as $place ) {
					// Whole elements, if that is the same.
					$there = $place >= $one['from'] && $place + $size <= $two['to'] && qtrad_readable_is_sound( '' === $put ? substr( $text, $place, $size ) : qtrad_readable_slide( $text, $from, $put, $place ) ) && ! qtrad_readable_inside_tag( $text, $place ) ? $place : $there;
				}
				$changes[ $n ] = array( 'from' => $there, 'to' => $there + $size, 'text' => '' === $put ? '' : qtrad_readable_slide( $text, $from, $put, $there ) ) + $one;
				unset( $changes[ $m ] );
				break;
			}
		}
	}
	$items = qtrad_readable_items( $original );
	$total = 0;
	foreach ( $items as $i => $item ) {
		$items[ $i ]['at'] = $total;
		$total            += strlen( $item['text'] );
	}
	$gone = array();
	foreach ( $changes as $n => $change ) {
		$list = '' === $change['text'] && $change['from'] < $change['to'] ? qtrad_readable_ranges( $items, $change['by'], $change['from'], $change['to'] ) : array();
		if ( $list ) {
			$gone[] = array( $list[0][0], $list[ count( $list ) - 1 ][1], $change['all'], $change['by'] );
		}
	}
	foreach ( $gone ? $changes : array() as $n => $change ) {
		if ( ! $plain( $change ) || $change['from'] !== $change['to'] || '' === trim( $change['text'] ) ) {
			continue;
		}
		$inside = function ( $place ) use ( $items, $total, $gone, $change ) {
			$at = qtrad_readable_place( $items, $change['by'], $place, $total )[0];
			foreach ( $gone as $one ) {
				if ( $one[2] !== $change['all'] && $one[3] !== $change['by'] && $at > $one[0] && $at < $one[1] ) {
					return true;
				}
			}
			return false;
		};
		if ( ! $inside( $change['from'] ) ) {
			continue;
		}
		$text   = qtrad_readable_text( $blocks, $change['by'] )['text'];
		$places = qtrad_readable_slides( $text, $change['from'], $change['to'], $change['text'] );
		$best   = null;
		foreach ( null === $places ? array() : $places as $place ) {
			$over = array_filter( qtrad_readable_ranges( $items, $change['by'], min( $place, $change['from'] ), max( $place, $change['from'] ) ), function ( $range ) use ( $items ) { return '' !== $items[ $range[2] ]['lang']; } );
			if ( ! $over && ! $inside( $place ) ) {
				// Best a whole element, and else as near as possible.
				$put  = qtrad_readable_slide( $text, $change['from'], $change['text'], $place );
				$rank = array( qtrad_readable_is_sound( $put ) ? 0 : 1, abs( $place - $change['from'] ) );
				$best = null === $best || $rank < $best[0] ? array( $rank, $place, $put ) : $best;
			}
		}
		if ( $best ) {
			$region        = $change['region'] ? array( min( $change['region'][0], $best[1] ), max( $change['region'][1], $best[1] ) ) : null;
			$changes[ $n ] = array( 'from' => $best[1], 'to' => $best[1], 'text' => $best[2], 'region' => $region ) + $change;
		}
	}
	return array_values( $changes );
}

/**
 * Between two paragraphs of the main language others can have one more, and the blank lines on both sides of it are
 * then beside each other on top. Taking one of them away there must not join that paragraph to its neighbor.
 */
function qtrad_readable_blank_kept( $changes, $original, $blocks ) {
	$items = null;
	$blank = '~^\s*?\n\s*?\n~';
	$ends  = '~\n\s*?\n\s*$~D';
	foreach ( $changes as $n => $change ) {
		if ( $change['all'] && PHP_INT_MAX !== $change['to'] && '' !== trim( $change['text'] ) && ! $change['region'] && preg_match( '~^\S~', $change['text'] ) && 0 === $change['from'] ) {
			// Something new above the first element of the main language, where others have a paragraph above that.
			$items = null === $items ? qtrad_readable_items( $original ) : $items;
			$text  = qtrad_readable_text( $blocks, $change['by'] )['text'];
			$space = substr( $text, 0, strspn( $text, " \t\r\n" ) );
			if ( preg_match( $blank, $space ) && $change['to'] <= strlen( $space ) && in_array( 0, qtrad_readable_hidden_places( $items, (string) $change['by'] ), true ) ) {
				$changes[ $n ] = array( 'from' => strlen( $space ), 'to' => strlen( $space ), 'text' => rtrim( $change['text'] ) . $space ) + $change;
			}
			continue;
		}
		if ( ! $change['all'] || '' !== trim( $change['text'] ) || PHP_INT_MAX === $change['to'] || $change['from'] === $change['to'] ) {
			continue;
		}
		$items = null === $items ? qtrad_readable_items( $original ) : $items;
		$text  = qtrad_readable_text( $blocks, $change['by'] )['text'];
		$gone  = substr( $text, $change['from'], $change['to'] - $change['from'] );
		$lead  = strlen( $gone ) - strlen( ltrim( $gone ) );
		if ( $lead === strlen( $gone ) && substr_count( $gone, "\n" ) > substr_count( $change['text'], "\n" ) ) {
			// Beside a heading or a list it is not needed. Another language can have two paragraphs there.
			$needed = function ( $before, $after ) { return ! preg_match( '~(?:^|</?(?:h[1-6]|ul|ol|dl|table|blockquote|div|p|figure|pre)\b[^<>]*>|-->)\s*$~iD', $before ) && ! preg_match( '~^\s*(?:$|</?(?:h[1-6]|ul|ol|dl|table|blockquote|div|p|figure|pre)\b|<!--)~iD', $after ); };
			$places = $items;
			$size   = 0;
			foreach ( $items as $i => $item ) {
				$places[ $i ]['at'] = $size;
				$size              += strlen( $item['text'] );
			}
			$range = qtrad_readable_ranges( $places, (string) $change['by'], $change['from'], $change['to'] );
			foreach ( $range && ! $needed( substr( $text, 0, $change['from'] ), substr( $text, $change['to'] ) ) ? array_keys( qtrad_readable_languages( $original ) ) : array() as $lang ) {
				$sides = array( '', '' );
				$at    = 0;
				foreach ( $items as $item ) {
					if ( '' === $item['lang'] || $item['lang'] === (string) $lang ) {
						$cut       = min( strlen( $item['text'] ), max( 0, $range[0][0] - $at ) );
						$sides[0] .= substr( $item['text'], 0, $cut );
						$sides[1] .= substr( $item['text'], min( strlen( $item['text'] ), max( 0, $range[ count( $range ) - 1 ][1] - $at ) ) );
					}
					$at += strlen( $item['text'] );
				}
				// With what is new in that language, such as a paragraph below its heading.
				$spot  = array( strlen( $sides[0] ), strlen( $sides[0] ) + strlen( $gone ) );
				$edits = array_filter( $changes, function ( $own ) use ( $lang ) { return ! $own['all'] && (string) $own['lang'] === (string) $lang && PHP_INT_MAX !== $own['to']; } );
				usort( $edits, function ( $one, $two ) { return $two['from'] - $one['from']; } );
				foreach ( $edits as $own ) {
					if ( $own['to'] <= $spot[0] || ( $own['from'] === $own['to'] && $own['from'] < $spot[1] ) ) {
						$sides[0] = substr_replace( $sides[0], $own['text'], min( $own['from'], $spot[0] ), $own['to'] <= $spot[0] ? $own['to'] - $own['from'] : 0 );
					} elseif ( $own['from'] >= $spot[1] ) {
						$sides[1] = substr_replace( $sides[1], $own['text'], $own['from'] - $spot[1], $own['to'] - $own['from'] );
					}
				}
				$space = array( substr( $sides[0], strlen( rtrim( $sides[0] ) ) ), substr( $sides[1], 0, strspn( $sides[1], " \t\r\n" ) ) );
				if ( (string) $lang !== (string) $change['by'] && $needed( $sides[0], $sides[1] ) && preg_match( $blank, $space[0] . $gone . $space[1] ) && ! preg_match( $blank, $space[0] . $change['text'] . $space[1] ) ) {
					$changes[ $n ]['not'][ $lang ] = true;
				}
			}
		}
		foreach ( qtrad_readable_hidden_places( $items, (string) $change['by'] ) as $place ) {
			if ( $place < $change['from'] || $place > $change['to'] ) {
				continue;
			}
			$above = preg_match( $ends, substr( $text, 0, $place ) ) && ! preg_match( $ends, substr( $text, 0, $change['from'] ) );
			$below = preg_match( $blank, substr( $text, $place ) ) && ! preg_match( $blank, substr( $text, $change['to'] ) );
			if ( $lead === strlen( $gone ) ) {
				if ( $above || $below ) {
					unset( $changes[ $n ] );
					break;
				}
			} elseif ( $below && $place <= $change['from'] + $lead ) {
				$changes[ $n ]['from'] = $change['from'] + $lead;
			}
		}
	}
	return array_values( $changes );
}

/** Where in the text of a language others have something, and it has not. */
function qtrad_readable_hidden_places( $items, $lang ) {
	$places = array();
	$at     = 0;
	$own    = false;
	$other  = false;
	foreach ( array_merge( $items, array( array( 'lang' => '', 'text' => ' ' ) ) ) as $item ) {
		if ( '' === $item['lang'] && '' !== $item['text'] ) {
			if ( $other && ! $own ) {
				$places[] = $at;
			}
			$own   = false;
			$other = false;
			$at   += strlen( $item['text'] );
		} elseif ( '' !== trim( $item['text'] ) ) {
			$own   = $own || $item['lang'] === $lang;
			$other = $other || $item['lang'] !== $lang;
			$at   += $item['lang'] === $lang ? strlen( $item['text'] ) : 0;
		}
	}
	return $places;
}

/**
 * An edited text with the line ends it had. The classic editor and every form send "\r\n" for all
 * of them, which nobody has typed.
 */
function qtrad_readable_line_ends( $written, $now ) {
	if ( $now === $written || ( false === strpos( $now, "\r" ) && false === strpos( $written, "\r" ) ) ) {
		return $now;
	}
	// Texts at even, line ends at odd places.
	$old   = preg_split( '~(\r?\n)~', $written, -1, PREG_SPLIT_DELIM_CAPTURE );
	$new   = preg_split( '~(\r?\n)~', $now, -1, PREG_SPLIT_DELIM_CAPTURE );
	$lines = function ( $parts ) { return array_values( array_filter( $parts, function ( $i ) { return 0 === $i % 2; }, ARRAY_FILTER_USE_KEY ) ); };
	$usual = 2 * substr_count( $written, "\r\n" ) > substr_count( $written, "\n" ) ? "\r\n" : "\n";
	$ends  = array();
	$at    = array( 0, 0 );
	$total = array( intdiv( count( $old ) + 1, 2 ), intdiv( count( $new ) + 1, 2 ) );
	foreach ( array_merge( qtrad_readable_differences( $lines( $old ), $lines( $new ) ), array( array( $total[0], $total[0], $total[1], $total[1] ) ) ) as $gap ) {
		for ( ; $at[1] < $gap[2]; $at[0]++, $at[1]++ ) {
			$ends[ $at[1] ] = isset( $old[ 2 * $at[0] + 1 ] ) ? $old[ 2 * $at[0] + 1 ] : $usual;
		}
		for ( ; $at[1] < $gap[3]; $at[1]++ ) {
			// An edited line has the end of the one it was.
			$line           = 2 * min( $gap[0] + $at[1] - $gap[2], $gap[1] - 1 ) + 1;
			$ends[ $at[1] ] = $gap[0] < $gap[1] && isset( $old[ $line ] ) ? $old[ $line ] : $usual;
		}
		$at = array( $gap[1], $gap[3] );
	}
	$text = '';
	for ( $i = 0; $i < $total[1]; $i++ ) {
		$text .= $new[ 2 * $i ] . ( isset( $new[ 2 * $i + 1 ] ) ? ( isset( $ends[ $i ] ) ? $ends[ $i ] : $usual ) : '' );
	}
	return $text;
}

/** What the result of a merge depends on, besides the texts. */
function qtrad_readable_site_now() {
	$codes = array();
	foreach ( array_keys( (array) qtrad_config( 'locale' ) ) as $lang ) {
		$code = qtrad_readable_lang_attribute( $lang );
		if ( $code !== $lang ) {
			$codes[ $lang ] = $code;
		}
	}
	return array(
		'languages' => array_values( array_unique( array_merge( array( qtrad_default_language() ), qtrad_enabled_languages() ) ) ),
		'codes'     => $codes,
		'format'    => qtrad_setting( 'write_format', 'keep' ),
		'home'      => get_option( 'home' ),
		'siteurl'   => get_option( 'siteurl' ),
	);
}

/**
 * The site as it counts for the post being merged.
 *
 * @param array|null $set New value.
 */
function qtrad_readable_site( $set = null ) {
	static $site = null;
	$site = null === $set ? $site : $set;
	return null === $site ? qtrad_readable_site_now() : $site;
}

/** Its languages, the default one first. */
function qtrad_readable_site_languages() {
	return qtrad_readable_site()['languages'];
}

/**
 * Record a question.
 *
 * @return string The answer, or an empty string while there is none.
 */
function qtrad_readable_ask( &$merge, $column, $reason, $lang, $old, $new, $answers ) {
	$key = substr( hash( 'sha256', implode( "\0", array( $column, $reason, $lang, $old, $new ) ) ), 0, 16 );
	foreach ( $merge['questions'] as $question ) {
		if ( 'order' === $reason && array( $column, $reason, $lang, $old, $new ) === array( $question['field'], $question['reason'], $question['language'], $question['old'], $question['new'] ) ) {
			// The whole text and its paragraphs are compared one after the other.
			return $question['answer'];
		}
		// The same text twice needs two answers.
		$key = $question['key'] === $key ? substr( hash( 'sha256', $key ), 0, 16 ) : $key;
	}
	$answers              = isset( $merge['asked'][ $key ] ) ? $merge['asked'][ $key ] : $answers;
	$answer               = isset( $merge['answers'][ $key ] ) && in_array( $merge['answers'][ $key ], $answers, true ) ? $merge['answers'][ $key ] : '';
	$merge['questions'][] = array( 'key' => $key, 'field' => $column, 'reason' => $reason, 'language' => $lang, 'old' => $old, 'new' => $new, 'answers' => $answers, 'answer' => $answer, 'site' => qtrad_readable_site() );
	return $answer;
}

/** A change of one language, or of all of them where the text is shared. */
function qtrad_readable_change( $lang, $from, $to, $text, $more = array() ) {
	return $more + array( 'by' => $lang, 'lang' => $lang, 'from' => $from, 'to' => $to, 'text' => $text, 'all' => false, 'region' => null, 'wide' => null );
}

/** Old addresses of the site and the new ones, if it has moved since the text was saved. */
function qtrad_readable_new_address( $row, $site ) {
	$pairs = array();
	$done  = array();
	foreach ( array( 'home', 'siteurl' ) as $option ) {
		$old = isset( $row['map'][ $option ] ) ? untrailingslashit( $row['map'][ $option ] ) : '';
		$new = untrailingslashit( (string) $site[ $option ] );
		// If both were the same, links are to the site and not to WordPress's own address.
		if ( '' !== $old && ! isset( $done[ $old ] ) && $old !== $new ) {
			$pairs[ $old ] = $new;
			$pairs[ str_replace( '/', '\/', $old ) ] = str_replace( '/', '\/', $new );
		}
		$done[ $old ] = true;
	}
	return $pairs;
}

/** Whether a text has only the old address. One old address typed among new ones does not count. */
function qtrad_readable_still_old( $pairs, $now ) {
	if ( ! $pairs ) {
		return false;
	}
	$all = array_map( 'strval', array_merge( array_keys( $pairs ), array_values( $pairs ) ) );
	usort( $all, function ( $one, $two ) { return strlen( $two ) - strlen( $one ); } );
	// The longest first, because one address can be the beginning of the other.
	preg_match_all( '~' . implode( '|', array_map( function ( $address ) { return preg_quote( $address, '~' ); }, $all ) ) . '~', $now, $found );
	return $found[0] && ! array_intersect( $found[0], $pairs );
}

/**
 * Function that gives a restored text the new address, if the current one has it.
 *
 * @param array|null $then The site when it was restored, if known. Its links could still have the address from before.
 */
function qtrad_readable_move( $row, $now, $then = null ) {
	$map   = is_array( $row['map'] ) ? $row['map'] : json_decode( $row['map'], true );
	$pairs = qtrad_readable_new_address( array( 'map' => is_array( $map ) ? $map : array() ), qtrad_readable_site_now() );
	if ( $then && ! qtrad_readable_still_old( qtrad_readable_new_address( array( 'map' => is_array( $map ) ? $map : array() ), $then ), $row['restored'] ) ) {
		$pairs = qtrad_readable_new_address( array( 'map' => $then ), qtrad_readable_site_now() );
	}
	$pairs = qtrad_readable_still_old( $pairs, $now ) ? array() : $pairs;
	return function ( $text ) use ( $pairs ) { return $pairs ? strtr( $text, $pairs ) : $text; };
}

/**
 * After a move to another address, the current text has the new one and the copies still have the old one.
 */
function qtrad_readable_moved_site( $row, $now ) {
	$pairs = qtrad_readable_new_address( $row, qtrad_readable_site() );
	if ( ! $pairs || $now === $row['written'] ) {
		return $row;
	}
	$move    = function ( $text ) use ( $pairs ) { return strtr( $text, $pairs ); };
	$written = $move( $row['written'] );
	if ( $written === $row['written'] ) {
		return $row;
	}
	if ( $written !== $now && qtrad_readable_still_old( $pairs, $now ) ) {
		return $row;
	}
	$before = $row;
	$offset = function ( $text, $position ) use ( $move ) { return strlen( $move( substr( $text, 0, $position ) ) ); };
	$row['written']  = $written;
	$row['original'] = $move( $row['original'] );
	if ( ! empty( $row['map']['sections'] ) ) {
		$row['map']['main'] = $offset( $before['written'], $before['map']['main'] );
		$blocks             = qtrad_language_blocks( $before['original'] );
		foreach ( $row['map']['sections'] as $lang => $section ) {
			$text = qtrad_readable_text( $blocks, $lang );
			if ( $section['intro'] ) {
				$section['intro'] = array( $offset( $before['written'], $section['intro'][0] ), $offset( $before['written'], $section['intro'][1] ) );
			}
			foreach ( $section['parts'] as $i => $part ) {
				$section['parts'][ $i ] = array( $offset( $before['written'], $part[0] ), $offset( $before['written'], $part[1] ), $offset( $text['text'], $part[2] ), $offset( $text['text'], $part[3] ), $part[4] );
			}
			foreach ( $section['left'] as $i => $range ) {
				$section['left'][ $i ] = array( $offset( $text['text'], $range[0] ), $offset( $text['text'], $range[1] ), $range[2] );
			}
			$row['map']['sections'][ $lang ] = $section;
		}
	}
	return $row;
}

/* Finding what changed. */

/**
 * The parts of a text that are compared. Between blocks, white space is no part.
 *
 * @return array[] list of array( start, end, text to compare ).
 */
function qtrad_readable_units( $text ) {
	$chunks = qtrad_readable_chunks( $text );
	if ( null === $chunks ) {
		return '' === $text ? array() : array( array( 0, strlen( $text ), $text ) );
	}
	$blocks = in_array( 'block', array_column( $chunks, 'type' ), true );
	$units  = array();
	foreach ( $chunks as $chunk ) {
		if ( $blocks && '' === trim( $chunk['text'] ) ) {
			continue;
		}
		$units[] = array( $chunk['start'], $chunk['start'] + strlen( $chunk['text'] ), 'block' === $chunk['type'] ? qtrad_readable_canonical( $chunk['text'] ) : $chunk['text'] );
	}
	return $units;
}

/** The parts of a stretch of a text. */
function qtrad_readable_units_at( $text, $from, $to ) {
	return array_map( function ( $unit ) use ( $from ) { return array( $unit[0] + $from, $unit[1] + $from, $unit[2] ); }, qtrad_readable_units( substr( $text, $from, $to - $from ) ) );
}

/** A block without what may differ in the same block: the order of its attributes and blank lines between two blocks inside it. */
function qtrad_readable_canonical( $text ) {
	$out  = '';
	$from = 0;
	preg_match_all( qtrad_readable_delimiter(), $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
	$between = false;
	foreach ( $matches as $match ) {
		$closes = '' !== $match[1][0];
		$html   = substr( $text, $from, $match[0][1] - $from );
		$out   .= $between && ! $closes && '' === trim( $html ) ? '' : $html;
		$attrs  = isset( $match[4] ) && '' !== $match[4][0] ? json_decode( trim( $match[4][0] ), false, 512, JSON_BIGINT_AS_STRING ) : null;
		$sort   = function ( $value ) use ( &$sort ) {
			if ( is_object( $value ) ) {
				$list = get_object_vars( $value );
				ksort( $list, SORT_STRING );
				return array( 'object', array_map( $sort, $list ) );
			}
			return is_array( $value ) ? array_map( $sort, $value ) : $value;
		};
		$same    = null === $attrs && isset( $match[4] ) ? trim( $match[4][0] ) : serialize( $sort( $attrs ) );
		$name    = preg_replace( '~^core/~', '', $match[2][0] . $match[3][0] );
		$out    .= "\0" . $match[1][0] . $name . ' ' . ( $closes ? '' : $same ) . ( empty( $match[5][0] ) ? '' : '/' ) . "\0";
		$from    = $match[0][1] + strlen( $match[0][0] );
		$between = $closes || ! empty( $match[5][0] );
	}
	return $out . substr( $text, $from );
}

/**
 * Where two lists differ.
 *
 * @param string[] $old
 * @param string[] $new
 * @return array[] list of array( from, to in the old list, from, to in the new list ).
 */
function qtrad_readable_differences( $old, $new ) {
	$old   = array_values( $old );
	$new   = array_values( $new );
	$n     = count( $old );
	$m     = count( $new );
	$start = 0;
	while ( $start < $n && $start < $m && $old[ $start ] === $new[ $start ] ) {
		++$start;
	}
	while ( $n > $start && $m > $start && $old[ $n - 1 ] === $new[ $m - 1 ] ) {
		--$n;
		--$m;
	}
	if ( $start === $n && $start === $m ) {
		return array();
	}
	if ( $start === $n || $start === $m || ( $n - $start ) * ( $m - $start ) > 1000000 ) {
		return array( array( $start, $n, $start, $m ) );
	}
	// The longest common subsequence; among equally long ones that with the fewest gaps. A word counts more than a space.
	$numbers = array();
	foreach ( array( &$old, &$new ) as &$list ) {
		foreach ( $list as $k => $entry ) {
			$list[ $k ] = isset( $numbers[ $entry ] ) ? $numbers[ $entry ] : ( $numbers[ $entry ] = array( count( $numbers ), '' === trim( $entry ) ? 10 : 100 ) );
		}
	}
	unset( $list );
	// Per old entry one string with the way to go: 1 same entry, 2 next new one, 3 next old one; 4 added when the entries after the same one are the same too.
	$ways      = array();
	$best      = array_fill( $start, $m - $start + 1, 0 );
	$same      = array_fill( $start, $m - $start + 1, -1 );
	$same[ $m ] = 0;
	for ( $i = $n - 1; $i >= $start; $i-- ) {
		list( $number, $counts ) = $old[ $i ];
		$best_here = array( $m => 0 );
		$same_here = array( $m => -1 );
		$way       = '';
		$right     = 0;
		for ( $j = $m - 1; $j >= $start; $j-- ) {
			$value = -1;
			$on    = 0;
			if ( $new[ $j ][0] === $number ) {
				$on    = $same[ $j + 1 ] >= $best[ $j + 1 ] ? 4 : 0;
				$value = $counts + ( $on ? $same[ $j + 1 ] + 1 : $best[ $j + 1 ] );
			}
			$go = 2;
			if ( $best[ $j ] > $right ) {
				$right = $best[ $j ];
				$go    = 3;
			}
			if ( $value >= $right ) {
				$right = $value;
				$go    = 1;
			}
			$same_here[ $j ] = $value;
			$best_here[ $j ] = $right;
			$way            .= $go + $on;
		}
		$best       = $best_here;
		$same       = $same_here;
		$ways[ $i ] = $way;
	}
	$result = array();
	$i      = $start;
	$j      = $start;
	$from   = null;
	$go     = false;
	while ( $i < $n || $j < $m ) {
		$way = $i < $n && $j < $m ? (int) $ways[ $i ][ $m - 1 - $j ] : ( $i < $n ? 3 : 2 );
		if ( $go || 1 === $way % 4 ) {
			if ( $from ) {
				$result[] = array( $from[0], $i, $from[1], $j );
				$from     = null;
			}
			$go = $way > 4;
			++$i;
			++$j;
			$go = $go && $i < $n && $j < $m;
			continue;
		}
		$from = $from ? $from : array( $i, $j );
		if ( 2 === $way % 4 ) {
			++$j;
		} else {
			++$i;
		}
	}
	if ( $from ) {
		$result[] = array( $from[0], $n, $from[1], $m );
	}
	return $result;
}

/**
 * The changed stretches of a text, as whole parts.
 *
 * @return array[] array( from, to in the old text, from, to in the new text, old units, new units ).
 */
function qtrad_readable_gaps( $old, $new ) {
	$old_units = qtrad_readable_units( $old );
	$new_units = qtrad_readable_units( $new );
	$range     = function ( $units, $from, $to ) {
		if ( $from < $to ) {
			return array( $units[ $from ][0], $units[ $to - 1 ][1] );
		}
		// Nothing on this side: the place after the part before.
		$at = $from > 0 ? $units[ $from - 1 ][1] : 0;
		return array( $at, $at );
	};
	$gaps = array();
	foreach ( qtrad_readable_differences( array_column( $old_units, 2 ), array_column( $new_units, 2 ) ) as $gap ) {
		$pairs = array( $gap );
		if ( $gap[1] - $gap[0] === $gap[3] - $gap[2] ) {
			// As many parts of the same kinds: each one was changed on its own.
			$pairs = array();
			$gone  = array();
			$added = array();
			for ( $i = 0; $i < $gap[1] - $gap[0]; $i++ ) {
				$one         = substr( $old, $old_units[ $gap[0] + $i ][0], $old_units[ $gap[0] + $i ][1] - $old_units[ $gap[0] + $i ][0] );
				$two         = substr( $new, $new_units[ $gap[2] + $i ][0], $new_units[ $gap[2] + $i ][1] - $new_units[ $gap[2] + $i ][0] );
				$gone[ $i ]  = array_diff_key( qtrad_readable_words( $one ), qtrad_readable_words( $two ) );
				$added[ $i ] = array_diff_key( qtrad_readable_words( $two ), qtrad_readable_words( $one ) );
				$one         = qtrad_readable_kinds( $one );
				$two         = qtrad_readable_kinds( $two );
				if ( ( $one ? $one[0] : '' ) !== ( $two ? $two[0] : '' ) ) {
					$pairs = array( $gap );
					break;
				}
				$pairs[] = array( $gap[0] + $i, $gap[0] + $i + 1, $gap[2] + $i, $gap[2] + $i + 1 );
			}
			foreach ( count( $pairs ) > 1 ? $gone : array() as $i => $words ) {
				foreach ( $added as $j => $others ) {
					if ( $i !== $j && 2 * count( array_intersect_key( $words, $others ) ) > count( $words ) ) {
						// Its text is in another one now, so they are not in the same order.
						$pairs = array( $gap );
						break 2;
					}
				}
			}
		}
		foreach ( $pairs as $pair ) {
			$before = $range( $old_units, $pair[0], $pair[1] );
			$after  = $range( $new_units, $pair[2], $pair[3] );
			$gaps[] = array( $before[0], $before[1], $after[0], $after[1], array_slice( $old_units, $pair[0], $pair[1] - $pair[0] ), array_slice( $new_units, $pair[2], $pair[3] - $pair[2] ) );
		}
	}
	return $gaps;
}

/** Whether single words were exchanged one by one, two of them, or numbers for numbers, as in a new price in another currency. */
function qtrad_readable_same_figures( $old, $new, $gaps ) {
	$found = false;
	foreach ( $gaps as $gap ) {
		if ( 1 !== $gap[1] - $gap[0] || 1 !== $gap[3] - $gap[2] ) {
			return false;
		}
		$number = 1 === preg_match( '~^\p{N}~u', $old[ $gap[0] ] );
		if ( $number !== ( 1 === preg_match( '~^\p{N}~u', $new[ $gap[2] ] ) ) && count( $gaps ) > 2 ) {
			return false;
		}
		$found = $found || $number;
	}
	return $found || count( $gaps ) < 3;
}

/**
 * The changed words of a text.
 *
 * @return array[] array( from, to in the old text, new text, whole words before, whole words after, from, to of the whole words ).
 */
function qtrad_readable_word_changes( $old, $new ) {
	$cut = function ( $text ) {
		return preg_match_all( '~<!--.*?-->|</?[a-z][^<>]*>|\s+|\p{N}+(?:[.,:]\p{N}+)+(?![\p{L}\p{M}\p{N}_])|[\p{L}\p{M}\p{N}_]+|.~sui', $text, $match ) ? $match[0] : array( $text );
	};
	$old_words = $cut( $old );
	$new_words = $cut( $new );
	$at        = function ( $words ) {
		$list = array( 0 );
		foreach ( $words as $word ) {
			$list[] = $list[ count( $list ) - 1 ] + strlen( $word );
		}
		return $list;
	};
	$old_at  = $at( $old_words );
	$new_at  = $at( $new_words );
	$changes = array();
	$gaps    = qtrad_readable_differences( $old_words, $new_words );
	if ( count( $gaps ) > 1 ) {
		// Hardly a word in between is the same: another text, not the old one with some changes.
		$first  = $gaps[0];
		$last   = $gaps[ count( $gaps ) - 1 ];
		$word   = function ( $word ) { return (bool) preg_match( '~^[\p{L}\p{M}\p{N}_]~u', $word ); };
		$words  = count( array_filter( array_slice( $old_words, $first[0], $last[1] - $first[0] ), $word ) );
		$others = count( array_filter( array_slice( $new_words, $first[2], $last[3] - $first[2] ), $word ) );
		$same   = $words;
		foreach ( $gaps as $gap ) {
			$same -= count( array_filter( array_slice( $old_words, $gap[0], $gap[1] - $gap[0] ), $word ) );
		}
		if ( min( $words, $others ) > 1 && 4 * $same < min( $words, $others ) && ! qtrad_readable_same_figures( $old_words, $new_words, $gaps ) ) {
			$gaps = array( array( $first[0], $last[1], $first[2], $last[3] ) );
		}
	}
	foreach ( $gaps as $gap ) {
		$from = $old_at[ $gap[0] ];
		$to   = $old_at[ $gap[1] ];
		$text = substr( $new, $new_at[ $gap[2] ], $new_at[ $gap[3] ] - $new_at[ $gap[2] ] );
		$was  = substr( $old, $from, $to - $from );
		$both = array( $was, $text );
		$list = min( $gap[1] - $gap[0], $gap[3] - $gap[2] ) > 0 && max( $gap[1] - $gap[0], $gap[3] - $gap[2] ) > 1 ? qtrad_readable_by_elements( $was, $text ) : array();
		foreach ( $list as $change ) {
			foreach ( array( 0, 1, 5, 6 ) as $k ) {
				$change[ $k ] += $from;
			}
			$changes[] = $change;
		}
		if ( $list ) {
			continue;
		}
		// Without the characters that are the same at both ends, but never in the middle of one.
		$max  = min( strlen( $was ), strlen( $text ) );
		$head = strspn( substr( $was, 0, $max ) ^ substr( $text, 0, $max ), "\0" );
		while ( $head > 0 && ( qtrad_readable_inside_character( $was, $head ) || qtrad_readable_inside_character( $text, $head ) ) ) {
			--$head;
		}
		$was  = substr( $was, $head );
		$text = substr( $text, $head );
		$max  = min( strlen( $was ), strlen( $text ) );
		$tail = 0;
		while ( $tail < $max && $was[ strlen( $was ) - 1 - $tail ] === $text[ strlen( $text ) - 1 - $tail ] ) {
			++$tail;
		}
		while ( $tail > 0 && ( qtrad_readable_inside_character( $was, strlen( $was ) - $tail ) || qtrad_readable_inside_character( $text, strlen( $text ) - $tail ) ) ) {
			--$tail;
		}
		$changes[] = array( $from + $head, $to - $tail, substr( $text, 0, strlen( $text ) - $tail ), $both[0], $both[1], $from, $to );
	}
	return $changes;
}

/**
 * Changes of a text with elements: those of each element, and of each text between them.
 *
 * @return array[] As qtrad_readable_word_changes(), none if there are no elements or not the same ones.
 */
function qtrad_readable_by_elements( $old, $new ) {
	$cut   = function ( $text ) { return preg_split( '~(<!--.*?-->|</?[a-z][^<>]*>)~si', $text, -1, PREG_SPLIT_DELIM_CAPTURE ); };
	$name  = function ( $tag ) { return preg_match( '~^<(?:!--\s+)?/?[a-z][a-z0-9:/-]*~i', $tag, $match ) ? strtolower( $match[0] ) : $tag; };
	$old   = $cut( $old );
	$new   = $cut( $new );
	$names = function ( $parts ) use ( $name ) {
		$list = array();
		for ( $i = 1; $i < count( $parts ); $i += 2 ) {
			$list[] = $name( $parts[ $i ] );
		}
		return $list;
	};
	if ( $names( $old ) !== $names( $new ) ) {
		// One was added or removed: a picture or link is the same one only with the same address.
		$name = function ( $tag ) use ( $name ) { return $name( $tag ) . ( preg_match( '~\s(?:src|href)\s*=\s*("[^"]*"|\'[^\']*\')~i', $tag, $match ) ? $match[1] : '' ); };
	}
	$start = 1;
	$least = min( count( $old ), count( $new ) );
	while ( $start < $least && $name( $old[ $start ] ) === $name( $new[ $start ] ) ) {
		$start += 2;
	}
	$end = 1;
	while ( $end < $least - $start && $name( $old[ count( $old ) - 1 - $end ] ) === $name( $new[ count( $new ) - 1 - $end ] ) ) {
		$end += 2;
	}
	if ( 1 === $start && 1 === $end ) {
		return array();
	}
	$pairs = array();
	for ( $i = 0; $i < $start - 1; $i++ ) {
		$pairs[] = array( $old[ $i ], $new[ $i ] );
	}
	// What is not the same in between is one change.
	$pairs[] = array( implode( '', array_slice( $old, $start - 1, count( $old ) - $start + 2 - $end ) ), implode( '', array_slice( $new, $start - 1, count( $new ) - $start + 2 - $end ) ) );
	for ( $i = $end - 2; $i >= 0; $i-- ) {
		$pairs[] = array( $old[ count( $old ) - 1 - $i ], $new[ count( $new ) - 1 - $i ] );
	}
	$changes = array();
	$at      = 0;
	foreach ( $pairs as $pair ) {
		foreach ( $pair[0] === $pair[1] ? array() : qtrad_readable_word_changes( $pair[0], $pair[1] ) as $change ) {
			foreach ( array( 0, 1, 5, 6 ) as $k ) {
				$change[ $k ] += $at;
			}
			$changes[] = $change;
		}
		$at += strlen( $pair[0] );
	}
	return $changes;
}

function qtrad_readable_inside_character( $text, $at ) {
	return $at < strlen( $text ) && 0x80 === ( ord( $text[ $at ] ) & 0xC0 );
}

/* The main text. */

/**
 * Merge the text of the language on top.
 *
 * @param array  $row     Row of the column.
 * @param string $text    Text of that language in the original.
 * @param string $written The part of the readable version that shows it.
 * @param string $now     The same part of the current text.
 * @param array  $known   Texts from the accordions: found in the main text, they have been moved there.
 * @param bool   $doubt   Whether part of the main text is now somewhere else.
 */
function qtrad_readable_merge_main( &$merge, $column, $row, $text, $written, $now, $known = array(), $doubt = false ) {
	$lang  = $row['language'];
	$items = qtrad_readable_items( $row['original'] );
	$own   = qtrad_readable_text( qtrad_language_blocks( $row['original'] ), $lang )['own'];
	$plain = ! qtrad_has_lang_tags( $row['original'] );
	$whole = array( $lang, 'all', 'discard' );
	$gaps  = qtrad_readable_gaps( $written, $now );
	if ( ! $gaps ) {
		return;
	}
	$formatted = 'post_content' === $column && ! empty( $row['map']['formatted'] );
	if ( $formatted || $doubt ) {
		// Not the bytes of the original, so there are no places to compare: all or nothing.
		$gaps = array( array( 0, strlen( $formatted ? rtrim( $text ) : $written ), 0, strlen( $now ), array(), qtrad_readable_units( $now ) ) );
	}
	if ( $plain && ! $formatted && ! $doubt ) {
		// One text for all languages: it becomes what it is now, blank lines included.
		$last = $gaps[ count( $gaps ) - 1 ];
		$gaps = array( array( $gaps[0][0], $last[1], $gaps[0][2], $last[3], array_merge( ...array_column( $gaps, 4 ) ), array_merge( ...array_column( $gaps, 5 ) ) ) );
	}
	foreach ( $formatted || $doubt || $plain ? array() : $gaps as $i => $gap ) {
		// Paragraphs without elements are one stretch. Only those that have changed are asked about.
		$one = array( substr( $written, $gap[0], $gap[1] - $gap[0] ), substr( $now, $gap[2], $gap[3] - $gap[2] ) );
		if ( ! $gap[4] || ! $gap[5] ) {
			continue;
		}
		// A paragraph of this language that was deleted beside others that are the same.
		$less = has_blocks( $written ) ? null : qtrad_readable_only_gone( $one[0], $one[1] );
		if ( $less && qtrad_readable_only_own( $own, $text, $gap[0] + $less[0], $gap[1] - $less[1] ) ) {
			$gap        = array( $gap[0] + $less[0], $gap[1] - $less[1], $gap[2] + $less[0], $gap[3] - $less[1] );
			$gaps[ $i ] = array_merge( $gap, array( qtrad_readable_units_at( $written, $gap[0], $gap[1] ), array() ) );
			continue;
		}
		if ( preg_match( '~<~', implode( '', $one ) ) ) {
			continue;
		}
		$cut  = array_map( function ( $text ) { return preg_match_all( '~\s*(?:(?!\n[ \t\r]*\n)\S|(?!\n[ \t\r]*\n)\s)+~', $text, $match ) ? $match[0] : array(); }, $one );
		if ( implode( '', $cut[0] ) !== $one[0] || implode( '', $cut[1] ) !== $one[1] ) {
			continue;
		}
		$size = min( count( $cut[0] ), count( $cut[1] ) );
		$head = 0;
		while ( $head < $size && $cut[0][ $head ] === $cut[1][ $head ] ) {
			++$head;
		}
		$tail = 0;
		while ( $tail < $size - $head && $cut[0][ count( $cut[0] ) - 1 - $tail ] === $cut[1][ count( $cut[1] ) - 1 - $tail ] ) {
			++$tail;
		}
		$head = strlen( implode( '', array_slice( $cut[0], 0, $head ) ) );
		$tail = $tail ? strlen( implode( '', array_slice( $cut[0], -$tail ) ) ) : 0;
		$gap  = array( $gap[0] + $head, $gap[1] - $tail, $gap[2] + $head, $gap[3] - $tail );
		if ( $head + $tail && ( $gap[0] === $gap[1] || $gap[2] === $gap[3] ) ) {
			// Only when it makes clear that something came or went.
			$gaps[ $i ] = array_merge( $gap, array( $gap[0] < $gap[1] ? qtrad_readable_units_at( $written, $gap[0], $gap[1] ) : array(), $gap[2] < $gap[3] ? qtrad_readable_units_at( $now, $gap[2], $gap[3] ) : array() ) );
		}
	}
	// What the accordions left out because the main text has it.
	$twins = array();
	foreach ( 'post_content' === $column && ! empty( $row['map']['sections'] ) ? $row['map']['sections'] : array() as $code => $section ) {
		$other = qtrad_readable_text( qtrad_language_blocks( $row['original'] ), $code );
		foreach ( $section['left'] as $left ) {
			if ( 'once' === $left[2] ) {
				$twins[ substr( $other['text'], $left[0], $left[1] - $left[0] ) ][] = array( $code, $left[0], $left[1] );
			}
		}
	}

	$parts = array();
	foreach ( $gaps as $gap ) {
		$part = array( 'gap' => $gap, 'changes' => null, 'twins' => array(), 'shared' => false );
		if ( ! $doubt ) {
			$part['changes'] = $formatted
				? ( qtrad_readable_only_own( $own, $text, 0, strlen( $text ) ) ? array( qtrad_readable_change( $lang, $gap[0], $gap[1], $now ) ) : null )
				: qtrad_readable_main_changes( $row['original'], $items, $own, $text, $lang, $plain, $written, $now, $gap );
		}
		foreach ( $twins as $twin => $places ) {
			$twin = (string) $twin;
			for ( $at = strpos( $text, $twin ); false !== $at; $at = strpos( $text, $twin, $at + 1 ) ) {
				$touched = $formatted && substr_count( $now, $twin ) !== substr_count( $written, $twin );
				foreach ( $formatted || ! $part['changes'] ? array() : $part['changes'] as $change ) {
					$touched = $touched || ( $change['from'] < $at + strlen( $twin ) && $change['to'] > $at ) || ( $change['from'] === $change['to'] && $change['from'] > $at && $change['from'] < $at + strlen( $twin ) );
				}
				if ( $touched && qtrad_readable_only_own( $own, $text, $at, $at + strlen( $twin ) ) ) {
					$part['twins'][ $twin ] = array( $at, $places );
				}
			}
		}
		foreach ( $gap[5] as $unit ) {
			$found = trim( substr( $now, $unit[0], $unit[1] - $unit[0] ) );
			if ( isset( $known[ $found ] ) || isset( $known[ trim( wp_strip_all_tags( $found ) ) ] ) || preg_match( '~\bqtrad-(?:translations?|title|lang-)~', $found ) ) {
				$part['changes'] = null;
			}
		}
		$parts[] = $part;
	}
	$gone  = array();
	$added = array();
	foreach ( $parts as $i => $part ) {
		$old         = qtrad_readable_words( substr( $written, $part['gap'][0], $part['gap'][1] - $part['gap'][0] ) );
		$new         = qtrad_readable_words( substr( $now, $part['gap'][2], $part['gap'][3] - $part['gap'][2] ) );
		$gone[ $i ]  = array_diff_key( $old, $new );
		$added[ $i ] = array_diff_key( $new, $old );
	}
	list( $gone_words, $added_words ) = qtrad_readable_without_values( $gone, $added );
	// A shared part taken away in one place and put back in another has been moved, not deleted.
	foreach ( $parts as $i => $part ) {
		foreach ( $part['gap'][4] as $unit ) {
			if ( $gone[ $i ] && ! $gone_words[ $i ] && count( $part['gap'][4] ) === count( $part['gap'][5] ) ) {
				// Only numbers have changed.
				break;
			}
			$gone_text = trim( substr( $written, $unit[0], $unit[1] - $unit[0] ) );
			$shared    = ! $formatted && ( isset( $twins[ $gone_text ] ) || ! qtrad_readable_only_own( $own, $text, $unit[0], $unit[1] ) );
			if ( '' === $gone_text || ! $shared || $plain ) {
				continue;
			}
			// Perhaps with a small change, if nothing like it stands in its place.
			$here = false;
			foreach ( $part['gap'][5] as $new ) {
				$here = $here || qtrad_readable_alike( $gone_text, trim( substr( $now, $new[0], $new[1] - $new[0] ) ) );
			}
			foreach ( $parts as $j => $other ) {
				foreach ( $other['gap'][5] as $new ) {
					$text_new = trim( substr( $now, $new[0], $new[1] - $new[0] ) );
					if ( $text_new === $gone_text || ( ! $here && $i !== $j && '' !== $text_new && ( qtrad_readable_alike( $gone_text, $text_new ) || qtrad_readable_other_figures( $gone_text, $text_new ) ) ) ) {
						$parts[ $i ]['with'] = $j;
						$parts[ $j ]['with'] = $i;
						$parts[ $i ]['changes'] = null;
						$parts[ $j ]['changes'] = null;
					}
				}
			}
		}
	}

	// The same when it would be taken from every language, and what looks like the new one comes to this language only.
	foreach ( $plain || $formatted ? array() : $parts as $i => $part ) {
		foreach ( (array) $part['changes'] as $change ) {
			if ( ! $change['all'] || '' !== trim( $change['text'] ) || PHP_INT_MAX === $change['to'] || '' === trim( substr( $text, $change['from'], $change['to'] - $change['from'] ) ) ) {
				continue;
			}
			foreach ( $parts as $j => $other ) {
				foreach ( (array) $other['changes'] as $new ) {
					if ( ! $new['all'] && '' !== trim( $new['text'] ) && qtrad_readable_same_kind( substr( $text, $change['from'], $change['to'] - $change['from'] ), $new['text'] ) ) {
						$parts[ $i ]['changes'] = null;
						$parts[ $j ]['changes'] = null;
						if ( $i !== $j ) {
							$parts[ $i ]['with'] = $j;
							$parts[ $j ]['with'] = $i;
						}
					}
				}
			}
		}
	}

	$certain = $merge['changes'][ $column ];
	foreach ( $parts as $i => $part ) {
		$try                     = null === $part['changes'] || $part['twins'] ? null : array_merge( $certain, $part['changes'] );
		$parts[ $i ]['certain'] = $try && qtrad_readable_keeps_markup( $row['original'], $try, $lang );
		$certain                 = $parts[ $i ]['certain'] ? $try : $certain;
		$parts[ $i ]['gone']    = $gone_words[ $i ];
		$parts[ $i ]['added']   = $added_words[ $i ];
	}
	// Text of the language on top that now stands where something shared was has been moved, and so has a shared text
	// that now stands somewhere else. Neither is a new wording for all languages.
	foreach ( $parts as $i => $part ) {
		if ( $plain || ! $part['certain'] || ! array_filter( $part['changes'], function ( $change ) { return $change['all']; } ) ) {
			continue;
		}
		foreach ( array( array( 'added', 'gone' ), array( 'gone', 'added' ) ) as $way ) {
			$found = array();
			foreach ( $parts as $j => $other ) {
				$here = $i === $j ? array() : array_intersect_key( $part[ $way[0] ], $other[ $way[1] ] );
				if ( $here ) {
					$found[ $j ] = count( $here );
				}
			}
			if ( 2 * array_sum( $found ) > count( $part[ $way[0] ] ) ) {
				arsort( $found );
				$parts[ $i ]['certain'] = false;
				$parts[ $i ]['with']    = key( $found );
			}
		}
	}
	// Text that went from a clear place to an unclear one, or back, is a part of the question. Else it would be missing, or there twice.
	do {
		$found = false;
		foreach ( $parts as $i => $part ) {
			foreach ( $part['certain'] ? $parts : array() as $j => $other ) {
				if ( ! $other['certain'] && ( array_intersect_key( $part['gone'], $other['added'] ) || array_intersect_key( $other['gone'], $part['added'] ) ) ) {
					$parts[ $i ]['certain'] = false;
					$parts[ $i ]['with']    = $j;
					$found                  = true;
					break;
				}
			}
		}
	} while ( $found );
	// Two unclear places that have exchanged most of their text are one question, so that nobody can say yes to only half of a move.
	$links = array();
	// Also a line with words of this language, in another element there: the others have it in their own words.
	$rows_of = function ( $text ) { return array_filter( array_map( 'trim', array_map( 'qtrad_readable_plain', preg_split( '~\n|(?=</?(?:p|h[1-6]|li|tr|div|ul|ol|table|br|blockquote|figure)\b)~i', $text ) ) ), 'strlen' ); };
	$went    = function ( $here, $there ) use ( $text, $own, $written, $now, $formatted, $rows_of ) {
		$words = array();
		foreach ( $formatted ? array() : $own as $range ) {
			$word = trim( substr( $text, $range[0], $range[1] - $range[0] ) );
			if ( $range[0] < $here[1] && $range[1] > $here[0] && preg_match( '~\p{L}~u', $word ) ) {
				$words[] = qtrad_readable_plain( $word );
			}
		}
		$gone = $words ? array_diff( $rows_of( substr( $written, $here[0], $here[1] - $here[0] ) ), $rows_of( substr( $now, $here[2], $here[3] - $here[2] ) ) ) : array();
		$came = $gone ? array_diff( $rows_of( substr( $now, $there[2], $there[3] - $there[2] ) ), $rows_of( substr( $written, $there[0], $there[1] - $there[0] ) ) ) : array();
		foreach ( array_intersect( $gone, $came ) as $row ) {
			foreach ( $words as $word ) {
				if ( '' !== $word && false !== strpos( $row, $word ) ) {
					return true;
				}
			}
		}
		return false;
	};
	foreach ( $parts as $i => $part ) {
		foreach ( $part['certain'] ? array() : $parts as $j => $other ) {
			if ( $i !== $j && ! $other['certain'] && ( ( $part['gone'] && 2 * count( array_intersect_key( $part['gone'], $other['added'] ) ) > count( $part['gone'] ) ) || $went( $part['gap'], $other['gap'] ) ) ) {
				$links[ $i ][ $j ] = true;
				$links[ $j ][ $i ] = true;
			}
		}
	}

	$asked = array();
	foreach ( $parts as $i => $part ) {
		if ( $part['certain'] ) {
			$merge['changes'][ $column ] = array_merge( $merge['changes'][ $column ], $part['changes'] );
			continue;
		}
		if ( isset( $asked[ $i ] ) ) {
			continue;
		}
		$group = array( $i );
		// Moves can form a chain.
		for ( $k = 0; $k < count( $group ); $k++ ) {
			foreach ( $parts as $j => $other ) {
				if ( ! in_array( $j, $group, true ) && ( ( isset( $parts[ $group[ $k ] ]['with'] ) && $parts[ $group[ $k ] ]['with'] === $j ) || ( isset( $other['with'] ) && $other['with'] === $group[ $k ] ) || isset( $links[ $group[ $k ] ][ $j ] ) ) ) {
					$group[] = $j;
				}
			}
		}
		sort( $group );
		$old = array();
		$new = array();
		foreach ( $group as $j ) {
			$asked[ $j ] = true;
			$gap         = $parts[ $j ]['gap'];
			$old[]       = substr( $formatted ? rtrim( $text ) : $written, $gap[0], $gap[1] - $gap[0] );
			$new[]       = substr( $now, $gap[2], $gap[3] - $gap[2] );
		}
		$places = $items;
		$size   = 0;
		foreach ( $items as $k => $item ) {
			$places[ $k ]['at'] = $size;
			$size              += strlen( $item['text'] );
		}
		$list   = qtrad_readable_ranges( $places, $lang, $part['gap'][0], $part['gap'][1] );
		$shared = array_filter( $list, function ( $range ) use ( $places ) { return '' === $places[ $range[2] ]['lang']; } );
		$reason = count( $group ) > 1 ? 'moved' : ( $part['twins'] && null !== $part['changes'] ? 'repeated' : 'shared' );
		// A part of what this language has in one place, and nothing that is for all: there is nothing to do in the others.
		$choose = 'shared' === $reason && ! $formatted && ! $doubt && $list && ! $shared && ! qtrad_readable_slots( $places, $lang, $list ) ? array( $lang, 'discard' ) : $whole;
		// What is common changes in all languages, and each keeps its own words.
		$common = 'shared' === $reason && ! $formatted && ! $plain && in_array( 'all', $choose, true ) ? qtrad_readable_common_changes( $row['original'], $items, $own, $text, $lang, $written, $now, $part['gap'], $doubt ) : null;
		$rows   = count( array_filter( qtrad_readable_text_rows( implode( '', $old ) ), function ( $row ) { return '' !== trim( strip_tags( $row, '<img><iframe><video><audio><hr>' ) ); } ) );
		$lose   = 'shared' === $reason && ! $plain && null === $common && ( $doubt || $formatted || $rows > 1 ) && qtrad_readable_slots( $places, $lang, $list );
		foreach ( 'shared' === $reason && ! $plain && null === $common ? $group : array() as $k ) {
			// Words that only other languages have there, and that would stay behind alone.
			$lose = $lose || qtrad_readable_edge_between( qtrad_readable_edges( $items, $lang, true ), $parts[ $k ]['gap'][0], $parts[ $k ]['gap'][1] );
		}
		if ( 'shared' === $reason && ! $plain && null === $common && ! $lose && qtrad_readable_slots( $places, $lang, $list ) ) {
			// One line, in which some of the translated words are still there.
			foreach ( $own as $range ) {
				$word = substr( $text, $range[0], $range[1] - $range[0] );
				foreach ( '' === trim( $word ) ? array() : $group as $m => $k ) {
					$gap  = $parts[ $k ]['gap'];
					// Or corrected: at least half of a sentence is the same.
					$lose = $lose || ( $range[0] < $gap[1] && $range[1] > $gap[0] && '' !== trim( $new[ $m ] ) && ( qtrad_readable_find_word( trim( $word ), $new[ $m ] ) || ( count( qtrad_readable_words( qtrad_readable_plain( $word ) ) ) > 2 && qtrad_readable_alike( qtrad_readable_plain( $word ), qtrad_readable_plain( $new[ $m ] ) ) ) ) );
				}
			}
		}
		$slots = 'shared' === $reason && ! $plain && null === $common && ! $lose ? qtrad_readable_slots( $places, $lang, $list ) : array();
		foreach ( null === $common ? array() : $common as $change ) {
			$slots += empty( $change['everything'] ) || '' !== trim( $change['text'] ) ? array() : qtrad_readable_slots( $places, $lang, qtrad_readable_ranges( $places, $lang, $change['from'], $change['to'] ) );
		}
		foreach ( $slots as $slot ) {
			// Another language has more paragraphs there, which nobody has seen here.
			$lines = array( $lang => 0 );
			for ( $k = $slot[2]; $k <= $slot[3]; $k++ ) {
				$one           = $places[ $k ]['lang'];
				$lines[ $one ] = ( isset( $lines[ $one ] ) ? $lines[ $one ] : 0 ) + ( '' === $one ? 0 : count( array_filter( qtrad_readable_text_rows( $places[ $k ]['text'] ), function ( $row ) { return '' !== trim( strip_tags( $row, '<img><iframe><video><audio><hr>' ) ); } ) ) );
			}
			$lose = $lose || max( $lines ) > $lines[ $lang ];
		}
		foreach ( 'moved' === $reason && ! $plain ? $group : array() as $m => $k ) {
			// A move with another change in it.
			$stays = ! qtrad_readable_slots( $places, $lang, qtrad_readable_ranges( $places, $lang, $parts[ $k ]['gap'][0], $parts[ $k ]['gap'][1] ) );
			foreach ( '' === trim( $new[ $m ] ) ? $group : array() as $n => $j ) {
				$stays = $stays || ( $n !== $m && $parts[ $j ]['gap'][0] === $parts[ $j ]['gap'][1] && trim( $old[ $m ] ) === trim( $new[ $n ] ) );
			}
			$lose = $lose || ! $stays;
		}
		foreach ( ! $plain && ! $formatted && ( 'moved' === $reason || ( 'shared' === $reason && null === $common ) ) ? $group : array() as $m => $k ) {
			// Lines of this language that have come to the place of something else. Each language can only move its own alone.
			$pure = 1 === count( array_filter( array_map( 'trim', $new ), 'strlen' ) ) && $parts[ $k ]['gap'][0] === $parts[ $k ]['gap'][1] && in_array( trim( $new[ $m ] ), array_map( 'trim', $old ), true );
			$here = $lose || $pure || '' === trim( $new[ $m ] ) ? array() : $rows_of( $new[ $m ] );
			foreach ( $here || false !== stripos( $new[ $m ], '<img' ) ? $own : array() as $range ) {
				foreach ( $lose || $pure ? array() : array_keys( $parts ) as $j ) {
					$from = max( $range[0], $parts[ $j ]['gap'][0] );
					$to   = min( $range[1], $parts[ $j ]['gap'][1] );
					$gone = $from < $to ? $rows_of( substr( $text, $from, $to - $from ) ) : array();
					$lose = $lose || preg_grep( '~\p{L}~u', array_intersect( $gone, $here ) );
					foreach ( $lose || ! in_array( $j, $group, true ) ? array() : preg_grep( '~\p{L}~u', $gone ) as $line ) {
						foreach ( $here as $like ) {
							$lose = $lose || qtrad_readable_alike( $line, $like );
						}
					}
					// The same with a picture that is in the text of each language.
					$lose = $lose || ( $from < $to && preg_match_all( '~<img\b[^>]*?\bsrc="([^"]+)"~i', substr( $text, $from, $to - $from ), $was ) && preg_match_all( '~<img\b[^>]*?\bsrc="([^"]+)"~i', $new[ $m ], $is ) && array_intersect( $was[1], $is[1] ) );
				}
			}
		}
		if ( $lose ) {
			// Else whole translations would be replaced by the text on top.
			$choose = array_values( array_diff( $choose, array( 'all' ) ) );
		}
		$copies = array();
		foreach ( 'repeated' === $reason ? $part['twins'] : array() as $twin => $place ) {
			$copies[ $twin ] = $formatted ? '' : qtrad_readable_twin( $text, (string) $twin, $place[0], $part['changes'] );
			if ( null !== $copies[ $twin ] && ! $formatted && qtrad_readable_new_ends( (string) $twin, $copies[ $twin ] ) ) {
				// Only the start or the end of an element would come to the others.
				$copies[ $twin ] = null;
			}
			$choose          = null === $copies[ $twin ] ? array( $lang, 'discard' ) : $choose;
		}
		$answer = qtrad_readable_ask( $merge, $column, $reason, $lang, implode( "\n\n", $old ), implode( "\n\n", $new ), $choose );
		if ( '' === $answer || 'discard' === $answer ) {
			continue;
		}
		if ( 'all' === $answer && null !== $common ) {
			$merge['changes'][ $column ] = array_merge( $merge['changes'][ $column ], $common );
			continue;
		}
		// What was only moved is moved in every language, each with its own text.
		$from = array();
		foreach ( 'all' === $answer ? $group : array() as $n => $j ) {
			foreach ( $group as $m => $k ) {
				if ( $n !== $m && $parts[ $j ]['gap'][0] === $parts[ $j ]['gap'][1] && '' === trim( $new[ $m ] ) && '' !== trim( $new[ $n ] ) && trim( $old[ $m ] ) === trim( $new[ $n ] ) ) {
					$from[ $n ] = array( 'follows' => $column . $k, 'copies' => array() );
					foreach ( $parts[ $k ]['twins'] as $twin => $place ) {
						foreach ( trim( $twin ) === trim( $old[ $m ] ) ? $place[1] : array() as $copy ) {
							$from[ $n ]['copies'][ $copy[0] ] = trim( $twin );
							$merge['changes'][ $column ][]    = qtrad_readable_change( $copy[0], $copy[1], $copy[2], '', array( 'copy' => true ) );
						}
					}
				}
			}
		}
		foreach ( $group as $n => $j ) {
			$gap    = $parts[ $j ]['gap'];
			$insert = $gap[0] === $gap[1] && '' !== trim( $new[ $n ] ) ? qtrad_readable_apart( $text, $gap[0], trim( $new[ $n ] ) ) : $new[ $n ];
			if ( $lang === $answer ) {
				$merge['changes'][ $column ][] = qtrad_readable_change( $lang, $gap[0], $gap[1], $insert, array( 'region' => array( $gap[0], $gap[1] ) ) );
				continue;
			}
			if ( 'repeated' === $reason ) {
				// The same change in the copy each language has.
				$merge['changes'][ $column ] = array_merge( $merge['changes'][ $column ], $part['changes'] );
				foreach ( $part['twins'] as $twin => $place ) {
					foreach ( $place[1] as $copy ) {
						if ( ! $formatted ) {
							$merge['changes'][ $column ][] = qtrad_readable_change( $copy[0], $copy[1], $copy[2], trim( $copies[ $twin ] ), array( 'copy' => true ) );
						}
					}
				}
				continue;
			}
			$merge['changes'][ $column ][] = qtrad_readable_change( $lang, $gap[0], $gap[1], $insert, array( 'all' => true, 'everything' => $column . $j ) + ( isset( $from[ $n ] ) ? $from[ $n ] : array() ) );
		}
	}
}

/**
 * Is the new text the old one without whole paragraphs in one place?
 *
 * @return int[]|null How much is the same at the start and at the end.
 */
function qtrad_readable_only_gone( $old, $new ) {
	$size = strlen( $new );
	if ( strlen( $old ) <= $size || '' === trim( $new ) ) {
		return null;
	}
	$head = 0;
	while ( $head < $size && $old[ $head ] === $new[ $head ] ) {
		++$head;
	}
	$found = null;
	for ( $at = $head; $at >= 0; $at-- ) {
		$tail = $size - $at;
		$gone = substr( $old, $at, strlen( $old ) - $size );
		if ( substr( $old, strlen( $old ) - $tail ) !== substr( $new, $at ) ) {
			break;
		}
		if ( preg_match( '~(?:\n\s*|</(?:p|h[1-6]|ul|ol|table|blockquote|div)>\s*)$~iD', $gone ) && ( 0 === $at || preg_match( '~(?:\n\s*|>)$~D', substr( $old, 0, $at ) ) ) && qtrad_readable_is_sound( $gone ) ) {
			if ( preg_match( '~^\S~', $gone ) ) {
				return array( $at, $tail );
			}
			// The visual editor leaves out the blank line behind a heading.
			$found = $found ? $found : array( $at, $tail );
		}
	}
	return $found;
}

/**
 * What becomes of an element that each language has, for example a form, by changes of the text around it.
 *
 * @return string|null Null when a change goes over its edge, and the others could get text of this language.
 */
function qtrad_readable_twin( $text, $twin, $at, $changes ) {
	$value = '';
	$from  = $at;
	$end   = $at + strlen( $twin );
	foreach ( $changes as $change ) {
		if ( $change['to'] < $at || $change['from'] > $end || ( $change['to'] === $at && $change['from'] < $change['to'] ) || $change['from'] === $end ) {
			continue;
		}
		if ( ( $change['from'] < $at && '' !== trim( substr( $text, $change['from'], $at - $change['from'] ) ) ) || ( $change['to'] > $end && '' !== trim( substr( $text, $end, $change['to'] - $end ) ) ) ) {
			if ( $change['from'] > $at || $change['to'] < $end || preg_match( '~\[|<!--\s+wp:(?!paragraph|heading|list)|<(?!/?(?:p|h[1-6]|ul|ol|li|a|b|i|em|strong|br|span)\b)[a-z]~i', $change['text'] ) ) {
				return null;
			}
			// Gone together with a paragraph next to it, which is a matter of this language.
			$from = $end;
			continue;
		}
		$value .= substr( $text, $from, max( 0, $change['from'] - $from ) ) . $change['text'];
		$from   = max( $from, $change['to'] );
	}
	return $value . ( $from < $end ? substr( $text, $from, $end - $from ) : '' );
}

/** A text without its elements, which end a word: the cells of a table are not one. */
function qtrad_readable_plain( $text ) {
	return wp_strip_all_tags( str_replace( '<', ' <', $text ) );
}

/** Whether two paragraphs or blocks are perhaps the same one, with a small change: the same elements, and at least half of the words. */
function qtrad_readable_alike( $one, $two ) {
	$kinds = qtrad_readable_kinds( $one );
	if ( $kinds !== qtrad_readable_kinds( $two ) ) {
		return false;
	}
	$one = qtrad_readable_words( qtrad_readable_plain( $one ) );
	$two = qtrad_readable_words( qtrad_readable_plain( $two ) );
	if ( $kinds && max( count( $one ), count( $two ) ) < 2 ) {
		// A heading or picture of one word: nothing is left to tell by.
		return true;
	}
	return $one || $two ? 2 * count( array_intersect_key( $one, $two ) ) >= max( count( $one ), count( $two ) ) : (bool) $kinds;
}

/** Whether a new text can stand for one taken away: another number or address, another picture or form, or nearly the same words. */
function qtrad_readable_same_kind( $gone, $new ) {
	$media = array();
	$rows  = array();
	foreach ( array( $gone, $new ) as $n => $text ) {
		preg_match_all( '~<(img|iframe|video|audio|form)\b|(?<!\[)\[([a-z][a-z0-9_-]*)~i', $text, $match );
		$media[ $n ] = array_filter( array_map( 'strtolower', array_merge( $match[1], $match[2] ) ) );
		$rows[ $n ]  = array_filter( array_map( 'trim', array_map( 'qtrad_readable_plain', preg_split( '~\n|(?=</?(?:p|h[1-6]|li|tr|div|ul|ol|table|br|blockquote|figure)\b)~i', $text ) ) ), 'strlen' );
	}
	if ( array_intersect( $media[0], $media[1] ) ) {
		return true;
	}
	// Dates are no phone number.
	$digits = function ( $text ) { return preg_match_all( '~\d~', preg_replace( '~\b\d{1,2}[./-]\d{1,2}[./-]\d{2,4}\b|\b\d{4}-\d{2}-\d{2}\b~', '', $text ) ); };
	$mail   = '~[^\s@]@[^\s@]+\.\w|^\s*@[\w.]+\s*$~u';
	foreach ( $rows[0] as $one ) {
		foreach ( $rows[1] as $two ) {
			if ( ( $digits( $one ) >= 6 && $digits( $two ) >= 6 ) || ( preg_match( $mail, $one ) && preg_match( $mail, $two ) ) || qtrad_readable_alike( $one, $two ) || qtrad_readable_other_figures( $one, $two ) ) {
				return true;
			}
		}
	}
	return false;
}

/** Whether two paragraphs differ only in their numbers, such as a new phone number. */
function qtrad_readable_other_figures( $one, $two ) {
	$words = array();
	foreach ( array( $one, $two ) as $text ) {
		$words[] = preg_grep( '~\p{N}~u', array_map( 'strval', array_keys( qtrad_readable_words( qtrad_readable_plain( $text ) ) ) ), PREG_GREP_INVERT );
	}
	$figures = preg_match( '~\d~', qtrad_readable_plain( $one ) ) && preg_match( '~\d~', qtrad_readable_plain( $two ) );
	return ( $words[0] || $figures ) && array_values( $words[0] ) === array_values( $words[1] ) && qtrad_readable_kinds( $one ) === qtrad_readable_kinds( $two );
}

/** @return bool[] The words of a text as keys, and what tells pictures, links and blocks without text apart. */
function qtrad_readable_words( $text ) {
	$words = array();
	// One after the other: a list of all matches of a long text takes a hundred times its size.
	$add = function ( $match ) use ( &$words ) {
		$words[ $match[0] ] = true;
		return '';
	};
	preg_replace_callback( '~[\p{L}\p{M}\p{N}_]+~u', $add, qtrad_readable_plain( $text ) );
	preg_replace_callback( '~\b(?:src|href|poster|data)\s*=\s*(?:"[^"]+"|\'[^\']+\')|<!--\s+wp:[a-z0-9/_-]+(?=[^>]*/-->)|"(?:ref|id|url)":\s*[^,}\s]+~i', $add, $text );
	return $words;
}

/** Whether a whole shared paragraph, item, cell or line has become another text, also when those beside it stay. */
function qtrad_readable_replaces_unit( $old, $new, $own, $text, $gap, $words ) {
	preg_match_all( '~</?(?:table|tr|td|th|li|dt|dd|p|h[1-6]|div|ul|ol|dl|figcaption)\b[^<>]*>|<br\b[^<>]*>|<!--.*?-->|\n~is', $old, $borders, PREG_OFFSET_CAPTURE );
	$units = array();
	$boxes = function ( $text ) { return preg_match_all( '~<(?:ul|ol|dl|table|div|section|blockquote|figure)\b~i', $text ); };
	$split = $boxes( $old ) !== $boxes( $new );
	foreach ( $words as $change ) {
		if ( $change[0] === $change[1] ) {
			continue;
		}
		if ( $split && qtrad_readable_words( substr( $old, $change[0], $change[1] - $change[0] ) ) && qtrad_readable_words( $change[2] ) ) {
			// The first item of a new list below is not the last one of this list with another text.
			return true;
		}
		$unit = array( 0, strlen( $old ) );
		foreach ( $borders[0] as $border ) {
			if ( $border[1] + strlen( $border[0] ) <= $change[0] ) {
				$unit[0] = $border[1] + strlen( $border[0] );
			} elseif ( $border[1] >= $change[1] ) {
				$unit[1] = $border[1];
				break;
			}
		}
		$units[ $unit[0] . ' ' . $unit[1] ][] = $change;
	}
	foreach ( $units as $place => $list ) {
		$unit = array_map( 'intval', explode( ' ', $place ) );
		if ( 'shared' !== qtrad_readable_owner( $own, $gap[0] + $unit[0], $gap[0] + $unit[1] ) ) {
			continue;
		}
		$was = substr( $old, $unit[0], $unit[1] - $unit[0] );
		$is  = $was;
		foreach ( array_reverse( $list ) as $change ) {
			$is = substr_replace( $is, $change[2], $change[0] - $unit[0], $change[1] - $change[0] );
		}
		if ( qtrad_readable_unrelated( $was, $is ) ) {
			return true;
		}
	}
	return false;
}

/** Whether a new wording has less than half of the words of the old one, so that it says something else, or words instead of a number. */
function qtrad_readable_unrelated( $old, $new ) {
	$old = qtrad_readable_plain( $old );
	$new = qtrad_readable_plain( $new );
	if ( preg_match( '~[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Khmer}\p{Lao}\p{Myanmar}]{6}~u', $old ) ) {
		// Written without spaces: each letter for itself.
		$old = preg_replace( '~\p{L}\p{M}*~u', '$0 ', $old );
		$new = preg_replace( '~\p{L}\p{M}*~u', '$0 ', $new );
	}
	$old     = qtrad_readable_words( $old );
	$new     = qtrad_readable_words( $new );
	$letters = array_filter( array_map( 'strval', array_keys( $old ) ), function ( $word ) { return 1 === preg_match( '~\p{L}~u', $word ); } );
	$number  = function ( $words ) { return 1 === preg_match( '~\p{N}~u', implode( ' ', array_keys( $words ) ) ); };
	if ( ! $new || ! $old ) {
		return false;
	}
	if ( $number( $old ) && ! $number( $new ) && ! array_intersect_key( $old, $new ) ) {
		return true;
	}
	return count( $letters ) > 1 && 2 * count( array_intersect_key( array_flip( $letters ), $new ) ) < min( count( $letters ), count( $new ) );
}

/** The innermost list or table a place in a text is in: array( start, end ), null for none. */
function qtrad_readable_list_around( $text, $at ) {
	$open = array();
	preg_match_all( '~<(/?)(ul|ol|dl|table)\b[^>]*>~i', $text, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
	foreach ( $tags as $tag ) {
		if ( '' === $tag[1][0] ) {
			$open[] = $tag[0][1];
			continue;
		}
		$start = array_pop( $open );
		if ( null !== $start && $start < $at && $tag[0][1] >= $at ) {
			return array( $start, $tag[0][1] );
		}
	}
	return null;
}

/** Whether blocks have words of their own, also in their settings or in a form. */
function qtrad_readable_says( $text ) {
	if ( qtrad_readable_words( preg_replace( '~<!--.*?-->|<[^<>]*>~s', ' ', $text ) ) || preg_match( '~<(?:input|textarea|button|select)\b[^<>]*\s(?:placeholder|value|title|aria-label)\s*=\s*["\'][^"\']*\p{L}~iu', $text ) ) {
		return true;
	}
	preg_match_all( '~<!--\s+wp:[a-z0-9/_-]+\s+(\{.*?\})\s+/?-->~s', $text, $match );
	$says = false;
	foreach ( $match[1] as $json ) {
		$values = json_decode( $json, true );
		$look   = function ( $values ) use ( &$look, &$says ) {
			foreach ( $values as $key => $value ) {
				if ( in_array( $key, array( 'className', 'style', 'layout', 'fontFamily', 'metadata', 'url', 'href', 'alt' ), true ) ) {
					continue;
				}
				if ( is_array( $value ) ) {
					$look( $value );
				} elseif ( is_string( $value ) && preg_match( '~\p{L}~u', $value ) && ( preg_match( '~\p{L}[.,!?]?\s+\p{L}~u', $value ) || preg_match( '~(?:title|text|label|caption|content|placeholder|description|heading|message|name)$~i', $key ) ) ) {
					$says = true;
				}
			}
		};
		$look( is_array( $values ) ? $values : array() );
	}
	return $says;
}

/** Whether all blocks and lists of a text begin and end in it. */
function qtrad_readable_is_balanced( $text ) {
	$open = array();
	preg_match_all( '~<!--\s+(/?)wp:([a-z0-9/_-]+)(?:\s(?:(?!-->).)*?)?(/?)-->|<(/?)(ul|ol|dl|table|div|figure|blockquote|section)\b[^<>]*>~is', $text, $tags, PREG_SET_ORDER );
	foreach ( $tags as $tag ) {
		$name = isset( $tag[5] ) ? strtolower( $tag[5] ) : 'wp:' . $tag[2];
		if ( ! isset( $tag[5] ) && '' !== $tag[3] ) {
			continue;
		}
		if ( '' === $tag[ isset( $tag[5] ) ? 4 : 1 ] ) {
			$open[] = $name;
		} elseif ( array_pop( $open ) !== $name ) {
			return false;
		}
	}
	return ! $open;
}

/**
 * New text that ends a list or block and begins another one, so that it is not in one place: an item
 * more, and a section with a list below. Given back as the part inside and the part outside.
 *
 * @return array[]|null Two times array( place, text ); null when it is something else.
 */
function qtrad_readable_split_insertion( $text, $from, $put, $places ) {
	if ( ! preg_match( '~<!--\s+/?wp:|</?(?:ul|ol|dl|table)\b~i', $put ) ) {
		return null;
	}
	$tag   = '(?:<!--\s+%swp:[^>]*?-->|<%s[a-z][^<>]*>)';
	$close = sprintf( $tag, '/', '/' );
	$open  = sprintf( $tag, '(?!/)', '' );
	foreach ( $places as $place ) {
		if ( qtrad_readable_is_balanced( qtrad_readable_slide( $text, $from, $put, $place ) ) ) {
			return null;
		}
	}
	foreach ( $places as $place ) {
		$piece = qtrad_readable_slide( $text, $from, $put, $place );
		if ( preg_match( '~\G(?:\s*' . $close . ')+~i', $text, $match, 0, $place ) ) {
			// The end that is there already comes first, and what follows it brings the end again.
			preg_match_all( '~\s*' . $close . '~i', $match[0], $ends );
			for ( $n = 1; $n <= count( $ends[0] ); $n++ ) {
				$end = implode( '', array_slice( $ends[0], 0, $n ) );
				for ( $at = strpos( $piece, $end ); false !== $at; $at = strpos( $piece, $end, $at + 1 ) ) {
					$parts = array( array( $place, substr( $piece, 0, $at ) ), array( $place + strlen( $end ), substr( $piece, $at + strlen( $end ) ) . $end ) );
					if ( qtrad_readable_is_balanced( $parts[0][1] ) && qtrad_readable_is_balanced( $parts[1][1] ) ) {
						return $parts;
					}
				}
			}
		}
		if ( preg_match( '~(?:' . $open . '\s*)+$~iD', substr( $text, max( 0, $place - 2000 ), min( $place, 2000 ) ), $match ) ) {
			preg_match_all( '~' . $open . '\s*~i', $match[0], $begins );
			for ( $n = 1; $n <= count( $begins[0] ); $n++ ) {
				$begin = implode( '', array_slice( $begins[0], -$n ) );
				for ( $at = strpos( $piece, $begin ); false !== $at; $at = strpos( $piece, $begin, $at + 1 ) ) {
					$parts = array( array( $place - strlen( $begin ), $begin . substr( $piece, 0, $at ) ), array( $place, substr( $piece, $at + strlen( $begin ) ) ) );
					if ( qtrad_readable_is_balanced( $parts[0][1] ) && qtrad_readable_is_balanced( $parts[1][1] ) ) {
						return $parts;
					}
				}
			}
		}
	}
	return null;
}

/** The block a place in a text is in: array( start, end, name ), null for none. */
function qtrad_readable_block_around( $text, $at ) {
	$open = array();
	preg_match_all( qtrad_readable_delimiter(), $text, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
	foreach ( $tags as $tag ) {
		$end = $tag[0][1] + strlen( $tag[0][0] );
		if ( ! empty( $tag[5][0] ) ) {
			continue;
		}
		if ( '' === $tag[1][0] ) {
			$open[] = array( $tag[0][1], preg_replace( '~^core/~', '', $tag[2][0] . $tag[3][0] ) );
			continue;
		}
		$block = array_pop( $open );
		if ( $block && $block[0] < $at && $tag[0][1] >= $at ) {
			return array( $block[0], $end, $block[1] );
		}
	}
	return null;
}

/**
 * Whether changes of a paragraph or table put something else in the place of a shared part of it, or words in the place of a number.
 *
 * @param array   $gap     From qtrad_readable_gaps().
 * @param array[] $changes From qtrad_readable_word_changes(), counted from the beginning of the gap.
 */
function qtrad_readable_says_else( $text, $own, $edges, $gap, $changes ) {
	$edges   = array_filter( $edges, function ( $edge ) use ( $gap ) { return $edge > $gap[0] && $edge < $gap[1]; } );
	$edges[] = $gap[0];
	$edges[] = $gap[1];
	sort( $edges );
	$edges  = array_values( array_unique( $edges ) );
	$number = function ( $text ) { return 1 === preg_match( '~(?<![\p{L}\p{M}\p{N}_])\p{N}~u', qtrad_readable_plain( $text ) ); };
	$letters = function ( $text ) { return preg_grep( '~^\p{L}~u', array_map( 'strval', array_keys( qtrad_readable_words( qtrad_readable_plain( $text ) ) ) ) ); };
	$i       = 0;
	$parts   = array();
	foreach ( $changes as $change ) {
		$from = $gap[0] + $change[0];
		$to   = $gap[0] + $change[1];
		while ( isset( $edges[ $i + 2 ] ) && $edges[ $i + 1 ] <= $from ) {
			++$i;
		}
		$before = substr( $text, $gap[0], $from - $gap[0] );
		if ( $from === $to || ! isset( $edges[ $i + 1 ] ) || $to > $edges[ $i + 1 ] || 'shared' !== qtrad_readable_owner( $own, $from, $to ) || 1 === preg_match( '~<[^<>]*$~D', $before ) || qtrad_readable_is_address( $text, $from, $to, $change[2], $own ) ) {
			// Nothing shared, or an attribute or another address.
			continue;
		}
		$piece = substr( $text, $from, $to - $from );
		if ( qtrad_readable_words( $change[2] ) && $number( $piece ) && ( ! $number( $change[2] ) || count( $letters( $change[2] ) ) > count( $letters( $piece ) ) + 1 ) ) {
			return true;
		}
		$parts[ $i ][] = array( $from - $edges[ $i ], $to - $from, $change[2] );
	}
	foreach ( $parts as $i => $list ) {
		$old = substr( $text, $edges[ $i ], $edges[ $i + 1 ] - $edges[ $i ] );
		$new = $old;
		foreach ( array_reverse( $list ) as $one ) {
			$new = substr_replace( $new, $one[2], $one[0], $one[1] );
		}
		if ( qtrad_readable_unrelated( $old, $new ) ) {
			return true;
		}
	}
	return false;
}

/** A new paragraph with blank lines to its neighbors, where there are none. */
function qtrad_readable_apart( $text, $at, $new ) {
	$before = rtrim( substr( $text, 0, $at ), " \t\r" );
	$after  = ltrim( substr( $text, $at ), " \t\r" );
	return ( '' === $before || "\n" === substr( $before, -1 ) || "\n" === $new[0] ? '' : "\n\n" ) . $new . ( '' === $after || "\n" === $after[0] || "\n" === substr( $new, -1 ) ? '' : "\n\n" );
}

/** The elements and blocks in a text, in their order. */
function qtrad_readable_kinds( $text ) {
	preg_match_all( '~<!--\s+/?wp:[a-z0-9/_-]+|</?[a-z][a-z0-9:-]*~i', $text, $matches );
	return $matches[0];
}

/** Whether a stretch of a text belongs to its language alone; white space does not count. */
function qtrad_readable_only_own( $own, $text, $from, $to ) {
	foreach ( $own as $range ) {
		if ( $range[1] <= $from || $range[0] >= $to ) {
			continue;
		}
		if ( $range[0] > $from && '' !== trim( substr( $text, $from, $range[0] - $from ) ) ) {
			return false;
		}
		$from = min( $to, $range[1] );
	}
	return $from >= $to || '' === trim( substr( $text, $from, $to - $from ) );
}

/**
 * The words that went and came in each place, without the places where only a number has changed.
 *
 * When 10 and 12 become 12 and 15, the 12 has not moved. That is only so if no other words have changed places.
 */
function qtrad_readable_without_values( $gone, $added ) {
	$letters = function ( $words ) { return preg_grep( '~\p{L}~u', array_map( 'strval', array_keys( $words ) ) ); };
	$values  = array();
	$here    = array();
	$come    = array();
	foreach ( $gone as $i => $words ) {
		$old = $letters( $words );
		$new = $letters( $added[ $i ] );
		if ( ! $old && ! $new && $words && $added[ $i ] ) {
			$values[] = $i;
		}
		foreach ( $new as $word ) {
			$come[ $word ][ $i ] = true;
		}
		$here[ $i ] = $old;
	}
	foreach ( $values ? $here : array() as $i => $old ) {
		foreach ( $old as $word ) {
			if ( isset( $come[ $word ] ) && array_diff_key( $come[ $word ], array( $i => true ) ) ) {
				return array( $gone, $added );
			}
		}
	}
	foreach ( $values as $i ) {
		$gone[ $i ]  = array();
		$added[ $i ] = array();
	}
	return array( $gone, $added );
}

/** What a stretch consists of: 'own', 'shared' or 'mixed'. */
function qtrad_readable_owner( $own, $from, $to ) {
	$size = 0;
	foreach ( $own as $range ) {
		$size += max( 0, min( $to, $range[1] ) - max( $from, $range[0] ) );
	}
	return $size === $to - $from ? 'own' : ( 0 === $size ? 'shared' : 'mixed' );
}

/**
 * The changes in one stretch of the main text.
 *
 * @return array[]|null Null when it is not certain which language one of them belongs to.
 */
function qtrad_readable_main_changes( $original, $items, $own, $text, $lang, $plain, $written, $now, $gap ) {
	if ( $plain ) {
		$same = array( strspn( $written ^ $now, "\0" ), strspn( strrev( $written ) ^ strrev( $now ), "\0" ) );
		$from = min( $gap[0], $same[0] );
		while ( $from > 0 && ( qtrad_readable_inside_character( $written, $from ) || qtrad_readable_inside_character( $now, $from ) ) ) {
			--$from;
		}
		$tail = min( strlen( $written ) - $gap[1], $same[1], strlen( $written ) - $from, strlen( $now ) - $from );
		while ( $tail > 0 && ( qtrad_readable_inside_character( $written, strlen( $written ) - $tail ) || qtrad_readable_inside_character( $now, strlen( $now ) - $tail ) ) ) {
			--$tail;
		}
		return array( qtrad_readable_change( '', $from, strlen( $written ) - $tail, substr( $now, $from, strlen( $now ) - $tail - $from ), array( 'all' => true ) ) );
	}
	$edges = array();
	$at    = 0;
	foreach ( $items as $item ) {
		if ( '' === $item['lang'] || $item['lang'] === $lang ) {
			$at += strlen( $item['text'] );
		} else {
			// Text of another language stands here.
			$edges[ $at ] = true;
		}
	}
	foreach ( $own as $range ) {
		$edges[ $range[0] ] = true;
		$edges[ $range[1] ] = true;
	}
	$new = substr( $now, $gap[2], $gap[3] - $gap[2] );
	if ( ! $gap[4] ) {
		// A new paragraph or block is a text in the language on top.
		return array( qtrad_readable_change( $lang, $gap[0], $gap[0], qtrad_readable_apart( $text, $gap[0], $new ) ) );
	}
	$old     = substr( $written, $gap[0], $gap[1] - $gap[0] );
	$changes = array();
	$last    = null;
	$words   = qtrad_readable_word_changes( $old, $new );
	foreach ( $words as $i => $change ) {
		$places = $change[0] === $change[1] && '' !== $change[2] ? qtrad_readable_slides( $text, $gap[0] + $change[0], $gap[0] + $change[1], $change[2] ) : null;
		$split  = $places ? qtrad_readable_split_insertion( $text, $gap[0] + $change[0], $change[2], $places ) : null;
		if ( $split ) {
			$words[ $i ] = array();
			foreach ( $split as $part ) {
				$at            = $part[0] - $gap[0];
				$words[ $i ][] = array( $at, $at, $part[1], '', $part[1], $at, $at );
			}
		} else {
			$words[ $i ] = array( $change );
		}
	}
	$words   = $words ? array_merge( ...$words ) : array();
	$gone    = array();
	$added   = array();
	foreach ( $words as $i => $change ) {
		$gone[ $i ]  = qtrad_readable_words( $change[3] );
		$added[ $i ] = qtrad_readable_words( $change[4] );
	}
	list( $gone, $added ) = qtrad_readable_without_values( $gone, $added );
	foreach ( $words as $i => $change ) {
		foreach ( $gone[ $i ] || $added[ $i ] ? array_keys( $words ) : array() as $j ) {
			if ( $i !== $j && ( 2 * count( array_intersect_key( $gone[ $i ], $added[ $j ] ) ) > count( $gone[ $i ] ) || 2 * count( array_intersect_key( $added[ $i ], $gone[ $j ] ) ) > count( $added[ $i ] ) ) && ! qtrad_readable_only_own( $own, $text, $gap[0], $gap[1] ) ) {
				// Replaced here and back in another place: moved, not a new wording.
				return null;
			}
		}
	}
	foreach ( $words as $i => $change ) {
		$tags = 'mixed' === qtrad_readable_owner( $own, $gap[0] + $change[0], $gap[0] + $change[1] ) ? qtrad_readable_tag_changes( $change ) : null;
		// Of a picture only the address and the number, not the translated description between them.
		$words[ $i ] = $tags ? $tags : array( $change );
	}
	$words = $words ? array_merge( ...array_values( $words ) ) : array();
	$near  = function ( $at ) use ( $edges, $text ) {
		foreach ( array_keys( $edges ) as $edge ) {
			if ( ! qtrad_readable_words( substr( $text, min( $edge, $at ), abs( $edge - $at ) ) ) ) {
				return true;
			}
		}
		return false;
	};
	$others = array_filter( $words, function ( $change ) use ( $text, $gap, $own ) { return ! qtrad_readable_is_address( $text, $gap[0] + $change[0], $gap[0] + $change[1], $change[2], $own ); } );
	if ( $others && qtrad_readable_unrelated( $old, $new ) && ! qtrad_readable_only_own( $own, $text, $gap[0], $gap[1] ) ) {
		// Another text instead of a shared one. The other languages may still need theirs.
		return null;
	}
	if ( qtrad_readable_says_else( $text, $own, array_keys( $edges ), $gap, $words ) || qtrad_readable_replaces_unit( $old, $new, $own, $text, $gap, $words ) ) {
		return null;
	}
	// A caption, a cell or a description in a block with translated words: the others may need theirs.
	$new_words = function ( $at, $first ) use ( $text, $edges, $gap ) {
		$around = $first ? qtrad_readable_block_around( $text, $at ) : null;
		$around = $around ? $around : $gap;
		return $first && array_filter( array_keys( $edges ), function ( $edge ) use ( $around ) { return $edge > $around[0] && $edge < $around[1]; } );
	};
	foreach ( $words as $change ) {
		$wide = array( $gap[0] + $change[5], $gap[0] + $change[6] );
		if ( $wide[0] < $wide[1] && 'mixed' !== qtrad_readable_owner( $own, $wide[0], $wide[1] ) ) {
			// The whole word, so that 10 and 100 are two numbers and not one with a 0 put in.
			$change = array( $change[5], $change[6], $change[4] ) + $change;
		}
		$from  = $gap[0] + $change[0];
		$to    = $gap[0] + $change[1];
		$put   = $change[2];
		$owner = $from === $to ? '' : qtrad_readable_owner( $own, $from, $to );
		if ( $last && '' !== $owner && '' !== $last[1] && $owner !== $last[1] && ! preg_match( '~^<[a-z][^<>]*>$~i', $put ) && '' === trim( substr( $text, $last[0], $from - $last[0] ) ) ) {
			// Side by side, a shared and a translated word: a new wording rather than two changes.
			return null;
		}
		// The address of a link is not a wording, also right beside its translated text.
		$element = 'shared' === $owner && preg_match( '~^<([a-z][a-z0-9-]*)\b[^<>]*>$~i', substr( $text, $from, $to - $from ), $was ) && preg_match( '~^<([a-z][a-z0-9-]*)\b[^<>]*>$~i', $put, $is ) && $was[1] === $is[1];
		$last    = array( $to, $element ? '' : $owner );
		if ( $element && $new_words( $from, preg_match( '~\s(?:alt|title|aria-label|placeholder)\s*=\s*(?:"[^"]*\p{L}|\'[^\']*\p{L})~iu', $put ) && ! preg_match( '~\s(?:alt|title|aria-label|placeholder)\s*=\s*(?:"[^"]*\p{L}|\'[^\']*\p{L})~iu', substr( $text, $from, $to - $from ) ) ) ) {
			return null;
		}
		if ( $element ) {
			$changes[] = qtrad_readable_change( '', $from, $to, $put, array( 'all' => true, 'by' => $lang ) );
			continue;
		}
		if ( $from === $to ) {
			// The same insertion can often be described in several places, "a b" with a second " b" or "b ".
			$place  = null;
			$places = qtrad_readable_slides( $text, $from, $to, $put );
			if ( null === $places ) {
				return null;
			}
			if ( qtrad_readable_words( $put ) && preg_match( '~<(?:li|tr|dt|dd)\b~i', $put ) && ! preg_match( '~<(?:ul|ol|table|dl)\b~i', $put ) ) {
				$list = qtrad_readable_list_around( $text, $from );
				foreach ( $list ? array_keys( $edges ) : array() as $edge ) {
					if ( $edge > $list[0] && $edge < $list[1] ) {
						// A row or item in a table or list that is translated in part: who gets it, and are its words translated?
						return null;
					}
				}
			}
			if ( preg_match( '~<!--\s+wp:~', $put ) ) {
				foreach ( $places as $slide ) {
					if ( preg_match( '~^\s*<!--\s+wp:.*-->\s*$~sD', qtrad_readable_slide( $text, $from, $put, $slide ) ) && qtrad_readable_is_balanced( qtrad_readable_slide( $text, $from, $put, $slide ) ) ) {
						// Whole blocks, not the end of one and the beginning of the next.
						$block  = qtrad_readable_slide( $text, $from, $put, $slide );
						$around = 'shared' === qtrad_readable_owner( $own, max( 0, $slide - 1 ), $slide + 1 ) && ! isset( $edges[ $slide ] ) ? qtrad_readable_block_around( $text, $slide ) : null;
						$inside = $around && array_filter( array_keys( $edges ), function ( $edge ) use ( $around ) { return $edge > $around[0] && $edge < $around[1]; } );
						$words_in = qtrad_readable_says( $block );
						$listed   = $around && in_array( $around[2], array( 'list', 'list-item', 'gallery', 'buttons', 'social-links' ), true );
						if ( $inside && $listed && ( in_array( $around[2], array( 'list', 'list-item' ), true ) || $words_in ) ) {
							// An item in a list that is translated item by item, or a picture with a caption among such.
							return null;
						}
						// In a gallery or list that all languages have, it is for all of them, and so is a picture in a column. A new text is in the language on top.
						$all       = $around && ( ! $words_in || ( $listed && ! $inside ) );
						$changes[] = $all ? qtrad_readable_change( '', $slide, $slide, $block, array( 'all' => true, 'by' => $lang ) ) : qtrad_readable_change( $lang, $slide, $slide, $block );
						continue 2;
					}
				}
			}
			foreach ( $places as $slide ) {
				$inside = isset( $edges[ $slide ] );
				foreach ( $own as $range ) {
					$inside = $inside || ( $slide >= $range[0] && $slide <= $range[1] );
				}
				if ( $inside && ( null === $place || abs( $slide - $from ) < abs( $place - $from ) ) ) {
					$place = $slide;
				}
			}
			if ( null !== $place && isset( $edges[ $place ] ) && preg_match( '~\p{N}~u', qtrad_readable_plain( $put ) ) && false === strpos( $put, "\n" ) ) {
				$sides = array( array( 0, $place ), array( $place, strlen( $text ) ) );
				foreach ( array_keys( $edges ) as $edge ) {
					$sides[0][0] = $edge < $place ? max( $edge, $sides[0][0] ) : $sides[0][0];
					$sides[1][1] = $edge > $place ? min( $edge, $sides[1][1] ) : $sides[1][1];
				}
				foreach ( $sides as $n => $side ) {
					$beside = 'shared' === qtrad_readable_owner( $own, $side[0], $side[1] ) ? preg_split( '~\n|</?(?:p|h[1-6]|li|td|th|div|figure)\b[^<>]*>~i', substr( $text, $side[0], $side[1] - $side[0] ) ) : array( '' );
					if ( preg_match( '~\p{N}~u', qtrad_readable_plain( $n ? $beside[0] : end( $beside ) ) ) ) {
						// Another number beside a shared one can belong to it.
						return null;
					}
				}
			}
			if ( null === $place && ( preg_match( '~\n[ \t\r]*\n|<!--\s+/?wp:~', $put ) || ( ( 0 === $from || strlen( rtrim( $text ) ) === $from ) && false !== strpos( $put, "\n" ) ) || ( qtrad_readable_words( $put ) && preg_match( '~</(?:p|h[1-6]|ul|ol|table|blockquote|figure|pre)\s*>~i', $put ) && ! preg_match( '~</?(?:li|tr|td|th)\b~i', $put ) ) ) ) {
				// Whole paragraphs, or lines before or after everything.
				foreach ( $places as $slide ) {
					if ( ( null === $place || abs( $slide - $from ) < abs( $place - $from ) ) && qtrad_readable_stands_alone( $text, $slide, qtrad_readable_slide( $text, $from, $put, $slide ) ) ) {
						$place = $slide;
					}
				}
				if ( null === $place && qtrad_readable_words( $put ) ) {
					// The end of a shared paragraph and the beginning of a new one.
					return null;
				}
			}
			if ( null === $place && qtrad_readable_words( $put ) && preg_match( '~\n|<br\b~i', $put ) && ! preg_match( '~\n[ \t\r]*\n~', $put ) ) {
				// A line in a paragraph with translated words.
				$start = preg_match( '~.*\n[ \t\r]*\n~s', substr( $text, 0, $from ), $match ) ? strlen( $match[0] ) : 0;
				$end   = $from + ( preg_match( '~^.*?(?=\n[ \t\r]*\n)~s', substr( $text, $from ), $match ) ? strlen( $match[0] ) : strlen( $text ) - $from );
				foreach ( array_keys( $edges ) as $edge ) {
					if ( $edge > $start && $edge < $end ) {
						return null;
					}
				}
			}
			if ( $new_words( $from, null === $place && qtrad_readable_words( $put ) && qtrad_readable_was_empty( $text, $from, $put ) ) ) {
				return null;
			}
			if ( null === $place && qtrad_readable_words( preg_replace( '~<[^<>]*>~', ' ', $put ) ) && ! qtrad_readable_in_value( $text, $from, array_keys( $edges ) ) && ( $near( $from ) || ( preg_match( '~\p{L}~u', qtrad_readable_plain( $put ) ) && qtrad_readable_ends_line( $text, $from, array_keys( $edges ) ) ) ) ) {
				// New words next to a translated one could belong to it, and so could those behind or before a value in its line.
				return null;
			}
			if ( null === $place ) {
				$changes[] = qtrad_readable_change( '', $from, $to, $put, array( 'all' => true, 'by' => $lang ) );
				continue;
			}
			$changes[] = qtrad_readable_change( $lang, $place, $place, qtrad_readable_slide( $text, $from, $put, $place ) );
			continue;
		}
		if ( '' === $put ) {
			$found  = array();
			$alone  = null;
			$places = qtrad_readable_slides( $text, $from, $to, substr( $text, $from, $to - $from ) );
			if ( null === $places ) {
				return null;
			}
			$whole = array_filter( $places, function ( $slide ) use ( $text, $from, $to ) { return 1 === preg_match( '~^\s*<!--\s+wp:.*-->\s*$~sD', substr( $text, $slide, $to - $from ) ); } );
			foreach ( $whole ? $whole : $places as $slide ) {
				$whose = qtrad_readable_owner( $own, $slide, $slide + $to - $from );
				$piece = substr( $text, $slide, $to - $from );
				$inner = array( $slide + strspn( $piece, " \t\r\n" ), $slide + strlen( rtrim( $piece ) ) );
				$inner = 'mixed' === $whose && '' !== trim( $piece ) ? array( qtrad_readable_owner( $own, $inner[0], $inner[1] ), $inner[0], $inner[1] ) : array( '' );
				if ( 'mixed' === $whose && $inner[0] && 'shared' !== $inner[0] ) {
					$whose = 'word';
					// Not one that stands in another place now.
					$alone = 'own' === $inner[0] && preg_match( '~\n[ \t\r]*\n~', $piece ) && false === strpos( $now, trim( $piece ) ) ? $inner : $alone;
				}
				if ( ! isset( $found[ $whose ] ) || abs( $slide - $from ) < abs( $found[ $whose ] - $from ) ) {
					$found[ $whose ] = $slide;
				}
			}
			$blank = '' === trim( substr( $text, $from, $to - $from ) );
			if ( isset( $found['own'] ) && ( ! isset( $found['shared'] ) || $blank ) ) {
				$changes[] = qtrad_readable_change( $lang, $found['own'], $found['own'] + $to - $from, '' );
			} elseif ( isset( $found['shared'] ) && ! isset( $found['own'] ) && ( $blank || ! isset( $found['word'] ) ) ) {
				foreach ( array_keys( $edges ) as $edge ) {
					if ( $edge > $found['shared'] && $edge < $found['shared'] + $to - $from ) {
						// Text of another language stands in the middle of it.
						return null;
					}
				}
				$changes[] = qtrad_readable_change( '', $found['shared'], $found['shared'] + $to - $from, '', array( 'all' => true, 'by' => $lang ) );
			} elseif ( $alone && ! isset( $found['shared'] ) ) {
				// A paragraph of its own. The blank line beside it belongs to all languages.
				$changes[] = qtrad_readable_change( $lang, $alone[1], $alone[2], '' );
			} else {
				return null;
			}
			continue;
		}
		if ( 'own' === $owner ) {
			$changes[] = qtrad_readable_change( $lang, $from, $to, $put );
			continue;
		}
		if ( 'mixed' === $owner || qtrad_readable_kinds( substr( $text, $from, $to - $from ) ) !== qtrad_readable_kinds( $put ) ) {
			// Both, or something else instead of a shared part.
			return null;
		}
		if ( preg_match( '~\n[ \t\r]*\n~', $put ) && ! preg_match( '~\n[ \t\r]*\n~', substr( $text, $from, $to - $from ) ) ) {
			// The end of a shared paragraph and a new one below it.
			return null;
		}
		$address = qtrad_readable_is_address( $text, $from, $to, $put, $own );
		$whole   = function ( $text ) { return qtrad_readable_words( preg_replace( '~(\p{N})[.,:](?=\p{N})~u', '$1', $text ) ); };
		$inside  = preg_match( '~<[a-z][^<>]*$~iD', substr( $text, 0, $from ) ) && ! preg_match( '~[<>]~', substr( $text, $from, $to - $from ) );
		if ( ! $address && ! $inside && count( $whole( $put ) ) > count( $whole( substr( $text, $from, $to - $from ) ) ) && ( $near( $from ) || $near( $to ) ) ) {
			// More words than before next to a translated one: some could belong to it.
			return null;
		}
		if ( ! $address && ! $inside && preg_match( '~\p{L}~u', qtrad_readable_plain( $put ) ) && ! preg_match( '~\p{L}~u', qtrad_readable_plain( substr( $text, $from, $to - $from ) ) ) ) {
			// A word instead of a sign, in a line that has translated words.
			$line = preg_match_all( '~\n|<br\b|</?li\b|</?tr\b~i', substr( $text, 0, $from ), $ends, PREG_OFFSET_CAPTURE ) ? array( end( $ends[0] )[1] ) : array( 0 );
			$line[] = preg_match( '~\n|<br\b|</?li\b|</?tr\b~i', $text, $ends, PREG_OFFSET_CAPTURE, $to ) ? $ends[0][1] : false;
			if ( qtrad_readable_edge_between( qtrad_readable_sorted( array_keys( $edges ) ), $line[0], false === $line[1] ? strlen( $text ) + 1 : $line[1] + 1 ) ) {
				return null;
			}
		}
		$digits = '~^\s*\p{N}+(?:[.,:]\p{N}+)*\s*$~uD';
		// A number for a number is no new word, and neither is another address.
		$whole  = $address || ( $from === $gap[0] && $to === $gap[1] ) || ( preg_match( $digits, $put ) && preg_match( $digits, substr( $text, $from, $to - $from ) ) );
		foreach ( array_keys( $edges ) as $edge ) {
			// Right next to a translated word, a new word could belong to it.
			if ( $edge > $from && $edge < $to || ( ! $whole && ( $edge === $from || $edge === $to ) ) ) {
				return null;
			}
		}
		$changes[] = qtrad_readable_change( '', $from, $to, $put, array( 'all' => true, 'by' => $lang ) );
	}
	$changes = qtrad_readable_signs_together( $changes, $text, array_keys( $edges ), $lang );
	return null === $changes || qtrad_readable_breaks_pairs( $changes, $text ) ? null : $changes;
}

/**
 * A value that all languages share, written in another way: 12 € becomes €12. What was put in stands at the border
 * of a translated word and would be for the language on top alone, while what was taken out goes from all of them.
 *
 * @return array[]|null Null when words were put in and others taken out.
 */
function qtrad_readable_signs_together( $changes, $text, $edges, $lang ) {
	sort( $edges );
	usort( $changes, function ( $one, $two ) { return $one['from'] - $two['from'] ? $one['from'] - $two['from'] : $one['to'] - $two['to']; } );
	$is_edge = array_flip( $edges );
	$only    = function ( $text ) {
		$list = preg_split( '~~u', preg_replace( '~\s+~u', '', $text ), -1, PREG_SPLIT_NO_EMPTY );
		sort( $list );
		return $list;
	};
	$count   = count( $changes );
	for ( $i = 0; $i < $count; $i++ ) {
		$put = isset( $changes[ $i ] ) ? $changes[ $i ] : null;
		if ( ! $put || $put['all'] || $put['from'] !== $put['to'] || ! isset( $is_edge[ $put['from'] ] ) ) {
			continue;
		}
		$at  = $put['from'];
		$new = trim( qtrad_readable_plain( $put['text'] ) );
		if ( '' === $new ) {
			continue;
		}
		foreach ( array( 1, -1 ) as $step ) {
			// What all languages share up to the next translated word.
			$beside = array();
			$less   = false;
			for ( $j = $i + $step; isset( $changes[ $j ] ); $j += $step ) {
				$change = $changes[ $j ];
				$from   = min( $at, $change['from'] );
				$to     = max( $at, $change['to'] );
				if ( ( $step > 0 ? $change['from'] < $at : $change['to'] > $at ) || ! $change['all'] || preg_match( '~\n|<!--|</?(?:p|h[1-6]|li|t[dhr]|div|figure|br)\b~i', substr( $text, $from, $to - $from ) . $change['text'] ) ) {
					break;
				}
				if ( qtrad_readable_edge_between( $edges, $from, $to ) ) {
					break;
				}
				$beside[ $j ] = $change;
				$less         = $less || ( '' === trim( $change['text'] ) && '' !== trim( qtrad_readable_plain( substr( $text, $change['from'], $change['to'] - $change['from'] ) ) ) );
			}
			if ( ! $beside ) {
				continue;
			}
			$from = min( $at, min( array_column( $beside, 'from' ) ) );
			$to   = max( $at, max( array_column( $beside, 'to' ) ) );
			$is   = substr( $text, $from, $to - $from );
			$all  = $beside + array( $i => $put );
			krsort( $all );
			foreach ( $all as $change ) {
				$is = substr_replace( $is, $change['text'], $change['from'] - $from, $change['to'] - $change['from'] );
			}
			$sign = ! preg_match( '~[\p{L}\p{N}]~u', $new );
			$pair = $sign && qtrad_readable_pairs( $new ) && ! qtrad_readable_pairs( $is ) && ! qtrad_readable_pairs( substr( $text, $from, $to - $from ) );
			if ( ! $less && ! $pair ) {
				// Only put in: for the language on top, whatever was changed beside it.
				continue;
			}
			if ( ! $sign && $only( $is ) !== $only( substr( $text, $from, $to - $from ) ) ) {
				return null;
			}
			$changes       = array_diff_key( $changes, $all );
			$changes[ $i ] = qtrad_readable_change( '', $from, $to, $is, array( 'all' => true, 'by' => $lang ) );
			break;
		}
	}
	ksort( $changes );
	return array_values( $changes );
}

function qtrad_readable_sorted( $list ) {
	sort( $list );
	return $list;
}

/** Whether text of another language, or its own, begins or ends between two places. $edges are sorted. */
function qtrad_readable_edge_between( $edges, $from, $to ) {
	$first = 0;
	$last  = count( $edges );
	while ( $first < $last ) {
		$middle = ( $first + $last ) >> 1;
		if ( $edges[ $middle ] <= $from ) {
			$first = $middle + 1;
		} else {
			$last = $middle;
		}
	}
	return isset( $edges[ $first ] ) && $edges[ $first ] < $to;
}

/**
 * A new text for all languages in which the words of the language on top are still there: only what
 * stands around them changes, and the others keep their own words in the same places.
 *
 * @param array $gap    The place in the text before and now.
 * @param bool  $doubt  The place is the whole text, so each change in it is looked at.
 * @return array[]|null Null when that is not possible.
 */
function qtrad_readable_common_changes( $original, $items, $own, $text, $lang, $written, $now, $gap, $doubt ) {
	$changes = array();
	foreach ( $doubt ? qtrad_readable_gaps( $written, $now ) : array( $gap ) as $one ) {
		$more = $doubt ? qtrad_readable_main_changes( $original, $items, $own, $text, $lang, false, $written, $now, $one ) : null;
		$more = null === $more ? qtrad_readable_around_words( $items, $own, $text, $lang, $one, substr( $now, $one[2], $one[3] - $one[2] ) ) : $more;
		if ( null === $more ) {
			// All rows as one, when a paragraph was moved past something common.
			$more = qtrad_readable_around_row( $items, $own, qtrad_readable_edges( $items, $lang ), $text, $lang, $one[0], $one[1], substr( $now, $one[2], $one[3] - $one[2] ) );
		}
		if ( null === $more ) {
			return null;
		}
		$changes = array_merge( $changes, $more );
	}
	if ( ! $changes || ! qtrad_readable_keeps_markup( $original, $changes, $lang ) ) {
		return null;
	}
	foreach ( $changes as $n => $change ) {
		if ( ! $change['all'] || '' !== trim( $change['text'] ) || '' !== trim( substr( $text, $change['from'], $change['to'] - $change['from'] ) ) ) {
			continue;
		}
		foreach ( $own as $range ) {
			if ( $change['from'] > $range[0] && $change['to'] < $range[1] ) {
				// White space inside the words of this language, such as between the items of its list.
				$changes[ $n ] = qtrad_readable_change( $lang, $change['from'], $change['to'], $change['text'] );
				break;
			}
		}
	}
	$edges = qtrad_readable_edges( $items, $lang );
	foreach ( $changes as $change ) {
		if ( $change['all'] && qtrad_readable_edge_between( $edges, $change['from'], $change['to'] ) && ! qtrad_readable_whole_slots( $items, $edges, $lang, $change['from'], $change['to'] ) ) {
			return null;
		}
	}
	$value = qtrad_readable_apply( $original, $changes, $lang );
	if ( null === $value ) {
		return null;
	}
	$new  = qtrad_language_blocks( $value );
	$old  = qtrad_language_blocks( $original );
	$both = 0;
	foreach ( array_keys( array_filter( qtrad_readable_languages( $original ) ) ) as $other ) {
		if ( (string) $other === (string) $lang ) {
			continue;
		}
		$was = qtrad_readable_text( $old, $other )['text'];
		if ( qtrad_readable_text( $new, $other )['text'] !== $was ) {
			++$both;
		}
		foreach ( $changes as $change ) {
			$gone = trim( wp_strip_all_tags( substr( $text, $change['from'], $change['to'] - $change['from'] ) ) );
			if ( ! $change['all'] && '' !== $gone && false !== strpos( wp_strip_all_tags( $was ), $gone ) ) {
				// Each language has a copy of its own, and that would stay.
				return null;
			}
		}
	}
	if ( ! $both && count( array_filter( qtrad_readable_languages( $original ) ) ) > 1 ) {
		return null;
	}
	if ( ! $doubt && qtrad_readable_text_hash( qtrad_readable_text( $new, $lang )['text'] ) !== qtrad_readable_text_hash( substr_replace( $text, substr( $now, $gap[2], $gap[3] - $gap[2] ), $gap[0], $gap[1] - $gap[0] ) ) ) {
		return null;
	}
	return $changes;
}

/** A text as rows: paragraphs, items, table rows, lines and block borders. */
function qtrad_readable_text_rows( $text ) {
	$open = '<(?:ul|ol|table|thead|tbody|tfoot|tr|figure|div|p)\b[^<>]*>';
	$end  = '</(?:li|tr|p|h[1-6]|figcaption|a|div|ul|ol|table|figure|summary)>|<br\b[^<>]*>|<!--.*?-->|\n|' . $open;
	return preg_match_all( '~(?:(?!' . $end . ').)*(?:' . $end . '|$)\s*~is', $text, $match ) ? array_values( array_filter( $match[0], 'strlen' ) ) : array( $text );
}

/**
 * The changes around the words of one language. Rows that are gone go with their translations, new
 * ones are new for all, and in the others every word must still be there.
 */
function qtrad_readable_around_words( $items, $own, $text, $lang, $gap, $new ) {
	$edges = qtrad_readable_edges( $items, $lang );
	$old   = array( qtrad_readable_text_rows( substr( $text, $gap[0], $gap[1] - $gap[0] ) ), qtrad_readable_text_rows( $new ) );
	$from  = $gap[0];
	$rows  = array();
	foreach ( $old[0] as $row ) {
		$rows[] = $from;
		$from  += strlen( $row );
	}
	$rows[] = $gap[1];
	if ( implode( '', $old[0] ) !== substr( $text, $gap[0], $gap[1] - $gap[0] ) || implode( '', $old[1] ) !== $new ) {
		return null;
	}
	$words = function ( $from, $to ) use ( $own, $text, $edges ) {
		foreach ( $own as $range ) {
			if ( $range[0] < $to && $range[1] > $from && '' !== trim( substr( $text, max( $from, $range[0] ), min( $to, $range[1] ) - max( $from, $range[0] ) ) ) ) {
				return true;
			}
		}
		return qtrad_readable_edge_between( $edges, $from, $to );
	};
	$changes = array();
	$gone    = array();
	$put     = array();
	foreach ( qtrad_readable_differences( $old[0], $old[1] ) as $hole ) {
		list( $a, $b, $c, $d ) = $hole;
		$has = $words( $rows[ $a ], $rows[ $b ] );
		if ( $c === $d || ! $has ) {
			if ( $has ) {
				if ( ! qtrad_readable_whole_slots( $items, $edges, $lang, $rows[ $a ], $rows[ $b ] ) ) {
					return null;
				}
				$gone = array_merge( $gone, array_slice( $old[0], $a, $b - $a ) );
			}
			$put       = array_merge( $put, array_slice( $old[1], $c, $d - $c ) );
			$changes[] = qtrad_readable_change( $has ? $lang : '', $rows[ $a ], $rows[ $b ], implode( '', array_slice( $old[1], $c, $d - $c ) ), array( 'all' => true, 'by' => $lang ) + ( $has ? array( 'everything' => 'row' . $rows[ $a ] ) : array() ) );
			continue;
		}
		$has   = array();
		$less  = array();
		$lost  = false;
		$extra = false;
		for ( $n = $a; $n < $b; $n++ ) {
			$has[ $n ] = $words( $rows[ $n ], $rows[ $n + 1 ] );
		}
		for ( $n = $a; $n < $b; $n++ ) {
			// Which new row has the words of this one?
			$more = null;
			$mine = $has[ $n ];
			for ( $k = $c; $k < $d; $k++ ) {
				if ( $mine || $b - $a === $d - $c || qtrad_readable_alike( trim( $old[0][ $n ] ), trim( $old[1][ $k ] ) ) ) {
					$more = qtrad_readable_around_row( $items, $own, $edges, $text, $lang, $rows[ $n ], $rows[ $n + 1 ], $old[1][ $k ] );
				}
				if ( null !== $more || ( ! $mine && $k - $c > 20 ) ) {
					break;
				}
			}
			if ( null === $more && $mine ) {
				if ( ! qtrad_readable_whole_slots( $items, $edges, $lang, $rows[ $n ], $rows[ $n + 1 ] ) ) {
					return null;
				}
				$lost      = true;
				$gone[]    = $old[0][ $n ];
				$less[]    = array( $rows[ $n ], $rows[ $n + 1 ], true );
				continue;
			}
			if ( null === $more ) {
				// Common to all, and gone.
				$less[] = array( $rows[ $n ], $rows[ $n + 1 ], false );
				continue;
			}
			if ( $k > $c ) {
				$extra     = true;
				$put       = array_merge( $put, array_slice( $old[1], $c, $k - $c ) );
				$changes[] = qtrad_readable_change( '', $rows[ $n ], $rows[ $n ], implode( '', array_slice( $old[1], $c, $k - $c ) ), array( 'all' => true, 'by' => $lang ) );
			}
			$changes = array_merge( $changes, $more );
			$c       = $k + 1;
		}
		// Rows next to each other go as one: who has edited one of them keeps the markup around it.
		for ( $n = 0; $n < count( $less ); $n++ ) {
			$row = $less[ $n ];
			if ( isset( $less[ $n + 1 ] ) && $row[1] === $less[ $n + 1 ][0] ) {
				$less[ $n + 1 ] = array( $row[0], $less[ $n + 1 ][1], $row[2] || $less[ $n + 1 ][2] );
				continue;
			}
			$changes[] = qtrad_readable_change( $row[2] ? $lang : '', $row[0], $row[1], '', array( 'all' => true, 'by' => $lang ) + ( $row[2] ? array( 'everything' => 'row' . $row[0] ) : array() ) );
		}
		if ( $lost && ( $extra || $c < $d ) ) {
			// A row that is gone and one that is new: perhaps it was rewritten.
			return null;
		}
		if ( $c < $d ) {
			$put       = array_merge( $put, array_slice( $old[1], $c, $d - $c ) );
			$changes[] = qtrad_readable_change( '', $rows[ $b ], $rows[ $b ], implode( '', array_slice( $old[1], $c, $d - $c ) ), array( 'all' => true, 'by' => $lang ) );
		}
	}
	$plain = array( qtrad_readable_plain( substr( $text, $gap[0], $gap[1] - $gap[0] ) ), qtrad_readable_plain( $new ) );
	foreach ( $changes as $change ) {
		foreach ( isset( $change['everything'] ) ? $own : array() as $range ) {
			$word = $range[0] < $change['to'] && $range[1] > $change['from'] ? trim( qtrad_readable_plain( substr( $text, $range[0], $range[1] - $range[0] ) ) ) : '';
			if ( '' !== $word && count( qtrad_readable_find_word( $word, $plain[1] ) ) >= count( qtrad_readable_find_word( $word, $plain[0] ) ) ) {
				// Still there, in another place, and its translations would not come with it.
				return null;
			}
		}
	}
	foreach ( $gone as $row ) {
		$is = trim( qtrad_readable_plain( $row ) );
		foreach ( '' === $is ? array() : $put as $one ) {
			$one = trim( qtrad_readable_plain( $one ) );
			if ( '' !== $one && ( $one === $is || qtrad_readable_alike( $is, $one ) ) ) {
				// Moved, and its translations would not come with it.
				return null;
			}
		}
	}
	return $changes;
}

/** Whether a stretch of one language's text has all that any language has there, so that it can go in all of them. */
function qtrad_readable_whole_slots( $items, $edges, $lang, $from, $to ) {
	$at   = 0;
	$main = 0;
	foreach ( $items as $i => $item ) {
		$items[ $i ]['at']   = $at;
		$items[ $i ]['main'] = $main;
		$at                 += strlen( $item['text'] );
		$main               += '' === $item['lang'] || $item['lang'] === $lang ? strlen( $item['text'] ) : 0;
	}
	$list  = qtrad_readable_ranges( $items, $lang, $from, $to );
	$slots = qtrad_readable_slots( $items, $lang, $list );
	$in    = function ( $i ) use ( $slots ) {
		foreach ( $slots as $slot ) {
			if ( $slot[2] <= $i && $slot[3] >= $i ) {
				return true;
			}
		}
		return false;
	};
	$ends  = array();
	foreach ( $list as $range ) {
		$item = $items[ $range[2] ];
		if ( $in( $range[2] ) ) {
			$ends[] = array( $item['main'], $item['main'] + strlen( $item['text'] ) );
		} elseif ( '' !== $item['lang'] && '' !== trim( substr( $item['text'], $range[0] - $item['at'], $range[1] - $range[0] ) ) ) {
			// Only a part of what the languages have here, so nobody knows which part it is in the others.
			return false;
		}
	}
	foreach ( $edges as $edge ) {
		$found = $edge <= $from || $edge >= $to;
		foreach ( $ends as $end ) {
			$found = $found || ( $edge >= $end[0] && $edge <= $end[1] );
		}
		if ( ! $found ) {
			// Words that only other languages have, and that would stay behind.
			return false;
		}
	}
	return true;
}

/**
 * The places in the text of one language at which others have words.
 *
 * @param bool $alone Only those at which this language has none.
 */
function qtrad_readable_edges( $items, $lang, $alone = false ) {
	$edges = array();
	$place = 0;
	$here  = false;
	foreach ( $items as $i => $item ) {
		if ( 0 === $i || ( '' === $item['lang'] && '' !== $item['text'] ) || ( $i && '' === $items[ $i - 1 ]['lang'] && '' !== $items[ $i - 1 ]['text'] ) ) {
			$here = false;
			for ( $n = $i; $alone && isset( $items[ $n ] ) && ( '' !== $items[ $n ]['lang'] || '' === $items[ $n ]['text'] ); $n++ ) {
				$here = $here || ( $items[ $n ]['lang'] === $lang && '' !== trim( $items[ $n ]['text'] ) );
			}
		}
		if ( '' === $item['lang'] || $item['lang'] === $lang ) {
			$place += strlen( $item['text'] );
		} elseif ( ! $here && '' !== trim( $item['text'] ) ) {
			$edges[] = $place;
		}
	}
	return $edges;
}

/** Where some words stand in a text, not as a part of other words. */
function qtrad_readable_find_word( $word, $in ) {
	$first = preg_match( '~^[\p{L}\p{N}]~u', $word ) ? '~[\p{L}\p{N}]$~uD' : '';
	$last  = preg_match( '~[\p{L}\p{N}]$~uD', $word ) ? '~^[\p{L}\p{N}]~u' : '';
	return '' === $word ? array() : array_column( qtrad_readable_search( $in, $word, $first, $last ), 0 );
}

/** The changes in one row, in which all words of the language are still there in their order. */
function qtrad_readable_around_row( $items, $own, $edges, $text, $lang, $start, $end, $new ) {
	$old   = substr( $text, $start, $end - $start );
	$parts = array();
	$at    = array( $start, 0 );
	$less  = array();
	foreach ( $own as $range ) {
		$from = max( $range[0], $start );
		$to   = min( $range[1], $end );
		$is   = $from < $to ? substr( $text, $from, $to - $from ) : '';
		if ( '' === trim( $is ) ) {
			continue;
		}
		$from += strlen( $is ) - strlen( ltrim( $is ) );
		$is    = trim( $is );
		$found = array( qtrad_readable_find_word( $is, $old ), qtrad_readable_find_word( $is, $new ) );
		$which = array_search( $from - $start, $found[0], true );
		if ( ! $found[1] ) {
			// Perhaps taken out.
			$less[ count( $parts ) ] = true;
			continue;
		}
		if ( false === $which || count( $found[0] ) !== count( $found[1] ) || $found[1][ $which ] < $at[1] ) {
			return null;
		}
		$parts[] = array( $at[0], $from, substr( $new, $at[1], $found[1][ $which ] - $at[1] ) );
		$at      = array( $from + strlen( $is ), $found[1][ $which ] + strlen( $is ) );
	}
	if ( $less && ! $parts ) {
		return null;
	}
	$parts[] = array( $at[0], $end, substr( $new, $at[1] ) );
	$changes = array();
	foreach ( $parts as $n => $part ) {
		$cut = array_map( function ( $piece ) { return preg_match_all( '~\s+|<[^<>]*>|[^\s<]+|<~', $piece, $match ) ? $match[0] : array(); }, array( substr( $text, $part[0], $part[1] - $part[0] ), $part[2] ) );
		while ( $cut[0] && $cut[1] && $cut[0][0] === $cut[1][0] ) {
			$part[0] += strlen( array_shift( $cut[0] ) );
			array_shift( $cut[1] );
		}
		while ( $cut[0] && $cut[1] && end( $cut[0] ) === end( $cut[1] ) ) {
			$part[1] -= strlen( array_pop( $cut[0] ) );
			array_pop( $cut[1] );
		}
		if ( ! $cut[0] && ! $cut[1] ) {
			continue;
		}
		if ( isset( $less[ $n ] ) ) {
			$rest = $cut[0];
			foreach ( $cut[1] as $piece ) {
				while ( $rest && $rest[0] !== $piece ) {
					array_shift( $rest );
				}
				if ( ! $rest ) {
					// Something else instead of the words, and that is in one language.
					return null;
				}
				array_shift( $rest );
			}
			if ( ! qtrad_readable_whole_slots( $items, $edges, $lang, $part[0], $part[1] ) ) {
				return null;
			}
			$changes[] = qtrad_readable_change( $lang, $part[0], $part[1], implode( '', $cut[1] ), array( 'all' => true, 'by' => $lang, 'everything' => 'row' . $part[0] ) );
			continue;
		}
		if ( $less && preg_match( '~\p{L}~u', wp_strip_all_tags( implode( '', array_diff( $cut[1], $cut[0] ) ) ) ) ) {
			// Words taken out and others put in: perhaps moved or rewritten.
			return null;
		}
		if ( qtrad_readable_edge_between( $edges, $part[0], $part[1] ) ) {
			// Only other languages have words here.
			return null;
		}
		$changes[] = qtrad_readable_change( '', $part[0], $part[1], implode( '', $cut[1] ), array( 'all' => true, 'by' => $lang ) );
	}
	return $changes;
}

/** @return int[] Kind of bracket or quotation mark => how many have no partner, only those that have one missing. */
function qtrad_readable_pairs( $text ) {
	$text = html_entity_decode( qtrad_readable_plain( $text ), ENT_QUOTES, 'UTF-8' );
	$open = array();
	foreach ( array( array( '(', ')' ), array( '[', ']' ), array( '¡', '!' ), array( '¿', '?' ) ) as $pair ) {
		$open[ $pair[0] ] = substr_count( $text, $pair[0] ) - substr_count( $text, $pair[1] );
	}
	// “ opens in English and closes in German, and so on.
	foreach ( array( '"', '„“”', '«»', '‹›', "'", '‚‘’' ) as $marks ) {
		$open[ $marks ] = preg_match_all( '~[' . $marks . ']~u', $text ) % 2;
	}
	return array_filter( $open );
}

/**
 * Whether another language would get only one of two brackets or quotation marks. Compared is what
 * the changes put in and take out for all languages and for the one on top, in each line.
 */
function qtrad_readable_breaks_pairs( $changes, $text ) {
	$list = array();
	foreach ( $changes as $change ) {
		$old = substr( $text, $change['from'], $change['to'] - $change['from'] );
		if ( ! preg_match( '~[()\[\]¡!¿?"„“”«»‹›\'‚‘’]|&~u', $old . $change['text'] ) ) {
			continue;
		}
		// An apostrophe between two letters is none of them.
		$side   = array( preg_match( '~\p{L}$~uD', substr( $text, max( 0, $change['from'] - 4 ), min( 4, $change['from'] ) ) ) ? 'x' : ' ', preg_match( '~^\p{L}~', substr( $text, $change['to'], 4 ) ) ? 'x' : ' ' );
		$count  = function ( $piece ) use ( $side ) { return qtrad_readable_pairs( preg_replace( '~(?<=\p{L})[\'’](?=\p{L})~u', '', $side[0] . html_entity_decode( $piece, ENT_QUOTES, 'UTF-8' ) . $side[1] ) ); };
		$list[] = array( $change['from'], (bool) $change['all'], $count( $change['text'] ), $count( $old ) );
	}
	if ( ! array_filter( array_column( $list, 1 ) ) ) {
		return false;
	}
	preg_match_all( '~\n[ \t\r]*\n|<!--|</(?:p|li|h[1-6]|t[dh]|figcaption|summary)>~i', $text, $ends, PREG_OFFSET_CAPTURE );
	$ends  = array_column( $ends[0], 1 );
	$total = count( $ends );
	$at    = 0;
	$lines = array();
	usort( $list, function ( $one, $two ) { return $one[0] - $two[0]; } );
	foreach ( $list as $one ) {
		while ( $at < $total && $ends[ $at ] < $one[0] ) {
			++$at;
		}
		foreach ( $one[2] + $one[3] as $kind => $yes ) {
			$more = ( isset( $one[2][ $kind ] ) ? $one[2][ $kind ] : 0 ) - ( isset( $one[3][ $kind ] ) ? $one[3][ $kind ] : 0 );
			$lines[ $at ][ $kind ][0] = $more + ( isset( $lines[ $at ][ $kind ][0] ) ? $lines[ $at ][ $kind ][0] : 0 );
			$lines[ $at ][ $kind ][1] = ( $one[1] ? $more : 0 ) + ( isset( $lines[ $at ][ $kind ][1] ) ? $lines[ $at ][ $kind ][1] : 0 );
		}
	}
	foreach ( $lines as $kinds ) {
		foreach ( $kinds as $kind => $more ) {
			if ( ! in_array( (string) $kind, array( '(', '[', '¡', '¿' ), true ) ) {
				$more = array( $more[0] % 2 ? 1 : 0, $more[1] % 2 ? 1 : 0 );
			} elseif ( $more[1] < 0 && in_array( (string) $kind, array( '¡', '¿' ), true ) ) {
				// Only Spanish has two of them, and the one at the end is right in every language.
				continue;
			}
			if ( $more[1] && $more[1] !== $more[0] ) {
				return true;
			}
		}
	}
	return false;
}

/** Whether a change is in an e-mail or web address and leaves it one. */
function qtrad_readable_is_address( $text, $from, $to, $put, $own ) {
	// Backwards by hand: a pattern is slow on a picture written into the page.
	$start = $from - strcspn( strrev( substr( $text, 0, $from ) ), " \t\r\n\v\f<>\"'()" );
	$end   = $to + ( preg_match( '~^[^\s<>"\'()]+~', substr( $text, $to ), $match ) ? strlen( $match[0] ) : 0 );
	$is    = '~^(?:[^\s@]+@[^\s@]+\.[^\s@]+|(?:[a-z]+://|www\.)\S+)$~iuD';
	return 'shared' === qtrad_readable_owner( $own, $start, $end ) && 1 === preg_match( $is, substr( $text, $start, $end - $start ) ) && 1 === preg_match( $is, substr( $text, $start, $from - $start ) . trim( $put ) . substr( $text, $to, $end - $to ) );
}

/** The value of the attribute or setting that a place is in, as what is before and behind the place. Null when it is in none. */
function qtrad_readable_value_at( $text, $at ) {
	if ( ! preg_match( '~<(?:[a-z]|!--\s+wp:)(?:(?!-->)[^<])*(["\'])((?:(?!\1).)*)$~iDs', substr( $text, 0, $at ), $start ) || ! preg_match( '~^((?:(?!' . $start[1] . ').)*)' . $start[1] . '~s', substr( $text, $at ), $end ) || false !== strpbrk( $start[2] . $end[1], '<>' ) ) {
		return null;
	}
	// Not between two values.
	return preg_match( '~^\s*[,:}\]]|^\s*[a-z-]+\s*=\s*$~i', $start[2] ) ? null : array( $start[2], $end[1] );
}

/** Whether a place is in an attribute or setting without translated words, such as the address of a picture. */
function qtrad_readable_in_value( $text, $at, $edges ) {
	$value = qtrad_readable_value_at( $text, $at );
	foreach ( $value ? $edges : array() as $edge ) {
		if ( $edge >= $at - strlen( $value[0] ) && $edge <= $at + strlen( $value[1] ) ) {
			return false;
		}
	}
	return (bool) $value;
}

/** Whether a place is at the beginning or end of a line or cell, and there are translated words in the paragraph, item or row. */
function qtrad_readable_ends_line( $text, $at, $edges ) {
	$before = substr( $text, 0, $at );
	$after  = substr( $text, $at );
	$line   = '\n|<!--|</?(?:p|h[1-6]|ul|ol|li|table|tr|td|th|dl|dt|dd|div|figure|figcaption|blockquote|br)\b';
	$value  = qtrad_readable_value_at( $text, $at );
	if ( $value ) {
		// An attribute with translated words, which its caller has found.
		return ! qtrad_readable_words( $value[0] ) || ! qtrad_readable_words( $value[1] );
	}
	$first  = preg_match( '~^(?:.*(?:' . $line . ')[^<>]*>?)?(.*)$~isD', $before, $match ) ? $match[1] : $before;
	$last   = preg_split( '~' . $line . '~i', $after, 2 )[0];
	if ( qtrad_readable_words( preg_replace( '~<[^<>]*>~', ' ', $first ) ) && qtrad_readable_words( preg_replace( '~<[^<>]*>~', ' ', $last ) ) ) {
		return false;
	}
	$part = '~\n[ \t\r]*\n|<!--|</?(?:p|h[1-6]|ul|ol|li|table|tr|dl|div|figure|figcaption|blockquote)\b~i';
	$to   = $at + strlen( preg_split( $part, $after, 2 )[0] );
	$list = preg_split( $part, $before );
	$from = $at - strlen( end( $list ) );
	foreach ( $edges as $edge ) {
		if ( $edge > $from && $edge < $to ) {
			return true;
		}
	}
	return false;
}

/** Whether words put in at a place are the first ones of an element or attribute there, or come with an element of their own. */
function qtrad_readable_was_empty( $text, $at, $put ) {
	$before = substr( $text, 0, $at );
	$after  = substr( $text, $at );
	return ( preg_match( '~=\s*"$~D', $before ) && '"' === substr( $after, 0, 1 ) )
		|| ( preg_match( '~<[a-z][^<>]*>\s*$~iD', $before ) && preg_match( '~^\s*</~', $after ) )
		|| preg_match( '~<(?:figcaption|caption|cite|td|th|summary|legend|p|div|h[1-6])\b|\s(?:alt|title|aria-label|placeholder)\s*=~i', $put );
}

/** Whether text put in at a place is made of whole lines, and does not go on in the words before and after it. */
function qtrad_readable_stands_alone( $text, $at, $put ) {
	$before = substr( $text, 0, $at );
	$after  = substr( $text, $at );
	return 1 === preg_match( '~(?:^|\n|-->)[ \t\r]*$~D', $before ) && 1 === preg_match( '~(?:\n|>)\s*$~D', $put )
		|| 1 === preg_match( '~^[ \t\r]*(?:\n|$|<!--)~D', $after ) && 1 === preg_match( '~^\s*(?:\n|<)~', $put );
}

/**
 * All places where taking out or putting in the same text gives the same result.
 *
 * @param string $piece The text put in at $from (= $to), or the one between $from and $to.
 * @return int[]|null Start offsets; null when there are too many to look at.
 */
function qtrad_readable_slides( $text, $from, $to, $piece ) {
	$size   = strlen( $piece );
	$places = array( $from );
	$delete = $from !== $to;
	for ( $k = 1; $k <= $from; $k++ ) {
		$end = $delete ? $text[ $to - $k ] : ( $k <= $size ? $piece[ $size - $k ] : $text[ $from - $k + $size ] );
		if ( $text[ $from - $k ] !== $end ) {
			break;
		}
		if ( $k > 5000 ) {
			return null;
		}
		$places[] = $from - $k;
	}
	$length = strlen( $text );
	for ( $k = 0; $to + $k < $length; $k++ ) {
		$begin = $delete ? $text[ $from + $k ] : ( $k < $size ? $piece[ $k ] : $text[ $from + $k - $size ] );
		if ( $text[ $to + $k ] !== $begin ) {
			break;
		}
		if ( $k > 5000 ) {
			return null;
		}
		$places[] = $from + $k + 1;
	}
	return array_values( array_filter( $places, function ( $place ) use ( $text ) { return ! qtrad_readable_inside_character( $text, $place ); } ) );
}

/** The text to put in at another of these places. */
function qtrad_readable_slide( $text, $from, $piece, $place ) {
	if ( $place < $from ) {
		return substr( substr( $text, $place, $from - $place ) . $piece, 0, strlen( $piece ) );
	}
	return $place > $from ? substr( $piece . substr( $text, $from, $place - $from ), -strlen( $piece ) ) : $piece;
}

/** Whether changes leave no element or block open in a language that had none open before. */
function qtrad_readable_keeps_markup( $original, $changes, $lang ) {
	$text   = qtrad_readable_text( qtrad_language_blocks( $original ), $lang )['text'];
	$shared = false;
	foreach ( $changes as $change ) {
		$shared = $shared || ( $change['all'] && ( false !== strpos( $change['text'], '<' ) || false !== strpos( substr( $text, $change['from'], $change['to'] - $change['from'] ), '<' ) ) );
	}
	if ( ! $shared || ! qtrad_has_lang_tags( $original ) ) {
		return true;
	}
	$value = qtrad_readable_apply( $original, $changes );
	if ( null === $value ) {
		return false;
	}
	$old = qtrad_language_blocks( $original );
	$new = qtrad_language_blocks( $value );
	foreach ( qtrad_readable_languages( $original ) as $code => $found ) {
		if ( $code === $lang || ! $found ) {
			continue;
		}
		$is  = qtrad_readable_text( $new, $code )['text'];
		$was = qtrad_readable_text( $old, $code )['text'];
		if ( ( null === qtrad_readable_chunks( $is ) && null !== qtrad_readable_chunks( $was ) ) || qtrad_readable_new_ends( $was, $is ) ) {
			return false;
		}
	}
	return true;
}

/* The accordions. */

/**
 * Take a readable text apart.
 *
 * @return array|null main: text above the accordions. sections: list of array( class, attribute: languages
 *                    named, label, title: null without one, body, start: offset of the body ). loose: other text
 *                    among or below the accordions. label: the heading above them. Null when elements are not closed.
 * @param string $main The main text as it was written: its own boxes stay when somebody has moved the accordions into one.
 */
function qtrad_readable_parse( $text, $main = '' ) {
	if ( null === qtrad_readable_boundaries( $text ) ) {
		return null;
	}
	$groups   = array();
	$sections = array();
	$boxes    = array();
	$open     = array();
	preg_match_all( '~<!--.*?-->|<(script|style|textarea)\b[^>]*>.*?</\1\s*>|<(/?)(div|details)\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*+)>~is', $text, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
	foreach ( $tags as $tag ) {
		if ( empty( $tag[3][0] ) ) {
			continue;
		}
		$start = $tag[0][1];
		$end   = $start + strlen( $tag[0][0] );
		if ( '' === $tag[2][0] ) {
			$open[] = array( strtolower( $tag[3][0] ), $start, $end, $tag[4][0] );
			continue;
		}
		$element = array_pop( $open );
		if ( ! $element || strtolower( $tag[3][0] ) !== $element[0] ) {
			return null;
		}
		$class = preg_match( '~\bclass\s*=\s*(?:"([^"]*)"|\'([^\']*)\')~i', $element[3], $match ) ? preg_split( '/\s+/', implode( '', array_slice( $match, 1 ) ) ) : array();
		$found = array( 'start' => $element[1], 'end' => $end, 'from' => $element[2], 'to' => $start, 'class' => $class, 'attrs' => $element[3] );
		if ( 'div' === $element[0] && in_array( 'qtrad-translations', $class, true ) ) {
			$groups[] = $found;
		} elseif ( 'div' === $element[0] ) {
			$boxes[] = $found;
		} elseif ( 'details' === $element[0] ) {
			$sections[] = $found;
		}
	}
	$inside   = function ( $one, $list ) {
		foreach ( $list as $other ) {
			if ( $one !== $other && $one['start'] >= $other['start'] && $one['end'] <= $other['end'] ) {
				return true;
			}
		}
		return false;
	};
	// One language's accordion dragged into that of another: taken out again.
	foreach ( $sections as $inner ) {
		foreach ( preg_grep( '~^qtrad-lang-[a-z]{2,3}$~', $inner['class'] ) ? $sections : array() as $outer ) {
			if ( $inner !== $outer && $inner['start'] >= $outer['start'] && $inner['end'] <= $outer['end'] && preg_grep( '~^qtrad-lang-[a-z]{2,3}$~', $outer['class'] ) ) {
				$inner = qtrad_readable_with_block( $text, $inner, 'details' );
				$outer = qtrad_readable_with_block( $text, $outer, 'details' );
				$piece = substr( $text, $inner['start'], $inner['end'] - $inner['start'] );
				return qtrad_readable_parse( substr( $text, 0, $inner['start'] ) . substr( $text, $inner['end'], $outer['end'] - $inner['end'] ) . "\n\n" . $piece . substr( $text, $outer['end'] ), $main );
			}
		}
	}
	$marked   = array_filter( $sections, function ( $section ) use ( $groups, $inside ) {
		return $inside( $section, $groups ) || in_array( 'qtrad-translation', $section['class'], true ) || preg_grep( '~^qtrad-lang-[a-z]{2,3}$~', $section['class'] );
	} );
	// Somebody's own accordion around ours is only a box.
	$named  = array_filter( $sections, function ( $section ) { return preg_grep( '~^qtrad-lang-[a-z]{2,3}$~', $section['class'] ); } );
	$marked = array_filter( $marked, function ( $section ) use ( $named ) {
		foreach ( in_array( $section, $named, true ) ? array() : $named as $inner ) {
			if ( $inner['start'] > $section['start'] && $inner['end'] < $section['end'] ) {
				return false;
			}
		}
		return true;
	} );
	if ( ! $marked && ! $groups && $sections && ! preg_match( '~\bclass\s*=\s*["\'][^"\']*\bqtrad-~i', $text ) ) {
		// Something has removed all class names. The languages are still named in the accordions.
		foreach ( $sections as $i => $section ) {
			$sections[ $i ]['bare'] = true;
			if ( preg_match( '~\slang\s*=~i', $section['attrs'] ) || preg_match( '~\G\s*<summary\b[^>]*>\s*<bdo\b[^>]*\slang\s*=~i', $text, $match, 0, $section['from'] ) ) {
				$marked[] = $sections[ $i ];
			}
		}
		foreach ( $marked ? $boxes : array() as $box ) {
			if ( $box['start'] <= $marked[0]['start'] && $box['end'] >= $marked[ count( $marked ) - 1 ]['end'] && ! $groups ) {
				// The smallest one around all of them: it is closed first.
				$groups[] = $box;
			}
		}
	}
	$sections = array_values( array_filter( $marked, function ( $section ) use ( $marked, $inside ) { return ! $inside( $section, $marked ); } ) );
	$groups   = array_values( array_filter( $groups, function ( $group ) use ( $groups, $sections, $inside ) { return ! $inside( $group, $groups ) && ! $inside( $group, $sections ); } ) );
	$wrap     = function ( $element, $name ) use ( $text ) { return qtrad_readable_with_block( $text, $element, $name ); };
	$cuts = array();
	foreach ( $groups as $group ) {
		$cuts[] = $wrap( $group, 'group' );
	}
	foreach ( $sections as $i => $section ) {
		$sections[ $i ] = $wrap( $section, 'details' );
		if ( ! $inside( $section, $groups ) ) {
			$cuts[] = $sections[ $i ];
		}
	}
	usort( $cuts, function ( $one, $two ) { return $one['start'] - $two['start']; } );
	usort( $sections, function ( $one, $two ) { return $one['start'] - $two['start']; } );
	$result = array( 'main' => $text, 'sections' => array(), 'loose' => array(), 'label' => '', 'language' => '', 'title' => '', 'excerpt' => '', 'around' => array() );
	if ( $cuts ) {
		$pieces = array( substr( $text, 0, $cuts[0]['start'] ) );
		$at     = $cuts[0]['end'];
		foreach ( array_slice( $cuts, 1 ) as $cut ) {
			$pieces[] = substr( $text, $at, $cut['start'] - $at );
			$at       = $cut['end'];
		}
		$pieces[] = substr( $text, $at );
		list( $pieces, $result['around'] ) = qtrad_readable_without_boxes( $pieces, $main );
		$result['main']  = $pieces[0];
		$result['loose'] = array_slice( $pieces, 1 );
	}
	foreach ( $groups as $group ) {
		foreach ( array( 'language' => 'main', 'title' => 'title', 'excerpt' => 'excerpt' ) as $key => $name ) {
			$names          = preg_grep( '~^qtrad-' . $name . '-[a-z]{2,3}$~D', $group['class'] );
			$result[ $key ] = 1 === count( $names ) ? substr( reset( $names ), strlen( $name ) + 7 ) : $result[ $key ];
		}
		$at   = $group['from'];
		$rest = array();
		foreach ( $sections as $section ) {
			if ( $section['start'] >= $group['from'] && $section['end'] <= $group['to'] ) {
				$rest[] = substr( $text, $at, $section['start'] - $at );
				$at     = $section['end'];
			}
		}
		$rest[] = substr( $text, $at, $group['to'] - $at );
		$rest   = qtrad_readable_without_boxes( $rest )[0];
		if ( preg_match( '~^\s*(?:<!--\s+wp:heading\b(?:(?!-->).)*-->\s*)?<(h[1-6])\b[^>]*>(.*?)</\1>(?:\s*<!--\s+/wp:heading\s+-->)?~is', $rest[0], $match ) ) {
			$result['label'] = $match[2];
			$rest[0]         = substr( $rest[0], strlen( $match[0] ) );
		}
		$result['loose'] = array_merge( $result['loose'], $rest );
	}
	$result['loose'] = array_values( array_filter( $result['loose'], function ( $loose ) { return '' !== trim( $loose ); } ) );
	foreach ( $sections as $section ) {
		$result['sections'][] = qtrad_readable_parse_section( $text, $section );
	}
	return $result;
}

/**
 * The text before, between and after the accordions without elements and blocks that begin in one piece and end in
 * another: somebody has put a box around the accordions. The columns of such a box go too, and what else belongs to it.
 * A box that was in the main text before stays, and is closed again there.
 *
 * @return array pieces; list of array( the beginning of a box, what the first piece has after it ).
 */
function qtrad_readable_without_boxes( $pieces, $main = '' ) {
	static $void = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr', 'p', 'li', 'dt', 'dd', 'tr', 'td', 'th', 'thead', 'tbody', 'tfoot', 'colgroup', 'option', 'optgroup', 'rt', 'rp' );
	$list = array();
	$open = array();
	foreach ( $pieces as $n => $piece ) {
		preg_match_all( '~<!--\s+(/?)wp:([a-z0-9/_-]+)\b(?:(?!-->).)*?(/?)-->|<!--.*?-->|<(script|style|textarea)\b[^>]*>.*?</\4\s*>|<(/?)([a-z][a-z0-9:-]*)(?:[^>"\']|"[^"]*"|\'[^\']*\')*+>~is', $piece, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		foreach ( $tags as $tag ) {
			$block = isset( $tag[2] ) && '' !== $tag[2][0];
			if ( ! $block && empty( $tag[6][0] ) ) {
				continue;
			}
			$name   = $block ? 'wp:' . $tag[2][0] : strtolower( $tag[6][0] );
			$closes = '' !== $tag[ $block ? 1 : 5 ][0];
			if ( in_array( $name, $void, true ) || ( $block ? '' !== $tag[3][0] : '/>' === substr( $tag[0][0], -2 ) ) ) {
				continue;
			}
			$place = array( $n, $tag[0][1], strlen( $tag[0][0] ) );
			if ( ! $closes ) {
				$list[] = array( 'name' => $name, 'parent' => $open ? end( $open ) : null, 'from' => $place, 'to' => null );
				$open[] = count( $list ) - 1;
			} elseif ( $open && $list[ end( $open ) ]['name'] === $name ) {
				$list[ array_pop( $open ) ]['to'] = $place;
			} else {
				return array( $pieces, array() );
			}
		}
	}
	$gone = array();
	$kept = array();
	$had  = array();
	foreach ( $open ? array() : $list as $element ) {
		$had[ $element['name'] ] = ( isset( $had[ $element['name'] ] ) ? $had[ $element['name'] ] : 0 ) + 1;
	}
	foreach ( $open ? array() : $list as $i => $element ) {
		if ( '' !== $main && 0 === $element['from'][0] && 0 !== $element['to'][0] ) {
			$above = $element['parent'];
			while ( null !== $above && 'wp:' !== substr( $list[ $above ]['name'], 0, 3 ) ) {
				$above = $list[ $above ]['parent'];
			}
			if ( null !== $above && 'wp:' !== substr( $element['name'], 0, 3 ) ) {
				// Part of a block, and stays or goes with it.
				$mine = isset( $kept[ $above ] );
			} else {
				// With the same text in it, or no more of them than before.
				$size = preg_match( '~\G(?:\s++|<!--.*?-->|<[^<>]*>)*+~s', $pieces[0], $match, 0, $element['from'][1] ) ? strlen( $match[0] ) : 0;
				$until = strlen( $pieces[0] );
				foreach ( $list as $other ) {
					// Not into a new box around the accordions.
					$until = 0 === $other['from'][0] && 0 !== $other['to'][0] && $other['from'][1] >= $element['from'][1] + $size ? min( $until, $other['from'][1] ) : $until;
				}
				$text = trim( substr( $pieces[0], $element['from'][1] + $size, $until - $element['from'][1] - $size ) );
				$mine = '' !== $text && false !== strpos( $main, rtrim( substr( $pieces[0], $element['from'][1], min( $size + 200, $until - $element['from'][1] ) ) ) );
				$text = '' !== $text || preg_match( '~<(?:img|video|audio|iframe|svg|hr)\b|/-->~i', substr( $pieces[0], $element['from'][1], $size ) ) || '' !== trim( preg_replace( '~<!--.*?-->|</?[a-z][^<>]*>~is', '', substr( $pieces[ $element['to'][0] ], 0, $element['to'][1] ) ) );
				$mine = $mine || $text && $had[ $element['name'] ] <= preg_match_all( '~<' . ( 'wp:' === substr( $element['name'], 0, 3 ) ? '!--\s+' : '' ) . preg_quote( $element['name'], '~' ) . '(?![a-z0-9/_-])~i', $main );
			}
			if ( $mine ) {
				$kept[ $i ] = $element['to'];
				continue;
			}
		}
		$within = null !== $element['parent'] && isset( $gone[ $element['parent'] ] ) ? $list[ $element['parent'] ]['name'] : '';
		if ( $element['from'][0] !== $element['to'][0] || ( '' !== $within && 'wp:column' === $element['name'] ) || ( 'wp:column' === $within && 'div' === $element['name'] ) ) {
			$gone[ $i ] = $element;
		}
	}
	$first = $pieces[0];
	foreach ( $gone as $i => $element ) {
		// What one clicks on, the background of a cover, and the picture beside a text.
		if ( preg_match( '~\G\s*(?:<summary\b[^>]*>.*?</summary\s*>|(?:<(img|span|div|video)\b[^>]*\bwp-block-cover__(?:image-background|video-background|background|gradient-background)\b[^>]*>(?:\s*</(?:span|div|video)\s*>)?\s*)+|<figure\b[^>]*\bwp-block-media-text__media\b[^>]*>.*?</figure\s*>)~is', $pieces[ $element['from'][0] ], $match, 0, $element['from'][1] + $element['from'][2] ) && 'wp:' !== substr( $element['name'], 0, 3 ) ) {
			$gone[ $i ]['from'][2] += strlen( $match[0] );
		}
		if ( 'div' === $element['name'] && preg_match( '~<figure\b[^>]*\bwp-block-media-text__media\b(?:(?!</figure).)*</figure\s*>\s*$~isD', substr( $pieces[ $element['to'][0] ], 0, $element['to'][1] ), $match ) ) {
			$gone[ $i ]['to'] = array( $element['to'][0], $element['to'][1] - strlen( $match[0] ), $element['to'][2] + strlen( $match[0] ) );
		}
	}
	$cuts = array_merge( array_column( $gone, 'from' ), array_column( $gone, 'to' ), array_map( function ( $to ) { return array( $to[0], $to[1], 0, "\0" ); }, $kept ) );
	usort( $cuts, function ( $one, $two ) { return $two[1] - $one[1]; } );
	foreach ( $cuts as $cut ) {
		$pieces[ $cut[0] ] = substr_replace( $pieces[ $cut[0] ], isset( $cut[3] ) ? $cut[3] : '', $cut[1], $cut[2] );
	}
	foreach ( $kept ? $pieces : array() as $n => $piece ) {
		$at = strpos( $piece, "\0" );
		if ( false !== $at ) {
			// The end of the box, and what comes after it in the main text.
			$pieces[ $n ] = substr( $piece, 0, $at );
			$top          = rtrim( $pieces[0] );
			$end          = substr( $top, -60 );
			$was          = '' === $end ? false : strpos( $main, $end );
			// With the line break that was there.
			$pieces[0] = $top . ( false === $was ? '' : substr( $main, $was + strlen( $end ), strspn( $main, " \t\r\n", $was + strlen( $end ) ) ) ) . str_replace( "\0", '', substr( $piece, $at ) );
		}
	}
	$around = array();
	foreach ( $gone as $element ) {
		if ( 0 === $element['from'][0] && 0 !== $element['to'][0] ) {
			$around[] = array( substr( $first, $element['from'][1], $element['from'][2] ), trim( preg_replace( '~<!--.*?-->|</?div\b[^>]*>~s', '', substr( $first, $element['from'][1] + $element['from'][2] ) ) ) );
		}
	}
	$pieces[0] = $gone ? ltrim( $pieces[0] ) : $pieces[0];
	return array( $pieces, $around );
}

/** Ask about boxes that had more in them than the accordions and their heading. They cannot be kept. */
function qtrad_readable_ask_around( &$merge, $parsed, $label ) {
	$boxes = array();
	foreach ( $parsed['around'] as $box ) {
		if ( ! in_array( trim( wp_strip_all_tags( $box[1] ) ), array( '', trim( wp_strip_all_tags( $label ) ) ), true ) || preg_match( '~<(?:img|iframe|video|audio|form|input|hr)\b~i', $box[1] ) || '' !== trim( wp_strip_all_tags( $box[0] ) ) ) {
			$boxes[] = $box[0];
		}
	}
	if ( $boxes ) {
		qtrad_readable_ask( $merge, 'post_content', 'around', '', '', implode( "\n", $boxes ), array( 'discard' ) );
	}
}

/** An element including the block around it. */
function qtrad_readable_with_block( $text, $element, $name ) {
	if ( preg_match( '~<!--\s+wp:' . $name . '\b(?:(?!-->).)*-->\s*$~sD', substr( $text, 0, $element['start'] ), $match ) && preg_match( '~^\s*<!--\s+/wp:' . $name . '\s+-->~', substr( $text, $element['end'] ), $after ) ) {
		$element['start'] -= strlen( $match[0] );
		$element['end']   += strlen( $after[0] );
	}
	return $element;
}

/** A text without the two HTML blocks around each accordion's text, for one where somebody has deleted only one of them. */
function qtrad_readable_without_wrappers( $text ) {
	return preg_replace( '~<!--\s+wp:html\b(?:(?!-->).)*-->\s*(?:<div\b[^>]*\blang\s*=[^>]*>|</div>)\s*<!--\s+/wp:html\s+-->~is', '', $text );
}

function qtrad_readable_parse_section( $text, $element ) {
	$inner  = substr( $text, $element['from'], $element['to'] - $element['from'] );
	$start  = $element['from'];
	$result = array( 'class' => array(), 'attribute' => array(), 'label' => '', 'title' => null, 'titles' => 0, 'short' => 0, 'units' => 0 );
	$skip   = function ( $size ) use ( &$inner, &$start ) {
		$inner  = substr( $inner, $size );
		$start += $size;
	};
	$lang   = function ( $attrs ) use ( &$result ) {
		if ( preg_match( '~\blang\s*=\s*["\']([^"\']*)["\']~i', $attrs, $match ) ) {
			$result['attribute'][ strtolower( $match[1] ) ] = strtolower( $match[1] );
		}
	};
	foreach ( $element['class'] as $class ) {
		if ( preg_match( '~^qtrad-lang-([a-z]{2,3})$~D', $class, $match ) ) {
			$result['class'][ $match[1] ] = $match[1];
		} elseif ( preg_match( '~^qtrad-short-(\d{1,4})-(\d{1,4})$~D', $class, $match ) ) {
			// So many paragraphs at the beginning are the short description of a product, and so many there were in all.
			$result['short'] = (int) $match[1];
			$result['units'] = (int) $match[2];
		}
	}
	$lang( $element['attrs'] );
	if ( preg_match( '~^\s*<summary\b[^>]*>(.*?)</summary>\s*~is', $inner, $match ) ) {
		if ( preg_match( '~^\s*<bdo\b([^>]*)>(.*)</bdo>\s*$~isD', $match[1], $label ) ) {
			$lang( $label[1] );
			$match[1] = $label[2];
		}
		$result['label'] = trim( $match[1] );
		$skip( strlen( $match[0] ) );
	}
	// The two HTML blocks around the text. Somebody can have put something above the first or below the second one.
	preg_match_all( '~(<!--\s+wp:html\b(?:(?!-->).)*-->)((?:(?!<!--\s+/?wp:).)*)<!--\s+/wp:html\s+-->~is', $inner, $boxes, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
	$divs = function ( $html ) { return preg_match_all( '~<div\b~i', $html ) - preg_match_all( '~</div\b~i', $html ); };
	// Ours are locked, unless something has removed that.
	$locked = array_filter( $boxes, function ( $box ) { return false !== strpos( $box[1][0], '"lock"' ); } );
	$boxes  = 2 <= count( $locked ) ? $locked : $boxes;
	$open   = null;
	$ends   = null;
	foreach ( $boxes as $box ) {
		if ( ! $open && 1 === $divs( $box[2][0] ) && preg_match( '~^\s*<div\b([^>]*\blang\s*=[^>]*)>(.*)$~isD', $box[2][0], $match ) ) {
			$open = array( $box[0][1], strlen( $box[0][0] ), $box[1][0], $match[1], trim( $match[2] ) );
		} elseif ( $open && -1 === $divs( $box[2][0] ) && preg_match( '~^(.*)</div>\s*$~isD', $box[2][0], $match ) ) {
			$ends = array( $box[0][1], strlen( $box[0][0] ), $box[1][0], trim( $match[1] ) );
		}
	}
	if ( $open && $ends ) {
		$lang( $open[3] );
		$parts = array(
			trim( substr( $inner, 0, $open[0] ) ),
			// Text that somebody has typed into them.
			'' === $open[4] ? '' : $open[2] . $open[4] . '<!-- /wp:html -->',
			trim( substr( $inner, $open[0] + $open[1], $ends[0] - $open[0] - $open[1] ) ),
			'' === $ends[3] ? '' : $ends[2] . $ends[3] . '<!-- /wp:html -->',
			trim( substr( $inner, $ends[0] + $ends[1] ) ),
		);
		$text_from = $open[0] + $open[1];
		$skip( $text_from + strspn( $inner, " \t\r\n", $text_from ) );
		$inner = implode( "\n\n", array_filter( $parts, 'strlen' ) );
	}
	$heading = '~(?:<!--\s+wp:heading\b(?:(?!-->).)*-->\s*)?<(h[1-6])\b[^>]*\bqtrad-title\b[^>]*>(.*?)</\1>(?:\s*<!--\s+/wp:heading\s+-->)?\s*~is';
	$result['titles'] = preg_match_all( $heading, $inner, $matches );
	if ( preg_match( '~^\s*' . substr( $heading, 1 ), $inner, $match ) ) {
		$result['title'] = trim( $match[2] );
		$skip( strlen( $match[0] ) );
	}
	if ( $result['titles'] > ( null === $result['title'] ? 0 : 1 ) ) {
		// Moved, or there twice. It is no part of the text.
		$result['title'] = implode( "\n\n", array_map( 'trim', $matches[2] ) );
		$inner           = preg_replace( $heading, '', $inner );
	}
	$skip( strlen( $inner ) - strlen( ltrim( $inner ) ) );
	return $result + array( 'body' => rtrim( $inner ), 'start' => $start, 'bare' => ! empty( $element['bare'] ), 'raw' => substr( $text, $element['start'], $element['end'] - $element['start'] ) );
}

/** An accordion without class names: the heading it begins with is the title if there was one, and the text did not begin with it. */
function qtrad_readable_bare_title( $section, $old ) {
	$heading = '~^\s*(?:<!--\s+wp:heading\b(?:(?!-->).)*-->\s*)?<(h3)\b[^>]*>(.*?)</\1>(?:\s*<!--\s+/wp:heading\s+-->)?\s*~is';
	if ( ! $section['bare'] || null === $old['title'] || ! preg_match( $heading, $section['body'], $match ) ) {
		return $section;
	}
	$title = trim( $match[2] );
	if ( $title !== $old['title'] && preg_match( $heading, $old['body'], $first ) && trim( $first[2] ) === $title ) {
		return $section;
	}
	return array( 'title' => $title, 'titles' => 1, 'body' => substr( $section['body'], strlen( $match[0] ) ), 'start' => $section['start'] + strlen( $match[0] ) ) + $section;
}

/** Somebody's own accordion among the translations: all of it is text, also what one clicks on. */
function qtrad_readable_own_details( $section, $labels ) {
	$label = function ( $text ) { return trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' ) ); };
	if ( $section['class'] || $section['attribute'] || null !== $section['title'] || in_array( $label( $section['label'] ), array_map( $label, $labels ), true ) ) {
		return $section;
	}
	return array( 'body' => trim( $section['raw'] ) ) + $section;
}

/** Merge a content with accordions. */
function qtrad_readable_merge_content( &$merge, $row, $now ) {
	$column = 'post_content';
	$main   = $row['language'];
	$text   = qtrad_readable_text( qtrad_language_blocks( $row['original'] ), $main )['text'];
	$before = qtrad_readable_parse( $row['written'] );
	$above  = substr( $row['written'], 0, $row['map']['main'] );
	$group  = ltrim( substr( $row['written'], $row['map']['main'] ), "\n" );
	$at     = strpos( $now, $group );
	if ( false !== $at && '' === trim( substr( $now, $at + strlen( $group ) ) ) ) {
		// The accordions are as they were. The main text may then have anything in it.
		qtrad_readable_merge_main( $merge, $column, $row, $text, $above, qtrad_readable_end( $above, substr( $now, 0, $at ) ) );
		foreach ( isset( $merge['texts']['post_title'], $merge['texts']['post_excerpt'] ) || null === $before ? array() : $before['sections'] as $section ) {
			// Only for what has no copy.
			$lang = (string) key( $section['class'] );
			qtrad_readable_merge_title( $merge, $lang, $section, $section );
			qtrad_readable_merge_section( $merge, $row, $lang, $section, $section );
		}
		return;
	}
	$after = qtrad_readable_parse( $now, $above );
	$after = null === $after ? qtrad_readable_parse( qtrad_readable_without_wrappers( $now ), $above ) : $after;
	if ( null === $before || null === $after ) {
		qtrad_readable_ask( $merge, $column, 'markup', '', $row['written'], $now, array( 'discard' ) );
		return;
	}
	if ( '' === $after['label'] && '' !== $before['label'] && $after['sections'] && preg_match( '~(?:<!--\s+wp:heading\b(?:(?!-->).)*-->\s*)?<(h[1-6])\b[^>]*>((?:(?!</?h[1-6]\b).)*)</\1>(?:\s*<!--\s+/wp:heading\s+-->)?\s*$~isD', $after['main'], $match ) && trim( wp_strip_all_tags( $match[2] ) ) === trim( wp_strip_all_tags( $before['label'] ) ) ) {
		// Taken out of their group. The heading above the accordions is still no text of a language.
		$after['main']  = substr( $after['main'], 0, -strlen( $match[0] ) );
		$after['label'] = $before['label'];
	}

	foreach ( '' === $after['label'] && '' !== $before['label'] ? $after['loose'] : array() as $i => $loose ) {
		// Something was put above it, inside the group.
		preg_match_all( '~(?:<!--\s+wp:heading\b(?:(?!-->).)*-->\s*)?<(h[1-6])\b[^>]*>((?:(?!</?h[1-6]\b).)*)</\1>(?:\s*<!--\s+/wp:heading\s+-->)?~is', $loose, $heads, PREG_SET_ORDER );
		foreach ( $heads as $match ) {
			if ( trim( wp_strip_all_tags( $match[2] ) ) === trim( wp_strip_all_tags( $before['label'] ) ) ) {
				$after['label']       = $before['label'];
				$after['loose'][ $i ] = trim( str_replace( $match[0], '', $loose ) );
				break 2;
			}
		}
	}
	$after['loose'] = array_values( array_filter( $after['loose'], 'strlen' ) );

	qtrad_readable_ask_around( $merge, $after, $before['label'] );

	$old = array();
	foreach ( $before['sections'] as $section ) {
		foreach ( $section['class'] as $lang ) {
			$old[ $lang ] = $section;
		}
	}
	$known = array( trim( wp_strip_all_tags( $before['label'] ) ) => true );
	$mine  = array();
	foreach ( qtrad_readable_units( $above ) as $unit ) {
		$mine[ trim( substr( $above, $unit[0], $unit[1] - $unit[0] ) ) ] = true;
	}
	foreach ( $old as $section ) {
		foreach ( qtrad_readable_units( $section['body'] ) as $unit ) {
			$known[ trim( substr( $section['body'], $unit[0], $unit[1] - $unit[0] ) ) ] = true;
		}
	}
	unset( $mine[''], $known[''] );
	$known = array_diff_key( $known, $mine );
	$after = qtrad_readable_moved_below( $after, $above, array_column( $before['sections'], 'body' ) );
	// The visual editor always takes the blank line after the name of a language away.
	$visual = false !== strpos( $row['written'], "</summary>\n\n" ) && ! preg_match( '~</summary>[ \t]*\n[ \t]*\n~', $now );
	if ( $visual ) {
		$after['main'] = qtrad_readable_editor_space( $above, $after['main'] );
	}
	$doubt = false;
	foreach ( $after['loose'] as $loose ) {
		foreach ( qtrad_readable_units( $loose ) as $unit ) {
			$doubt = $doubt || isset( $mine[ trim( substr( $loose, $unit[0], $unit[1] - $unit[0] ) ) ] );
		}
	}
	$top   = qtrad_readable_end( $above, $after['main'] );
	$units = qtrad_readable_units( $above );
	if ( $units && $after['loose'] ) {
		// The last part is not on top any more, but there is text below: perhaps an accordion was put in between, and the part edited.
		$last  = end( $units );
		$doubt = $doubt || ( count( qtrad_readable_units( $top ) ) < count( $units ) && false === strpos( $top, trim( substr( $above, $last[0], $last[1] - $last[0] ) ) ) );
	}
	qtrad_readable_merge_main( $merge, $column, $row, $text, $above, $top, $known, $doubt && $top !== $above );

	// Which accordion is which language.
	$found   = array();
	$unclear = array();
	foreach ( $after['sections'] as $section ) {
		$lang = qtrad_readable_section_language( $section, $old );
		if ( '' === $lang ) {
			$unclear[] = array( 'unknown', '', qtrad_readable_own_details( $section, array_column( $old, 'label' ) ) );
		} else {
			$section = isset( $old[ $lang ] ) ? qtrad_readable_bare_title( $section, $old[ $lang ] ) : $section;
			if ( $visual && isset( $old[ $lang ] ) ) {
				$section['body'] = qtrad_readable_editor_space( $old[ $lang ]['body'], $section['body'] );
			}
			$found[ $lang ][] = $section;
		}
	}
	foreach ( $found as $lang => $list ) {
		$same = array_filter( $list, function ( $section ) use ( $old, $lang ) { return isset( $old[ $lang ] ) && $section['body'] === $old[ $lang ]['body'] && $section['title'] === $old[ $lang ]['title']; } );
		if ( ! isset( $old[ $lang ] ) ) {
			$keep = null;
		} elseif ( 1 === count( $list ) ) {
			$keep = 0;
		} else {
			$keep = 1 === count( $same ) ? key( $same ) : null;
		}
		foreach ( $list as $i => $section ) {
			if ( $i !== $keep ) {
				$unclear[] = array( isset( $old[ $lang ] ) ? 'twice' : 'new', $lang, $section );
			}
		}
		if ( null === $keep ) {
			unset( $found[ $lang ] );
		} else {
			$found[ $lang ] = $list[ $keep ];
		}
	}
	$chosen  = array();
	$choices = array_keys( array_filter( qtrad_readable_languages( $row['original'] ) ) );
	$choices = array_values( array_unique( array_merge( $choices, qtrad_readable_site_languages(), array_filter( array_column( $unclear, 1 ) ) ) ) );
	$given   = array();
	foreach ( $unclear as $one ) {
		$section = $one[2];
		$answer  = qtrad_readable_ask( $merge, $column, $one[0], $one[1], '' !== $one[1] && isset( $old[ $one[1] ] ) ? $old[ $one[1] ]['body'] : '', trim( ( null === $section['title'] ? '' : $section['title'] . "\n\n" ) . $section['body'] ), array_merge( $choices, array( 'discard' ) ) );
		if ( '' === $answer || 'discard' === $answer ) {
			continue;
		}
		// Its own accordion comes before one of another language.
		$given[ $answer === $one[1] ? 0 : 1 ][] = array( $answer, $section );
	}
	ksort( $given );
	foreach ( $given ? array_merge( ...$given ) : array() as $one ) {
		list( $answer, $section ) = $one;
		if ( isset( $old[ $answer ] ) && ! isset( $found[ $answer ] ) ) {
			$found[ $answer ] = $section;
		} else {
			// The question has shown its title too.
			$other    = null !== $section['title'] && ! in_array( $section['title'], array( '', isset( $found[ $answer ] ) ? $found[ $answer ]['title'] : null, isset( $old[ $answer ] ) ? $old[ $answer ]['title'] : null ), true );
			$chosen[] = array( $answer, trim( ( $other ? qtrad_readable_stored_title( $section['title'] ) . "\n\n" : '' ) . $section['body'] ) );
		}
	}

	$missing = array_keys( array_diff_key( $old, $found ) );
	$twice   = array_filter( $unclear, function ( $one ) { return 'twice' === $one[0]; } );
	$missing = array_values( array_diff( $missing, array_map( function ( $one ) { return $one[1]; }, $twice ) ) );
	if ( $missing && ! $found && ! $after['sections'] ) {
		$names  = implode( ' ', $missing );
		$answer = qtrad_readable_ask( $merge, $column, 'removed', $names, '', '', array( 'keep', 'remove', 'discard' ) );
		foreach ( 'remove' === $answer ? $missing : array() as $lang ) {
			qtrad_readable_remove_language( $merge, $lang );
		}
	} else {
		foreach ( $missing as $lang ) {
			if ( 'remove' === qtrad_readable_ask( $merge, $column, 'removed', $lang, $old[ $lang ]['body'], '', array( 'keep', 'remove', 'discard' ) ) ) {
				qtrad_readable_remove_language( $merge, $lang );
			}
		}
	}

	qtrad_readable_note_dragged( $merge, $above, $after, $old, $found );
	foreach ( $found as $lang => $section ) {
		if ( ! qtrad_readable_same_label( $section['label'], $old[ $lang ]['label'] ) ) {
			qtrad_readable_ask( $merge, $column, 'label', $lang, $old[ $lang ]['label'], $section['label'], array( 'discard' ) );
		}
		qtrad_readable_merge_title( $merge, $lang, $old[ $lang ], $section );
		qtrad_readable_merge_section( $merge, $row, $lang, $old[ $lang ], $section );
	}
	if ( $after['sections'] && ! qtrad_readable_same_label( $after['label'], $before['label'] ) ) {
		qtrad_readable_ask( $merge, $column, 'label', '', $before['label'], $after['label'], array( 'discard' ) );
	}
	foreach ( $after['loose'] as $loose ) {
		$answer = qtrad_readable_ask( $merge, $column, 'loose', '', '', trim( $loose ), array_merge( $choices, array( 'all', 'discard' ) ) );
		if ( '' !== $answer && 'discard' !== $answer ) {
			$chosen[] = array( $answer, trim( $loose ) );
		}
	}
	foreach ( $chosen as $one ) {
		$merge['changes'][ $column ][] = qtrad_readable_change( 'all' === $one[0] ? '' : $one[0], PHP_INT_MAX, PHP_INT_MAX, "\n\n" . $one[1], 'all' === $one[0] ? array( 'all' => true, 'by' => $main ) : array() );
	}
}

/**
 * A text as it was saved by the visual editor, with the white space and the <p> tags it had before.
 *
 * The editor takes away blank lines around headings, lists and tables, and plain <p> tags. That is no edit as long as
 * WordPress shows the same paragraphs. A line break or a paragraph somebody has made or taken away stays as it is now,
 * and so does everything in code, preformatted text, shortcodes and scripts.
 */
function qtrad_readable_editor_space( $written, $now ) {
	if ( $written === $now || false !== strpos( $written . $now, '<!-- wp:' ) ) {
		return $now;
	}
	$was = qtrad_readable_spaced( $written );
	$is  = qtrad_readable_spaced( $now );
	if ( ! $was || ! $is || ! $was['items'] || ! $is['items'] ) {
		return $now;
	}
	$bare  = $was['paragraphs'] && ! $is['paragraphs'];
	$old   = $was['items'];
	$items = $is['items'];
	if ( $bare && preg_match( '~<p>\s*</p>~', $written ) && false === strpos( $written, '<p>&nbsp;</p>' ) ) {
		// So the editor writes a paragraph with nothing in it.
		$empty = preg_match_all( '~<p>\s*</p>~', $written );
		$items = array_values( array_filter( $items, function ( $item ) use ( &$empty ) { return '&nbsp;' !== $item['text'] || 0 > --$empty; } ) );
	}
	if ( ! $items ) {
		return $now;
	}
	$twin  = array();
	$place = array();
	$near  = array();
	$at    = 0;
	$from  = 0;
	$gaps  = qtrad_readable_differences( array_column( $old, 'key' ), array_column( $items, 'key' ) );
	foreach ( array_merge( $gaps, array( array( count( $old ), count( $old ), count( $items ), count( $items ) ) ) ) as $gap ) {
		while ( $at < $gap[2] ) {
			$twin[ $at++ ] = $from++;
		}
		// More or fewer paragraphs than before: with tags if all of them had some.
		$texts = array_filter( array_slice( $old, $gap[0], $gap[1] - $gap[0] ), function ( $one ) { return 'text' === $one['type']; } );
		if ( $texts && ! array_filter( $texts, function ( $one ) { return '' === $one['open'] . $one['close']; } ) ) {
			$near += array_fill( $gap[2], max( 1, $gap[3] - $gap[2] ), true );
		}
		for ( $i = 0; $gap[1] - $gap[0] === $gap[3] - $gap[2] && $i < $gap[1] - $gap[0]; $i++ ) {
			$pair = array( $old[ $gap[0] + $i ], $items[ $gap[2] + $i ] );
			if ( 'text' === $pair[0]['type'] && 'text' === $pair[1]['type'] ) {
				$place[ $gap[2] + $i ] = $gap[0] + $i;
				if ( qtrad_readable_alike( $pair[0]['key'], $pair[1]['key'] ) ) {
					$twin[ $gap[2] + $i ] = $gap[0] + $i;
				}
			}
		}
		$at   = $gap[3];
		$from = $gap[1];
	}
	$kept  = array_flip( $twin );
	// Whether the texts beside it in the same box are paragraphs with a tag.
	$beside = function ( $n ) use ( $items, $twin, $place, $near, $old ) {
		foreach ( array( -1, 1 ) as $step ) {
			for ( $i = $n + $step; isset( $items[ $i ] ) && ! in_array( $items[ $i ]['type'], array( 'open', 'close' ), true ); $i += $step ) {
				$then = isset( $twin[ $i ] ) ? $twin[ $i ] : ( isset( $place[ $i ] ) ? $place[ $i ] : null );
				if ( null !== $then ) {
					return '' !== $old[ $then ]['open'] . $old[ $then ]['close'];
				}
			}
		}
		return isset( $near[ $n ] );
	};
	// Half a paragraph whose text is gone: its tag still belongs to the other half.
	$halves = array();
	foreach ( $bare ? $old : array() as $o => $one ) {
		if ( ! empty( $one['part'] ) && ! isset( $kept[ $o ] ) && ! in_array( $o, $place, true ) ) {
			for ( $next = $o + 1; isset( $old[ $next ] ) && ! isset( $kept[ $next ] ); $next++ ) {
				continue;
			}
			$n            = isset( $kept[ $next ] ) ? $kept[ $next ] : count( $items );
			$halves[ $n ] = ( isset( $halves[ $n ] ) ? $halves[ $n ] : '' ) . $one['open'] . $one['close'] . "\n";
		}
	}
	$blank = function ( $one, $two, $space ) { return '' !== $one['close'] || '' !== $two['open'] || 1 < substr_count( $space, "\n" ); };
	$text  = '';
	$depth = 0;
	foreach ( $items as $n => $item ) {
		$mine = isset( $twin[ $n ] ) ? $old[ $twin[ $n ] ] : null;
		if ( $mine && $mine['key'] === $item['key'] ) {
			$item['text'] = $mine['text'];
		}
		$inside = $n && 'open' === $items[ $n - 1 ]['type'] && ! isset( $twin[ $n - 1 ] );
		$tags   = $mine ? $mine : ( isset( $place[ $n ] ) && ! $inside ? $old[ $place[ $n ] ] : null );
		if ( $bare && ! $inside && ( $tags ? in_array( $item['type'], array( 'text', 'fixed' ), true ) && '' !== $tags['open'] . $tags['close'] : 'text' === $item['type'] && ( 0 === $depth || $beside( $n ) ) ) ) {
			$item['open']  = $tags ? $tags['open'] : '<p>';
			$item['close'] = $tags ? $tags['close'] : '</p>';
			$item['text']  = $mine && $mine['key'] === $item['key'] ? $item['text'] : qtrad_readable_outside( $item['text'], qtrad_readable_fixed(), function ( $part ) { return preg_replace( '~(?<!<br />)\n~', "<br />\n", $part ); } );
		}
		$depth += 'open' === $item['type'] ? 1 : ( 'close' === $item['type'] ? -1 : 0 );
		$space  = $item['space'];
		// What it was beside before, past the tags of a heading, list or box that is new around one of them.
		for ( $left = $n - 1; $left >= 0 && ! isset( $twin[ $left ] ) && 'close' === $items[ $left ]['type']; $left-- ) {
			continue;
		}
		for ( $right = $n; isset( $items[ $right ] ) && ! isset( $twin[ $right ] ) && 'open' === $items[ $right ]['type']; $right++ ) {
			continue;
		}
		$left  = isset( $twin[ $left ] ) ? $twin[ $left ] : null;
		$right = isset( $twin[ $right ] ) ? $twin[ $right ] : null;
		if ( 0 === $n ) {
			$space = 0 === $right ? $old[0]['space'] : $space;
		} elseif ( ! $inside && ( $mine || 'close' !== $item['type'] ) ) {
			$then  = null !== $left && isset( $old[ $left + 1 ] ) ? $left + 1 : ( $right ? $right : null );
			// Past the end of a heading or box that is gone.
			while ( null !== $left && null !== $then && 'close' === $old[ $then ]['type'] && ! isset( $kept[ $then ] ) && isset( $old[ $then + 1 ] ) ) {
				++$then;
			}
			$prior = $items[ $n - 1 ];
			if ( null !== $then ) {
				$had  = $bare ? $old[ $then ]['space'] : preg_replace( '~<p>\s*</p>~', '', $old[ $then ]['space'] );
				$same = $blank( $old[ $then - 1 ], $old[ $then ], $had ) === $blank( $prior, $items[ $n ], $space );
				// There WordPress makes a new paragraph anyway.
				$same  = $same || 'close' === $prior['type'] || 'open' === $item['type'] || preg_match( '~^<(?:pre|hr)\b~i', $prior['text'] ) || preg_match( '~^<(?:pre|hr)\b~i', $item['text'] );
				// The last paragraph of a box, unless it is the only thing in it.
				$same  = $same || ( 'text' === $prior['type'] && preg_match( '~^</div\b~i', $item['text'] ) && $n > 1 && 'open' !== $items[ $n - 2 ]['type'] );
				// A line break somebody has taken away.
				$same  = $same && ! ( ! array_intersect( array( $prior['type'], $item['type'] ), array( 'open', 'close' ) ) && '' !== $space && false === strpos( $space, "\n" ) );
				$space = $same && ( ( null !== $left && $left + 1 === $right ) || false !== strpos( $had, "\n" ) ) ? $had : $space;
			}
		}
		$text .= $space . ( isset( $halves[ $n ] ) ? $halves[ $n ] : '' ) . $item['open'] . $item['text'] . $item['close'];
	}
	return $text . ( isset( $halves[ count( $items ) ] ) ? "\n" . rtrim( $halves[ count( $items ) ] ) : '' ) . ( isset( $twin[ count( $items ) - 1 ] ) && count( $old ) - 1 === $twin[ count( $items ) - 1 ] ? $was['end'] : $is['end'] );
}

/** Code, paired shortcodes, comments and other parts of a text whose white space is never touched. */
function qtrad_readable_fixed() {
	return '<(?<name>pre|script|style|textarea|code|svg|iframe|object)\b[^>]*>.*?</\k<name>\s*>|\[(?<code>[a-z][a-z0-9_-]*)\b[^\]]*\][^\[]*+(?:\[(?!\k<code>\b|/\k<code>\])[^\[]*+)*+\[/\k<code>\]|<!--.*?-->|<hr\b[^>]*>';
}

/** Change what is between the matches of a pattern. */
function qtrad_readable_outside( $text, $pattern, $change ) {
	if ( ! preg_match_all( '~' . $pattern . '~is', $text, $marks, PREG_OFFSET_CAPTURE ) ) {
		return $change( $text );
	}
	$done = '';
	$from = 0;
	foreach ( $marks[0] as $mark ) {
		$done .= $change( substr( $text, $from, $mark[1] - $from ) ) . $mark[0];
		$from  = $mark[1] + strlen( $mark[0] );
	}
	return $done . $change( substr( $text, $from ) );
}

/**
 * A text without blocks as a list of its tags and paragraphs, each with the white space before it.
 *
 * @return array|null items: list of array( type: text, open, close or fixed; space, open: '<p>' or '', text, close, key ).
 *                    end: white space. paragraphs: whether it has plain <p> tags. Null when it cannot be put together again.
 */
function qtrad_readable_spaced( $text ) {
	$block = 'table|thead|tfoot|caption|colgroup|tbody|tr|td|th|div|dl|dd|dt|ul|ol|li|form|blockquote|address|p|h[1-6]|fieldset|legend|section|article|aside|header|footer|nav|figure|figcaption|details|menu|summary';
	$fixed = qtrad_readable_fixed();
	$items = array();
	$space = '';
	$open  = '';
	$found = false;
	$end   = 0;
	$key   = function ( $piece ) use ( $fixed ) {
		return qtrad_readable_outside( $piece, $fixed, function ( $part ) { return preg_replace( array( '~\s*<br\s*/?>\s*~i', '~[ \t]+~' ), array( "\n", ' ' ), $part ); } );
	};
	$add   = function ( $type, $piece ) use ( &$items, &$space, &$open, $key ) {
		$items[] = array( 'type' => $type, 'space' => $space, 'open' => $open, 'text' => $piece, 'close' => '', 'key' => 'text' === $type ? $key( $piece ) : preg_replace( '~\s+~', 'fixed' === $type ? '$0' : ' ', $piece ) );
		$space   = '';
		$open    = '';
	};
	$plain = function ( $piece ) use ( &$space, $add ) {
		$body = trim( $piece, " \t\r\n" );
		if ( '' === $body ) {
			$space .= $piece;
			return;
		}
		$start  = strspn( $piece, " \t\r\n" );
		$space .= substr( $piece, 0, $start );
		$add( 'text', $body );
		$space = substr( $piece, $start + strlen( $body ) );
	};
	$ready = false;
	// Its </p> is not here.
	$apart = function ( $last ) use ( &$items, &$ready, $key ) {
		if ( $last >= 0 && $last === $ready + 1 && 'text' === $items[ $last ]['type'] && '<p>' === $items[ $last ]['open'] && '' === $items[ $last ]['close'] ) {
			preg_match( '~(?:\s*<br\s*/?>)*$~iD', $items[ $last ]['text'], $breaks );
			$items[ $last ]['close'] = $breaks[0];
			$items[ $last ]['text']  = substr( $items[ $last ]['text'], 0, strlen( $items[ $last ]['text'] ) - strlen( $breaks[0] ) );
			$items[ $last ]['key']   = $key( $items[ $last ]['text'] );
			$items[ $last ]['part']  = true;
		}
	};
	$count = preg_match_all( '~(?<fixed>' . $fixed . ')|(?<tag></?(?:' . $block . ')\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*+>)|(?<blank>\n[ \t\r]*\n\s*)~is', $text, $marks, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
	if ( false === $count ) {
		return null;
	}
	$class = false;
	foreach ( $marks as $mark ) {
		$to = $mark[0][1] + strlen( $mark[0][0] );
		if ( isset( $mark['fixed'] ) && '' !== $mark['fixed'][0] && ! preg_match( '~^<(?:pre|script|style|textarea|svg|hr)\b|^<!--\s*(?:more|nextpage)\b|\n[ \t\r]*\n|</?(?:' . $block . ')\b~i', $mark[0][0] ) && ( '<!--' !== substr( $mark[0][0], 0, 4 ) || preg_match( '~[^\n][ \t]*$~D', substr( $text, max( 0, $mark[0][1] - 200 ), min( 200, $mark[0][1] ) ) ) || preg_match( '~\G[ \t]*[^\s]~', $text, $next, 0, $to ) ) ) {
			// Code, a video or a pair of shortcodes in a line: part of the paragraph.
			continue;
		}
		$plain( substr( $text, $end, $mark[0][1] - $end ) );
		$end   = $to;
		$piece = $mark[0][0];
		if ( isset( $mark['blank'] ) && '' !== $mark['blank'][0] ) {
			$space .= $piece;
		} elseif ( $class && '</p>' === $piece ) {
			$class = false;
			$add( 'close', $piece );
		} elseif ( '<p>' === $piece || '</p>' === $piece ) {
			$last = count( $items ) - 1;
			if ( '</p>' === $piece && '' !== $open && '' === trim( $space ) ) {
				// Nothing in it. The editor takes it away.
				$space = $before . $open . substr( $space, strlen( $before ) ) . $piece;
				$open  = '';
			} elseif ( '<p>' === $piece ) {
				if ( '' !== $open ) {
					return null;
				}
				$apart( $last );
				$before = $space;
				$open   = $piece;
				$found  = true;
				$ready = $last;
			} elseif ( $last >= 0 && $last !== $ready + 1 && 'text' === $items[ $last ]['type'] && '' === $items[ $last ]['open'] . $items[ $last ]['close'] && ( ! $last || '</p>' === $items[ $last - 1 ]['close'] || 'close' === $items[ $last - 1 ]['type'] ) ) {
				// Its <p> is not here.
				preg_match( '~^(?:<br\s*/?>\s*)*~i', $items[ $last ]['text'], $breaks );
				$text_only                = substr( $items[ $last ]['text'], strlen( $breaks[0] ) );
				$items[ $last ]           = array( 'open' => $breaks[0], 'text' => $text_only, 'close' => $space . $piece, 'key' => $key( $text_only ) ) + $items[ $last ];
				$items[ $last ]['part']   = true;
				$space                    = '';
			} elseif ( $last < 0 || $last !== $ready + 1 || '' !== $space || '<p>' !== $items[ $last ]['open'] || ! in_array( $items[ $last ]['type'], array( 'text', 'fixed' ), true ) || '' !== $items[ $last ]['close'] ) {
				// More than one thing in it, or nothing.
				return null;
			} else {
				$items[ $last ]['close'] = $piece;
			}
		} else {
			$apart( count( $items ) - 1 );
			// A paragraph with a class or a style.
			$class = $class || 1 === preg_match( '~^<p\s~i', $piece );
			$add( isset( $mark['tag'] ) && '' !== $mark['tag'][0] ? ( '/' === $piece[1] ? 'close' : 'open' ) : 'fixed', $piece );
		}
	}
	$plain( substr( $text, $end ) );
	$apart( count( $items ) - 1 );
	$again = '';
	foreach ( $items as $item ) {
		$again .= $item['space'] . $item['open'] . $item['text'] . $item['close'];
		if ( empty( $item['part'] ) && ( '' === $item['open'] ) !== ( '' === $item['close'] ) ) {
			return null;
		}
	}
	return $again . $space === $text && '' === $open ? array( 'items' => $items, 'end' => $space, 'paragraphs' => $found ) : null;
}

/**
 * Paragraphs of the main text that stand between or below the accordions now, because somebody has moved an accordion
 * up or a paragraph down. They are still the main text, and not a deleted and a new one.
 */
function qtrad_readable_moved_below( $after, $above, $bodies ) {
	$cut  = function ( $text ) { return array_values( array_filter( array_map( function ( $unit ) use ( $text ) { return trim( substr( $text, $unit[0], $unit[1] - $unit[0] ) ); }, qtrad_readable_units( $text ) ), 'strlen' ) ); };
	$same = function ( $one, $two ) { return preg_replace( '~\s+~', ' ', $one ) === preg_replace( '~\s+~', ' ', $two ); };
	$left = $after['loose'] ? $cut( $above ) : array();
	$top  = $left ? $cut( $after['main'] ) : array();
	foreach ( array( $same, 'qtrad_readable_alike' ) as $is ) {
		foreach ( $top as $t => $one ) {
			foreach ( $left as $l => $two ) {
				if ( $is( $two, $one ) ) {
					unset( $left[ $l ], $top[ $t ] );
					break;
				}
			}
		}
	}
	$back = array();
	// Text of another language can be alike too.
	$theirs = $left ? $cut( implode( "\n\n", $bodies ) ) : array();
	$rest = array_map( $cut, $left ? $after['loose'] : array() );
	foreach ( array( $same, 'qtrad_readable_alike' ) as $is ) {
		foreach ( $rest as $n => $units ) {
			foreach ( $units as $u => $one ) {
				foreach ( $left as $l => $two ) {
					if ( $is( $two, $one ) && ( $is === $same || ! array_filter( $theirs, function ( $line ) use ( $one ) { return qtrad_readable_alike( $line, $one ); } ) ) ) {
						$back[ $n * 100000 + $u ] = $one;
						unset( $left[ $l ], $rest[ $n ][ $u ] );
						break;
					}
				}
			}
		}
	}
	if ( $back ) {
		ksort( $back );
		$after['main']  = ltrim( rtrim( $after['main'] ) . "\n\n" . implode( "\n\n", $back ) );
		$after['loose'] = array_values( array_filter( array_map( function ( $units ) { return implode( "\n\n", $units ); }, $rest ), 'strlen' ) );
	}
	return $after;
}

/** Whether one of the lines is this one, or has it in it. Something short only when the rest is a line that was there before. */
function qtrad_readable_has_line( $lines, $line, $before = array(), $all = array() ) {
	if ( isset( $lines[ $line ] ) ) {
		return true;
	}
	if ( $before && 4 > preg_match_all( '~\p{L}{2,}~u', $line ) && preg_match( '~\p{L}{2}~u', $line ) ) {
		// Dropped into a paragraph that is the same apart from it.
		$bare   = function ( $text ) { return preg_replace( '~\s+~u', '', $text ); };
		$before = array_flip( array_map( $bare, array_map( 'strval', array_keys( $before ) ) ) );
		foreach ( $all as $one => $count ) {
			$at = strpos( (string) $one, (string) $line );
			if ( false !== $at && isset( $before[ $bare( substr_replace( (string) $one, '', $at, strlen( $line ) ) ) ] ) ) {
				return true;
			}
		}
	}
	foreach ( 3 < preg_match_all( '~\p{L}{2,}~u', $line ) ? $lines : array() as $one => $count ) {
		if ( false !== strpos( (string) $one, (string) $line ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Lines that were taken out of the accordion of a language and stand in the main text, among the accordions or in
 * the accordion of another language now, also inside a paragraph there. That is no reason to take them away from the
 * language. Neither is something that was only moved in the main text a reason to take away a line which the accordion
 * still has.
 */
function qtrad_readable_note_dragged( &$merge, $above, $after, $old, $found ) {
	$lines = function ( $text ) { return array_filter( qtrad_readable_line_counts( $text ), function ( $line ) { return 1 === preg_match( '~\p{L}|\d~u', $line ); }, ARRAY_FILTER_USE_KEY ); };
	// What is there more often.
	$more  = function ( $one, $two ) { return array_filter( $one, function ( $count, $line ) use ( $two ) { return $count > ( isset( $two[ $line ] ) ? $two[ $line ] : 0 ); }, ARRAY_FILTER_USE_BOTH ); };
	$above = $lines( $above );
	$now   = $lines( $after['main'] . "\n\n" . implode( "\n\n", $after['loose'] ) );
	// Something short that stands for a line like it there is an edit, with the same words by chance.
	$fresh = function ( $added, $gone ) {
		return array_filter( $added, function ( $line ) use ( $gone ) {
			return 3 < preg_match_all( '~\p{L}{2,}~u', $line ) || ! array_filter( array_keys( $gone ), function ( $one ) use ( $line ) { return qtrad_readable_alike( (string) $one, (string) $line ) || qtrad_readable_other_figures( (string) $one, (string) $line ); } );
		}, ARRAY_FILTER_USE_KEY );
	};
	$new   = $fresh( $more( $now, $above ), $more( $above, $now ) );
	// The short description has a field of its own.
	$short = isset( $merge['texts']['post_excerpt'], $merge['top']['post_excerpt'] ) ? array( $lines( qtrad_readable_text( qtrad_language_blocks( $merge['texts']['post_excerpt'] ), $merge['top']['post_excerpt'][0] )['text'] ), $lines( $merge['top']['post_excerpt'][1] ) ) : array( array(), array() );
	$box   = $fresh( $more( $short[1], $short[0] ), $more( $short[0], $short[1] ) );
	$gone  = $more( $above, $now ) + $more( $short[0], $short[1] );
	$come  = $more( $now, $above );
	$else  = $more( $short[1], $short[0] );
	$was   = array();
	$is    = array();
	$added = array();
	foreach ( $found as $lang => $section ) {
		$was[ $lang ]   = $lines( $old[ $lang ]['body'] );
		$is[ $lang ]    = $lines( $section['body'] );
		$added[ $lang ] = $more( $is[ $lang ], $was[ $lang ] );
		$gone          += $more( $was[ $lang ], $is[ $lang ] );
	}
	$moved = ! $more( $above, $now );
	foreach ( $found as $lang => $section ) {
		$others = $box;
		$apart  = $else;
		$theirs = $above;
		foreach ( $found as $code => $one ) {
			$others += (string) $code === (string) $lang ? array() : $fresh( $added[ $code ], $more( $was[ $code ], $is[ $code ] ) );
			$apart  += (string) $code === (string) $lang ? array() : $added[ $code ];
			$theirs += (string) $code === (string) $lang ? array() : $was[ $code ];
		}
		foreach ( $moved ? array_diff_key( array_intersect_key( $was[ $lang ], $is[ $lang ] ), $theirs ) : array() as $line => $count ) {
			$merge['dragged'][ $lang ][ $line ] = true;
		}
		foreach ( $come || $apart ? $more( $was[ $lang ], $is[ $lang ] ) : array() as $line => $count ) {
			$line  = (string) $line;
			if ( qtrad_readable_has_line( array(), $line, $gone, $added[ $lang ] ) ) {
				// Joined with its neighbor there.
				continue;
			}
			// Edited where it was?
			$parts = array_filter( array_keys( $added[ $lang ] ), function ( $one ) use ( $line ) { return qtrad_readable_alike( $line, (string) $one ) || qtrad_readable_other_figures( $line, (string) $one ); } ) ? array() : array( $line );
			if ( ! $parts || ! qtrad_readable_has_line( $new + $others, $line, $gone, $come + $apart ) ) {
				// One sentence of it can have been taken away.
				$parts = preg_split( '~(?<=[.!?…])\s+~u', $line );
				$parts = 1 < count( $parts ) ? array_filter( $parts, function ( $part ) use ( $is, $lang ) { return 3 < preg_match_all( '~\p{L}{2,}~u', $part ) && ! qtrad_readable_has_line( $is[ $lang ], $part ); } ) : array();
			}
			foreach ( $parts as $part ) {
				if ( qtrad_readable_has_line( $new, $part, $gone, $come ) ) {
					$merge['dragged'][ $lang ][ $part ] = ! isset( $theirs[ $part ] );
					$merge['often'][ $lang ][ $part ]   = isset( $was[ $lang ][ $part ] ) ? $was[ $lang ][ $part ] : 1;
				} elseif ( qtrad_readable_has_line( $others, $part, $gone, $apart ) ) {
					$merge['dragged'][ $lang ][ $part ] = false;
					$merge['often'][ $lang ][ $part ]   = isset( $was[ $lang ][ $part ] ) ? $was[ $lang ][ $part ] : 1;
				}
			}
			// Dragged on top and changed there. A line like it that has gone from there is what was changed.
			if ( 1 < preg_match_all( '~\p{L}{2,}~u', $line ) && ! isset( $merge['dragged'][ $lang ][ $line ] ) ) {
				$like = function ( $lines ) use ( $line ) { return array_filter( array_keys( $lines ), function ( $one ) use ( $line ) { return qtrad_readable_alike( $line, (string) $one ); } ); };
				if ( ! $like( $added[ $lang ] ) && ! $like( $more( $above, $now ) ) && $like( $come ) ) {
					$merge['dragged'][ $lang ][ $line ] = false;
				}
			}
		}
	}
}

/** Such a line stays in its language, unless it has it from the main text now. */
function qtrad_readable_keep_dragged( &$merge, $column, $original, $main, $value ) {
	// The short description of a product stands in the accordion too.
	$pair  = array( 'post_content' => 'post_excerpt', 'post_excerpt' => 'post_content' );
	$other = isset( $pair[ $column ] ) ? $pair[ $column ] : null;
	$lost  = function ( $lines, $there ) {
		$there = implode( "\n", array_keys( $there ) );
		return array_filter( $lines, function ( $line ) use ( $there ) { return false === strpos( $there, (string) $line ); }, ARRAY_FILTER_USE_KEY );
	};
	$often = array();
	$lacks = function ( $lines, $there ) use ( &$often ) { return array_filter( $lines, function ( $line ) use ( $there, &$often ) { return ! qtrad_readable_has_line( $there, $line ) || ( isset( $there[ $line ], $often[ $line ] ) && $there[ $line ] < $often[ $line ] ); }, ARRAY_FILTER_USE_KEY ); };
	if ( 'post_content' === $column && empty( $merge['alone'] ) && isset( $merge['texts'][ $other ] ) && ! empty( $merge['changes'][ $other ] ) ) {
		// It comes next. Something can have been moved into it.
		$next = qtrad_readable_apply( $merge['texts'][ $other ], $merge['changes'][ $other ], $main );
		$next = null === $next ? $merge['texts'][ $other ] : $next;
	} else {
		$next = null !== $other && isset( $merge['texts'][ $other ] ) ? $merge['texts'][ $other ] : '';
	}
	$get   = function ( $value, $lang ) use ( $next ) {
		$short = '' === $next ? '' : qtrad_readable_text( qtrad_language_blocks( $next ), $lang )['text'];
		return qtrad_readable_line_counts( qtrad_readable_text( qtrad_language_blocks( $value ), $lang )['text'] . "\n" . $short );
	};
	foreach ( null !== $other && null !== $value && ! empty( $merge['dragged'] ) ? $merge['dragged'] : array() as $lang => $lines ) {
		$lang  = (string) $lang;
		$often = isset( $merge['often'][ $lang ] ) ? $merge['often'][ $lang ] : array();
		$miss  = $lacks( $lines, $get( $value, $lang ) );
		$text = qtrad_readable_text( qtrad_language_blocks( $original ), $lang )['text'];
		// Only what this text had: the rest is of the other one.
		$miss = $miss && ! isset( $merge['without'][ $lang ] ) ? array_filter( $miss, function ( $line ) use ( $text ) { return qtrad_readable_has_line( qtrad_readable_line_counts( $text ), $line ); }, ARRAY_FILTER_USE_KEY ) : array();
		if ( ! $miss ) {
			continue;
		}
		$has = function ( $piece ) use ( $miss ) {
			$there = qtrad_readable_line_counts( $piece );
			return (bool) array_filter( array_keys( $miss ), function ( $line ) use ( $there ) { return qtrad_readable_has_line( $there, (string) $line ); } );
		};
		foreach ( array( true, false ) as $only ) {
			// Best only this deletion is not made, and else none of the changes of this language.
			$try  = $merge['changes'][ $column ];
			$held = array();
			foreach ( $try as $n => $change ) {
				if ( ! $change['all'] && (string) $change['lang'] === $lang ) {
					$gone = PHP_INT_MAX === $change['to'] ? '' : substr( $text, $change['from'], $change['to'] - $change['from'] );
					if ( ! $only || $has( $gone ) ) {
						unset( $try[ $n ] );
						if ( '' !== trim( $change['text'] ) || array_diff_key( qtrad_readable_line_counts( $gone ), $miss, array( '' => 1 ) ) ) {
							// More than the line: somebody should know that it was not done.
							$held[] = $change + array( 'was' => $gone );
						}
					}
				} elseif ( $change['all'] && ( ! $only || $has( $change['text'] ) || ( PHP_INT_MAX !== $change['to'] && $has( substr( qtrad_readable_text( qtrad_language_blocks( $original ), (string) $change['by'] )['text'], $change['from'], $change['to'] - $change['from'] ) ) ) ) ) {
					$try[ $n ]['not'][ $lang ] = true;
					$held[]                    = $change;
				}
			}
			$then = qtrad_readable_apply( $original, array_values( $try ), $main );
			if ( $only && null !== $then && $lost( $get( $value, $lang ), $get( $then, $lang ) ) && array_filter( $try, function ( $change ) use ( $lang, $text ) { return ! $change['all'] && (string) $change['lang'] === $lang && PHP_INT_MAX !== $change['to'] && '' !== trim( substr( $text, $change['from'], $change['to'] - $change['from'] ) ); } ) ) {
				// What is not done now can be the new text of what another change takes away. Not one without the other.
				continue;
			}
			if ( $only && null !== $then ) {
				$there = array( $get( $value, $lang ), $get( $original, $lang ) );
				if ( array_filter( $get( $then, $lang ), function ( $count, $line ) use ( $there ) { return $count > max( isset( $there[0][ $line ] ) ? $there[0][ $line ] : 0, isset( $there[1][ $line ] ) ? $there[1][ $line ] : 0 ); }, ARRAY_FILTER_USE_BOTH ) ) {
					// Two paragraphs without the blank line between them, or something twice.
					continue;
				}
			}
			if ( $only && null !== $then && qtrad_readable_is_sound( $text ) && ! qtrad_readable_is_sound( qtrad_readable_text( qtrad_language_blocks( $then ), $lang )['text'] ) ) {
				// Half a list or box.
				continue;
			}
			if ( null !== $then && ! $lacks( $miss, $get( $then, $lang ) ) ) {
				$merge['changes'][ $column ] = array_values( $try );
				$value                       = $then;
				$told = array();
				foreach ( $held as $change ) {
					$was = isset( $change['was'] ) ? $change['was'] : ( PHP_INT_MAX === $change['to'] ? '' : substr( qtrad_readable_text( qtrad_language_blocks( $original ), (string) $change['by'] )['text'], $change['from'], $change['to'] - $change['from'] ) );
					qtrad_readable_ask( $merge, $column, 'missed', $lang, $was, $change['text'], array( 'discard' ) );
					$told += '' === trim( $change['text'] ) ? qtrad_readable_line_counts( $was ) : array();
				}
				$miss = array_diff_key( $miss, $told );
				if ( in_array( false, $miss, true ) ) {
					// It stands in the accordion of another language now, so somebody should look at both.
					qtrad_readable_ask( $merge, $column, 'missed', $lang, implode( "\n", array_keys( $miss, false, true ) ), '', array( 'discard' ) );
				}
				break;
			}
		}
	}
	return $value;
}

/** The white space at the end of the main text is the converter's. */
function qtrad_readable_end( $written, $now ) {
	return rtrim( $now ) === rtrim( $written ) ? $written : rtrim( $now );
}

function qtrad_readable_same_label( $one, $two ) {
	$plain = function ( $text ) { return trim( str_replace( "\xC2\xA0", ' ', html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) ) ); };
	return $plain( $one ) === $plain( $two );
}

/** The one language an accordion names by its class, else by its lang attribute, else by its unchanged text. */
function qtrad_readable_section_language( $section, $old ) {
	$names = array();
	$codes = qtrad_readable_site()['codes'];
	foreach ( $section['attribute'] as $attribute ) {
		foreach ( array_merge( array_keys( $old ), qtrad_readable_site_languages(), array_keys( $section['class'] ) ) as $lang ) {
			if ( strtolower( isset( $codes[ $lang ] ) ? $codes[ $lang ] : $lang ) === $attribute || 0 === strpos( $attribute . '-', $lang . '-' ) || ( isset( $old[ $lang ] ) && in_array( $attribute, $old[ $lang ]['attribute'], true ) ) ) {
				$names[ $lang ] = $lang;
			}
		}
	}
	if ( count( $section['class'] ) > 1 || count( $section['attribute'] ) > 1 ) {
		return '';
	}
	if ( $section['class'] ) {
		$lang = (string) key( $section['class'] );
		return ! $section['attribute'] || isset( $names[ $lang ] ) ? $lang : '';
	}
	if ( $section['attribute'] ) {
		return 1 === count( $names ) ? (string) key( $names ) : '';
	}
	$same = array_keys( array_filter( $old, function ( $one ) use ( $section ) { return '' !== $one['body'] && $one['body'] === $section['body']; } ) );
	return 1 === count( $same ) ? $same[0] : '';
}

/** Take a language out of all three texts. */
function qtrad_readable_remove_language( &$merge, $lang ) {
	$merge['without'][ $lang ] = true;
	foreach ( array_keys( $merge['texts'] ) as $column ) {
		foreach ( qtrad_readable_text( qtrad_language_blocks( $merge['texts'][ $column ] ), $lang )['own'] as $range ) {
			$merge['changes'][ $column ][] = qtrad_readable_change( $lang, $range[0], $range[1], '' );
		}
	}
}

/** The heading in an accordion is the title of its language. */
function qtrad_readable_merge_title( &$merge, $lang, $old, $section ) {
	if ( $section['title'] === $old['title'] && 1 >= $section['titles'] ) {
		if ( null !== $old['title'] && ! isset( $merge['texts']['post_title'] ) ) {
			// The copy of the title is damaged. This is all there is of it.
			qtrad_readable_ask( $merge, 'post_content', 'title', $lang, (string) $old['title'], (string) $section['title'], array( 'discard' ) );
		}
		return;
	}
	if ( null === $old['title'] || null === $section['title'] || '' === $section['title'] || 1 !== $section['titles'] || ! isset( $merge['texts']['post_title'] ) ) {
		if ( 'remove' !== qtrad_readable_ask( $merge, 'post_content', 'title', $lang, (string) $old['title'], (string) $section['title'], null === $section['title'] && isset( $merge['texts']['post_title'] ) ? array( 'keep', 'remove', 'discard' ) : array( 'discard' ) ) ) {
			return;
		}
		$section['title'] = '';
	}
	$title  = qtrad_readable_stored_title( $section['title'] );
	$stored = qtrad_readable_text( qtrad_language_blocks( $merge['texts']['post_title'] ), $lang );
	qtrad_readable_replace_text( $merge, 'post_title', $lang, $stored['text'], $title );
}

/** A heading as a title: shortcodes were doubled there. */
function qtrad_readable_stored_title( $title ) {
	return preg_replace_callback( '/' . get_shortcode_regex() . '/', function ( $match ) { return '[' === $match[1] && ']' === $match[6] ? substr( $match[0], 1, -1 ) : $match[0]; }, $title );
}

/** A new title or short description from an accordion. The same text can also stand on top, and be edited there. */
function qtrad_readable_replace_text( &$merge, $column, $lang, $stored, $text ) {
	$top = isset( $merge['top'][ $column ] ) && $merge['top'][ $column ][0] === $lang ? $merge['top'][ $column ][1] : null;
	if ( null !== $top ) {
		if ( trim( $top ) === trim( $text ) || $lang !== qtrad_readable_ask( $merge, $column, 'both', $lang, $top, $text, array( $lang, 'discard' ) ) ) {
			return;
		}
		$merge['changes'][ $column ] = array();
	}
	$merge['changes'][ $column ][] = qtrad_readable_change( $lang, 0, strlen( $stored ), $text, array( 'region' => array( 0, strlen( $stored ) ) ) );
}

/** The text of one accordion. Everything in it belongs to its language. */
function qtrad_readable_merge_section( &$merge, $row, $lang, $old, $new ) {
	$map = $row['map']['sections'][ $lang ];
	if ( $old['body'] === $new['body'] ) {
		if ( $map['intro'] && ! isset( $merge['texts']['post_excerpt'] ) ) {
			// The copy of the short description is damaged.
			$short = substr( $old['body'], 0, $map['intro'][1] - $old['start'] );
			qtrad_readable_ask( $merge, 'post_content', 'part', $lang, $short, $short, array( 'discard' ) );
		}
		return;
	}
	$text   = qtrad_readable_text( qtrad_language_blocks( $row['original'] ), $lang )['text'];
	$blocks = has_blocks( $text );
	$gaps   = qtrad_readable_gaps( $old['body'], $new['body'] );
	$intro  = $map['intro'] ? $map['intro'][1] - $old['start'] : 0;
	$parts  = array();
	foreach ( $map['parts'] as $part ) {
		$part[0] -= $old['start'];
		$part[1] -= $old['start'];
		$parts[]  = $part;
	}
	foreach ( $gaps as $gap ) {
		foreach ( $gap[5] as $unit ) {
			if ( ! $blocks && 0 === strpos( $unit[2], "\0" ) && 0 !== strpos( $unit[2], "\0html N;\0" ) && $gap[1] >= $intro && $gap[0] >= $intro && $parts ) {
				// Blocks have come into a text without any. WordPress then adds no paragraphs, so the rest needs its own too.
				$start = $intro ? $parts[0][0] : 0;
				$rest  = qtrad_readable_gaps( $old['body'], $new['body'] );
				$list  = function ( $body, $units ) { return array_values( array_filter( $units, function ( $unit ) use ( $body ) { return is_array( $unit ) && '' !== trim( substr( $body, $unit[0], $unit[1] - $unit[0] ) ); } ) ); };
				$count = count( array_filter( $list( $old['body'], qtrad_readable_units( $old['body'] ) ), function ( $unit ) use ( $start ) { return $unit[0] < $start; } ) );
				foreach ( $rest as $one ) {
					$count += $one[1] <= $start ? count( $list( $new['body'], $one[5] ) ) - count( $list( $old['body'], $one[4] ) ) : 0;
				}
				$all   = $list( $new['body'], qtrad_readable_units( $new['body'] ) );
				$shift = isset( $all[ $count ] ) ? $all[ $count ][0] : strlen( $new['body'] );
				$gaps   = array_values( array_filter( $rest, function ( $one ) use ( $start ) { return $one[1] < $start; } ) );
				$body   = ltrim( substr( $new['body'], $shift ) );
				$gaps[] = array( $start, strlen( $old['body'] ), strlen( $new['body'] ) - strlen( $body ), strlen( $new['body'] ), array( true ), array() );
				$blocks = true;
				break 2;
			}
		}
	}

	$edits = array();
	$split = $intro && $parts ? qtrad_readable_split_intro( $gaps, $old['body'], $new['body'], $intro ) : $gaps;
	$words = function ( $text ) { return preg_replace( '~\s+~', '', wp_strip_all_tags( $text ) ); };
	foreach ( $split as $gap ) {
		if ( $intro && 0 === $gap[0] && $gap[1] <= $intro && '' === trim( substr( $old['body'], $gap[1], $intro - $gap[1] ) ) && '' === $words( substr( $new['body'], $gap[2], $gap[3] - $gap[2] ) ) ) {
			foreach ( $gaps as $one ) {
				if ( 0 === $one[0] && $one[1] > $intro && '' !== $words( substr( $old['body'], 0, $intro ) ) && false !== strpos( $words( substr( $new['body'], $one[2], $one[3] - $one[2] ) ), $words( substr( $old['body'], 0, $intro ) ) ) ) {
					// The short description was not deleted. It is in one group or paragraph with the text behind it.
					$split = $gaps;
					break 2;
				}
			}
		}
	}
	$gaps = $split;
	// A paragraph taken away in one place and put back in another: both happen, or neither.
	$units = function ( $body, $list ) { return array_filter( array_map( function ( $unit ) use ( $body ) { return is_array( $unit ) ? trim( substr( $body, $unit[0], $unit[1] - $unit[0] ) ) : ''; }, $list ), 'strlen' ); };
	$with  = array_keys( $gaps );
	foreach ( $gaps as $i => $gap ) {
		foreach ( $gaps as $j => $other ) {
			if ( $i !== $j && $with[ $i ] !== $with[ $j ] && array_intersect( $units( $old['body'], $gap[4] ), $units( $new['body'], $other[5] ) ) ) {
				$with = array_map( function ( $group ) use ( $with, $i, $j ) { return $group === $with[ $j ] ? $with[ $i ] : $group; }, $with );
			}
		}
	}
	$start = count( $merge['changes']['post_content'] );
	$found = array();
	$stop  = array();
	foreach ( $gaps as $i => $gap ) {
		foreach ( $gaps as $j => $other ) {
			$moved = min( $gap[0], $other[0] ) >= $intro && qtrad_readable_is_moved( $units( $old['body'], $gap[4] ), $units( $new['body'], $other[5] ), $i === $j ? null : $units( $new['body'], $gap[5] ) );
			if ( ! $moved || ! qtrad_readable_moves_over( $text, $parts, $map['left'], $i === $j ? array( 0 => $gap[1], 1 => $gap[1] ) : $gap, $i === $j ? array( 0 => $gap[0], 1 => $gap[0] ) : $other, $i !== $j && $other[0] === $other[1] ? $other[0] : null ) ) {
				if ( $moved && $i !== $j && $other[0] === $other[1] && $gap[0] > $other[0] ) {
					// From further down: before the paragraph it stands before now, and behind what is for all languages above that.
					$gaps[ $j ]['before'] = true;
				}
				continue;
			}
			if ( $i !== $j && $other[0] === $other[1] && $gap[0] > $other[0] ) {
				$gaps[ $j ]['before'] = true;
			}
			// The accordion does not show what is for all languages there, such as the price below a name.
			if ( $lang !== qtrad_readable_ask( $merge, 'post_content', 'order', $lang, $old['body'], $new['body'], array( $lang, 'discard' ) ) ) {
				$stop[ $with[ $i ] ] = true;
				$stop[ $with[ $j ] ] = true;
			}
			break 2;
		}
	}
	foreach ( $gaps as $i => $gap ) {
		if ( isset( $stop[ $with[ $i ] ] ) ) {
			continue;
		}
		$more = array( '', '' );
		foreach ( $gaps as $j => $other ) {
			if ( $i !== $j && $with[ $i ] === $with[ $j ] ) {
				$more[0] .= "\n\n" . trim( substr( $old['body'], $other[0], $other[1] - $other[0] ) );
				$more[1] .= "\n\n" . trim( substr( $new['body'], $other[2], $other[3] - $other[2] ) );
			}
		}
		$put = substr( $new['body'], $gap[2], $gap[3] - $gap[2] );
		if ( $gap[0] < $intro ) {
			$to = $gap[1];
			if ( ! empty( $gap['unclear'] ) || $to > $intro && '' !== trim( substr( $old['body'], $intro, $to - $intro ) ) || ( $gap[0] === $gap[1] && ! $parts && '' === trim( substr( $old['body'], $gap[0], $intro - $gap[0] ) ) ) ) {
				$at = $to > $intro ? qtrad_readable_border( substr( $old['body'], $gap[0], $intro - $gap[0] ), substr( $old['body'], $intro, $to - $intro ), $put ) : null;
				if ( null !== $at ) {
					// Only the white space there is another one, as after a save in the visual tab.
					$was     = substr( $old['body'], $gap[0], $intro - $gap[0] );
					$rest    = substr( $old['body'], $intro, $to - $intro );
					$edits[] = array( $with[ $i ], $gap[0], $intro, rtrim( substr( $put, 0, $at ) ) . substr( $was, strlen( rtrim( $was ) ) ) );
					$put     = substr( $rest, 0, strlen( $rest ) - strlen( ltrim( $rest ) ) ) . ltrim( substr( $put, $at ) );
					$gap     = array( $intro, $to ) + $gap;
					$count   = count( $merge['changes']['post_content'] );
					if ( $put !== $rest && false === qtrad_readable_section_changes( $merge, $row, $lang, $text, $blocks, $old['body'], $parts, $map['left'], $gap, $put, $more ) ) {
						$stop[ $with[ $i ] ] = true;
					}
					$found[] = array( $with[ $i ], array_slice( $merge['changes']['post_content'], $count ) );
					continue;
				}
				// The short description and the text behind it are no longer told apart.
				$answer = qtrad_readable_ask( $merge, 'post_content', 'part', $lang, substr( $old['body'], $gap[0], $gap[1] - $gap[0] ), $put, array( 'post_excerpt', 'post_content', 'discard' ) );
				if ( '' === $answer || 'discard' === $answer ) {
					$stop[ $with[ $i ] ] = true;
					continue;
				}
				$edits[] = array( $with[ $i ], $gap[0], min( $intro, $to ), 'post_excerpt' === $answer ? $put : '' );
				$put     = 'post_content' === $answer ? $put : '';
				$gap     = array( $intro, max( $intro, $to ) ) + $gap;
				if ( '' === trim( $put ) && $gap[0] === $gap[1] ) {
					continue;
				}
				if ( '' !== trim( $put ) ) {
					// The blank line behind the short description is none of the content.
					$gap[0] += strspn( substr( $old['body'], $gap[0], $gap[1] - $gap[0] ), " \t\r\n" );
					$put     = ltrim( $put );
				}
			} else {
				$to     = min( $to, $intro );
				// The blank line below stays as it was.
				$was    = substr( $old['body'], $gap[0], $to - $gap[0] );
				$put    = $gap[0] === $gap[1] ? trim( $put ) : ( '' === trim( $put ) ? '' : rtrim( $put ) . substr( $was, strlen( rtrim( $was ) ) ) );
				$behind = $gap[0] > 0 && ! ctype_space( $old['body'][ $gap[0] - 1 ] );
				$put    = $gap[0] === $gap[1] ? ( $behind ? "\n\n" . $put : $put . "\n\n" ) : $put;
				$edits[] = array( $with[ $i ], $gap[0], $to, $put );
				continue;
			}
		} elseif ( $gap[0] === $gap[1] && $intro && $gap[0] <= $intro + 2 && ! $parts ) {
			$answer = qtrad_readable_ask( $merge, 'post_content', 'part', $lang, '', $put, array( 'post_excerpt', 'post_content', 'discard' ) );
			if ( 'post_excerpt' === $answer ) {
				$edits[] = array( $with[ $i ], $intro, $intro, "\n\n" . trim( $put ) );
			}
			if ( 'post_content' !== $answer ) {
				continue;
			}
		}
		$count = count( $merge['changes']['post_content'] );
		if ( false === qtrad_readable_section_changes( $merge, $row, $lang, $text, $blocks, $old['body'], $parts, $map['left'], $gap, $put, $more ) ) {
			$stop[ $with[ $i ] ] = true;
		}
		$found[] = array( $with[ $i ], array_slice( $merge['changes']['post_content'], $count ) );
	}
	if ( $stop ) {
		$merge['changes']['post_content'] = array_slice( $merge['changes']['post_content'], 0, $start );
		foreach ( $found as $one ) {
			$merge['changes']['post_content'] = array_merge( $merge['changes']['post_content'], isset( $stop[ $one[0] ] ) ? array() : $one[1] );
		}
	}
	$short = substr( $old['body'], 0, $intro );
	foreach ( array_reverse( $edits ) as $edit ) {
		$short = isset( $stop[ $edit[0] ] ) ? $short : substr_replace( $short, $edit[3], $edit[1], $edit[2] - $edit[1] );
	}
	if ( $intro && ( substr( $old['body'], 0, $intro ) !== $short || ! isset( $merge['texts']['post_excerpt'] ) ) ) {
		if ( ! isset( $merge['texts']['post_excerpt'] ) ) {
			qtrad_readable_ask( $merge, 'post_content', 'part', $lang, substr( $old['body'], 0, $intro ), $short, array( 'discard' ) );
			return;
		}
		$stored = qtrad_readable_text( qtrad_language_blocks( $merge['texts']['post_excerpt'] ), $lang )['text'];
		qtrad_readable_replace_text( $merge, 'post_excerpt', $lang, $stored, has_blocks( $stored ) ? $short : qtrad_readable_unwrap( trim( $short ) ) );
	}
}

/**
 * Where the text behind the short description begins in an edited text, if the words on both sides of
 * the border are the same as before.
 *
 * @return int|null Null when it is not certain.
 */
function qtrad_readable_border( $short, $rest, $new ) {
	$tight = array_map( function ( $text ) { return preg_replace( '~[ \t\r\n]+~', '', $text ); }, array( $short, $rest, $new ) );
	$near  = array( substr( $tight[0], -40 ), substr( $tight[1], 0, 40 ) );
	if ( strlen( $near[0] ) < 4 || strlen( $near[1] ) < 4 || 1 !== substr_count( $tight[2], $near[0] . $near[1] ) || 1 !== substr_count( $tight[0] . $tight[1], $near[0] . $near[1] ) ) {
		return qtrad_readable_border_line( $short, $rest, $new );
	}
	$count = strpos( $tight[2], $near[0] . $near[1] ) + strlen( $near[0] );
	for ( $at = 0; $count > 0; $at++ ) {
		$count -= false === strpos( " \t\r\n", $new[ $at ] ) ? 1 : 0;
	}
	// Not in the middle of a group or quote that is around both now.
	return qtrad_readable_is_balanced( substr( $new, 0, $at ) ) || ! qtrad_readable_is_balanced( $short ) ? $at : null;
}

/**
 * The same line by line, for words that were edited right beside the border.
 *
 * @return int|null Null when something came in at the border, or lines were joined or written anew there.
 */
function qtrad_readable_border_line( $short, $rest, $new ) {
	$tags  = '</?(?:h[1-6]|p|ul|ol|li|dl|dt|dd|table|thead|tbody|tfoot|tr|td|th|blockquote|div|pre|figure|figcaption|details|summary)\b[^<>]*>';
	$lines = function ( $text ) use ( $tags ) {
		$list = array();
		foreach ( preg_split( '~\n|(' . $tags . '|<!--.*?-->)~is', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_OFFSET_CAPTURE ) as $line ) {
			if ( '' !== trim( $line[0] ) ) {
				$list[] = array( trim( preg_replace( '~\s+~', ' ', $line[0] ) ), $line[1] + strspn( $line[0], " \t\r\n" ) );
			}
		}
		return $list;
	};
	$above = array_column( $lines( $short ), 0 );
	$below = array_column( $lines( $rest ), 0 );
	$now   = $lines( $new );
	$is    = array_column( $now, 0 );
	$was   = array_merge( $above, $below );
	$text  = function ( $line ) { return '<' !== $line[0]; };
	$size  = count( $above );
	$at    = $size;
	if ( ! $above || ! $below || ( count( $was ) !== count( $is ) && array_filter( array_intersect( $above, $below ), $text ) ) ) {
		return null;
	}
	foreach ( qtrad_readable_differences( $was, $is ) as $gap ) {
		if ( $gap[0] > $size ) {
			break;
		}
		if ( $gap[1] < $size ) {
			$at = $size + $gap[3] - $gap[1];
			continue;
		}
		if ( $gap[2] === $gap[3] && $gap[0] < $gap[1] && ( $gap[0] === $size || $gap[1] === $size ) && ! array_filter( array_intersect( array_slice( $was, $gap[0], $gap[1] - $gap[0] ), $is ), $text ) ) {
			// Only taken away, on one side of it, and not put somewhere else.
			$at = $gap[2];
			continue;
		}
		if ( $gap[1] - $gap[0] !== $gap[3] - $gap[2] ) {
			return null;
		}
		for ( $i = 0; $i < $gap[1] - $gap[0]; $i++ ) {
			$pair = array( $was[ $gap[0] + $i ], $is[ $gap[2] + $i ] );
			if ( $pair[0] !== $pair[1] && ( ! $text( $pair[0] ) || ! $text( $pair[1] ) || ! qtrad_readable_alike( $pair[0], $pair[1] ) ) ) {
				return null;
			}
		}
		$at = $gap[2] + $size - $gap[0];
	}
	$at = isset( $now[ $at ] ) ? $now[ $at ][1] : strlen( $new );
	$check = qtrad_readable_is_sound( $new ) ? 'qtrad_readable_is_sound' : 'qtrad_readable_is_balanced';
	return $check( substr( $new, 0, $at ) ) && $check( substr( $new, $at ) ) ? $at : null;
}

/**
 * The short description and the text behind it as two changes, where paragraphs came or went at their border.
 *
 * @param int $intro Where the short description ends.
 * @return array[] As qtrad_readable_gaps().
 */
function qtrad_readable_split_intro( $gaps, $old, $new, $intro ) {
	$all  = array_map( function ( $unit ) use ( $new ) { return trim( substr( $new, $unit[0], $unit[1] - $unit[0] ) ); }, qtrad_readable_units( $new ) );
	$list = array();
	foreach ( $gaps as $gap ) {
		$real  = function ( $unit ) { return is_array( $unit ) && $unit[0] < $unit[1]; };
		$was   = array_values( array_filter( $gap[4], $real ) );
		$is    = array_values( array_filter( $gap[5], $real ) );
		$mine  = count( array_filter( $was, function ( $unit ) use ( $intro ) { return $unit[0] < $intro; } ) );
		$rest  = array_slice( $was, $mine );
		$said  = function ( $body, $unit ) { return trim( substr( $body, $unit[0], $unit[1] - $unit[0] ) ); };
		// Paragraphs that are still like one of the short description, or one of the text, show where the border is.
		$low   = 0;
		$high  = count( $is );
		$known = true;
		$like  = function ( $one, $two, $share ) {
			$one = qtrad_readable_words( strtolower( qtrad_readable_plain( $one ) ) );
			$two = qtrad_readable_words( strtolower( qtrad_readable_plain( $two ) ) );
			// Bold now, or one half of it.
			return $one && $two && count( array_intersect_key( $one, $two ) ) >= $share * count( $two );
		};
		$seen  = 0;
		$pairs = array();
		foreach ( array( true, false ) as $sure ) {
			// Bold paragraphs only among those that no other one is like, and halves with all of their words.
			$left = array( array_column( $pairs, 0 ), array_column( $pairs, 1 ) );
			foreach ( $was as $n => $unit ) {
				foreach ( $is as $m => $one ) {
					$texts = array( $said( $old, $unit ), $said( $new, $one ) );
					if ( $sure ? $texts[0] === $texts[1] || qtrad_readable_alike( $texts[0], $texts[1] ) : ! in_array( $m, $left[1], true ) && $like( $texts[0], $texts[1], in_array( $n, $left[0], true ) ? 1 : 0.5 ) ) {
						$pairs[] = array( $n, $m );
					}
				}
			}
		}
		foreach ( $was as $n => $unit ) {
			$there = $n >= $mine && in_array( $said( $old, $unit ), $all, true );
			foreach ( $pairs as $pair ) {
				if ( $pair[0] === $n ) {
					$there = true;
					$seen |= $n < $mine ? 1 : 2;
					$low   = $n < $mine ? max( $low, $pair[1] + 1 ) : $low;
					$high  = $n < $mine ? $high : min( $high, $pair[1] );
				}
			}
			$known = $known && ( $there || $n < $mine );
		}
		$border = max( $low, min( $high, $mine ) );
		if ( $mine && ! $rest && count( $is ) > $mine && ! $seen ) {
			// Other paragraphs, and nothing tells which of them are the short description.
			$list[] = $gap + array( 'unclear' => true );
			continue;
		}
		if ( ! $mine || ! $is || ! $known || $low > $high || ( count( $is ) < $mine && count( $is ) === $high ) || ( count( $is ) === $border && ! $rest ) || '' !== trim( substr( $old, $gap[1], max( 0, $intro - $gap[1] ) ) ) ) {
			$list[] = $gap;
			continue;
		}
		$end    = $was[ $mine - 1 ][1];
		$to     = $border ? $is[ $border - 1 ][1] : $gap[2];
		$begin  = $rest ? $rest[0][0] : max( $gap[1], $intro + strspn( $old, " \t\r\n", $intro ) );
		$list[] = array( $gap[0], $end, $gap[2], $to, array_slice( $was, 0, $mine ), array_slice( $is, 0, $border ) );
		$list[] = array( $begin, max( $begin, $gap[1] ), isset( $is[ $border ] ) ? $is[ $border ][0] : $gap[3], $gap[3], $rest, array_slice( $is, $border ) );
	}
	return $list;
}

/** A Custom HTML block around text that was not in a block before. */
function qtrad_readable_unwrap( $text ) {
	return trim( preg_replace( '~<!--\s+wp:html\s+-->\s*(.*?)\s*<!--\s+/wp:html\s+-->~s', '$1', $text ) );
}

/**
 * Whether a paragraph stands somewhere else now, also with some of its words changed.
 *
 * @param array|null $stay What stands at the old place now, or null if these are the paragraphs of one place. Only their order counts then.
 */
function qtrad_readable_is_moved( $old, $new, $stay ) {
	$old  = array_values( $old );
	$new  = array_values( $new );
	$best = array();
	$like = function ( $one, $two ) {
		$words  = qtrad_readable_words( qtrad_readable_plain( $one ) );
		$others = qtrad_readable_words( qtrad_readable_plain( $two ) );
		return $one === $two ? 2 : count( array_intersect_key( $words, $others ) ) / max( 1, count( $words ), count( $others ) );
	};
	foreach ( $old as $i => $one ) {
		$found = array( 0, null );
		foreach ( $new as $j => $two ) {
			$common = $like( $one, $two );
			// At the same place first when several are as much alike.
			if ( $common >= 0.5 && ( $common > $found[0] || ( $common === $found[0] && $i === $j ) ) ) {
				$found = array( $common, $j );
			}
		}
		foreach ( null !== $found[1] && $stay ? $stay : array() as $two ) {
			// It is still there, perhaps edited, and the other one is only much alike.
			$found = $like( $one, $two ) >= $found[0] ? array( 0, null ) : $found;
		}
		if ( null !== $found[1] ) {
			$best[] = $found[1];
		}
	}
	if ( null !== $stay ) {
		return (bool) $best;
	}
	foreach ( $best as $i => $j ) {
		if ( $i && $j < $best[ $i - 1 ] ) {
			return true;
		}
	}
	return false;
}

/**
 * Whether words for all languages stand between two places of an accordion, in the text itself.
 *
 * @param int|null $put Where a paragraph is only put in. It goes beside the one it has moved over, so nothing beyond that counts.
 */
function qtrad_readable_moves_over( $text, $parts, $left, $one, $two, $put = null ) {
	$from = min( $one[1], $two[1] );
	$to   = max( $one[0], $two[0] );
	$last = null;
	foreach ( $parts as $part ) {
		$beyond = null !== $put && null !== $last && ( ( $from === $put && $last[0] < $put ) || ( $to === $put && $part[1] > $put ) );
		if ( null !== $last && ! $beyond && $part[0] >= $from && $last[1] <= $to && qtrad_readable_words( qtrad_readable_between( $text, $left, $last[3], $part[2] ) ) ) {
			return true;
		}
		$last = $part;
	}
	return false;
}

/**
 * One changed stretch of an accordion, given back to the parts of the original it shows.
 *
 * @param string[] $more Old and new text of the other stretches it exchanged paragraphs with, for the question.
 * @return bool|null False when it is not merged, so that those must not be either.
 */
function qtrad_readable_section_changes( &$merge, $row, $lang, $text, $blocks, $body, $parts, $left, $gap, $put, $more ) {
	$column = 'post_content';
	if ( ! $parts ) {
		// This language had no text of its own here, only a short description. Its text goes to the end.
		$answer = qtrad_readable_ask( $merge, $column, 'new', $lang, '', $put, array( $lang, 'discard' ) );
		if ( $lang === $answer ) {
			$merge['changes'][ $column ][] = qtrad_readable_change( $lang, PHP_INT_MAX, PHP_INT_MAX, "\n\n" . $put );
		}
		return;
	}
	if ( $gap[0] < $parts[0][0] && $gap[1] > $parts[0][0] && '' !== trim( $put ) && '' === trim( substr( $body, $gap[0], $parts[0][0] - $gap[0] ) ) ) {
		// The blank line below the title or the short description is none of the text.
		$gap[0] = $parts[0][0];
		$put    = ltrim( $put );
	}
	$touched = array();
	foreach ( $parts as $part ) {
		if ( $part[0] < $gap[1] && $part[1] > $gap[0] ) {
			$touched[] = $part;
		}
	}
	// Where text goes in: after the part before it, or before the first one.
	$place = function ( $at ) use ( $parts ) {
		$to = null;
		foreach ( $parts as $part ) {
			if ( $part[0] > $at ) {
				break;
			}
			$to = $part[4] && $at < $part[1] ? $part[2] + $at - $part[0] : $part[3];
		}
		return null === $to ? $parts[0][2] : $to;
	};
	if ( ! $touched ) {
		$first = $gap[0] <= $parts[0][0];
		if ( '' !== trim( $put ) ) {
			$at  = $first ? $parts[0][2] : $place( $gap[0] );
			foreach ( empty( $gap['before'] ) ? array() : array_reverse( $parts ) as $part ) {
				$at = $part[0] >= $gap[0] ? $part[2] : $at;
			}
			$put = $blocks ? trim( $put ) : trim( qtrad_readable_unwrap( $put ) );
			$merge['changes'][ $column ][] = qtrad_readable_change( $lang, $at, $at, qtrad_readable_apart( $text, $at, $put ) );
		}
		return;
	}
	$from    = $touched[0][4] ? $touched[0][2] + max( 0, $gap[0] - $touched[0][0] ) : $touched[0][2];
	$last    = $touched[ count( $touched ) - 1 ];
	$to      = $last[4] ? $last[3] - max( 0, $last[1] - $gap[1] ) : $last[3];
	$copied  = ! in_array( false, array_column( $touched, 4 ), true );
	$region  = array( 'region' => array( $from, $to ) );
	$changes = array();
	$words   = $copied ? qtrad_readable_word_changes( substr( $body, $gap[0], $gap[1] - $gap[0] ), $put ) : array();
	$gone    = '' === trim( $put );
	if ( $words ) {
		$gap_text = substr( $body, $gap[0], $gap[1] - $gap[0] );
		$first    = min( array_column( $words, 5 ) );
		$end      = max( array_column( $words, 6 ) );
		$whole    = qtrad_readable_whole_rows( $gap_text, $first, $end );
		$was      = substr( $gap_text, $whole[0], $whole[1] - $whole[0] );
		$is       = substr( $put, $whole[0], strlen( $put ) - ( strlen( $gap_text ) - $whole[1] ) - $whole[0] );
		if ( qtrad_readable_reordered( $was, $is ) || qtrad_readable_rows_moved( $was, $is ) ) {
			// Rows or items in another order, and not one word instead of another. Whole ones, so that each value stays with its own.
			$words = array( array( $whole[0], $whole[1], $is, $was, $is, $whole[0], $whole[1] ) );
		}
	}
	$list = array();
	foreach ( $words as $change ) {
		$was = substr( $body, $gap[0] + $change[0], $change[1] - $change[0] );
		if ( '' === trim( $was ) || trim( $was ) !== trim( $change[2] ) ) {
			$list[] = $change;
			continue;
		}
		// The same words with other white space around them: only that.
		$ends = function ( $text ) { return array( strlen( $text ) - strlen( ltrim( $text ) ), strlen( rtrim( $text ) ) ); };
		$old  = $ends( $was );
		$new  = $ends( $change[2] );
		foreach ( array( array( 0, $old[0], substr( $change[2], 0, $new[0] ) ), array( $old[1], strlen( $was ), (string) substr( $change[2], $new[1] ) ) ) as $end ) {
			if ( substr( $was, $end[0], $end[1] - $end[0] ) !== $end[2] ) {
				$list[] = array( $change[0] + $end[0], $change[0] + $end[1], $end[2], substr( $was, $end[0], $end[1] - $end[0] ), $end[2], $change[0] + $end[0], $change[0] + $end[1] );
			}
		}
	}
	$words = $list;
	foreach ( $words as $n => $change ) {
		foreach ( '' === trim( $change[2] ) && '' === trim( substr( $body, $gap[0] + $change[0], $change[1] - $change[0] ) ) ? $parts : array() as $i => $part ) {
			$next = isset( $parts[ $i + 1 ] ) ? $parts[ $i + 1 ] : null;
			if ( $next && '' !== trim( substr( $text, $part[3], max( 0, $next[2] - $part[3] ) ) ) && '' === trim( substr( $body, min( $part[1], $gap[0] + $change[0] ), max( $next[0], $gap[0] + $change[1] ) - min( $part[1], $gap[0] + $change[0] ) ) ) && $gap[0] + $change[0] <= $next[0] + strspn( $body, " \t\r\n", $next[0] ) && $gap[0] + $change[1] >= $part[0] + strlen( rtrim( substr( $body, $part[0], $part[1] - $part[0] ) ) ) ) {
				// Only a blank line between two parts, and in the original something for all languages stands there: it is not that blank line.
				unset( $words[ $n ] );
				break;
			}
		}
	}
	foreach ( $words as $change ) {
		// One change over two parts would join what does not stand together in the original.
		$over   = array_filter( $touched, function ( $part ) use ( $gap, $change ) { return $part[0] < $gap[0] + $change[1] && $part[1] > $gap[0] + $change[0]; } );
		$whole  = '' === $change[2];
		foreach ( $over as $part ) {
			// Of each part all or nothing, apart from blank lines.
			$first = max( $part[0], $gap[0] + $change[0] );
			$end   = min( $part[1], $gap[0] + $change[1] );
			$whole = $whole && ( '' === trim( substr( $body, $first, $end - $first ) ) || '' === trim( substr( $body, $part[0], $first - $part[0] ) . substr( $body, $end, $part[1] - $end ) ) );
		}
		$copied = $copied && ( count( $over ) < 2 || $whole );
		$gone   = $gone || ( count( $over ) > 1 && $whole );
	}
	if ( $copied ) {
		// The whole words of a change, in the text of the language.
		$wide = function ( $part, $change ) use ( $gap ) {
			$from = max( $part[0], $gap[0] + $change[5] );
			$to   = min( $part[1], $gap[0] + $change[6] );
			return $from < $to ? array( 'wide' => array( $part[2] + $from - $part[0], $part[2] + $to - $part[0] ) ) : array();
		};
		foreach ( $words as $change ) {
			$start = $gap[0] + $change[0];
			$end   = $gap[0] + $change[1];
			$first = true;
			foreach ( $start === $end ? array() : $touched as $part ) {
				if ( $part[0] < $end && $part[1] > $start && ! ( '' === $change[2] && ( $part[0] > $start || $part[1] < $end ) && '' === trim( substr( $body, max( $start, $part[0] ), min( $end, $part[1] ) - max( $start, $part[0] ) ) ) ) ) {
					// Taken out over two parts, but not a blank line at the end of one: something else can stand behind it in the original.
					$changes[] = qtrad_readable_change( $lang, $part[2] + max( 0, $start - $part[0] ), $part[3] - max( 0, $part[1] - $end ), $first ? $change[2] : '', $region + $wide( $part, $change ) );
					$first     = false;
				}
			}
			if ( $first && '' !== $change[2] ) {
				$whole     = array();
				foreach ( $touched as $part ) {
					$whole += $wide( $part, $change );
				}
				$at    = $place( $start );
				$after = substr( $text, $at );
				$next  = array( ltrim( substr( $body, $start ) ), ltrim( $after ) );
				if ( ! $blocks && $start === $end && preg_match( '~(?:^|>)\s*$~D', substr( $body, 0, $start ) ) && preg_match( '~\S[ \t]*$~D', $change[2] ) && ! preg_match( '~>\s*$~D', $change[2] ) && ! preg_match( '~^\s*(?:\n\s*\n|$|</?(?:h[1-6]|ul|ol|dl|table|blockquote|div|p|figure|pre)\b)~iD', $after ) && preg_match( '~^\s*\n~', $after ) && substr( $next[0], 0, 20 ) !== substr( $next[1], 0, 20 ) ) {
					// The accordion does not show what stands behind it for all languages: that is another paragraph.
					$change[2] .= "\n";
				}
				$changes[] = qtrad_readable_change( $lang, $at, $at, $change[2], $region + $whole );
			}
		}
		$sorted = $changes;
		usort( $sorted, function ( $one, $two ) { return $two['from'] - $one['from']; } );
		// Parts side by side are one: an element can begin in one and end in the next, unless something the accordion does not show stands between them.
		$runs = array();
		foreach ( $touched as $part ) {
			$last = count( $runs ) - 1;
			if ( $last >= 0 && '' === trim( substr( $text, $runs[ $last ][1], max( 0, $part[2] - $runs[ $last ][1] ) ) ) ) {
				$runs[ $last ][1] = $part[3];
			} else {
				$runs[] = array( $part[2], $part[3] );
			}
		}
		foreach ( count( $runs ) > 1 && $sorted ? $runs : array() as $n => $part ) {
			$old   = substr( $text, $part[0], $part[1] - $part[0] );
			$then  = $old;
			$rest  = $old;
			$sides = array( '', '' );
			$known = qtrad_readable_is_sound( $old );
			$carry = $n ? $carry : '';
			if ( ! $known || null === $carry ) {
				// A piece of a list or the like: whether a tag beside it is closed cannot be told from the piece.
				$carry = $known ? '' : null;
				continue;
			}
			foreach ( $sorted as $change ) {
				$put_in = $change['from'] === $change['to'];
				if ( $put_in && $change['from'] === $part[1] ) {
					$sides[1] = $change['text'] . $sides[1];
				} elseif ( $put_in && ( $change['from'] === $part[0] || ( $n && $change['from'] === $runs[ $n - 1 ][1] ) ) ) {
					$sides[0] = $change['text'] . $sides[0];
				} elseif ( $change['from'] >= $part[0] && $change['to'] <= $part[1] ) {
					$then = substr_replace( $then, $change['text'], $change['from'] - $part[0], $change['to'] - $change['from'] );
					$rest = substr_replace( $rest, '', $change['from'] - $part[0], $change['to'] - $change['from'] );
				}
			}
			$sides[0] = $carry . $sides[0];
			$carry    = '';
			if ( ! preg_match( '~[\p{L}\p{N}]~u', $rest ) && preg_match( '~[\p{L}\p{N}]~u', $old ) ) {
				// All its words are gone, and what stands there instead belongs to the next part.
				$carry = $sides[0] . $then;
				continue;
			}
			// What goes in between two parts can belong to either of them.
			$sound = qtrad_readable_is_sound( $then ) || qtrad_readable_is_sound( $sides[0] . $then ) || qtrad_readable_is_sound( $then . $sides[1] ) || qtrad_readable_is_sound( $sides[0] . $then . $sides[1] );
			if ( ! $sound ) {
				// A heading that would begin in one part and end in the next, around what stands between them.
				$copied  = false;
				$changes = array();
				break;
			}
		}
	}
	if ( ! $copied ) {
		if ( ! $blocks && false !== strpos( $put, '<!-- wp:html' ) ) {
			$put = qtrad_readable_unwrap( $put );
		}
		foreach ( $left as $range ) {
			foreach ( $touched as $part ) {
				if ( ! $part[4] && $range[0] >= $part[2] && $range[1] <= $part[3] ) {
					// The place of what was left out is not known any more. It goes to the end of this part.
					$put = rtrim( $put ) . "\n\n" . trim( substr( $text, $range[0], $range[1] - $range[0] ) );
				}
			}
		}
		$ranges = array();
		$rest   = $text;
		foreach ( $touched as $part ) {
			$ranges[] = array( max( $from, $part[2] ), min( $to, $part[3] ) );
		}
		foreach ( array_reverse( $ranges ) as $range ) {
			$rest = substr_replace( $rest, '', $range[0], $range[1] - $range[0] );
		}
		for ( $i = 1; $i < count( $ranges ) && '' !== trim( $put ); $i++ ) {
			if ( '' !== trim( qtrad_readable_between( $text, $left, $ranges[ $i - 1 ][1], $ranges[ $i ][0] ) ) ) {
				// Something that is for all languages stands between the parts that were written anew.
				if ( $lang !== qtrad_readable_ask( $merge, $column, 'order', $lang, substr( $body, $gap[0], $gap[1] - $gap[0] ) . $more[0], $put . $more[1], array( $lang, 'discard' ) ) ) {
					return false;
				}
				break;
			}
		}
		if ( '' !== trim( $put ) && ( count( $ranges ) > 1 || preg_match( '~\n\s*$~D', substr( $text, $from, $to - $from ) ) ) ) {
			// The blank lines around these parts went with them.
			$put = qtrad_readable_apart( $rest, $ranges[0][0], $put );
		}
		foreach ( $ranges as $i => $range ) {
			$changes[] = qtrad_readable_change( $lang, $range[0], $range[1], 0 === $i ? $put : '', $region );
		}
	}
	$merge['changes'][ $column ] = array_merge( $merge['changes'][ $column ], $changes );
	if ( $gone || ! $copied ) {
		// What was left out here is still there, but what stood before it is gone.
		$rest = array();
		foreach ( $left as $range ) {
			if ( $range[0] >= $from && $range[0] <= $to + strspn( $text, " \t\r\n", $to ) ) {
				$rest[] = substr( $text, $range[0], $range[1] - $range[0] );
			}
		}
		$again = array_filter( qtrad_readable_units( substr( $body, $gap[0], $gap[1] - $gap[0] ) ), function ( $unit ) use ( $body, $gap, $more ) {
			$gone = trim( substr( $body, $gap[0] + $unit[0], $unit[1] - $unit[0] ) );
			return '' !== $gone && false === strpos( $more[1], $gone );
		} );
		if ( $rest && $again ) {
			// Not for a paragraph that only stands somewhere else now.
			qtrad_readable_ask( $merge, $column, 'left', $lang, substr( $body, $gap[0], $gap[1] - $gap[0] ), implode( "\n\n", $rest ), array( 'discard' ) );
		}
	}
}

/** A stretch of a text without what was left out of the accordion there. */
function qtrad_readable_between( $text, $left, $from, $to ) {
	foreach ( array_reverse( $left ) as $range ) {
		if ( $range[0] >= $from && $range[1] <= $to ) {
			$text = substr_replace( $text, str_repeat( ' ', $range[1] - $range[0] ), $range[0], $range[1] - $range[0] );
		}
	}
	return substr( $text, $from, max( 0, $to - $from ) );
}

/**
 * A post with accordions but no original, a copy for example: made from what the accordions hold.
 *
 * @return array As qtrad_readable_merge().
 */
function qtrad_readable_rebuild( $merge, $rows, $current ) {
	$column = 'post_content';
	$parsed = qtrad_readable_parse( $current[ $column ] );
	$stay   = function () use ( &$merge, $current ) { return array( 'fields' => $current, 'questions' => $merge['questions'] ); };
	$copy   = '' === $rows[ $column ]['original'] ? '' : qtrad_readable_moved_site( $rows[ $column ], $current[ $column ] )['original'];
	if ( qtrad_has_lang_tags( $current[ $column ] ) ) {
		$before = '' === $copy ? null : qtrad_readable_parse( $copy );
		$has    = array_filter( qtrad_readable_languages( $current[ $column ] ) );
		foreach ( $before ? $before['sections'] : array() as $section ) {
			$lang = qtrad_readable_section_language( $section, array() );
			if ( '' !== $lang && ! isset( $has[ $lang ] ) && '' !== $section['body'] ) {
				// Shown before it goes with the copy.
				qtrad_readable_ask( $merge, $column, 'removed', $lang, trim( $section['title'] . "\n\n" . $section['body'] ), '', array( 'remove' ) );
			}
		}
		return $stay();
	}
	if ( null === $parsed ) {
		// With the text from before, which can have a language that this one has not.
		qtrad_readable_ask( $merge, $column, 'markup', '', $copy === $current[ $column ] ? '' : $copy, $current[ $column ], array( 'discard' ) );
		return $stay();
	}
	qtrad_readable_ask_around( $merge, $parsed, $parsed['label'] );
	$found = array();
	foreach ( $parsed['sections'] as $section ) {
		$lang              = qtrad_readable_section_language( $section, array() );
		$found[ $lang ][] = '' === $lang ? qtrad_readable_own_details( $section, qtrad_config( 'language_name' ) ) : $section;
	}
	// An accordion removed since the copy was made.
	$row  = $rows[ $column ];
	$old  = '' === $copy ? null : qtrad_readable_parse( $copy );
	$said = function ( $list ) { return implode( "\n\n", array_map( function ( $section ) { return trim( $section['title'] . "\n\n" . $section['body'] ); }, $list ) ); };
	$gone = array();
	foreach ( $old ? $old['sections'] : array() as $section ) {
		$lang = qtrad_readable_section_language( $section, array() );
		if ( '' !== $lang && ! isset( $found[ $lang ] ) ) {
			$gone[ $lang ][] = $section;
		}
	}
	$enabled = array_values( array_unique( array_merge( qtrad_readable_site_languages(), array_filter( array_keys( $found + $gone ) ) ) ) );
	$free    = array_diff( $enabled, array_keys( $found + $gone ) );
	$main    = '' === $parsed['language'] && $old ? $old['language'] : $parsed['language'];
	$same    = '' === $parsed['language'] && $old ? $old : $parsed;
	// An accordion of the language on top is right when it only has the short description.
	$both    = '' !== $main && '' !== $same['excerpt'] && $same['excerpt'] !== $main;
	if ( '' === $main || ( ! $both && ( isset( $found[ $main ] ) || isset( $gone[ $main ] ) ) ) ) {
		// Not known any more. Only certain when all languages but the default one have an accordion.
		$main = array_values( $free ) === array( qtrad_readable_site_languages()[0] ) ? reset( $free ) : '';
	}
	if ( '' === $main ) {
		$main = qtrad_readable_ask( $merge, $column, 'main', '', '', $parsed['main'], array_merge( array_values( $free ? $free : array_diff( array_keys( qtrad_config( 'locale' ) ), array_keys( $found + $gone ) ) ), array( 'discard' ) ) );
		if ( '' === $main || 'discard' === $main ) {
			foreach ( 'discard' === $main ? $gone : array() as $lang => $list ) {
				// The post stays as it is, so nothing can bring this back. It is shown before it goes.
				qtrad_readable_ask( $merge, $column, 'removed', $lang, $said( $list ), '', array( 'remove' ) );
			}
			return $stay();
		}
	}
	foreach ( $gone as $lang => $list ) {
		if ( 'remove' !== qtrad_readable_ask( $merge, $column, 'removed', $lang, $said( $list ), '', array( 'keep', 'remove', 'discard' ) ) ) {
			$found[ $lang ] = $list;
		}
	}
	$shorts = array( ( '' === $same['excerpt'] ? $main : $same['excerpt'] ) => isset( $current['post_excerpt'] ) ? $current['post_excerpt'] : '' );
	$apart  = isset( $current['post_excerpt'] ) && ! qtrad_has_lang_tags( $current['post_excerpt'] );
	$texts  = array( $main => rtrim( $parsed['main'] ) );
	$titles = array( ( '' === $same['title'] ? $main : $same['title'] ) => isset( $current['post_title'] ) ? $current['post_title'] : '' );
	$bodies = array();
	// First those that are certain, so that nothing takes the place of their titles.
	uasort( $found, function ( $one, $two ) { return count( $one ) - count( $two ); } );
	if ( isset( $found[''] ) ) {
		$found += array( '' => array() );
		$last   = $found[''];
		unset( $found[''] );
		$found[''] = $last;
	}
	foreach ( $found as $lang => $list ) {
		foreach ( $list as $section ) {
			$to = $lang;
			if ( '' === $lang || count( $list ) > 1 ) {
				$to = qtrad_readable_ask( $merge, $column, '' === $lang ? 'unknown' : 'twice', $lang, '', trim( (string) $section['title'] . "\n\n" . $section['body'] ), array_merge( $enabled, array( 'discard' ) ) );
			}
			if ( '' === $to || 'discard' === $to ) {
				continue;
			}
			$body  = $section['body'];
			$units = $apart && $section['short'] ? array_values( array_filter( qtrad_readable_units( $body ), function ( $unit ) use ( $body ) { return '' !== trim( substr( $body, $unit[0], $unit[1] - $unit[0] ) ); } ) ) : array();
			if ( $units && ! isset( $shorts[ $to ] ) ) {
				$size  = min( $section['short'], count( $units ) );
				$other = max( 0, min( count( $units ), $section['short'] + count( $units ) - $section['units'] ) );
				if ( $other !== $size ) {
					// Paragraphs have come or gone since: these could be the short description or the text.
					$first  = $units[ min( $size, $other ) ][0];
					$answer = qtrad_readable_ask( $merge, $column, 'part', $lang, '', trim( substr( $body, $first, $units[ max( $size, $other ) - 1 ][1] - $first ) ), array( 'post_excerpt', 'post_content' ) );
					$size   = 'post_excerpt' === $answer ? max( $size, $other ) : ( '' === $answer ? $size : min( $size, $other ) );
				}
				$end = $size ? $units[ $size - 1 ][1] : 0;
				if ( $end ) {
					$shorts[ $to ] = qtrad_readable_unwrap( substr( $body, 0, $end ) );
				}
				$body = trim( substr( $body, $end ) );
			}
			$bodies[ $lang ] = $body;
			$body            = preg_match( '~<!--\s+wp:(?!html\s+-->)~', $body ) ? $body : qtrad_readable_unwrap( $body );
			if ( null !== $section['title'] && isset( $titles[ $to ] ) && qtrad_readable_title( $titles[ $to ] ) !== $section['title'] ) {
				if ( $to !== $lang || count( $list ) > 1 ) {
					// A second title for this language, which the question has shown.
					$body = trim( qtrad_readable_stored_title( $section['title'] ) . "\n\n" . $body );
				} else {
					qtrad_readable_ask( $merge, $column, 'title', $lang, $titles[ $to ], $section['title'], array( 'discard' ) );
				}
			}
			$texts[ $to ] = isset( $texts[ $to ] ) && '' !== $texts[ $to ] ? $texts[ $to ] . ( '' === $body ? '' : "\n\n" . $body ) : $body;
			if ( null !== $section['title'] && ! isset( $titles[ $to ] ) ) {
				$titles[ $to ] = qtrad_readable_stored_title( $section['title'] );
			}
		}
	}
	$count = function ( $text ) { return count( array_filter( qtrad_readable_units( $text ), function ( $unit ) { return '' !== trim( $unit[2] ); } ) ); };
	$only = function ( $text ) {
		preg_match_all( '~\ssrc\s*=\s*(?:"[^"]+"|\'[^\']+\')|<!--\s+wp:[^>]*/-->|\[[a-z][^\]\n]*\]~i', $text, $match );
		return $match[0];
	};
	$shared_text = $bodies && '' === implode( '', $bodies ) && 1 === count( array_filter( $texts, 'strlen' ) );
	foreach ( $shared_text ? array() : $found as $lang => $list ) {
		if ( '' !== $lang && $lang !== $main && 1 === count( $list ) && ( $count( $bodies[ $lang ] ) < $count( $parsed['main'] ) || array_diff( $only( $parsed['main'] ), $only( $bodies[ $lang ] ) ) ) ) {
			// Shared pictures, forms or paragraphs are only on top. Nobody can tell them from a text that was not translated.
			qtrad_readable_ask( $merge, $column, 'less', $lang, $parsed['main'], $list[0]['body'], array( 'discard' ) );
		}
	}
	$shared = '';
	$adds   = array();
	foreach ( $parsed['loose'] as $loose ) {
		$to = qtrad_readable_ask( $merge, $column, 'loose', '', '', trim( $loose ), array_merge( $enabled, array( 'all', 'discard' ) ) );
		if ( 'all' === $to ) {
			$shared .= "\n\n" . trim( $loose );
		} elseif ( $shared_text && '' !== $to && 'discard' !== $to ) {
			$adds[] = qtrad_readable_change( $to, PHP_INT_MAX, PHP_INT_MAX, "\n\n" . trim( $loose ) );
		} elseif ( '' !== $to && 'discard' !== $to ) {
			$texts[ $to ] = ( isset( $texts[ $to ] ) ? $texts[ $to ] . "\n\n" : '' ) . trim( $loose );
		}
	}
	$marks  = qtrad_readable_markers( '' );
	$join   = function ( $texts ) use ( $marks ) {
		$out = '';
		foreach ( $texts as $lang => $text ) {
			$out .= '' === trim( $text ) ? '' : sprintf( $marks[0], $lang ) . $text . ( '<' === $marks[0][0] ? $marks[1] : '' );
		}
		return $out . ( '' !== $out && '<' !== $marks[0][0] ? $marks[1] : '' );
	};
	// Only the short description and the title are translated: the text is for all.
	$fields = array( $column => $shared_text ? qtrad_readable_apply( $texts[ $main ] . $shared, $adds, $main ) : $join( $texts ) . $shared );
	if ( null === $fields[ $column ] ) {
		qtrad_readable_ask( $merge, $column, 'markup', '', '', $current[ $column ], array( 'discard' ) );
		return $stay();
	}
	if ( $apart && count( $shorts ) > 1 ) {
		$fields['post_excerpt'] = $join( $shorts );
	}
	foreach ( isset( $current['post_title'] ) ? array() : array_filter( $titles, 'strlen' ) as $lang => $title ) {
		// The copy of the title is damaged. This is all there is of it.
		qtrad_readable_ask( $merge, $column, 'title', $lang, $title, $title, array( 'discard' ) );
	}
	if ( isset( $current['post_title'] ) ) {
		$fields['post_title'] = count( $titles ) > 1 && ! qtrad_has_lang_tags( $current['post_title'] ) ? $join( $titles ) : $current['post_title'];
	}
	foreach ( $fields as $field => $value ) {
		$back = qtrad_language_blocks( $value );
		foreach ( $value === $current[ $field ] ? array() : ( $column === $field ? ( $adds ? array() : $texts ) : ( 'post_title' === $field ? $titles : $shorts ) ) as $lang => $text ) {
			if ( '' !== trim( $text ) && qtrad_readable_text( $back, $lang )['text'] !== $text . ( $column === $field ? $shared : '' ) ) {
				qtrad_readable_ask( $merge, $column, 'markup', '', '', $current[ $column ], array( 'discard' ) );
				return $stay();
			}
		}
	}
	return array( 'fields' => $fields + $current, 'questions' => $merge['questions'] );
}

/* Putting changes into the original. */

/**
 * The stored text as a list of its parts and markers.
 *
 * @return array[] marker: the marker, or an empty string; lang: language, empty for shared parts; text.
 */
function qtrad_readable_items( $value ) {
	$items = array();
	$lang  = '';
	foreach ( '' === $value ? array() : qtrad_language_blocks( $value ) as $block ) {
		if ( preg_match( '/^(?:<!--:|\[:|\{:)([a-z]{2,3})?(?:-->|\]|\})$/iD', $block, $match ) ) {
			$lang    = isset( $match[1] ) ? strtolower( $match[1] ) : '';
			$items[] = array( 'marker' => $block, 'lang' => $lang, 'text' => '' );
		} else {
			$items[] = array( 'marker' => '', 'lang' => $lang, 'text' => $block );
		}
	}
	return $items;
}

/** @return bool[] By language: whether it has text of its own. */
function qtrad_readable_languages( $value ) {
	$found = array();
	foreach ( qtrad_readable_items( $value ) as $item ) {
		if ( '' !== $item['lang'] ) {
			$found[ $item['lang'] ] = ! empty( $found[ $item['lang'] ] ) || '' !== trim( $item['text'] );
		}
	}
	return $found;
}

/**
 * Apply changes to a stored text. What they do not touch keeps its bytes, markers included.
 *
 * @param array[] $changes From qtrad_readable_change().
 * @param string  $main    Language on top, which gets a text without markers once another language is added to it.
 * @return string|null Null if a language would not read back as intended.
 */
function qtrad_readable_apply( $original, $changes, $main = '' ) {
	if ( ! $changes ) {
		return $original;
	}
	if ( '' !== $main && '' !== trim( $original ) && ! qtrad_has_lang_tags( $original ) ) {
		$own = array_values( array_filter( $changes, function ( $change ) { return ! $change['all']; } ) );
		if ( $own ) {
			$shared = qtrad_readable_apply( $original, array_values( array_filter( $changes, function ( $change ) { return $change['all']; } ) ) );
			$marks  = qtrad_readable_markers( $original );
			$part   = array_filter( $own, function ( $change ) use ( $original ) { return $change['from'] > 0 || $change['to'] < strlen( rtrim( $original ) ); } );
			if ( null !== $shared && $part ) {
				// A part of a text that all languages show. The others keep it as it is.
				$text = '';
				foreach ( array_unique( array_merge( array( $main ), qtrad_readable_site_languages(), array_column( $own, 'lang' ) ) ) as $lang ) {
					$text .= sprintf( $marks[0], $lang ) . $shared . ( '<' === $marks[0][0] ? $marks[1] : '' );
				}
				return qtrad_readable_apply( $text . ( '<' === $marks[0][0] ? '' : $marks[1] ), $own );
			}
			return null === $shared ? null : qtrad_readable_apply( sprintf( $marks[0], $main ) . $shared . $marks[1], $own );
		}
	}
	$items = qtrad_readable_items( $original );
	$found = array_filter( qtrad_readable_languages( $original ) );
	// Positions count the bytes of all parts, of whatever language, without markers.
	$total = 0;
	foreach ( $items as $i => $item ) {
		$items[ $i ]['at'] = $total;
		$total            += strlen( $item['text'] );
	}

	list( $changes, $conflicts ) = qtrad_readable_conflicts( $items, array_values( $changes ), $total );

	$removed = array();
	$added   = array();
	$regions = array();
	foreach ( $changes as $n => $change ) {
		$reader = $change['by'];
		$owner  = $change['all'] ? '' : $change['lang'];
		$list   = qtrad_readable_ranges( $items, $reader, $change['from'], $change['to'] );
		$spot   = $list ? array( $list[0][0], $list[0][2] ) : qtrad_readable_place( $items, $reader, $change['from'], $total );
		// Below everything is below what only others have there too.
		$spot   = $change['all'] && PHP_INT_MAX === $change['from'] ? array( $total, -1 ) : $spot;
		$shared = ! $list && $spot[1] >= 0 && '' === $items[ $spot[1] ]['lang'] && $change['region'];
		foreach ( $list as $range ) {
			$shared    = $shared || '' === $items[ $range[2] ]['lang'];
			$removed[] = array( 'from' => $range[0], 'to' => $range[1], 'lang' => $owner, 'n' => $n, 'all' => $change['all'], 'except' => array() );
		}
		if ( ! empty( $change['everything'] ) && $list ) {
			// Including the translations of what it says.
			foreach ( qtrad_readable_slots( $items, $reader, $list ) as $slot ) {
				$removed[] = array( 'from' => $slot[0], 'to' => $slot[1], 'lang' => '*', 'n' => $n, 'all' => true, 'except' => array() );
			}
		}
		foreach ( $change['all'] && $list && ! empty( $change['everything'] ) && '' === trim( $change['text'] ) ? $found : array() as $lang => $yes ) {
			// Is there still something between the texts before and behind it? The blank line can have been a part of it.
			$first = $list[0][0];
			$last  = $list[ count( $list ) - 1 ][1];
			$gone  = '';
			$sides = array( '', '' );
			$slots = qtrad_readable_slots( $items, $reader, $list );
			foreach ( $lang === $reader ? array() : $items as $i => $item ) {
				if ( '' !== $item['lang'] && $item['lang'] !== (string) $lang ) {
					continue;
				}
				if ( array_filter( $slots, function ( $slot ) use ( $i ) { return $i >= $slot[2] && $i <= $slot[3]; } ) && '' !== $item['lang'] ) {
					continue;
				}
				$cut = array( max( 0, min( strlen( $item['text'] ), $first - $item['at'] ) ), max( 0, min( strlen( $item['text'] ), $last - $item['at'] ) ) );
				if ( '' !== $item['lang'] ) {
					// A text of its own stays, although the one on top is gone.
					$cut = $item['at'] < $last ? array( strlen( $item['text'] ), strlen( $item['text'] ) ) : array( 0, 0 );
				}
				$sides[0] = substr( $sides[0] . substr( $item['text'], 0, $cut[0] ), -200 );
				$gone    .= substr( $item['text'], $cut[0], $cut[1] - $cut[0] );
				$sides[1] = strlen( $sides[1] ) > 200 ? $sides[1] : $sides[1] . substr( $item['text'], $cut[1] );
			}
			if ( preg_match( '~\n\s*\n~', $gone ) && preg_match( '~\S$~D', $sides[0] ) && ! preg_match( '~<(?!img\b|/|!)[^<>]*>$~Di', $sides[0] ) && preg_match( '~^(?!</)\S~', $sides[1] ) ) {
				$added[] = array( 'at' => $last, 'item' => $list[ count( $list ) - 1 ][2], 'lang' => (string) $lang, 'text' => "\n\n", 'not' => array(), 'n' => $n, 'new' => 'text' );
			}
		}
		if ( '' !== $change['text'] ) {
			$new = array( 'at' => $spot[0], 'item' => $spot[1], 'lang' => $owner, 'text' => $change['text'], 'not' => array(), 'n' => $n, 'new' => $change['region'] ? 'region' : 'text' );
			if ( '' === $owner && $spot[1] >= 0 && '' !== $items[ $spot[1] ]['lang'] ) {
				// For all languages, but next to text of one: before or after what the others have in its place.
				$item  = $items[ $spot[1] ];
				$start = $spot[0] === $item['at'];
				$end   = $spot[0] === $item['at'] + strlen( $item['text'] );
				$other = $spot[1];
				for ( $i = $other; isset( $items[ $i ] ) && ( '' !== $items[ $i ]['lang'] || '' === $items[ $i ]['text'] ); $start && ! $end ? $i-- : $i++ ) {
					$other = '' === $items[ $i ]['text'] ? $other : $i;
				}
				$at = $items[ $other ]['at'] + ( $start && ! $end ? 0 : strlen( $items[ $other ]['text'] ) );
				if ( $start || $end ) {
					$added[] = array( 'at' => $at, 'item' => $other ) + $new;
				} else {
					$added[] = array( 'lang' => $item['lang'] ) + $new;
					foreach ( array_diff_key( $found, array( $item['lang'] => true ) ) as $lang => $yes ) {
						$space = '';
						$place = null;
						// Behind what it replaces there, also when that goes on in the text after it.
						$end   = $spot[0];
						foreach ( $list as $range ) {
							$end = $range[2] === $spot[1] ? $range[1] : $end;
						}
						foreach ( qtrad_readable_slots_around( $items, $spot[1] ) as $i ) {
							$same  = $items[ $i ]['lang'] === (string) $lang && '' !== trim( $items[ $i ]['text'] ) ? qtrad_readable_same_paragraph( $item['text'], $end - $item['at'], $items[ $i ]['text'] ) : null;
							$place = null !== $same ? array( $i, $items[ $i ]['at'] + $same ) : $place;
						}
						if ( $place ) {
							// Between the same two paragraphs as on top.
							$put = rtrim( ltrim( $new['text'] ) );
							$gap = has_blocks( $item['text'] ) || ! preg_match( '~>$~D', $put ) || preg_match( '~<img\b[^>]*>$~Di', $put ) ? "\n\n" : ( preg_match( '~\n~', $item['text'] ) ? "\n" : '' );
							$added[] = array( 'at' => $place[1], 'item' => $place[0], 'lang' => $lang, 'text' => '' === $put ? '' : $put . $gap ) + $new;
							continue;
						}
						$line = $list ? null : qtrad_readable_same_line( $items, $spot[1], $spot[0] - $item['at'], (string) $lang, $new['text'] );
						if ( $line ) {
							$added[] = array( 'at' => $line[1], 'item' => $line[0], 'lang' => $lang ) + $new;
							continue;
						}
						$lines = preg_match( '~\n\s*\n\s*$~D', substr( $item['text'], 0, $spot[0] - $item['at'] ) );
						for ( $i = $other; ( $lines || ! empty( $change['everything'] ) ) && isset( $items[ $i ] ) && ( '' !== $items[ $i ]['lang'] || '' === $items[ $i ]['text'] ); $i-- ) {
							if ( $items[ $i ]['lang'] === $lang && '' !== $items[ $i ]['text'] ) {
								// It comes behind a text that ends with this, and not with what is in front of it in the language on top.
								$space = preg_match( '~\S$~D', $items[ $i ]['text'] ) && preg_match( '~^\S~', $new['text'] ) ? ( preg_match( '~\n\s*$~D', substr( $item['text'], 0, $spot[0] - $item['at'] ) ) ? "\n\n" : ' ' ) : '';
								break;
							}
						}
						$added[] = array( 'at' => $at, 'item' => $other, 'lang' => $lang, 'text' => $space . $new['text'] ) + $new;
					}
				}
			} else {
				$added[] = $new;
			}
		}
		if ( ! $change['all'] && $shared ) {
			$span = $change['region'] ? qtrad_readable_ranges( $items, $reader, $change['region'][0], $change['region'][1] ) : $list;
			$span = $span ? $span : $list;
			if ( $span ) {
				$regions[] = array( min( $span[0][0], $spot[0] ), max( $span[ count( $span ) - 1 ][1], $list ? $list[ count( $list ) - 1 ][1] : $spot[0] ) );
			}
		}
	}
	$added     = qtrad_readable_moved_texts( $items, $changes, $added, $found, $conflicts );
	$added     = qtrad_readable_beside_new( $items, $changes, $added );
	$by_change = array();
	$texts     = array();
	foreach ( $removed as $r => $range ) {
		$by_change[ $range['n'] ][] = $r;
	}
	foreach ( $added as $a => $text ) {
		$texts[ $text['n'] ][] = $a;
	}
	// Changed for all languages in the main text, and by one language in its accordion: that language keeps its own change.
	foreach ( $conflicts as $conflict ) {
		foreach ( $conflict['shared'] as $n => $yes ) {
			foreach ( isset( $by_change[ $n ] ) ? $by_change[ $n ] : array() as $r ) {
				$removed[ $r ]['except'] += in_array( $removed[ $r ]['lang'], array( '', '*' ), true ) ? array( $conflict['lang'] => true ) : array();
			}
			foreach ( isset( $texts[ $n ] ) ? $texts[ $n ] : array() as $a ) {
				$added[ $a ]['not'][ $conflict['lang'] ] = true;
				if ( (string) $added[ $a ]['lang'] === (string) $conflict['lang'] && $changes[ $n ]['all'] ) {
					// Its own copy of the text for all.
					$added[ $a ]['text'] = '';
				}
			}
		}
		if ( $conflict['from'] < $conflict['to'] ) {
			$regions[] = array( $conflict['from'], $conflict['to'] );
		}
	}
	// Text put in front of something comes before the text that replaces it.
	$replaces = function ( $text ) use ( $changes ) { return $changes[ $text['n'] ]['from'] < $changes[ $text['n'] ]['to']; };
	$added    = array_merge( array_filter( $added, function ( $text ) use ( $replaces ) { return ! $replaces( $text ); } ), array_filter( $added, $replaces ) );


	// At the same place: a paragraph of one side stands in front of the element that the other side begins there, and behind the one it ends.
	$added = array_values( $added );
	for ( $i = 1; $i < count( $added ); $i++ ) {
		for ( $j = $i; $j > 0 && $added[ $j ]['at'] === $added[ $j - 1 ]['at']; $j-- ) {
			$one = $added[ $j - 1 ];
			$two = $added[ $j ];
			if ( $changes[ $one['n'] ]['all'] === $changes[ $two['n'] ]['all'] || ! ( ( preg_match( '~^\s*(?:<[a-z][^<>]*>\s*)+$~iD', $one['text'] ) && preg_match( '~(?:\n\s*\n|</(?:p|h[1-6]|ul|ol|table)>\s*)$~iD', $two['text'] ) ) || ( preg_match( '~^\s*(?:</[a-z][^<>]*>\s*)+$~iD', $two['text'] ) && preg_match( '~^\s*(?:\n\s*\n|<(?:p|h[1-6]|ul|ol|table)\b)~i', $one['text'] ) ) ) ) {
				break;
			}
			$added[ $j - 1 ] = $two;
			$added[ $j ]     = $one;
		}
	}

	$languages = $found + array_fill_keys( array_filter( array_column( $added, 'lang' ) ), true );
	$pieces    = qtrad_readable_pieces( $items, $removed, $added, $regions, $languages, $total );
	$pieces    = '' === $main ? $pieces : qtrad_readable_still_apart( qtrad_readable_space_around( $pieces, $languages, (string) $main ), $languages, (string) $main );
	$value     = qtrad_readable_serialize( qtrad_readable_markers( $original ), $pieces, $regions, $languages );
	$back      = '' === $value ? array() : qtrad_language_blocks( $value );
	foreach ( $languages as $lang => $yes ) {
		$expect = '';
		foreach ( $pieces as $piece ) {
			$expect .= qtrad_readable_reads( $piece, $lang ) ? $piece['text'] : '';
		}
		if ( qtrad_readable_text( $back, $lang )['text'] !== $expect ) {
			return null;
		}
	}
	return $value;
}

/** A new paragraph that has a blank line beside it in the main language has one in the others too, whatever stands there. */
function qtrad_readable_space_around( $pieces, $languages, $main ) {
	$beside = function ( $i, $step, $lang ) use ( &$pieces ) {
		$text = '';
		for ( $j = $i + $step; isset( $pieces[ $j ] ) && '' === trim( $text ) && strlen( $text ) < 200; $j += $step ) {
			$more = '' === $pieces[ $j ]['marker'] && qtrad_readable_reads( $pieces[ $j ], $lang ) ? $pieces[ $j ]['text'] : '';
			$text = $step < 0 ? $more . $text : $text . $more;
		}
		return $text;
	};
	for ( $i = count( $pieces ) - 1; $i >= 0; $i-- ) {
		$piece = $pieces[ $i ];
		if ( '' === $piece['new'] || '' !== $piece['marker'] || '' === trim( $piece['text'] ) || ! qtrad_readable_reads( $piece, $main ) ) {
			continue;
		}
		$sides = array( 1 => '~^\s*\n\s*\n.*\S$~sD', -1 => '~^\S.*\n\s*\n\s*$~sD' );
		foreach ( $sides as $step => $shape ) {
			$one  = $beside( $i, $step, $main );
			$open = 1 === $step ? '~^(?!</)\S~' : '~(?:\S(?<!>)|/>|</[a-z][a-z0-9]*>|-->)$~iD';
			if ( ! preg_match( $shape, $piece['text'] ) || preg_match( $open, $one ) || '' === $one ) {
				continue;
			}
			foreach ( $languages as $lang => $yes ) {
				if ( (string) $lang !== $main && qtrad_readable_reads( $piece, $lang ) && preg_match( $open, $beside( $i, $step, $lang ) ) ) {
					array_splice( $pieces, 1 === $step ? $i + 1 : $i, 0, array( array( 'lang' => (string) $lang, 'text' => "\n\n", 'not' => array(), 'gone' => false ) + $piece ) );
				}
			}
		}
	}
	return $pieces;
}

/** Two paragraphs a language keeps stay two when the blank line between them went with something that was taken out for all. */
function qtrad_readable_still_apart( $pieces, $languages, $main ) {
	$block = 'h[1-6]|ul|ol|li|dl|dt|dd|table|thead|tbody|tr|td|th|blockquote|div|p|figure|figcaption|pre|br|details|summary';
	$ends  = '~(?:</?(?:' . $block . ')\b[^<>]*>|-->)\s*$~iD';
	$opens = '~^\s*(?:</?(?:' . $block . ')\b|<!--)~i';
	// Whether the main language has a list, a heading or nothing on one side there, so that one line end was enough for it.
	$alone = function ( $at ) use ( &$pieces, $main, $ends, $opens ) {
		$sides = array( '', '' );
		for ( $i = $at - 1; $i >= 0 && ( '' === trim( $sides[0] ) || strlen( $sides[0] ) < 200 ); $i-- ) {
			$sides[0] = ( qtrad_readable_reads( $pieces[ $i ], $main ) ? $pieces[ $i ]['text'] : '' ) . $sides[0];
		}
		for ( $i = $at; isset( $pieces[ $i ] ) && ( '' === trim( $sides[1] ) || strlen( $sides[1] ) < 50 ); $i++ ) {
			$sides[1] .= qtrad_readable_reads( $pieces[ $i ], $main ) ? $pieces[ $i ]['text'] : '';
		}
		return '' === trim( $sides[0] ) || '' === trim( $sides[1] ) || preg_match( $ends, $sides[0] ) || preg_match( $opens, $sides[1] );
	};
	foreach ( array_keys( $languages ) as $lang ) {
		$last = '';
		$gone = '';
		$all  = '';
		$old  = '';
		$typed = false;
		$own   = function ( $piece ) use ( $lang ) { return '' !== $piece['new'] && (string) $piece['lang'] === (string) $lang; };
		for ( $i = 0; (string) $lang !== $main && $i < count( $pieces ); $i++ ) {
			$piece = $pieces[ $i ];
			if ( '' !== $piece['marker'] || '' === $piece['text'] ) {
				continue;
			}
			$mine = '' === $piece['new'] && in_array( $piece['lang'], array( '', (string) $lang ), true );
			if ( ! qtrad_readable_reads( $piece, (string) $lang ) ) {
				$old  .= $mine ? $piece['text'] : '';
				$gone .= $mine ? $piece['text'] : '';
				$all  .= '' === $piece['new'] && '' === $piece['lang'] && ! qtrad_readable_reads( $piece, $main ) ? $piece['text'] : '';
				continue;
			}
			if ( '' === trim( $piece['text'] ) ) {
				$last  = substr( $last . $piece['text'], -300 );
				$typed = $typed || ( $own( $piece ) && false !== strpos( $piece['text'], "\n" ) );
				$old .= $mine ? $piece['text'] : '';
				continue;
			}
			// A line break this language was given by somebody.
			$typed = $typed || ( $own( $piece ) && false !== strpos( substr( $piece['text'], 0, strspn( $piece['text'], " \t\r\n" ) ), "\n" ) );
			$space = substr( $last, strlen( rtrim( $last ) ) ) . substr( $piece['text'], 0, strspn( $piece['text'], " \t\r\n" ) );
			$lines = substr_count( $space, "\n" );
			$old  .= $mine ? substr( $piece['text'], 0, strspn( $piece['text'], " \t\r\n" ) ) : '';
			if ( '' !== trim( $last ) && $lines < 2 && ! preg_match( $ends, $last ) && ! preg_match( '~<(?!img\b|/)[a-z][^<>]*(?<!/)>\s*$~iD', $last ) && ! preg_match( $opens, $piece['text'] ) && ( ( '' === $space && '' !== $all && preg_match( '~\n\s*\n~', $gone ) && preg_match( '~^[\p{L}\d<\["„“¿¡(]~u', $piece['text'] ) ) || ( 1 === $lines && ! $typed && false !== strpos( $all, "\n" ) && preg_match( '~\n\s*\n~', $old ) && $alone( $i ) ) ) ) {
				array_splice( $pieces, $i, 0, array( array( 'lang' => (string) $lang, 'text' => $lines ? "\n" : "\n\n", 'not' => array(), 'gone' => false ) + $piece ) );
				++$i;
			}
			$last = substr( $last . $piece['text'], -300 );
			$typed = $own( $piece ) && false !== strpos( substr( $piece['text'], strlen( rtrim( $piece['text'] ) ) ), "\n" );
			$gone = '';
			$all  = '';
			$old  = $mine ? substr( $piece['text'], strlen( rtrim( $piece['text'] ) ) ) : '';
		}
	}
	return $pieces;
}

/** The start or the end of an element for all, where a language has a new paragraph of its own at the same place: that one stays outside. */
function qtrad_readable_beside_new( $items, $changes, $added ) {
	foreach ( $added as $a => $text ) {
		if ( '' !== $text['lang'] || ! $changes[ $text['n'] ]['all'] || $text['item'] < 0 || '' === $items[ $text['item'] ]['lang'] || ! preg_match( '~^\s*(?:<(/?)[a-z][^<>]*>\s*)+$~iD', $text['text'], $tag ) ) {
			continue;
		}
		$slots = qtrad_readable_slots_around( $items, $text['item'] );
		foreach ( $added as $own ) {
			$lang = (string) $own['lang'];
			if ( '' === $lang || $changes[ $own['n'] ]['all'] || isset( $added[ $a ]['not'][ $lang ] ) || ! in_array( $own['item'], $slots, true ) || $items[ $own['item'] ]['lang'] !== $lang ) {
				continue;
			}
			$item = $items[ $own['item'] ];
			$edge = '' === $tag[1] ? $own['at'] === $item['at'] && preg_match( '~\n\s*\n\s*$~D', $own['text'] ) : $own['at'] === $item['at'] + strlen( $item['text'] ) && preg_match( '~^\s*\n\s*\n~', $own['text'] );
			if ( $edge ) {
				$added[ $a ]['not'][ $lang ] = true;
				$added[]                     = array( 'at' => $own['at'], 'item' => $own['item'], 'lang' => $lang ) + $text;
			}
		}
	}
	return $added;
}

/** The place of a new line in the text of another language that has as many lines. Null when there is none. */
function qtrad_readable_same_line( $items, $spot, $at, $lang, $new ) {
	$text  = $items[ $spot ]['text'];
	$above = preg_match( '~\S[^\n]*\n$~D', $new ) && "\n" === substr( $text, $at - 1, 1 );
	$below = preg_match( '~^\n[^\n]*\S$~D', $new ) && "\n" === substr( $text, $at, 1 );
	foreach ( $at > 0 && ( $above || $below ) ? qtrad_readable_slots_around( $items, $spot ) : array() as $i ) {
		$other = $items[ $i ]['text'];
		if ( $items[ $i ]['lang'] !== $lang || substr_count( $other, "\n" ) !== substr_count( $text, "\n" ) ) {
			continue;
		}
		$found = -1;
		for ( $n = substr_count( substr( $text, 0, $at ), "\n" ) + ( $above ? 0 : 1 ); $n > 0; $n-- ) {
			$found = strpos( $other, "\n", $found + 1 );
		}
		return array( $i, $items[ $i ]['at'] + $found + ( $above ? 1 : 0 ) );
	}
	return null;
}

/** The items around one, each with the text of a language for the same place. */
function qtrad_readable_slots_around( $items, $at ) {
	$first = $at;
	$last  = $at;
	$in    = function ( $i ) use ( $items ) { return isset( $items[ $i ] ) && ( '' !== $items[ $i ]['lang'] || '' === $items[ $i ]['text'] ); };
	while ( $in( $first - 1 ) ) {
		--$first;
	}
	while ( $in( $last + 1 ) ) {
		++$last;
	}
	return range( $first, $last );
}

/**
 * The places where a text stands in several languages, of which a stretch of one language holds all it has there.
 *
 * @param array[] $list From qtrad_readable_ranges().
 * @return array[] array( from, to, first item, last item ).
 */
function qtrad_readable_slots( $items, $lang, $list ) {
	$slots = array();
	foreach ( $list as $range ) {
		if ( '' === $items[ $range[2] ]['lang'] ) {
			continue;
		}
		$first = $range[2];
		$last  = $first;
		$in    = function ( $i ) use ( $items ) { return isset( $items[ $i ] ) && ( '' !== $items[ $i ]['lang'] || '' === $items[ $i ]['text'] ); };
		while ( $in( $first - 1 ) ) {
			--$first;
		}
		while ( $in( $last + 1 ) ) {
			++$last;
		}
		$slots[ $first ] = array( $items[ $first ]['at'], $items[ $last ]['at'] + strlen( $items[ $last ]['text'] ), $first, $last );
	}
	return array_filter( $slots, function ( $slot ) use ( $items, $lang, $list ) {
		for ( $i = $slot[2]; $i <= $slot[3]; $i++ ) {
			$text = $items[ $i ]['lang'] === $lang ? $items[ $i ]['text'] : '';
			foreach ( $list as $range ) {
				$text = $range[2] === $i ? substr_replace( $text, str_repeat( ' ', $range[1] - $range[0] ), $range[0] - $items[ $i ]['at'], $range[1] - $range[0] ) : $text;
			}
			if ( '' !== trim( $text ) ) {
				return false;
			}
		}
		return true;
	} );
}

/** Texts put in where something was moved to for all languages: each language gets what it had in the old place. */
function qtrad_readable_moved_texts( $items, $changes, $added, $languages, $conflicts ) {
	$sources = array();
	$stays   = array();
	foreach ( $changes as $n => $change ) {
		if ( ! empty( $change['everything'] ) ) {
			$sources[ $change['everything'] ] = $change;
			foreach ( $conflicts as $conflict ) {
				if ( isset( $conflict['shared'][ $n ] ) ) {
					// Edited there in this language, so it is still in the old place.
					$stays[ $change['everything'] ][ $conflict['lang'] ] = true;
				}
			}
		}
	}
	$result = array();
	foreach ( $added as $text ) {
		$change = $changes[ $text['n'] ];
		if ( empty( $change['follows'] ) || ! isset( $sources[ $change['follows'] ] ) ) {
			$result[] = $text;
			continue;
		}
		$reader = $change['by'];
		$source = $sources[ $change['follows'] ];
		$list   = qtrad_readable_ranges( $items, $reader, $source['from'], $source['to'] );
		$slots  = qtrad_readable_slots( $items, $reader, $list );
		$words  = trim( $text['text'] );
		$start  = strpos( $text['text'], $words );
		foreach ( '' === $text['lang'] ? $languages + array( $reader => true ) : array( $text['lang'] => true ) as $lang => $yes ) {
			$own = '';
			foreach ( $items as $i => $item ) {
				foreach ( '' === $item['lang'] ? $list : array() as $range ) {
					$own .= $range[2] === $i ? substr( $item['text'], $range[0] - $item['at'], $range[1] - $range[0] ) : '';
				}
				foreach ( $lang === $item['lang'] ? $slots : array() as $slot ) {
					$own .= $i >= $slot[2] && $i <= $slot[3] ? $item['text'] : '';
				}
			}
			$own = $reader === $lang ? $words : trim( $own );
			$own = '' === $own && isset( $change['copies'][ $lang ] ) ? $change['copies'][ $lang ] : $own;
			foreach ( $reader === $lang ? array() : $changes as $one ) {
				if ( ! $one['all'] && $one['lang'] === (string) $lang && $own === trim( $one['text'] ) ) {
					// This language has moved it too, to the place it has now.
					$own = '';
				}
			}
			if ( '' !== $own && ! isset( $stays[ $change['follows'] ][ $lang ] ) ) {
				$result[] = array( 'lang' => (string) $lang, 'text' => substr( $text['text'], 0, $start ) . $own . substr( $text['text'], $start + strlen( $words ) ) ) + $text;
			}
		}
	}
	return $result;
}

/**
 * Where the main text was changed for all languages, and the same words by one language in its accordion.
 *
 * @return array The changes without those that say the same as the shared one, and a list of
 *               array( shared: numbers of the shared changes, lang: which keeps its own, from, to ).
 */
function qtrad_readable_conflicts( $items, $changes, $total ) {
	$spans = array();
	$index = array();
	foreach ( $changes as $n => $change ) {
		$reader = $change['by'];
		$wide   = $change['wide'] ? $change['wide'] : array( $change['from'], $change['to'] );
		$list   = qtrad_readable_ranges( $items, $reader, $wide[0], $wide[1] );
		if ( $list ) {
			$spans[ $n ] = array( $list[0][0], $list[ count( $list ) - 1 ][1] );
			foreach ( empty( $change['everything'] ) ? array() : qtrad_readable_slots( $items, $reader, $list ) as $slot ) {
				$spans[ $n ] = array( min( $spans[ $n ][0], $slot[0] ), max( $spans[ $n ][1], $slot[1] ) );
			}
		} else {
			$place = qtrad_readable_place( $items, $reader, $change['from'], $total );
			if ( $change['all'] && $place[1] >= 0 && '' !== $items[ $place[1] ]['lang'] && $place[0] === $items[ $place[1] ]['at'] + strlen( $items[ $place[1] ]['text'] ) ) {
				// Behind the text of one language is behind that of the others.
				for ( $i = $place[1] + 1; isset( $items[ $i ] ) && ( '' !== $items[ $i ]['lang'] || '' === $items[ $i ]['text'] ); $i++ ) {
					$place[0] = $items[ $i ]['at'] + strlen( $items[ $i ]['text'] );
				}
			}
			if ( ! $change['all'] && PHP_INT_MAX === $change['from'] ) {
				// New text for the end is behind everything, also behind the last words of the other languages.
				$place[0] = $total;
			}
			$spans[ $n ] = array( $place[0], $place[0] );
		}
		if ( $change['all'] ) {
			$size = '' === $change['text'] ? 0 : min( 200, strlen( $change['text'] ) );
			if ( '' === trim( $change['text'] ) && $spans[ $n ][1] - $spans[ $n ][0] < 10 ) {
				// A blank line. The same place in another language can be behind the words of all the others.
				$size = 2000;
			}
			for ( $k = max( 0, $spans[ $n ][0] - $size ) >> 8; $k <= ( $spans[ $n ][1] + $size ) >> 8; $k++ ) {
				$index[ $k ][ $n ] = true;
			}
		}
	}
	$conflicts = array();
	$breaks    = function ( $text ) { return 1 === preg_match( '~\n[ \t\r]*\n|<!--\s+/?wp:~', $text ); };
	$row       = function ( $text ) { return 1 === preg_match( '~<(?:tr|li|p|h[1-6]|br)\b~i', $text ); };
	$between   = function ( $lang, $from, $to ) use ( $items ) {
		$text = '';
		foreach ( $items as $item ) {
			if ( ( '' === $item['lang'] || $lang === $item['lang'] ) && $item['at'] < $to && $item['at'] + strlen( $item['text'] ) > $from ) {
				$text .= substr( $item['text'], max( 0, $from - $item['at'] ), min( $to, $item['at'] + strlen( $item['text'] ) ) - max( $from, $item['at'] ) );
			}
		}
		return $text;
	};
	$used      = array();
	foreach ( $index ? $changes : array() as $o => $own ) {
		if ( $own['all'] || ! isset( $changes[ $o ] ) ) {
			continue;
		}
		list( $from, $to ) = $spans[ $o ];
		$near              = array();
		for ( $k = $from >> 8; $k <= $to >> 8; $k++ ) {
			$near += isset( $index[ $k ] ) ? $index[ $k ] : array();
		}
		$met   = array();
		$mine  = null;
		$edits = array();
		$done  = array();
		foreach ( $near as $n => $yes ) {
			$shared            = $changes[ $n ];
			list( $one, $two ) = $spans[ $n ];
			if ( $shared['by'] === $own['lang'] || isset( $shared['not'][ $own['lang'] ] ) ) {
				// Both are of the language on top, or it is not for this language.
				if ( $shared['by'] !== $own['lang'] && $one <= $to && $two >= $from ) {
					$met[ $n ]  = true;
					$done[ $n ] = true;
				}
				continue;
			}
			// Words that were put in everywhere, beside others that only one of them has changed.
			$has   = function ( $long, $short ) {
				$short = trim( $short );
				$long  = trim( $long );
				$size  = strlen( $short );
				return '' !== $short && ( $long === $short || ( substr( $long, -$size ) === $short && ctype_space( substr( $long, -$size - 1, 1 ) ) ) || ( substr( $long, 0, $size ) === $short && ctype_space( substr( $long, $size, 1 ) ) ) );
			};
			$meets = $one < $to && $two > $from;
			if ( ! $meets && $one <= $to && $two >= $from ) {
				// Side by side both can be done, unless there are more or fewer lines now.
				$gone  = $between( $own['lang'], $one, $two );
				$lines = function ( $text ) { return preg_match_all( '~\n|<!--\s~', $text ); };
				$meets = $lines( $shared['text'] ) !== $lines( $gone ) || ( '' === trim( $shared['text'] ) && ! empty( $shared['everything'] ) );
			}
			if ( $meets && '' === trim( $own['text'] ) && '' === trim( $between( $own['lang'], $from, $to ) ) && ( '' !== trim( $shared['text'] ) || '' !== trim( $between( $own['lang'], $one, $two ) ) ) ) {
				// Words change for all, where this language has only other white space: that is no reason to keep the old ones.
				unset( $changes[ $o ] );
				continue 2;
			}
			$aside = ( $one === $two || $from === $to ) && '' === trim( $between( $own['lang'], min( $to, $two ), max( $from, $one ) ) ) && empty( $used[ $n ][ $own['lang'] ] );
			if ( $aside && $from === $to && $has( $shared['text'], $own['text'] ) ) {
				$same = true;
			} elseif ( $aside && $from < $to && $has( $own['text'], $shared['text'] ) ) {
				$same = false;
			} elseif ( $one === $two && $from === $to ) {
				// The same words at another place are another change, unless the text gets the same from both.
				$space = $between( $own['lang'], min( $one, $from ), max( $one, $from ) );
				$same  = '' === trim( $space ) ? trim( $shared['text'] ) === trim( $own['text'] ) : ( $one < $from ? $shared['text'] . $space === $space . $own['text'] : $own['text'] . $space === $space . $shared['text'] );
				$same  = $same && empty( $used[ $n ][ $own['lang'] ] );
				if ( ! $same && ( $one !== $from || $breaks( $shared['text'] ) || $breaks( $own['text'] ) ) ) {
					// Two new paragraphs at the same place are two paragraphs.
					continue;
				}
			} elseif ( $from === $to && $one < $two && ( $from <= $one || $from >= $two ) && '' === trim( $shared['text'] ) && '' !== trim( $own['text'] ) && '' === trim( $between( $own['lang'], $one, $two ) ) && '' === $between( $own['lang'], $from <= $one ? $from : $two, $from <= $one ? $one : $from ) ) {
				// Another blank line for all, where one of them has a new paragraph now: that one keeps its own.
				$same = false;
			} elseif ( $one === $two ? $one < $from || $one > $to || ( ( $one === $from || $one === $to ) && ( $breaks( $shared['text'] ) || ( '' === $own['text'] && $row( $shared['text'] ) && $row( $between( $own['lang'], $from, $to ) ) ) || ( '' === trim( $own['text'] ) && preg_match( '~^\s*\n|\n\s*$~D', $shared['text'] ) ) ) ) : ( $from === $to ? $from <= $one || $from >= $two : $from >= $two || $to <= $one ) ) {
				continue;
			} else {
				$words = array( qtrad_readable_whole_change( $items, $shared ), qtrad_readable_whole_change( $items, $own ) );
				$same  = $one === $from && $two === $to && $words[0] === $words[1];
				$tag   = null;
				if ( ! $same && $own['wide'] && $one >= $from && $two <= $to && ( $one < $two || ( $one > $from && $one < $to ) ) ) {
					// All of them together: an address and a number can be changed at several places.
					$old   = $between( $own['lang'], $from, $to );
					$new   = $old;
					$mine  = null === $mine ? $words[1] : $mine;
					$tries = $edits + array( strlen( $between( $own['lang'], $from, $one ) ) => array( strlen( $between( $own['lang'], $one, $two ) ), $words[0] ) );
					krsort( $tries );
					foreach ( $tries as $at => $edit ) {
						$new = substr_replace( $new, $edit[1], $at, $edit[0] );
					}
					$tag   = qtrad_readable_merge_tags( $old, $new, $mine );
					$edits = null === $tag ? $edits : $tries;
					// In a list of settings that could not be merged, the old value at the same place can be that of another item.
					$done += null === $tag && ! preg_match( '~^<!--.*\[~s', $old ) ? array() : array( $n => true );
				}
				if ( null !== $tag ) {
					// Another picture on top, and another description of it in the accordion.
					$own           = array( 'from' => $own['wide'][0], 'to' => $own['wide'][1], 'text' => $tag ) + $own;
					$changes[ $o ] = $own;
				}
			}
			if ( $same ) {
				$used[ $n ][ $own['lang'] ] = true;
				unset( $changes[ $o ] );
				continue 2;
			}
			$met[ $n ] = true;
		}
		foreach ( $met as $n => $yes ) {
			$from = min( $from, $spans[ $n ][0] );
			$to   = max( $to, $spans[ $n ][1] );
		}
		if ( array_diff_key( $met, $done ) && $spans[ $o ][0] < $spans[ $o ][1] ) {
			// Those that are not in it yet.
			$changes = qtrad_readable_follow( $items, $changes, $own, array_intersect_key( $changes, array_diff_key( $met, $done ) ) );
		}
		if ( $met ) {
			$conflicts[] = array( 'shared' => $met, 'lang' => $own['lang'], 'from' => $from, 'to' => $to );
		}
	}
	foreach ( $changes as $n => $change ) {
		foreach ( empty( $change['not'] ) ? array() : $change['not'] as $lang => $yes ) {
			$conflicts[] = array( 'shared' => array( $n => true ), 'lang' => $lang, 'from' => $spans[ $n ][0], 'to' => $spans[ $n ][1] );
		}
	}
	return array( $changes, $conflicts );
}

/**
 * Look at the merged text of each language that was edited itself. A change for all languages belongs beside
 * the name it has in the original, such as a price in a row. Where it does not, because the language has moved
 * or removed rows, it is asked about, and the language keeps what it has until then. Nothing is written here.
 *
 * @return string|null The merged text, unless it has to be made again.
 */
function qtrad_readable_check_places( &$merge, $column, $original, $main ) {
	$every   = array_values( $merge['changes'][ $column ] );
	// What goes to the end for all languages has no wrong place.
	$changes = array_filter( $every, function ( $change ) { return ! $change['all'] || PHP_INT_MAX !== $change['from']; } );
	$own     = array_values( array_filter( $changes, function ( $change ) { return ! $change['all']; } ) );
	$shared  = array_filter( $changes, function ( $change ) { return $change['all']; } );
	$langs   = array_diff( array_unique( array_map( 'strval', array_column( $own, 'lang' ) ) ), array_map( 'strval', array_keys( empty( $merge['without'] ) ? array() : $merge['without'] ) ) );
	if ( ! $langs || ! $shared || ! qtrad_has_lang_tags( $original ) ) {
		return null;
	}
	$apply  = function ( $changes ) use ( $original, $main ) {
		$value = qtrad_readable_apply( $original, $changes, $main );
		return null === $value ? null : qtrad_language_blocks( $value );
	};
	$value  = qtrad_readable_apply( $original, $every, $main );
	$merged = null === $value ? null : $apply( $changes );
	$alone  = $apply( $own );
	$all    = $apply( array_values( $shared ) );
	if ( null === $merged || null === $alone || null === $all ) {
		return $value;
	}
	$blocks = qtrad_language_blocks( $original );
	foreach ( $langs as $lang ) {
		$here = array_filter( $shared, function ( $change ) use ( $lang ) { return $change['by'] !== $lang; } );
		$text = qtrad_readable_text( $blocks, $lang )['text'];
		$now  = qtrad_readable_text( $alone, $lang )['text'];
		if ( ! $here || $text === $now ) {
			continue;
		}
		$known  = qtrad_readable_known( qtrad_readable_items( $original ), $lang, $text, array_column( $here, 'text' ) );
		$sides  = array( qtrad_readable_names( $text, $known ), qtrad_readable_names( $now, $known ) );
		// A word that only one row has, in both versions. That of a removed row must not make another one special.
		$once = array();
		foreach ( $sides[0]['count'] + $sides[1]['count'] as $word => $count ) {
			if ( 1 === $count && ( ! isset( $sides[1]['count'][ $word ] ) || 1 === $sides[1]['count'][ $word ] ) ) {
				$once[ $word ] = true;
			}
		}
		$sides[0]['kind'] = qtrad_readable_without_numbers( $text );
		$sides[1]['kind'] = qtrad_readable_without_numbers( $now );
		$sides[0]['once'] = $once;
		$sides[0]['lone'] = array_fill_keys( array_keys( $sides[0]['count'], 1, true ), true );
		$sides[1]['once'] = $once;
		$right = qtrad_readable_places( $text, qtrad_readable_text( $all, $lang )['text'], $sides[0] );
		$right = qtrad_readable_around( $right, qtrad_readable_items( $original ), $lang, $text, $now, $sides[0]['borders'] );
		$check  = function ( $blocks ) use ( $right, $now, $text, $sides, $lang ) {
			$places = qtrad_readable_places( $now, qtrad_readable_text( $blocks, $lang )['text'], $sides[1] );
			return array( qtrad_readable_misplaced( $right, $places, $sides ), qtrad_readable_missed( $right, $places, $text, $now, $sides, qtrad_readable_text( $blocks, $lang )['text'] ) );
		};
		list( $wrong, $missed ) = $check( $merged );
		if ( ! $wrong && ! $missed ) {
			continue;
		}
		$lines = function ( $places, $key ) { return implode( "\n", array_unique( array_column( $places, $key ) ) ); };
		if ( $wrong ) {
			$without = function ( $held ) use ( $changes, $lang ) { return qtrad_readable_without_change( $changes, $held, $lang ); };
			// Only those that are beside another name. The others are for this language as well.
			$from = qtrad_readable_changes_of( $here, $right, $original, $lang );
			foreach ( array( true, false ) as $only ) {
				// First without those rows that have their value, and only if that is not enough all with the same value.
				$held = array();
				$then = $merged;
				$more = $wrong;
				$all_wrong = $wrong;
				for ( $try = 0; $try < 5 && $more; $try++ ) {
					$add = array();
					$has = $only && null !== $then ? qtrad_readable_arrived( $right, qtrad_readable_places( $now, qtrad_readable_text( $then, $lang )['text'], $sides[1] ), $sides ) : array();
					foreach ( array_diff_key( $right, $has ) as $i => $was ) {
						foreach ( $more as $place ) {
							$add += trim( $was['new'] ) === trim( $place['new'] ) && isset( $from[ $i ] ) ? $from[ $i ] : array();
						}
					}
					$add = array_diff_key( $add, $held );
					if ( ! $add ) {
						break;
					}
					$held     += $add;
					$then      = $apply( $without( $held ) );
					$more      = null === $then ? $wrong : $check( $then )[0];
					$all_wrong = array_merge( $all_wrong, null === $then ? array() : $more );
				}
				if ( ! $more ) {
					break;
				}
			}
			if ( $more ) {
				$held = array_fill_keys( array_keys( $here ), true );
				$then = $apply( $without( $held ) );
			}
			$there = function ( $place ) use ( $sides ) {
				$name = array_diff_key( array_flip( array_merge( $place['words'] ? $place['words'] : $place['near'][0], $place['above'] ) ), $sides[0]['shared'], $sides[1]['shared'] );
				return $name && ! array_diff_key( $name, $sides[0]['count'] );
			};
			if ( $held && ! $more && null !== $then && count( array_filter( $all_wrong, $there ) ) === count( $all_wrong ) ) {
				// It would have come to a row that was there before. Without it each value is beside its name, and what is missing is only told. A new name can be a new wording.
				$changes = $without( $held );
				$value   = null;
				$missed  = $check( $then )[1];
				$wrong   = array();
				foreach ( $right as $i => $was ) {
					// What is held back is told, if the row is still there, or only its value.
					$name = array_intersect_key( array_flip( $was['words'] ? $was['words'] : $was['near'][0] ), $sides[0]['lone'] );
					$gone = $name && '' !== trim( $was['new'] ) && ! array_intersect_key( $name, $sides[1]['count'] ) && count( qtrad_readable_stands( qtrad_readable_text( $then, $lang )['text'], trim( $was['old'] ) ) ) > count( qtrad_readable_stands( qtrad_readable_text( $all, $lang )['text'], trim( $was['old'] ) ) );
					if ( isset( $from[ $i ] ) && array_intersect_key( $from[ $i ], $held ) && $name && ( $gone || ! array_diff_key( $name, $sides[1]['count'] ) ) && ( '' === trim( $was['old'] ) || qtrad_readable_stands( $now, trim( $was['old'] ) ) ) ) {
						$missed[ $i ] = $was;
					}
				}
				ksort( $missed );
			}
		}
		if ( $wrong ) {
			$rows = qtrad_readable_rows_shown( $wrong );
			if ( $lang !== qtrad_readable_ask( $merge, $column, 'beside', $lang, $lines( $rows, 'was' ), $lines( $rows, 'is' ), array( $lang, 'discard' ) ) ) {
				$changes = $without( $held );
				$value   = null;
				$missed  = null === $then ? $missed : $check( $then )[1];
			}
			foreach ( $missed as $i => $place ) {
				// It did arrive, only beside another name. That is asked above. A row that still has its name is told.
				$name = array_flip( $place['words'] ? $place['words'] : $place['near'][0] );
				$name = array_intersect_key( $name, $sides[0]['lone'] ) ? array_intersect_key( $name, $sides[0]['lone'] ) : array();
				$seen = $all_wrong ? array_flip( array_merge( ...array_map( function ( $one ) { return array_merge( $one['words'], $one['near'][0] ); }, array_values( $all_wrong ) ) ) ) : array();
				if ( $name && ! array_diff_key( $name, $sides[1]['count'] ) && ! array_intersect_key( $name, $seen ) ) {
					continue;
				}
				if ( array_filter( $all_wrong, function ( $one ) use ( $place ) { return trim( $one['new'] ) === trim( $place['new'] ); } ) ) {
					unset( $missed[ $i ] );
				}
			}
		}
		$missed = array_filter( $missed, function ( $place ) use ( $merge, $column, $lang ) { return ! qtrad_readable_is_told( $merge['questions'], $column, $lang, $place['was'], $place['is'] ); } );
		// Not the comment of a block alone, unless it has settings.
		$says = function ( $text ) { return false !== strpos( $text, '":' ) || preg_match( '~<(?:img|iframe|video|audio|source|a|form|input)\b~i', $text ) || '' !== trim( qtrad_readable_plain( preg_replace( '~<!--(?:(?!-->).)*(?:-->|$)|^(?:(?!<!--).)*-->~s', '', $text ) ) ); };
		$missed = array_filter( $missed, function ( $place ) use ( $says ) { return $says( $place['was'] ) || $says( $place['is'] ); } );
		$missed = array_filter( $missed, function ( $place ) use ( $text, $now ) { return ! qtrad_readable_has_added( $place['was'], $place['is'], $text, $now ); } );
		if ( $missed ) {
			$tell = array( $lines( $missed, 'was' ), $lines( $missed, 'is' ) );
			$had  = qtrad_readable_line_counts( $text );
			foreach ( qtrad_readable_line_counts( $tell[0] ) as $line => $times ) {
				if ( isset( $had[ $line ] ) && $times > $had[ $line ] ) {
					// Rows that have changed their places: the lines as they were and as they would be, each once.
					$tell = qtrad_readable_lines_changed( $text, qtrad_readable_text( $all, $lang )['text'] );
					break;
				}
			}
			qtrad_readable_ask( $merge, $column, 'missed', $lang, $tell[0], $tell[1], array( 'discard' ) );
		}
	}
	if ( null === $value ) {
		// What is left out must be whole elements.
		$merged = $apply( $changes );
		foreach ( null === $merged ? array() : $langs as $lang ) {
			$mine  = qtrad_readable_text( $alone, $lang )['text'];
			$whole = function ( $blocks ) use ( $mine, $lang ) { return null !== $blocks && ! qtrad_readable_new_ends( $mine, qtrad_readable_text( $blocks, $lang )['text'] ); };
			foreach ( $whole( $merged ) ? array() : qtrad_readable_hold_markup( $changes, $lang, $apply, $original, $mine, array() ) as $group ) {
				$changes = qtrad_readable_without_change( $changes, $group, $lang );
			}
		}
	}
	$merged = $apply( $changes );
	foreach ( null === $merged ? array() : $langs as $lang ) {
		$texts = array_map( function ( $blocks ) use ( $lang ) { return qtrad_readable_text( $blocks, $lang )['text']; }, array( $blocks, $all, $merged ) );
		$lines = qtrad_readable_links_missed( $texts[0], $texts[1], $texts[2] );
		$told  = array_filter( $merge['questions'], function ( $question ) use ( $lines, $column, $lang ) { return $lines && $question['field'] === $column && (string) $question['language'] === (string) $lang && ! array_filter( $lines[2], function ( $link ) use ( $question ) { return false === strpos( $question['new'], $link ); } ); } );
		if ( $lines && ! $told ) {
			qtrad_readable_ask( $merge, $column, 'missed', $lang, $lines[0], $lines[1], array( 'discard' ) );
		}
	}
	$merge['changes'][ $column ] = array_replace( $every, $changes );
	return $value;
}

/** Another picture or address for all that did not come to a language, which still has the old one. Returns array( old lines, new lines, addresses ). */
function qtrad_readable_links_missed( $was, $all, $is ) {
	$links = function ( $text ) { return preg_match_all( '~\b(?:src|href)="[^"]+"~i', $text, $names ) ? array_unique( $names[0] ) : array(); };
	$new   = array_diff( $links( $all ), $links( $was ), $links( $is ) );
	$old   = $new ? array_intersect( array_diff( $links( $was ), $links( $all ) ), $links( $is ) ) : array();
	$lines = function ( $text, $links ) {
		return implode( "\n", array_filter( explode( "\n", $text ), function ( $line ) use ( $links ) { return array_filter( $links, function ( $link ) use ( $line ) { return false !== strpos( $line, $link ); } ); } ) );
	};
	return $old ? array( $lines( $is, $old ), $lines( $all, $new ), $new ) : array();
}

/** Each row once, for a question. */
function qtrad_readable_rows_shown( $places ) {
	$rows = array();
	foreach ( $places as $place ) {
		$rows[ $place['was'] . "\0" . $place['is'] ] = $place;
	}
	return array_values( $rows );
}

/** Which changes for all languages each changed place in the text of a language comes from. */
function qtrad_readable_changes_of( $here, $right, $original, $lang ) {
	$items = qtrad_readable_items( $original );
	$total = 0;
	$size  = 0;
	$parts = array();
	foreach ( $items as $i => $item ) {
		$items[ $i ]['at'] = $total;
		if ( '' !== $item['text'] && ( '' === $item['lang'] || $lang === $item['lang'] ) ) {
			$parts[] = array( $total, strlen( $item['text'] ), $size );
			$size   += strlen( $item['text'] );
		}
		$total += strlen( $item['text'] );
	}
	$of = array();
	foreach ( $here as $n => $change ) {
		$list  = qtrad_readable_ranges( $items, $change['by'], $change['from'], $change['to'] );
		$place = $list ? 0 : qtrad_readable_place( $items, $change['by'], $change['from'], $total )[0];
		foreach ( $list ? $list : array( array( $place, $place ) ) as $span ) {
			foreach ( $parts as $part ) {
				if ( $span[0] > $part[0] + $part[1] || $span[1] < $part[0] ) {
					continue;
				}
				foreach ( $right as $i => $one ) {
					if ( $one['at'] <= $part[2] + $span[1] - $part[0] && $one['end'] >= $part[2] + $span[0] - $part[0] ) {
						$of[ $i ][ $n ] = true;
					}
				}
			}
		}
	}
	return $of;
}

/** Which words and numbers of a text are names: what a language has itself, and what stands there only once. */
function qtrad_readable_known( $items, $lang, $text, $new ) {
	$known = array( 'shared' => array(), 'own' => array(), 'pairs' => array(), 'once' => array() );
	foreach ( $new as $one ) {
		// Also the new values for all languages, which this one may have typed itself.
		$items[] = array( 'lang' => '', 'text' => $one );
	}
	foreach ( $items as $item ) {
		if ( '' !== $item['lang'] && $lang !== $item['lang'] ) {
			continue;
		}
		$last = null;
		foreach ( qtrad_readable_letters( $item['text'] ) as $word ) {
			$known[ '' === $item['lang'] ? 'shared' : 'own' ][ $word[0] ] = true;
			if ( '' !== $item['lang'] && null !== $last ) {
				$known['pairs'][ $last . ' ' . $word[0] ] = true;
			}
			$last = $word[0];
		}
	}
	foreach ( array_count_values( array_column( qtrad_readable_letters( $text ), 0 ) ) as $word => $count ) {
		if ( 1 === $count && 'w' === substr( (string) $word, 0, 1 ) ) {
			$known['once'][ $word ] = true;
		}
	}
	return $known;
}

/** The words of a text, and those of them that are names. */
function qtrad_readable_name_words( $text, $known ) {
	$list  = qtrad_readable_letters( $text );
	$names = array();
	$with  = function ( $i, $j ) use ( $text, $list ) {
		// In one wording: nothing but spaces, signs or a tag such as strong between them.
		$between = isset( $list[ $i ], $list[ $j ] ) ? substr( $text, $list[ $i ][2], $list[ $j ][1] - $list[ $i ][2] ) : '"';
		return ! preg_match( '~[<>"{}\n]~', preg_replace( '~</?(?:strong|b|em|i|a|span|mark|small)\b[^<>]*>~i', '', $between ) );
	};
	foreach ( $list as $i => $word ) {
		if ( 'w' === $word[0][0] && ( ! isset( $known['shared'][ $word[0] ] ) || isset( $known['once'][ $word[0] ] ) || isset( $known['own'][ $word[0] ] ) ) ) {
			$names[ $i ] = $word;
		}
	}
	$found = $names;
	foreach ( $list as $i => $word ) {
		if ( 'n' !== $word[0][0] ) {
			continue;
		}
		foreach ( array( $i - 1, $i + 1 ) as $j ) {
			// "Room 9" is a name, and "9 EUR" is not.
			if ( isset( $names[ $j ] ) && $with( min( $i, $j ), max( $i, $j ) ) && ( ! isset( $known['shared'][ $word[0] ] ) || isset( $known['pairs'][ $j < $i ? $list[ $j ][0] . ' ' . $word[0] : $word[0] . ' ' . $list[ $j ][0] ] ) ) ) {
				$found[ $i ] = $word;
			}
		}
	}
	ksort( $found );
	return array( $list, array_values( $found ) );
}

/**
 * The words and numbers of a text and of the settings of its blocks, without tags, block names and keys.
 *
 * @return array[] array( word, from, to ). A word begins with w and a number with n.
 */
function qtrad_readable_letters( $text ) {
	$blank = function ( $match ) { return str_repeat( ' ', strlen( $match[0] ) ); };
	$text  = preg_replace_callback( '~<(?!!--)[^<>]*>|<!--\s*/?wp:[a-z0-9/_-]+|"[^"\\\\]*"\s*:|\\\\[nrt]~i', $blank, $text );
	$list  = array();
	preg_match_all( '~[\p{L}\p{M}\p{N}_]+~u', (string) $text, $match, PREG_OFFSET_CAPTURE );
	foreach ( $match[0] as $word ) {
		// Capitals do not make another name.
		$list[] = array( 1 === preg_match( '~\p{L}~u', $word[0] ) ? 'w' . ( function_exists( 'mb_strtolower' ) ? mb_strtolower( $word[0], 'UTF-8' ) : strtolower( $word[0] ) ) : 'n' . $word[0], $word[1], $word[1] + strlen( $word[0] ) );
	}
	return $list;
}

/**
 * The names in a text, which are the words that are not for all languages, and the borders of its rows.
 *
 * @param array $known From qtrad_readable_known().
 */
function qtrad_readable_names( $text, $known ) {
	$border = '</?(?:table|tr|li|dt|dd|p|h[1-6]|div|ul|ol|dl|td|th|figure|figcaption)\b[^<>]*>|<br\b[^<>]*>|<!--.*?-->|\n';
	preg_match_all( '~' . $border . '~is', $text, $match, PREG_OFFSET_CAPTURE );
	$borders = array_map( function ( $tag ) { return array( $tag[1], $tag[1] + strlen( $tag[0] ) ); }, $match[0] );
	$names   = array();
	$count   = array();
	$last    = -1;
	$next    = 0;
	$letters = qtrad_readable_name_words( $text, $known );
	$is_name = array_column( $letters[1], 0, 1 );
	foreach ( $letters[0] as $word ) {
		$from = $word[1];
		if ( ! isset( $is_name[ $from ] ) ) {
			$last = -1;
			continue;
		}
		for ( $new = $last < 0; isset( $borders[ $next ] ) && $borders[ $next ][0] < $from; $next++ ) {
			$new = true;
		}
		if ( $new ) {
			$last           = count( $names );
			$names[ $last ] = array( $from, $from, array() );
		}
		$names[ $last ][1]   = $word[2];
		$names[ $last ][2][] = $word[0];
		$count[ $word[0] ]   = isset( $count[ $word[0] ] ) ? $count[ $word[0] ] + 1 : 1;
	}
	$rows = array();
	$head = null;
	$word = 0;
	preg_match_all( '~<table\b|<tr\b(?:(?!</?tr\b).)*</tr\s*>~is', $text, $match, PREG_OFFSET_CAPTURE );
	foreach ( $match[0] as $row ) {
		if ( 0 === strncasecmp( $row[0], '<table', 6 ) ) {
			$head = null;
			continue;
		}
		preg_match_all( '~<t[dh]\b[^<>]*>(.*?)</t[dh]\s*>~is', $row[0], $cells, PREG_OFFSET_CAPTURE );
		$list = array();
		foreach ( $cells[1] as $cell ) {
			$from  = $row[1] + $cell[1];
			$to    = $from + strlen( $cell[0] );
			$found = array();
			for ( ; isset( $letters[1][ $word ] ) && $letters[1][ $word ][1] < $to; $word++ ) {
				if ( $letters[1][ $word ][1] >= $from ) {
					$found[] = $letters[1][ $word ][0];
				}
			}
			$list[] = array( $from, $to, $found );
		}
		$head   = null === $head ? $list : $head;
		// Below cells over several rows the columns are not counted.
		$rows[] = array( $row[1], $row[1] + strlen( $row[0] ), $list, count( $head ) === count( $list ) ? $head : array() );
	}
	$opens = array();
	$place = 0;
	$words = array_column( $letters[0], 1 );
	foreach ( $names as $i => $name ) {
		for ( ; $words[ $place ] < $name[0]; $place++ ) {
			continue;
		}
		$opens[ $name[0] ] = 0 === $i || ( $place > 0 && $words[ $place - 1 ] >= $names[ $i - 1 ][1] );
	}
	return array( 'text' => $text, 'opens' => $opens, 'names' => $names, 'count' => $count, 'shared' => array_diff_key( $known['shared'], $known['own'] ), 'rows' => $rows, 'borders' => $borders, 'starts' => array_column( $names, 0 ), 'words' => array_column( $letters[0], 1 ) );
}

/** What stands beside a place: the names of its row, or the nearest ones. */
function qtrad_readable_beside( $text, $at, $end, $sides ) {
	$row  = array( 0, strlen( $text ) );
	$head = null;
	foreach ( $sides['borders'] as $border ) {
		if ( $border[1] <= $at ) {
			$row[0] = $border[1];
		} elseif ( $border[0] >= $end ) {
			$row[1] = $border[0];
			break;
		}
	}
	foreach ( $sides['rows'] as $one ) {
		if ( $one[0] <= $at && $one[1] >= $end ) {
			$row = $one;
			foreach ( $one[2] as $i => $cell ) {
				$head = $cell[0] <= $at && $cell[1] >= $end && isset( $one[3][ $i ] ) && $one[3][ $i ][0] !== $cell[0] ? $one[3][ $i ][2] : $head;
			}
		}
	}
	$beside = array( null, null );
	$above  = array();
	$mine   = array( array(), array() );
	$all    = array();
	// In a tag, or in the settings of a block, only what is in its row or in the same settings belongs to it.
	$open   = $at ? strrpos( $text, '<', $at - strlen( $text ) - ( $at === strlen( $text ) ? 1 : 0 ) ) : false;
	$inside = false !== $open && $open < $at && false === strpos( substr( $text, $open, $at - $open ), '>' );
	if ( $inside && '<!--' === substr( $text, $open, 4 ) ) {
		$close = strpos( $text, '-->', $at );
		$row   = array( $open, false === $close ? strlen( $text ) : $close );
	}
	foreach ( $sides['names'] as $name ) {
		$only = array_intersect_key( array_flip( $name[2] ), $sides['once'] );
		$here = $name[0] >= $row[0] && $name[1] <= $row[1];
		$all  = $here ? array_merge( $all, $name[2] ) : $all;
		if ( $inside && ! $here ) {
			continue;
		}
		if ( $name[1] <= $at ) {
			$beside[0] = $name;
			$above     = $only ? $name[2] : $above;
			$mine[0]   = $only && $here ? $name[2] : $mine[0];
		} elseif ( $name[0] >= $end ) {
			$beside[1] = $beside[1] ? $beside[1] : $name;
			$mine[1]   = $only && $here && ! $mine[1] ? $name[2] : $mine[1];
			if ( ! $here ) {
				break;
			}
		}
	}
	$first = 0;
	$last  = count( $sides['words'] );
	while ( $first < $last ) {
		$middle = ( $first + $last ) >> 1;
		if ( $sides['words'][ $middle ] < $row[0] ) {
			$first = $middle + 1;
		} else {
			$last = $middle;
		}
	}
	// A row that begins with a name has each value behind its name, and what follows is the next one.
	$begins = isset( $sides['words'][ $first ] ) && in_array( $sides['words'][ $first ], $sides['starts'], true );
	$in     = array_map( function ( $name ) use ( $row ) { return $name && $name[0] >= $row[0] && $name[1] <= $row[1] ? $name[2] : array(); }, $beside );
	// The names before and after that of this place, without words that all languages share.
	$around = function ( $name, $step ) use ( $sides ) {
		for ( $i = $name ? array_search( $name[0], $sides['starts'], true ) + $step : -1; isset( $sides['names'][ $i ] ); $i += $step ) {
			if ( array_diff_key( array_flip( $sides['names'][ $i ][2] ), $sides['shared'] ) ) {
				return $sides['names'][ $i ][2];
			}
		}
		return array();
	};
	return array(
		'at'    => $at,
		'from'  => $at,
		'old'   => '',
		'end'   => $end,
		'row'   => $row,
		'in'    => $begins && $in[0] ? array( $in[0], array() ) : $in,
		'near'  => $head ? array( $head, array() ) : array_map( function ( $name ) { return $name ? $name[2] : array(); }, $beside ),
		'above' => $head ? array() : $above,
		'head'  => (bool) $head,
		'name'  => $beside[0] && $beside[0][1] <= $row[0] ? array( $beside[0][0], $beside[0][1] ) : null,
		'all'   => $begins ? array() : $all,
		'words' => $all,
		// A name with a value before it begins a row of its own. With a name before it, it can be the description below that.
		'opens' => $beside[0] && $sides['opens'][ $beside[0][0] ],
		'next'  => array( $around( $beside[ $begins || ! $in[1] ? 0 : 1 ], -1 ), $around( $beside[ $begins || ! $in[1] ? 0 : 1 ], 1 ) ),
		// The nearest one in the row that no other row has.
		'mine'  => $mine[0] ? $mine[0] : $mine[1],
	);
}

/** Each place where a text changes, and what stands beside it. */
function qtrad_readable_places( $text, $new, $sides ) {
	$places  = array();
	$changes = $text === $new ? array() : qtrad_readable_word_changes( $text, $new );
	$often   = array();
	$whole   = array();
	foreach ( $changes as $change ) {
		// Of the whole word, and of a number such as 12.50 or 9:00 all of it.
		preg_match( '~(?:\p{N}+[.,:])*[\p{L}\p{M}\p{N}_]*$~uD', substr( $text, 0, $change[0] ), $start );
		preg_match( '~^[\p{L}\p{M}\p{N}_]*(?:[.,:]\p{N}+)*~u', substr( $text, $change[1] ), $stop );
		$from = $change[0] - ( $start ? strlen( $start[0] ) : 0 );
		$to   = $change[1] + ( $stop ? strlen( $stop[0] ) : 0 );
		$last = count( $whole ) - 1;
		if ( $last >= 0 && $whole[ $last ][1] > $from ) {
			$whole[ $last ][1]   = max( $whole[ $last ][1], $to );
			$whole[ $last ][3]   = $change[1];
			$whole[ $last ][4][] = $change;
		} else {
			$whole[] = array( $from, $to, $change[0], $change[1], array( $change ) );
		}
	}
	foreach ( $whole as $one ) {
		$old = substr( $text, $one[0], $one[1] - $one[0] );
		$put = $old;
		foreach ( array_reverse( $one[4] ) as $change ) {
			$put = substr_replace( $put, $change[2], $change[0] - $one[0], $change[1] - $change[0] );
		}
		if ( ! isset( $often[ $old ] ) ) {
			$often[ $old ] = count( qtrad_readable_stands( $text, $old ) ) > 1;
		}
		$beside   = qtrad_readable_beside( $text, $one[2], $one[3], $sides );
		$row      = $beside['row'];
		$places[] = array( 'from' => $one[0], 'old' => $old ) + $beside + array( 'new' => $put, 'often' => $often[ $old ], 'was' => trim( substr( $text, $row[0], $row[1] - $row[0] ) ), 'is' => '', 'title' => '' );
		$places[ count( $places ) - 1 ]['title'] = qtrad_readable_line_above( $text, $beside, $sides['borders'] );
	}
	foreach ( $places as $i => $place ) {
		// The row as it is then, with all that changes in it.
		$row = array( $place['row'][0], $place['row'][1] );
		foreach ( $changes as $change ) {
			$more    = strlen( $change[2] ) - ( $change[1] - $change[0] );
			$row[0] += $change[1] <= $place['row'][0] && $change[0] < $place['row'][0] ? $more : 0;
			$row[1] += $change[1] <= $place['row'][1] ? $more : 0;
		}
		$places[ $i ]['is']  = $place['title'] . trim( substr( $new, $row[0], max( 0, $row[1] - $row[0] ) ) );
		$places[ $i ]['was'] = $place['title'] . $place['was'];
	}
	return $places;
}

/** What stands around each changed place for all languages, such as the unit behind a number, and whether the value is there once. */
function qtrad_readable_around( $places, $items, $lang, $text, $now, $borders ) {
	foreach ( $places as $i => $place ) {
		$old  = trim( $place['old'] );
		$from = $place['from'] + strlen( $place['old'] ) - strlen( ltrim( $place['old'] ) );
		$to   = $from + strlen( $old );
		$unit = array( $from, $to );
		$at   = 0;
		foreach ( $items as $item ) {
			if ( '' !== $item['lang'] && $lang !== $item['lang'] ) {
				continue;
			}
			if ( '' === $item['lang'] && $at <= $from && $at + strlen( $item['text'] ) >= $to ) {
				$unit = array( $at, $at + strlen( $item['text'] ) );
			}
			$at += strlen( $item['text'] );
		}
		$line = array( 0, strlen( $text ) );
		foreach ( $borders as $border ) {
			if ( $border[1] <= $from ) {
				$line[0] = $border[1];
			} elseif ( $border[0] >= $to ) {
				$line[1] = $border[0];
				break;
			}
		}
		$unit  = array( max( $unit[0], $line[0] ), min( $unit[1], $line[1] ) );
		$open  = strrpos( substr( $text, 0, $from ), '<' );
		if ( false !== $open && false === strpos( substr( $text, $open, $from - $open ), '>' ) ) {
			// In a tag or in the settings of a block it is only the value.
			$unit = array( $from, $to );
			$line = array( -1, strlen( $text ) + 1 );
		}
		// Not over a tag, a sign that divides, or a word with a number: those are values of their own.
		// Only a sign, such as that of a currency, is told by the number beside it.
		$stop = '(?:[<>(),;/|\n]|[.!?](?=\s)' . ( preg_match( '~[\p{L}\p{N}]~u', $old ) ? '|[\p{L}\p{M}\p{N}_]*\p{N}[\p{L}\p{M}\p{N}_]*' : '' ) . ')';
		$core = array( $from, $to );
		if ( preg_match( '~^\p{N}+$~uD', $old ) ) {
			// The parts of a telephone number are one.
			$core[0] -= preg_match( '~(?<![\p{L}\p{N}])(?:\+?\p{N}+ )+$~uD', substr( $text, $unit[0], $from - $unit[0] ), $match ) ? strlen( $match[0] ) : 0;
			$core[1] += preg_match( '~^(?: \p{N}+)+(?![\p{L}\p{N}])~u', substr( $text, $to, $unit[1] - $to ), $match ) ? strlen( $match[0] ) : 0;
		}
		if ( preg_match_all( '~' . $stop . '~u', substr( $text, $unit[0], $core[0] - $unit[0] ), $match, PREG_OFFSET_CAPTURE ) ) {
			$match   = end( $match[0] );
			$unit[0] += $match[1] + strlen( $match[0] );
		}
		if ( preg_match( '~' . $stop . '~u', substr( $text, $core[1], $unit[1] - $core[1] ), $match, PREG_OFFSET_CAPTURE ) ) {
			$unit[1] = $core[1] + $match[0][1];
		}
		$whole = substr( $text, $unit[0], $unit[1] - $unit[0] );
		$start = $unit[0] + strlen( $whole ) - strlen( ltrim( $whole ) );
		$sign  = preg_match( '~^[\s,;:.]+~', substr( $text, $start, max( 0, $from - $start ) ), $match ) ? strlen( $match[0] ) : 0;
		$whole = rtrim( substr( $whole, $start + $sign - $unit[0] ) );
		$end   = $start + $sign + strlen( $whole );
		$whole = $end > $to ? substr( $whole, 0, $to - $start - $sign ) . preg_replace( '~[\s,;:.]+$~D', '', substr( $text, $to, $end - $to ) ) : $whole;
		$start += $sign;
		$places[ $i ]['unit'] = array( $whole, $from - $start, strlen( $old ), $line[0] >= 0 && '' === trim( substr( $text, $line[0], $start - $line[0] ) ), $line[0] >= 0 && '' === trim( substr( $text, $start + strlen( $whole ), $line[1] - $start - strlen( $whole ) ) ) );
		$places[ $i ]['stands'] = qtrad_readable_stands_old( $now, $places[ $i ] );
		$places[ $i ]['many']   = count( qtrad_readable_stands_old( $text, $places[ $i ] ) ) > 1 || count( $places[ $i ]['stands'] ) > 1;
	}
	return $places;
}

/** Where the old value stands with all that it had around it. The same number in the words of a language is not it. */
function qtrad_readable_stands_old( $text, $was, $alone = true ) {
	list( $unit, $from, $size, $first, $last ) = $was['unit'];
	$found = array();
	if ( ! $size ) {
		return $found;
	}
	foreach ( qtrad_readable_stands( $text, $unit ) as $place ) {
		if ( $alone && $first && ! preg_match( '~(?:^|>|\n)[ \t\r]*$~D', substr( $text, max( 0, $place[0] - 200 ), min( 200, $place[0] ) ) ) ) {
			continue;
		}
		if ( $alone && $last && ! preg_match( '~^[ \t\r]*(?:$|<|\n)~D', substr( $text, $place[1], 200 ) ) ) {
			continue;
		}
		$found[] = array( $place[0] + $from, $place[0] + $from + $size );
	}
	return $found;
}

/** The line with the name above a value that has no name in its row, for the question. */
function qtrad_readable_line_above( $text, $place, $borders ) {
	if ( array_filter( $place['in'] ) || ! $place['name'] ) {
		return '';
	}
	$line = array( 0, $place['name'][1] );
	foreach ( $borders as $border ) {
		if ( $border[1] <= $place['name'][0] ) {
			$line[0] = $border[1];
		} elseif ( $border[0] >= $place['name'][1] ) {
			$line[1] = $border[0];
			break;
		}
	}
	$line = trim( wp_strip_all_tags( substr( $text, $line[0], $line[1] - $line[0] ) ) );
	return '' === $line ? '' : $line . "\n";
}

/** Where whole words stand in a text. */
function qtrad_readable_stands( $text, $word ) {
	$word = trim( $word );
	if ( '' === $word ) {
		return array();
	}
	return qtrad_readable_search( $text, $word, '~(?:[\p{L}\p{M}\p{N}_]|\p{N}[.,:])$~uD', '~^(?:[\p{L}\p{M}\p{N}_]|[.,:]\p{N})~u' );
}

/**
 * Where a piece of text stands in another. A regular expression cannot hold a piece of any size, such as a picture that
 * is written into the page.
 *
 * @param string $before What must not stand before it, up to two characters. Empty when anything can.
 * @param string $after  What must not stand behind it.
 * @return array[] list of array( from, to ).
 */
function qtrad_readable_search( $text, $piece, $before, $after ) {
	$found = array();
	$size  = strlen( $piece );
	for ( $at = strpos( $text, $piece ); false !== $at; $at = strpos( $text, $piece, $at ) ) {
		// Twelve bytes are at least two whole characters, without the one that is cut.
		$left  = $at > 12 ? preg_replace( '~^[\x80-\xBF]+~', '', substr( $text, $at - 12, 12 ) ) : substr( $text, 0, $at );
		$right = (string) substr( $text, $at + $size, 12 );
		$right = 12 === strlen( $right ) ? preg_replace( '~[\xC0-\xFF][\x80-\xBF]*$~D', '', $right ) : $right;
		if ( ( '' !== $before && preg_match( $before, $left ) ) || ( '' !== $after && preg_match( $after, $right ) ) ) {
			++$at;
			continue;
		}
		$found[] = array( $at, $at + $size );
		$at     += $size;
	}
	return $found;
}

/** Whether two places are the same change. */
function qtrad_readable_is_same_change( $one, $two ) {
	return trim( $one['new'] ) === trim( $two['new'] ) && trim( $one['old'] ) === trim( $two['old'] );
}

/** Each place where the old value still stands, with what is beside it, and whether none of the changes is there. */
function qtrad_readable_found( $was, $now, $places, $sides, &$known, $alone = true ) {
	$key = serialize( array( $alone, $was['unit'], trim( $was['old'] ), trim( $was['new'] ) ) );
	if ( isset( $known[ $key ] ) ) {
		return $known[ $key ];
	}
	$found = array();
	foreach ( qtrad_readable_stands_old( $now, $was, $alone ) as $one ) {
		$open = true;
		foreach ( $places as $place ) {
			$open = $open && ! ( $place['at'] < $one[1] && $place['end'] > $one[0] );
		}
		if ( $open ) {
			$found[] = qtrad_readable_beside( $now, $one[0], $one[1], $sides[1] );
		}
	}
	$known[ $key ] = $found;
	return $found;
}

/** The same changes, those beside the same name first. */
function qtrad_readable_same_changes( $list ) {
	$same = array();
	foreach ( $list as $i => $one ) {
		$same[ trim( $one['old'] ) . "\0" . trim( $one['new'] ) ][ implode( ' ', array_merge( $one['words'], $one['near'][0] ) ) ][ $i ] = $one;
	}
	return function ( $one ) use ( $same ) {
		$key  = trim( $one['old'] ) . "\0" . trim( $one['new'] );
		$name = implode( ' ', array_merge( $one['words'], $one['near'][0] ) );
		if ( ! isset( $same[ $key ] ) ) {
			return array();
		}
		$first = isset( $same[ $key ][ $name ] ) ? $same[ $key ][ $name ] : array();
		foreach ( $same[ $key ] as $list ) {
			$first += $list;
		}
		return $first;
	};
}

/** Those changes that are beside their name in the text of a language. */
function qtrad_readable_arrived( $right, $places, $sides ) {
	$same = qtrad_readable_same_changes( $places );
	return array_filter( $right, function ( $was ) use ( $same, $sides ) {
		foreach ( $same( $was ) as $place ) {
			if ( qtrad_readable_belongs( $was, $place, $sides ) ) {
				return true;
			}
		}
		return false;
	} );
}

/** Where an amount stands with its unit, also written in another way, such as 12.00 EUR or EUR 12 for 12 EUR. */
function qtrad_readable_stands_amount( $text, $was ) {
	$plain = preg_replace( '~[.,]0+$~D', '', trim( $was['old'] ) );
	$sides = array( substr( $was['unit'][0], 0, $was['unit'][1] ), substr( $was['unit'][0], $was['unit'][1] + $was['unit'][2] ) );
	$found = array();
	$sign  = '';
	foreach ( $sides as $i => $side ) {
		$sign = preg_match( $i ? '~^[ \x{a0}]?([\p{Sc}%]|\p{L}+)~u' : '~([\p{Sc}%]|\p{L}+)[ \x{a0}]?$~uD', $side, $match ) ? $match[1] : $sign;
	}
	if ( '' === $sign || '' === $plain ) {
		return $found;
	}
	$sign   = preg_quote( $sign, '~' );
	$space  = '(?:[ \x{a0}]|&nbsp;)?';
	$number = preg_quote( $plain, '~' ) . '(?:[.,]0+)?';
	preg_match_all( '~(?:(?<![\p{L}\p{M}\p{N}_])' . $sign . $space . '(' . $number . ')(?![\p{L}\p{M}\p{N}_]|[.,:]\p{N})|(?<![\p{L}\p{M}\p{N}_])(?<!\p{N}[.,:])(' . $number . ')' . $space . $sign . '(?![\p{L}\p{M}\p{N}_]))~u', $text, $match, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
	foreach ( $match as $one ) {
		$one     = end( $one );
		$found[] = array( $one[1], $one[1] + strlen( $one[0] ) );
	}
	return $found;
}

/** Those changes that did not get into the text of a language, which still has the old value. */
function qtrad_readable_missed( $right, $places, $text, $now, $sides, $result ) {
	$missed = array();
	$known  = array();
	$same   = qtrad_readable_same_changes( $places );
	foreach ( $right as $i => $was ) {
		foreach ( $same( $was ) as $place ) {
			if ( qtrad_readable_belongs( $was, $place, $sides ) ) {
				continue 2;
			}
		}
		$open  = function ( $one ) use ( $places ) {
			foreach ( $places as $place ) {
				if ( $place['at'] < $one[1] && $place['end'] > $one[0] ) {
					return false;
				}
			}
			return true;
		};
		$lines = array_filter( array_map( 'trim', preg_split( '~<[^<>]*>|\n~', $was['old'] ) ), 'strlen' );
		if ( count( $lines ) > 1 && '' !== trim( $was['new'] ) && false === strpos( $result, trim( $was['new'] ) ) ) {
			// Several lines were replaced as one, and the language has some of them in another order.
			foreach ( $lines as $line ) {
				if ( qtrad_readable_stands( $now, $line ) && qtrad_readable_stands( $result, $line ) && ! qtrad_readable_stands( $was['new'], $line ) ) {
					$missed[ $i ] = $was;
					continue 2;
				}
			}
		}
		$left  = qtrad_readable_found( $was, $now, $places, $sides, $known );
		$found = false;
		foreach ( $left as $place ) {
			$found = $found || qtrad_readable_belongs( $was, $place, $sides );
		}
		foreach ( $found ? array() : qtrad_readable_found( $was, $now, $places, $sides, $known, false ) as $place ) {
			// The language has written something before or behind the value, in a row with its name.
			$found = $found || ( array_intersect( $was['words'] ? $was['words'] : $was['near'][0], array_merge( $place['words'], $place['near'][0] ) ) && qtrad_readable_belongs( array( 'stands' => qtrad_readable_stands_old( $now, $was, false ) ) + $was, $place, $sides ) );
		}
		if ( ! $found && preg_match( '~^\p{N}+(?:[.,]\p{N}+)*$~uD', trim( $was['old'] ) ) ) {
			// The language has only written the same amount in another way.
			$stands = qtrad_readable_stands_amount( $now, $was );
			$mine   = array_flip( $was['words'] ? $was['words'] : $was['near'][0] );
			$mine   = array_intersect_key( $mine, $sides[0]['lone'] );
			$above  = $mine ? array() : array_intersect_key( array_flip( $was['above'] ), $sides[0]['lone'] );
			$mine  += $above;
			foreach ( $mine && count( $stands ) >= count( qtrad_readable_stands_amount( $text, $was ) ) ? array_filter( $stands, $open ) : array() as $one ) {
				$place = qtrad_readable_beside( $now, $one[0], $one[1], $sides[1] );
				$found = $found || ! array_diff_key( $mine, array_flip( array_merge( $place['words'], $place['near'][0], $above ? $place['above'] : array() ) ) );
			}
		}
		if ( ! $left ) {
			// The name was replaced with its value, and the language has another wording of the name.
			$value = $was['old'];
			foreach ( $sides[0]['names'] as $name ) {
				$value = $name[0] >= $was['from'] && $name[1] <= $was['from'] + strlen( $was['old'] ) ? substr( $was['old'], $name[1] - $was['from'] ) : $value;
			}
			$value = preg_replace( '~^[^\p{L}\p{N}]+~u', '', $value );
			if ( $value !== $was['old'] && '' !== trim( $value ) && ! preg_match( '~[<\n]~', $was['old'] ) && ! qtrad_readable_stands( $was['new'], $value ) ) {
				$left = array_filter( qtrad_readable_stands( $now, $value ), $open );
				$left = count( $left ) >= count( qtrad_readable_stands( $text, $value ) ) ? $left : array();
			}
		}
		$name = array_flip( $was['words'] ? $was['words'] : $was['near'][0] );
		// Words that stand in other names too do not tell which one it is.
		$name = array_intersect_key( $name, $sides[0]['lone'] ) ? array_intersect_key( $name, $sides[0]['lone'] ) : $name;
		$new  = false;
		if ( $left && ! $found && $name && ! array_intersect_key( $name, $sides[1]['count'] ) ) {
			// The name is gone, and the old value stands beside one that was not there.
			foreach ( qtrad_readable_found( $was, $now, $places, $sides, $known ) as $beside ) {
				$here = $beside['words'] ? $beside['words'] : $beside['near'][0];
				$new  = $new || ( array_diff_key( array_flip( $here ), $sides[0]['count'] ) && ! array_intersect_key( array_flip( $here ), $sides[0]['lone'] ) );
			}
		}
		if ( $found || $new || ( $left && count( $left ) >= count( qtrad_readable_stands_old( $text, $was ) ) ) ) {
			$missed[ $i ] = $was;
		}
	}
	return $missed;
}

/** Whether another name stands instead of the name of a row: a new wording, or another row instead of this one. Nobody can tell. */
function qtrad_readable_is_replaced( $was, $place, $sides ) {
	// Words that all languages share, such as "new", are no names.
	$own  = function ( $words ) use ( $sides ) { return array_diff_key( array_flip( $words ), $sides[0]['shared'], $sides[1]['shared'] ); };
	$row  = array( $own( $was['words'] ), $own( $place['words'] ) );
	$near = array( $own( $was['near'][0] ), $own( $place['near'][0] ) );
	if ( $row[0] || $row[1] ) {
		return $row[0] && $row[1] && ! array_intersect_key( $row[0], $row[1] );
	}
	return $was['opens'] && $place['opens'] && $near[0] && $near[1] && ! array_intersect_key( $near[0], $near[1] );
}

/** The same for a value that is there once, before and after. Then it is that of another row only if its own row is gone, or has another value. */
function qtrad_readable_belongs_once( $was, $place, $sides, $other ) {
	$names = array_filter( $was['in'] );
	$name  = $names ? array_merge( ...array_values( $names ) ) : $was['near'][0];
	if ( ! array_diff_key( array_flip( array_merge( $place['words'], $place['near'][0], $place['near'][1] ) ), $sides[0]['shared'], $sides[1]['shared'] ) ) {
		// The language has no words of its own there any more, so no other name either.
		return true;
	}
	if ( ! $name || array_intersect( $name, $place['in'][0], $place['all'] ) || array_intersect( $name, $place['in'][1] ) || array_intersect( $name, $place['near'][0] ) ) {
		return true;
	}
	if ( ! array_diff( $name, array_map( 'strval', array_keys( $sides[1]['count'] ) ) ) ) {
		// The name stands somewhere else. Has it a value of the same kind there?
		foreach ( $sides[1]['names'] as $i => $one ) {
			if ( array_diff( $name, $one[2] ) ) {
				continue;
			}
			$next = isset( $sides[1]['names'][ $i + 1 ] ) ? $sides[1]['names'][ $i + 1 ][0] : strlen( $sides[1]['text'] );
			if ( $place['at'] < $one[0] || $place['at'] > $next ) {
				return '' === $was['unit'][0] || false === strpos( qtrad_readable_without_numbers( wp_strip_all_tags( substr( $sides[1]['text'], $one[0], $next - $one[0] ) ) ), qtrad_readable_without_numbers( $was['unit'][0] ) );
			}
			return true;
		}
		return true;
	}
	if ( qtrad_readable_is_replaced( $was, $place, $sides ) ) {
		return false;
	}
	$away = function ( $one, $two ) use ( $other ) { return $one && $two ? $other( $one, $two ) : (bool) $one !== (bool) $two; };
	return ! ( $away( $was['next'][0], $place['next'][0] ) && $away( $was['next'][1], $place['next'][1] ) );
}

/** Those places that are beside another name than the same change is without the edits of the language. */
function qtrad_readable_misplaced( $right, $places, $sides ) {
	$wrong = array();
	$same  = qtrad_readable_same_changes( $right );
	foreach ( $places as $place ) {
		$list = $same( $place );
		foreach ( $list as $was ) {
			if ( qtrad_readable_belongs( $was, $place, $sides ) ) {
				continue 2;
			}
		}
		if ( $list ) {
			$wrong[] = $place;
		}
	}
	return $wrong;
}

/** Whether two rows are the same apart from numbers, and there is only one such row before and after. Its name can stand in a sentence too. */
function qtrad_readable_is_same_row( $was, $place, $sides ) {
	if ( ! $was['words'] || $was['words'] !== $place['words'] || ! array_diff_key( array_flip( $was['words'] ), $sides[0]['shared'], $sides[1]['shared'] ) ) {
		return false;
	}
	$row = trim( qtrad_readable_without_numbers( substr( $sides[0]['text'], $was['row'][0], $was['row'][1] - $was['row'][0] ) ) );
	return '' !== $row && trim( qtrad_readable_without_numbers( substr( $sides[1]['text'], $place['row'][0], $place['row'][1] - $place['row'][0] ) ) ) === $row
		&& 1 === substr_count( $sides[0]['kind'], $row ) && 1 === substr_count( $sides[1]['kind'], $row );
}

/** The same text with 0 for every number. */
function qtrad_readable_without_numbers( $text ) {
	return preg_replace( '~\p{N}+(?:[.,:]\p{N}+)*~u', '0', $text );
}

/** Whether a language has written a word once more than before, so that it stands in its old place too. */
function qtrad_readable_is_again( $word, $sides ) {
	return isset( $sides[0]['count'][ $word ], $sides[1]['count'][ $word ] ) && $sides[1]['count'][ $word ] > $sides[0]['count'][ $word ];
}

/** Whether a place in the text of a language is beside the same name as one in the original. */
function qtrad_readable_belongs( $was, $place, $sides ) {
	if ( qtrad_readable_is_same_row( $was, $place, $sides ) ) {
		return true;
	}
	$some  = function ( $words, $count ) { return count( array_intersect_key( array_flip( $words ), $count ) ); };
	$only  = $sides[0]['lone'];
	if ( '' === trim( $was['old'] ) && preg_match( '~<(?:tr|li|p|h[1-6]|br)\b|\n~i', $was['new'] ) ) {
		$above = array_intersect_key( array_flip( $was['near'][0] ), $only );
		if ( $above && ! array_intersect_key( $above, $sides[1]['count'] ) ) {
			// A new row below one that the language has deleted: it is below the next one now.
			return true;
		}
	}
	$name  = array_merge( $was['words'], $was['near'][0] );
	$here  = array_merge( $place['words'], $place['near'][0] );
	if ( preg_match( '~\p{N}~u', $was['old'] ) && ! in_array( $place['from'] + strlen( $place['old'] ) - strlen( ltrim( $place['old'] ) ), array_column( $was['stands'], 0 ), true ) && $name && ! array_intersect( array_intersect_key( array_flip( $name ), $only ) ? array_map( 'strval', array_keys( array_intersect_key( array_flip( $name ), $only ) ) ) : $name, $here ) ) {
		// The same number in other words, those of the language.
		return false;
	}
	$own   = function ( $words ) use ( $sides ) { return (bool) array_diff_key( array_flip( $words ), $sides[0]['shared'], $sides[1]['shared'] ); };
	$text  = array( substr( $sides[0]['text'], $was['row'][0], $was['row'][1] - $was['row'][0] ), substr( $sides[1]['text'], $place['row'][0], $place['row'][1] - $place['row'][0] ) );
	$stood = in_array( $place['from'] + strlen( $place['old'] ) - strlen( ltrim( $place['old'] ) ), array_column( $was['stands'], 0 ), true );
	$count = function ( $text ) { return preg_match_all( '~\p{N}+(?:[.,:]\p{N}+)*~u', wp_strip_all_tags( $text ) ); };
	if ( ! $stood && preg_match( '~\p{N}~u', $was['old'] ) && $count( $text[1] ) > $count( $text[0] ) ) {
		// The language has one more number in this row, and what stood around the value is not there any more.
		return false;
	}
	if ( $was['words'] && $place['words'] && 1 === count( qtrad_readable_stands( $text[0], $was['unit'][0] ) ) && 1 >= count( qtrad_readable_stands( $text[1], $was['unit'][0] ) ) ) {
		// One value in the row: a word that only this row has tells which one it is.
		$common = array_intersect_key( array_flip( array_intersect( $was['words'], $place['words'] ) ), $only );
		$strange = array_filter( array_intersect_key( array_flip( array_diff( $place['words'], $was['words'] ) ), $only ), function ( $word ) use ( $sides ) { return ! qtrad_readable_is_again( $word, $sides ); }, ARRAY_FILTER_USE_KEY );
		if ( $common && ! $strange && ( $own( array_map( 'strval', array_keys( $common ) ) ) || ( ! $own( $was['words'] ) && ! $own( $was['near'][0] ) ) ) ) {
			return true;
		}
	}
	$lone  = array_map( 'strval', array_keys( $only ) );
	$other = function ( $one, $two ) use ( $sides, $some, $only, $lone ) {
		$gone = array_diff( $one, $two );
		// A word that this row has got, while it still stands where it was, does not make another row of it.
		$come = array_filter( array_diff( $two, $one ), function ( $word ) use ( $sides ) { return ! qtrad_readable_is_again( $word, $sides ); } );
		if ( ! $one || ( ! $gone && ! $come ) ) {
			return false;
		}
		$count = array( $some( $gone, $sides[1]['count'] ), $some( $come, $sides[0]['count'] ) );
		// With a word in common it can be the same name in a new wording.
		return array_intersect( $one, $two ) ? $some( array_intersect( $gone, $lone ), $sides[1]['count'] ) + $some( $come, $only ) > 0 || ( $gone && $count[0] === count( array_unique( $gone ) ) ) || ( $come && $count[1] === count( array_unique( $come ) ) ) : $count[0] + $count[1] > 0;
	};
	$often = $was['many'] || $was['head'];
	$names = array_filter( $was['in'] );
	if ( ! $often ) {
		return qtrad_readable_belongs_once( $was, $place, $sides, $other );
	}
	$one   = array_filter( $names ? array_merge( ...array_values( $names ) ) : array(), function ( $word ) use ( $sides ) { return isset( $sides[0]['count'][ $word ] ) && 1 === $sides[0]['count'][ $word ]; } );
	$else  = $names && ( $other( $was['in'][0], $place['in'][0] ) || $other( $was['in'][1], $place['in'][1] ) );
	// Without a name in common the row does not say which one it is, then what is around it does.
	$same  = $names && ( array_intersect( $was['in'][0], $place['in'][0] ) || array_intersect( $was['in'][1], $place['in'][1] ) );
	if ( $same && ! $own( array_merge( $was['in'][0], $was['in'][1] ) ) && $own( $was['near'][0] ) && $own( $place['near'][0] ) && ! $own( array_intersect( $was['all'], $place['all'] ) ) ) {
		// A word such as "new", which all languages share, is no name beside those that are translated.
		$same = false;
	}
	// Where the language has removed its own words, the shared ones further up are not another name.
	$above = function ( $one, $two ) use ( $other, $own ) { return ! ( $own( $one ) && ! $own( $two ) ) && $other( $one, $two ); };
	$else  = $else || ( ! $same && $often && $above( $was['near'][0], $place['near'][0] ) );
	$name = $names ? array_merge( ...array_values( $names ) ) : $was['near'][0];
	$here = array_merge( $place['in'][0], $place['in'][1], $place['near'][0] );
	if ( ! $else && $often && ! $same && $name && $own( $here ) && ! array_intersect( $name, $here ) ) {
		// Another name is a new wording when the ones around it are the same, or one of them.
		$away = function ( $one, $two ) use ( $other ) { return $one && $two ? $other( $one, $two ) : (bool) $one !== (bool) $two; };
		$else = $away( $was['next'][0], $place['next'][0] ) && $away( $was['next'][1], $place['next'][1] );
	}
	$else = $else || qtrad_readable_is_replaced( $was, $place, $sides );
	// A row without a name of its own, such as an item in a list of an item, belongs to the last name above it.
	return ! ( $else || ( ( ! $one || ! $same ) && $often && ( $was['mine'] && $same ? $other( $was['mine'], $place['mine'] ) : $above( $was['above'], $place['above'] ) ) ) );
}

/**
 * A paragraph that a language has moved, or a shared stretch that is still in a paragraph written anew:
 * what was changed in it for all languages goes with it.
 */
function qtrad_readable_follow( $items, $changes, $own, $shared ) {
	$lang  = $own['lang'];
	$text  = '';
	$at    = array();
	foreach ( qtrad_readable_ranges( $items, $lang, $own['from'], $own['to'] ) as $range ) {
		$at[]  = array( $range[0], $range[1], strlen( $text ), $range[2] );
		$text .= substr( $items[ $range[2] ]['text'], $range[0] - $items[ $range[2] ]['at'], $range[1] - $range[0] );
	}
	$edits  = array();
	$pieces = array();
	foreach ( $shared as $change ) {
		$list = qtrad_readable_ranges( $items, $change['by'], $change['from'], $change['to'] );
		$from = $list ? $list[0][0] : qtrad_readable_place( $items, $change['by'], $change['from'], 0 )[0];
		$to   = $list ? $list[ count( $list ) - 1 ][1] : $from;
		foreach ( $at as $range ) {
			if ( $from >= $range[0] && $to <= $range[1] ) {
				$edits[ $from - $range[0] + $range[2] ] = array( $to - $from, $change['text'] );
				$pieces[ $range[2] ]                    = array( substr( $text, $range[2], $range[1] - $range[0] ), $range[2] );
				break;
			}
		}
	}
	krsort( $edits );
	preg_match_all( '~\S(?:(?!\n[ \t\r]*\n).)*~s', $text, $paragraphs, PREG_OFFSET_CAPTURE );
	// Rows, items and lines, which can be in another order.
	$rows = qtrad_readable_rows( $text );
	$rows = count( $rows ) > 1 ? $rows : array();
	if ( $rows && qtrad_readable_rows_moved( $text, $own['text'] ) ) {
		// What stands between the names of two rows is not at its place any more.
		$pieces = array();
	}
	foreach ( array_merge( $paragraphs[0], $pieces, $rows ) as $piece ) {
		$old  = rtrim( $piece[0] );
		$new  = $old;
		$used = array();
		foreach ( $edits as $from => $edit ) {
			$start = $from - $piece[1];
			if ( $start >= 0 && $start + $edit[0] <= strlen( $old ) ) {
				$new    = substr_replace( $new, $edit[1], $start, $edit[0] );
				$used[] = $from;
			}
		}
		if ( ! $used || count( qtrad_readable_words( $old ) ) < 2 ) {
			continue;
		}
		foreach ( $changes as $n => $change ) {
			if ( ! $change['all'] && $change['lang'] === $lang && 1 === substr_count( $change['text'], $old ) ) {
				$changes[ $n ]['text'] = str_replace( $old, $new, $change['text'] );
				$edits                 = array_diff_key( $edits, array_flip( $used ) );
				break;
			}
		}
	}
	foreach ( $changes as $n => $change ) {
		if ( ! $edits || $change['all'] || $change['lang'] !== $lang ) {
			continue;
		}
		if ( $change['from'] === $change['to'] && $change['from'] !== $own['from'] ) {
			// Perhaps the same paragraph in another place, with an edit of its own.
			$was = qtrad_readable_words( $text );
			if ( count( $was ) < 3 || 2 * count( array_intersect_key( $was, qtrad_readable_words( $change['text'] ) ) ) <= count( $was ) ) {
				continue;
			}
		} elseif ( $change['from'] !== $own['from'] || $change['to'] !== $own['to'] || ! qtrad_readable_reordered( $text, $change['text'] ) ) {
			continue;
		}
		// In another order or place: a word that is there only once is found again.
		foreach ( $edits as $from => $edit ) {
			$start = $from - strlen( preg_match( '~[\p{L}\p{M}\p{N}_]*$~uD', substr( $text, 0, $from ), $match ) ? $match[0] : '' );
			$end   = $from + $edit[0] + strlen( preg_match( '~^[\p{L}\p{M}\p{N}_]*~u', substr( $text, $from + $edit[0] ), $match ) ? $match[0] : '' );
			$word  = substr( $text, $start, $end - $start );
			$find  = function ( $in ) use ( $word ) { return '' === trim( $word ) ? array() : qtrad_readable_search( $in, $word, '~[\p{L}\p{M}\p{N}_]$~uD', '~^[\p{L}\p{M}\p{N}_]~u' ); };
			$there = $find( $changes[ $n ]['text'] );
			if ( 1 === count( $there ) && 1 === count( $find( $text ) ) ) {
				$changes[ $n ]['text'] = substr_replace( $changes[ $n ]['text'], substr_replace( $word, $edit[1], $from - $start, $edit[0] ), $there[0][0], strlen( $word ) );
			}
		}
	}
	return $changes;
}

/** The same for a block comment where a setting was added or removed. Null when it is something else, or both changed one setting. */
function qtrad_readable_merge_attributes( $old, $shared, $own, $always = false ) {
	$parts = array();
	foreach ( array( $old, $shared, $own ) as $text ) {
		if ( ! preg_match( '~^<!--\s+wp:([a-z0-9/_-]+)\s+(?:(\{.*\})\s+)?(/?)-->$~isD', $text, $match ) || preg_match( '~\d{16}|\d[eE][+-]?\d~', preg_replace( '~"(?:[^"\\\\]|\\\\.)*"~', '""', $text ) ) ) {
			return null;
		}
		$parts[] = array( $match[1] . $match[3], '' === $match[2] ? new stdClass() : json_decode( $match[2] ), $match );
	}
	if ( $parts[0][0] !== $parts[1][0] || $parts[0][0] !== $parts[2][0] || in_array( null, array_column( $parts, 1 ), true ) ) {
		return null;
	}
	$shape = function ( $value ) use ( &$shape ) { return is_scalar( $value ) || null === $value ? 0 : array( is_object( $value ), array_map( $shape, (array) $value ) ); };
	$same  = function ( $one, $two ) { return wp_json_encode( $one ) === wp_json_encode( $two ); };
	$sizes = array_map( function ( $part ) use ( $shape ) { return $shape( $part[1] ); }, $parts );
	if ( ! $always && $sizes[0] === $sizes[1] && $sizes[0] === $sizes[2] ) {
		// Value by value, without writing the rest anew.
		return null;
	}
	$failed = false;
	$merge  = function ( $old, $shared, $own ) use ( &$merge, &$failed, $same ) {
		if ( $same( $own, $old ) ) {
			return $shared;
		}
		if ( $same( $shared, $old ) || $same( $shared, $own ) ) {
			return $own;
		}
		$lists = is_array( $old ) && is_array( $shared ) && is_array( $own ) && count( $old ) === count( $shared );
		if ( ! $lists && ! ( is_object( $old ) && is_object( $shared ) && is_object( $own ) ) ) {
			$failed = true;
			return $own;
		}
		if ( $lists ) {
			$texts = array_map( function ( $list ) { return array_map( 'wp_json_encode', $list ); }, array( $old, $own ) );
			$order = $texts;
			sort( $order[0] );
			sort( $order[1] );
			if ( count( $own ) === count( $old ) && $order[0] !== $order[1] ) {
				// The same items, some of them edited.
				foreach ( $own as $i => $item ) {
					if ( $old[ $i ] !== $item && ( ! is_scalar( $item ) || preg_match( '~\pL~u', (string) $item ) ) && in_array( $texts[1][ $i ], array_diff_key( $texts[0], array( $i => 1 ) ), true ) && $texts[0][ $i ] !== $texts[1][ $i ] ) {
						// But not at their places any more.
						$failed = true;
					}
					$own[ $i ] = $merge( $old[ $i ], $shared[ $i ], $item );
				}
				return $own;
			}
			// Items can be gone, new or in another order in this language: those that are as they were get the new version.
			foreach ( $texts[1] as $i => $item ) {
				$found = array_keys( $texts[0], $item, true );
				$new   = array_unique( array_map( function ( $j ) use ( $shared ) { return wp_json_encode( $shared[ $j ] ); }, $found ) );
				if ( count( $new ) > 1 ) {
					// Which of several equal ones it is, nobody can tell.
					$failed = true;
				} elseif ( $found ) {
					$own[ $i ] = $shared[ $found[0] ];
				}
			}
			return $own;
		}
		$result = new stdClass();
		foreach ( get_object_vars( $own ) as $key => $value ) {
			if ( ! property_exists( $old, $key ) ) {
				$result->$key = $value;
			} elseif ( property_exists( $shared, $key ) ) {
				$result->$key = $merge( $old->$key, $shared->$key, $value );
			} elseif ( ! $same( $old->$key, $value ) ) {
				$result->$key = $value;
			}
		}
		foreach ( get_object_vars( $shared ) as $key => $value ) {
			if ( ! property_exists( $old, $key ) && ! property_exists( $result, $key ) ) {
				$result->$key = $value;
			}
		}
		return $result;
	};
	$result = $merge( $parts[0][1], $parts[1][1], $parts[2][1] );
	if ( $failed ) {
		return null;
	}
	// As serialize_block_attributes() does it in current versions. Older ones escape slashes.
	$json = wp_json_encode( $result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
	if ( false === $json ) {
		return null;
	}
	$json = strtr( $json, array( '\\\\' => '\\u005c', '--' => '\\u002d\\u002d', '<' => '\\u003c', '>' => '\\u003e', '&' => '\\u0026', '\\"' => '\\u0022' ) );
	$json = get_object_vars( $result ) ? $json . ' ' : '';
	return '<!-- wp:' . $parts[2][2][1] . ' ' . $json . $parts[2][2][3] . '-->';
}

/**
 * An element or block comment of which two edits have changed different attributes.
 *
 * @return string|null Null when it is something else.
 */
function qtrad_readable_merge_tags( $old, $shared, $own ) {
	if ( '<!--' === substr( $old, 0, 4 ) && preg_match( '~\[.*\]~s', $old ) ) {
		// By position, a change could go to another item of a list.
		return qtrad_readable_merge_attributes( $old, $shared, $own, true );
	}
	$merged = qtrad_readable_merge_attributes( $old, $shared, $own );
	$merged = null === $merged ? qtrad_readable_merge_values( $old, $shared, $own ) : $merged;
	return null === $merged ? qtrad_readable_merge_attributes( $old, $shared, $own, true ) : $merged;
}

/** Value by value, without writing the rest anew. */
function qtrad_readable_merge_values( $old, $shared, $own ) {
	$cut = function ( $text ) {
		if ( ! preg_match( '~^(?:<[a-z][^<>]*>|<!--\s+wp:[^<>]*-->)$~iD', $text ) ) {
			return null;
		}
		$parts = array();
		$rest  = preg_replace_callback( '~\s+[a-z_:][a-z0-9_:.-]*(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?|"[a-z0-9_-]+":(?:"(?:[^"\\\\]|\\\\.)*"|[^,{}\[\]"]+)~i', function ( $match ) use ( &$parts ) {
			$name = strtolower( trim( preg_split( '~[=:](?!\w+=)~', trim( $match[0] ), 2 )[0] ) );
			for ( $n = 2, $base = $name; '"' === $base[0] && isset( $parts[ $name ] ); $n++ ) {
				// The same key in each item of a list.
				$name = $base . ' ' . $n;
			}
			$parts[ $name ] = $match[0];
			return "\0";
		}, $text );
		return array( $rest, $parts );
	};
	list( $old_tag, $shared_tag, $own_tag ) = array( $cut( $old ), $cut( $shared ), $cut( $own ) );
	foreach ( array( $old_tag, $shared_tag, $own_tag ) as $tag ) {
		if ( ! $tag || substr_count( $tag[0], "\0" ) !== count( $tag[1] ) || str_replace( "\0", '', $tag[0] ) !== str_replace( "\0", '', $old_tag[0] ) ) {
			return null;
		}
		if ( '<!--' === substr( $old, 0, 4 ) && array_keys( $tag[1] ) !== array_keys( $old_tag[1] ) ) {
			return null;
		}
	}
	$parts = array();
	foreach ( $own_tag[1] as $name => $value ) {
		if ( isset( $old_tag[1][ $name ] ) && $value === $old_tag[1][ $name ] ) {
			// As it is for all now, which can be without it.
			$value = isset( $shared_tag[1][ $name ] ) ? $shared_tag[1][ $name ] : '';
		}
		$parts[] = $value;
	}
	$new = implode( '', array_diff_key( $shared_tag[1], $old_tag[1], $own_tag[1] ) );
	if ( '' !== $new ) {
		if ( ! $parts ) {
			return null;
		}
		$parts[ count( $parts ) - 1 ] .= $new;
	}
	return preg_replace_callback( '~\0~', function () use ( &$parts ) { return array_shift( $parts ); }, $own_tag[0] );
}

/**
 * The change of an element as changes of its attributes.
 *
 * @param array $change From qtrad_readable_word_changes().
 * @return array[]|null The same, for each attribute; null when it is something else.
 */
function qtrad_readable_tag_changes( $change ) {
	$cut = function ( $text ) {
		if ( ! preg_match( '~^<[a-z][^<>]*>$~iD', $text ) || ! preg_match_all( '~\s+([a-z_:][a-z0-9_:.-]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')~i', $text, $match, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		$list = array();
		$rest = $text;
		foreach ( array_reverse( $match ) as $one ) {
			$value = end( $one );
			$rest  = substr_replace( $rest, '', $value[1], strlen( $value[0] ) );
			$list  = array_merge( array( $value ), $list );
		}
		return array( $rest, $list );
	};
	$number = '~(?<![\p{L}\p{M}\p{N}_\\\\])\p{N}+(?:[.,:]\p{N}+)*(?![\p{L}\p{M}\p{N}_])~u';
	if ( 0 === strpos( $change[3], '<!--' ) && preg_replace( $number, '0', $change[3] ) === preg_replace( $number, '0', $change[4] ) ) {
		// Settings of a block in which only numbers are others, such as prices beside translated names.
		preg_match_all( $number, $change[3], $was, PREG_OFFSET_CAPTURE );
		preg_match_all( $number, $change[4], $is );
		$changes = array();
		foreach ( $was[0] as $i => $value ) {
			if ( $value[0] !== $is[0][ $i ] ) {
				$from      = $change[5] + $value[1];
				$to        = $from + strlen( $value[0] );
				$changes[] = array( $from, $to, $is[0][ $i ], $value[0], $is[0][ $i ], $from, $to );
			}
		}
		return $changes;
	}
	$old = $cut( $change[3] );
	$new = $cut( $change[4] );
	if ( ! $old || ! $new || $old[0] !== $new[0] ) {
		return null;
	}
	$changes = array();
	foreach ( $old[1] as $i => $value ) {
		if ( $value[0] === $new[1][ $i ][0] ) {
			continue;
		}
		foreach ( qtrad_readable_word_changes( $value[0], $new[1][ $i ][0] ) as $one ) {
			foreach ( array( 0, 1, 5, 6 ) as $k ) {
				$one[ $k ] += $change[5] + $value[1];
			}
			$changes[] = $one;
		}
	}
	return $changes;
}

/** A stretch of a text up to the ends of the rows, items, lines or paragraphs it begins and ends in. */
function qtrad_readable_whole_rows( $text, $from, $to ) {
	$border = '~</?(?:tr|li|dt|dd|p|h[1-6]|div|ul|ol|dl|tbody|table)\b[^<>]*>|<br\b[^<>]*>|<!--.*?-->|\n~is';
	$start  = 0;
	$end    = strlen( $text );
	preg_match_all( $border, $text, $match, PREG_OFFSET_CAPTURE );
	foreach ( $match[0] as $tag ) {
		$after = $tag[1] + strlen( $tag[0] );
		if ( $after <= $from ) {
			$start = preg_match( '~^<(?!br\b)[a-z]~i', $tag[0] ) ? $tag[1] : $after;
		} elseif ( $tag[1] >= $to ) {
			$end = '</' === substr( $tag[0], 0, 2 ) ? $after : $tag[1];
			break;
		}
	}
	return array( $start, $end );
}

/** @return array[] The rows of a table, the items of a list or the lines of a text, each with its place. */
function qtrad_readable_rows( $text ) {
	foreach ( array( '~<tr\b(?:(?!</?tr\b).)*</tr\s*>~is', '~<li\b(?:(?!</?li\b).)*</li\s*>~is' ) as $find ) {
		if ( preg_match_all( $find, $text, $match, PREG_OFFSET_CAPTURE ) ) {
			return $match[0];
		}
	}
	$rows = preg_split( '~<!--.*?-->|</?(?:p|h[1-6]|div|figure|dl|dt|dd)\b[^<>]*>|<br\b[^<>]*>|\s*\n\s*~is', $text, -1, PREG_SPLIT_OFFSET_CAPTURE );
	return array_values( array_filter( $rows, function ( $row ) { return '' !== trim( $row[0] ); } ) );
}

/** Whether rows, items or lines that are as they were stand in another order, or at the place of another one. */
function qtrad_readable_rows_moved( $old, $new ) {
	$old  = array_map( 'trim', array_column( qtrad_readable_rows( $old ), 0 ) );
	$new  = array_map( 'trim', array_column( qtrad_readable_rows( $new ), 0 ) );
	$once = function ( $rows ) { return array_keys( array_count_values( $rows ), 1, true ); };
	$both = array_map( 'strval', array_intersect( $once( $old ), $once( $new ) ) );
	$one  = array_intersect( $old, $both );
	$two  = array_intersect( $new, $both );
	return array_values( $one ) !== array_values( $two ) || ( count( $old ) === count( $new ) && $one !== $two );
}

/** Whether two texts consist of the same words, elements and signs, in another order. */
function qtrad_readable_reordered( $old, $new ) {
	$cut = function ( $text ) {
		$list = preg_match_all( '~</?[a-z][^<>]*>|[\p{L}\p{M}\p{N}_]+|\S~ui', $text, $match ) ? $match[0] : array();
		sort( $list, SORT_STRING );
		return $list;
	};
	return $old !== $new && strlen( $old ) === strlen( $new ) && $cut( $old ) === $cut( $new );
}

/** What stands instead of the whole words of a change. */
function qtrad_readable_whole_change( $items, $change ) {
	$reader = $change['by'];
	$wide   = $change['wide'] ? $change['wide'] : array( $change['from'], $change['to'] );
	$text   = function ( $from, $to ) use ( $items, $reader ) {
		$text = '';
		foreach ( qtrad_readable_ranges( $items, $reader, $from, $to ) as $range ) {
			$text .= substr( $items[ $range[2] ]['text'], $range[0] - $items[ $range[2] ]['at'], $range[1] - $range[0] );
		}
		return $text;
	};
	return $text( $wide[0], $change['from'] ) . $change['text'] . $text( $change['to'], $wide[1] );
}

/** Opening marker, with %s for the language, and closing marker in the format of a stored text. */
function qtrad_readable_markers( $original ) {
	$formats = array( 'comment' => array( '<!--:%s-->', '<!--:-->' ), 'swirly' => array( '{:%s}', '{:}' ), 'bracket' => array( '[:%s]', '[:]' ) );
	$format  = qtrad_detect_format( $original );
	return $formats[ $format ? $format : qtrad_resolve_format( $original, qtrad_readable_site()['format'] ) ];
}

/** Where a stretch of one language's text is stored: list of array( from, to, item ). */
function qtrad_readable_ranges( $items, $lang, $from, $to ) {
	// Where the pieces of each language begin. Asked for every change of a long text.
	static $of     = null;
	static $starts = array();
	if ( $of !== $items ) {
		$of     = $items;
		$starts = array();
	}
	if ( ! isset( $starts[ $lang ] ) ) {
		$starts[ $lang ] = array();
		$at              = 0;
		foreach ( $items as $i => $item ) {
			if ( '' !== $item['text'] && ( '' === $item['lang'] || $item['lang'] === $lang ) ) {
				$starts[ $lang ][] = array( $at, $i );
				$at               += strlen( $item['text'] );
			}
		}
	}
	$list  = array();
	$first = 0;
	$last  = count( $starts[ $lang ] );
	while ( $last - $first > 1 ) {
		$middle = ( $first + $last ) >> 1;
		if ( $starts[ $lang ][ $middle ][0] <= $from ) {
			$first = $middle;
		} else {
			$last = $middle;
		}
	}
	for ( ; isset( $starts[ $lang ][ $first ] ) && $starts[ $lang ][ $first ][0] < $to; $first++ ) {
		list( $at, $i ) = $starts[ $lang ][ $first ];
		$start          = max( $from, $at );
		$end            = min( $to, $at + strlen( $items[ $i ]['text'] ) );
		if ( $start < $end ) {
			$list[] = array( $items[ $i ]['at'] + $start - $at, $items[ $i ]['at'] + $end - $at, $i );
		}
	}
	return $list;
}

/** Where text goes in: next to text of the same language if there is any. Returns array( position, item ), item -1 for the end. */
function qtrad_readable_place( $items, $lang, $offset, $total ) {
	$at   = 0;
	$best = null;
	foreach ( $items as $i => $item ) {
		if ( '' === $item['text'] || ( '' !== $item['lang'] && $item['lang'] !== $lang ) ) {
			continue;
		}
		$size = strlen( $item['text'] );
		if ( ( $offset >= $at && $offset <= $at + $size && ( null === $best || ( '' === $items[ $best[1] ]['lang'] && '' !== $item['lang'] ) ) ) ) {
			$best = array( $item['at'] + $offset - $at, $i );
		}
		$at  += $size;
		$last = array( $item['at'] + $size, $i );
	}
	if ( null === $best && isset( $last ) ) {
		return $last;
	}
	return null === $best ? array( $total, -1 ) : $best;
}

/** Cut the stored parts wherever a change begins or ends, and put the new texts between them. */
function qtrad_readable_pieces( $items, $removed, $added, $regions, $languages, $total ) {
	$points = array( 0, $total );
	foreach ( $removed as $range ) {
		array_push( $points, $range['from'], $range['to'] );
	}
	foreach ( $regions as $range ) {
		array_push( $points, $range[0], $range[1] );
	}
	$points = array_values( array_unique( array_merge( $points, array_column( $added, 'at' ) ) ) );
	sort( $points );

	$pieces = array();
	$piece  = array( 'marker' => '', 'lang' => '', 'text' => '', 'at' => 0, 'not' => array(), 'gone' => false, 'new' => '' );
	$insert = function ( $item, $at ) use ( &$pieces, &$added, $piece ) {
		foreach ( $added as $a => $text ) {
			if ( $text['item'] === $item && ( null === $at || $text['at'] === $at ) ) {
				$pieces[] = array( 'lang' => $text['lang'], 'text' => $text['text'], 'at' => $text['at'], 'not' => $text['not'], 'new' => $text['new'] ) + $piece;
				unset( $added[ $a ] );
			}
		}
	};
	foreach ( $items as $i => $item ) {
		if ( '' !== $item['marker'] ) {
			$pieces[] = array( 'marker' => $item['marker'], 'lang' => $item['lang'], 'at' => $item['at'] ) + $piece;
			continue;
		}
		$from = $item['at'];
		$end  = $from + strlen( $item['text'] );
		foreach ( $points as $point ) {
			if ( $point < $item['at'] || $point > $end ) {
				continue;
			}
			if ( $point > $from ) {
				$pieces[] = qtrad_readable_piece( $item, $from, $point, $removed, $languages ) + $piece;
				$from     = $point;
			}
			$insert( $i, $point );
		}
		if ( $end > $from ) {
			$pieces[] = qtrad_readable_piece( $item, $from, $end, $removed, $languages ) + $piece;
		}
	}
	$insert( -1, null );
	return $pieces;
}

function qtrad_readable_piece( $item, $from, $to, $removed, $languages ) {
	$not  = array();
	$gone = false;
	foreach ( $removed as $range ) {
		if ( $range['from'] > $from || $range['to'] < $to ) {
			continue;
		}
		if ( '*' === $range['lang'] || $range['lang'] === $item['lang'] || ( '' !== $item['lang'] && '' === $range['lang'] ) ) {
			$gone = $gone || ( '' === $item['lang'] ? ! $range['except'] : ! isset( $range['except'][ $item['lang'] ] ) );
			$not += '' === $item['lang'] ? array_diff_key( $languages, $range['except'] ) : array();
		} elseif ( '' === $item['lang'] ) {
			$not[ $range['lang'] ] = true;
		}
	}
	return array( 'lang' => $item['lang'], 'text' => substr( $item['text'], $from - $item['at'], $to - $from ), 'at' => $from, 'not' => $not, 'gone' => $gone );
}

function qtrad_readable_reads( $piece, $lang ) {
	return '' === $piece['marker'] && ! $piece['gone'] && ( $piece['lang'] === $lang || ( '' === $piece['lang'] && ! isset( $piece['not'][ $lang ] ) ) );
}

/** Pieces as one text. In a region, one language is written after the other. */
function qtrad_readable_serialize( $marks, $pieces, $regions, $languages ) {
	// Regions as numbers of pieces. A shared piece that not every language shares any more needs one too.
	$spans = array();
	foreach ( $regions as $region ) {
		$inside = array_keys( array_filter( $pieces, function ( $piece ) use ( $region ) {
			return '' === $piece['marker'] && $piece['at'] >= $region[0] && ( $piece['at'] < $region[1] || ( 'region' === $piece['new'] && $piece['at'] === $region[1] ) );
		} ) );
		if ( $inside ) {
			$spans[] = array( $inside[0], $inside[ count( $inside ) - 1 ] );
		}
	}
	foreach ( $pieces as $i => $piece ) {
		if ( $piece['not'] && ! $piece['gone'] ) {
			$spans[] = array( $i, $i );
		}
	}
	sort( $spans );
	$region = array();
	$until  = -1;
	foreach ( $spans as $span ) {
		if ( $span[0] > $until ) {
			$first = $span[0];
		}
		$until            = max( $until, $span[1] );
		$region[ $first ] = $until;
	}

	$codes   = array_keys( $languages );
	$enabled = qtrad_readable_site_languages();
	$order   = array_merge( array_intersect( $enabled, $codes ), array_diff( $codes, $enabled ) );
	$comment = '<' === $marks[0][0];
	$out     = '';
	$state   = '';
	$made    = false;
	$dropped = false;
	$switch  = function ( $lang ) use ( &$out, &$state, &$made, $marks, $comment ) {
		if ( $state === $lang ) {
			return;
		}
		$out  .= ( '' !== $state && ( '' === $lang || $comment ) ? $marks[1] : '' ) . ( '' === $lang ? '' : sprintf( $marks[0], $lang ) );
		$state = $lang;
		$made  = true;
	};
	$count = count( $pieces );
	for ( $i = 0; $i < $count; $i++ ) {
		$piece = $pieces[ $i ];
		if ( isset( $region[ $i ] ) ) {
			$part = array_slice( $pieces, $i, $region[ $i ] - $i + 1 );
			foreach ( $order as $lang ) {
				$text = '';
				foreach ( $part as $one ) {
					$text .= qtrad_readable_reads( $one, $lang ) ? $one['text'] : '';
				}
				if ( '' !== $text ) {
					$switch( $lang );
					$out .= $text;
				}
			}
			// Texts of languages that only have white space stay as they are.
			foreach ( $part as $one ) {
				if ( '' === $one['marker'] && '' !== $one['lang'] && ! isset( $languages[ $one['lang'] ] ) && ! $one['gone'] ) {
					$switch( $one['lang'] );
					$out .= $one['text'];
				}
			}
			$i       = $region[ $i ];
			$dropped = true;
			continue;
		}
		if ( '' !== $piece['marker'] ) {
			$had  = false;
			$left = false;
			for ( $j = $i + 1; $j < $count && '' === $pieces[ $j ]['marker']; $j++ ) {
				if ( isset( $region[ $j ] ) ) {
					// Its text is written with the region, which sets its own markers.
					$left = $left && $had;
					$had  = true;
					break;
				}
				$had  = true;
				$left = $left || ! $pieces[ $j ]['gone'];
			}
			// A marker whose text is gone goes too, and a closing one that closes nothing any more.
			if ( ( $had && ! $left && '' !== $piece['lang'] ) || ( '' === $piece['lang'] && '' === $state && ( $made || $dropped ) ) ) {
				$dropped = true;
				continue;
			}
			$out    .= ( $comment && $made && '' !== $state && '' !== $piece['lang'] ? $marks[1] : '' ) . $piece['marker'];
			$state   = $piece['lang'];
			$made    = false;
			$dropped = false;
			continue;
		}
		if ( $piece['gone'] ) {
			$dropped = true;
			continue;
		}
		$switch( $piece['lang'] );
		$out .= $piece['text'];
	}
	return $out . ( '' !== $state && $made ? $marks[1] : '' );
}
