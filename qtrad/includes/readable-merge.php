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
 * @return array fields: new text by column. questions: list of array( key, field, reason,
 *               language, old, new, answers ), the last one being the possible answers.
 */
function qtrad_readable_merge( $rows, $current, $answers = array() ) {
	$merge = array( 'texts' => array(), 'changes' => array(), 'questions' => array(), 'answers' => $answers );
	$done  = array();
	if ( isset( $rows['post_content'] ) && ! empty( $rows['post_content']['map']['rebuild'] ) ) {
		return qtrad_readable_rebuild( $merge, $current );
	}
	foreach ( array( 'post_title', 'post_excerpt', 'post_content' ) as $column ) {
		if ( ! isset( $rows[ $column ] ) ) {
			continue;
		}
		$row = qtrad_readable_moved_site( $rows[ $column ], $current[ $column ] );
		$now = qtrad_readable_line_ends( $row['written'], $current[ $column ] );
		$merge['texts'][ $column ]   = $row['original'];
		$merge['changes'][ $column ] = array();
		if ( $now === $row['written'] || $now === $row['original'] ) {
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
	foreach ( $merge['texts'] as $column => $original ) {
		if ( isset( $done[ $column ] ) ) {
			$merge['texts'][ $column ] = $done[ $column ];
			continue;
		}
		$value = qtrad_readable_apply( $original, $merge['changes'][ $column ], $rows[ $column ]['language'] );
		if ( null === $value ) {
			// The languages could not be told apart afterwards. Nothing of this text is merged.
			$merge['questions'] = array_values( array_filter( $merge['questions'], function ( $question ) use ( $column ) { return $question['field'] !== $column; } ) );
			qtrad_readable_ask( $merge, $column, 'markup', '', $original, $current[ $column ], array( 'discard' ) );
			$value = $original;
		}
		$merge['texts'][ $column ] = $value;
	}
	return array( 'fields' => $merge['texts'], 'questions' => $merge['questions'] );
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

/**
 * Record a question.
 *
 * @return string The answer, or an empty string while there is none.
 */
function qtrad_readable_ask( &$merge, $column, $reason, $lang, $old, $new, $answers ) {
	$key = substr( hash( 'sha256', implode( "\0", array( $column, $reason, $lang, $old, $new ) ) ), 0, 16 );
	foreach ( $merge['questions'] as $question ) {
		// The same text twice needs two answers.
		$key = $question['key'] === $key ? substr( hash( 'sha256', $key ), 0, 16 ) : $key;
	}
	$answer               = isset( $merge['answers'][ $key ] ) && in_array( $merge['answers'][ $key ], $answers, true ) ? $merge['answers'][ $key ] : '';
	$merge['questions'][] = array( 'key' => $key, 'field' => $column, 'reason' => $reason, 'language' => $lang, 'old' => $old, 'new' => $new, 'answers' => $answers, 'answer' => $answer );
	return $answer;
}

/** A change of one language, or of all of them where the text is shared. */
function qtrad_readable_change( $lang, $from, $to, $text, $more = array() ) {
	return $more + array( 'lang' => $lang, 'from' => $from, 'to' => $to, 'text' => $text, 'all' => false, 'region' => null );
}

/** Old addresses of the site and the new ones, if it has moved since the text was saved. */
function qtrad_readable_new_address( $row ) {
	$pairs = array();
	foreach ( array( 'home', 'siteurl' ) as $option ) {
		$old = isset( $row['map'][ $option ] ) ? untrailingslashit( $row['map'][ $option ] ) : '';
		$new = untrailingslashit( (string) get_option( $option ) );
		if ( '' !== $old && $old !== $new ) {
			$pairs[ $old ] = $new;
			$pairs[ str_replace( '/', '\/', $old ) ] = str_replace( '/', '\/', $new );
		}
	}
	return $pairs;
}

/** Function that gives a saved text the new address, if the current one has it. */
function qtrad_readable_move( $row, $now ) {
	$map   = is_array( $row['map'] ) ? $row['map'] : json_decode( $row['map'], true );
	$pairs = qtrad_readable_new_address( array( 'map' => is_array( $map ) ? $map : array() ) );
	foreach ( array_keys( $pairs ) as $old ) {
		$pairs = false === strpos( $now, (string) $old ) ? $pairs : array();
	}
	return function ( $text ) use ( $pairs ) { return $pairs ? strtr( $text, $pairs ) : $text; };
}

/**
 * After a move to another address, the current text has the new one and the copies still have the old one.
 */
function qtrad_readable_moved_site( $row, $now ) {
	$pairs = qtrad_readable_new_address( $row );
	if ( ! $pairs || $now === $row['written'] ) {
		return $row;
	}
	$move    = function ( $text ) use ( $pairs ) { return strtr( $text, $pairs ); };
	$written = $move( $row['written'] );
	if ( $written === $row['written'] ) {
		return $row;
	}
	if ( $written !== $now ) {
		foreach ( array_keys( $pairs ) as $old ) {
			if ( false !== strpos( $now, (string) $old ) ) {
				return $row;
			}
		}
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
		$attrs  = isset( $match[4] ) && '' !== $match[4][0] ? json_decode( trim( $match[4][0] ) ) : null;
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
	// The longest common subsequence, one row of the table per old entry. A word counts more than a space.
	$table = array( $n => array_fill( $start, $m - $start + 1, 0 ) );
	for ( $i = $n - 1; $i >= $start; $i-- ) {
		$table[ $i ] = array_fill( $start, $m - $start + 1, 0 );
		$counts      = '' === trim( $old[ $i ] ) ? 1 : 10;
		for ( $j = $m - 1; $j >= $start; $j-- ) {
			$table[ $i ][ $j ] = $old[ $i ] === $new[ $j ] ? $table[ $i + 1 ][ $j + 1 ] + $counts : max( $table[ $i + 1 ][ $j ], $table[ $i ][ $j + 1 ] );
		}
	}
	$result = array();
	$i      = $start;
	$j      = $start;
	$from   = null;
	while ( $i < $n || $j < $m ) {
		if ( $i < $n && $j < $m && $old[ $i ] === $new[ $j ] ) {
			if ( $from ) {
				$result[] = array( $from[0], $i, $from[1], $j );
				$from     = null;
			}
			++$i;
			++$j;
			continue;
		}
		$from = $from ? $from : array( $i, $j );
		if ( $j < $m && ( $i === $n || $table[ $i ][ $j + 1 ] >= $table[ $i + 1 ][ $j ] ) ) {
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

/**
 * The changed words of a text.
 *
 * @return array[] array( from, to in the old text, new text, whole words before, whole words after ).
 */
function qtrad_readable_word_changes( $old, $new ) {
	$cut = function ( $text ) {
		return preg_match_all( '~<!--.*?-->|</?[a-z][^<>]*>|\s+|[\p{L}\p{M}\p{N}_]+|.~sui', $text, $match ) ? $match[0] : array( $text );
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
		if ( min( $words, $others ) > 1 && 4 * $same < min( $words, $others ) ) {
			$gaps = array( array( $first[0], $last[1], $first[2], $last[3] ) );
		}
	}
	foreach ( $gaps as $gap ) {
		$from = $old_at[ $gap[0] ];
		$to   = $old_at[ $gap[1] ];
		$text = substr( $new, $new_at[ $gap[2] ], $new_at[ $gap[3] ] - $new_at[ $gap[2] ] );
		$was  = substr( $old, $from, $to - $from );
		$both = array( $was, $text );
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
		$changes[] = array( $from + $head, $to - $tail, substr( $text, 0, strlen( $text ) - $tail ), $both[0], $both[1] );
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
			if ( isset( $known[ $found ] ) || preg_match( '~\bqtrad-(?:translations?|title|lang-)~', $found ) ) {
				$part['changes'] = null;
			}
		}
		$parts[] = $part;
	}
	// A shared part taken away in one place and put back in another has been moved, not deleted.
	foreach ( $parts as $i => $part ) {
		foreach ( $part['gap'][4] as $unit ) {
			$gone   = trim( substr( $written, $unit[0], $unit[1] - $unit[0] ) );
			$shared = ! $formatted && ( isset( $twins[ $gone ] ) || ! qtrad_readable_only_own( $own, $text, $unit[0], $unit[1] ) );
			if ( '' === $gone || ! $shared || $plain ) {
				continue;
			}
			foreach ( $parts as $j => $other ) {
				foreach ( $other['gap'][5] as $new ) {
					if ( trim( substr( $now, $new[0], $new[1] - $new[0] ) ) === $gone ) {
						$parts[ $i ]['with'] = $j;
						$parts[ $j ]['with'] = $i;
						$parts[ $i ]['changes'] = null;
						$parts[ $j ]['changes'] = null;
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
		$old                     = substr( $written, $part['gap'][0], $part['gap'][1] - $part['gap'][0] );
		$new                     = substr( $now, $part['gap'][2], $part['gap'][3] - $part['gap'][2] );
		$parts[ $i ]['gone']    = array_diff_key( qtrad_readable_words( $old ), qtrad_readable_words( $new ) );
		$parts[ $i ]['added']   = array_diff_key( qtrad_readable_words( $new ), qtrad_readable_words( $old ) );
	}
	// Text of the language on top that now stands where something shared was has been moved, and so has a shared text
	// that now stands somewhere else. Neither is a new wording for all languages.
	foreach ( $parts as $i => $part ) {
		if ( ! $part['certain'] || ! array_filter( $part['changes'], function ( $change ) { return $change['all'] && '' !== $change['text']; } ) ) {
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
				if ( ! in_array( $j, $group, true ) && ( ( isset( $parts[ $group[ $k ] ]['with'] ) && $parts[ $group[ $k ] ]['with'] === $j ) || ( isset( $other['with'] ) && $other['with'] === $group[ $k ] ) ) ) {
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
		$reason = count( $group ) > 1 ? 'moved' : ( $part['twins'] && null !== $part['changes'] ? 'repeated' : 'shared' );
		$answer = qtrad_readable_ask( $merge, $column, $reason, $lang, implode( "\n\n", $old ), implode( "\n\n", $new ), $whole );
		if ( '' === $answer || 'discard' === $answer ) {
			continue;
		}
		foreach ( $group as $n => $j ) {
			$gap    = $parts[ $j ]['gap'];
			$insert = $gap[0] === $gap[1] ? "\n\n" . $new[ $n ] : $new[ $n ];
			if ( $lang === $answer ) {
				$merge['changes'][ $column ][] = qtrad_readable_change( $lang, $gap[0], $gap[1], $insert, array( 'region' => array( $gap[0], $gap[1] ) ) );
				continue;
			}
			if ( 'repeated' === $reason ) {
				// The same change in the copy each language has.
				$merge['changes'][ $column ] = array_merge( $merge['changes'][ $column ], $part['changes'] );
				foreach ( $part['twins'] as $twin => $place ) {
					$value = '';
					$from  = $place[0];
					$end   = $from + strlen( $twin );
					foreach ( $part['changes'] as $change ) {
						if ( $formatted || $change['to'] < $place[0] || $change['from'] > $end || ( $change['to'] === $place[0] && $change['from'] < $change['to'] ) || $change['from'] === $end ) {
							continue;
						}
						$value .= substr( $text, $from, max( 0, $change['from'] - $from ) ) . $change['text'];
						$from   = max( $from, $change['to'] );
					}
					$value .= $from < $end ? substr( $text, $from, $end - $from ) : '';
					foreach ( $place[1] as $copy ) {
						if ( ! $formatted ) {
							$merge['changes'][ $column ][] = qtrad_readable_change( $copy[0], $copy[1], $copy[2], trim( $value ) );
						}
					}
				}
				continue;
			}
			$merge['changes'][ $column ][] = qtrad_readable_change( $lang, $gap[0], $gap[1], $insert, array( 'all' => true, 'everything' => true ) );
		}
	}
}

/** @return bool[] The words of a text as keys. */
function qtrad_readable_words( $text ) {
	preg_match_all( '~[\p{L}\p{M}\p{N}_]+~u', wp_strip_all_tags( $text ), $matches );
	return array_fill_keys( $matches[0], true );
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
		return array( qtrad_readable_change( '', $gap[0], $gap[1], ( $gap[0] === $gap[1] && $gap[0] > 0 ? "\n\n" : '' ) . substr( $now, $gap[2], $gap[3] - $gap[2] ), array( 'all' => true ) ) );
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
	$gone    = array();
	$added   = array();
	foreach ( $words as $i => $change ) {
		$gone[ $i ]  = qtrad_readable_words( $change[3] );
		$added[ $i ] = qtrad_readable_words( $change[4] );
	}
	foreach ( $words as $i => $change ) {
		foreach ( $gone[ $i ] && $added[ $i ] ? array_keys( $words ) : array() as $j ) {
			if ( $i !== $j && ( 2 * count( array_intersect_key( $gone[ $i ], $added[ $j ] ) ) > count( $gone[ $i ] ) || 2 * count( array_intersect_key( $added[ $i ], $gone[ $j ] ) ) > count( $added[ $i ] ) ) && ! qtrad_readable_only_own( $own, $text, $gap[0], $gap[1] ) ) {
				// Replaced here and back in another place: moved, not a new wording.
				return null;
			}
		}
	}
	foreach ( $words as $change ) {
		$from  = $gap[0] + $change[0];
		$to    = $gap[0] + $change[1];
		$put   = $change[2];
		$owner = $from === $to ? '' : qtrad_readable_owner( $own, $from, $to );
		if ( $last && '' !== $owner && '' !== $last[1] && $owner !== $last[1] && '' === trim( substr( $text, $last[0], $from - $last[0] ) ) ) {
			// Side by side, a shared and a translated word: a new wording rather than two changes.
			return null;
		}
		$last = array( $to, $owner );
		if ( $from === $to ) {
			// The same insertion can often be described in several places, "a b" with a second " b" or "b ".
			$place  = null;
			$places = qtrad_readable_slides( $text, $from, $to, $put );
			if ( null === $places ) {
				return null;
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
			if ( null === $place && ( preg_match( '~\n[ \t\r]*\n|<!--\s+/?wp:~', $put ) || 0 === $from || strlen( rtrim( $text ) ) === $from ) ) {
				// Whole paragraphs, or text before or after everything.
				$place = $from;
			}
			foreach ( null === $place && qtrad_readable_words( $put ) ? array_keys( $edges ) : array() as $edge ) {
				if ( '' === trim( substr( $text, min( $edge, $from ), abs( $edge - $from ) ) ) ) {
					// New words next to a translated one could belong to it.
					return null;
				}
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
			$places = qtrad_readable_slides( $text, $from, $to, substr( $text, $from, $to - $from ) );
			if ( null === $places ) {
				return null;
			}
			foreach ( $places as $slide ) {
				$whose = qtrad_readable_owner( $own, $slide, $slide + $to - $from );
				if ( ! isset( $found[ $whose ] ) || abs( $slide - $from ) < abs( $found[ $whose ] - $from ) ) {
					$found[ $whose ] = $slide;
				}
			}
			$blank = '' === trim( substr( $text, $from, $to - $from ) );
			if ( isset( $found['own'] ) && ( ! isset( $found['shared'] ) || $blank ) ) {
				$changes[] = qtrad_readable_change( $lang, $found['own'], $found['own'] + $to - $from, '' );
			} elseif ( isset( $found['shared'] ) && ! isset( $found['own'] ) ) {
				foreach ( array_keys( $edges ) as $edge ) {
					if ( $edge > $found['shared'] && $edge < $found['shared'] + $to - $from ) {
						// Text of another language stands in the middle of it.
						return null;
					}
				}
				$changes[] = qtrad_readable_change( '', $found['shared'], $found['shared'] + $to - $from, '', array( 'all' => true, 'by' => $lang ) );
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
		$whole = $from === $gap[0] && $to === $gap[1];
		foreach ( array_keys( $edges ) as $edge ) {
			// Right next to a translated word, a new word could belong to it.
			if ( $edge > $from && $edge < $to || ( ! $whole && ( $edge === $from || $edge === $to ) ) ) {
				return null;
			}
		}
		$changes[] = qtrad_readable_change( '', $from, $to, $put, array( 'all' => true, 'by' => $lang ) );
	}
	return $changes;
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
	$shared = false;
	foreach ( $changes as $change ) {
		$shared = $shared || $change['all'];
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
		if ( $code !== $lang && $found && null === qtrad_readable_chunks( qtrad_readable_text( $new, $code )['text'] ) && null !== qtrad_readable_chunks( qtrad_readable_text( $old, $code )['text'] ) ) {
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
 */
function qtrad_readable_parse( $text ) {
	if ( null === qtrad_readable_boundaries( $text ) ) {
		return null;
	}
	$groups   = array();
	$sections = array();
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
	$marked   = array_filter( $sections, function ( $section ) use ( $groups, $inside ) {
		return $inside( $section, $groups ) || in_array( 'qtrad-translation', $section['class'], true ) || preg_grep( '~^qtrad-lang-[a-z]{2,3}$~', $section['class'] );
	} );
	$sections = array_values( array_filter( $marked, function ( $section ) use ( $marked, $inside ) { return ! $inside( $section, $marked ); } ) );
	$groups   = array_values( array_filter( $groups, function ( $group ) use ( $groups, $sections, $inside ) { return ! $inside( $group, $groups ) && ! $inside( $group, $sections ); } ) );
	// Including the block around the element.
	$wrap = function ( $element, $name ) use ( $text ) {
		if ( preg_match( '~<!--\s+wp:' . $name . '\b(?:(?!-->).)*-->\s*$~sD', substr( $text, 0, $element['start'] ), $match ) && preg_match( '~^\s*<!--\s+/wp:' . $name . '\s+-->~', substr( $text, $element['end'] ), $after ) ) {
			$element['start'] -= strlen( $match[0] );
			$element['end']   += strlen( $after[0] );
		}
		return $element;
	};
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
	$result = array( 'main' => $text, 'sections' => array(), 'loose' => array(), 'label' => '' );
	if ( $cuts ) {
		$result['main'] = substr( $text, 0, $cuts[0]['start'] );
		$at             = $cuts[0]['end'];
		foreach ( array_slice( $cuts, 1 ) as $cut ) {
			$result['loose'][] = substr( $text, $at, $cut['start'] - $at );
			$at                = $cut['end'];
		}
		$result['loose'][] = substr( $text, $at );
	}
	foreach ( $groups as $group ) {
		$at   = $group['from'];
		$rest = array();
		foreach ( $sections as $section ) {
			if ( $section['start'] >= $group['from'] && $section['end'] <= $group['to'] ) {
				$rest[] = substr( $text, $at, $section['start'] - $at );
				$at     = $section['end'];
			}
		}
		$rest[] = substr( $text, $at, $group['to'] - $at );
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

function qtrad_readable_parse_section( $text, $element ) {
	$inner  = substr( $text, $element['from'], $element['to'] - $element['from'] );
	$start  = $element['from'];
	$result = array( 'class' => array(), 'attribute' => array(), 'label' => '', 'title' => null, 'titles' => 0 );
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
	// The two HTML blocks around the text.
	$open  = '~^\s*<!--\s+wp:html\b(?:(?!-->).)*-->\s*<div\b([^>]*\blang\s*=[^>]*)>\s*<!--\s+/wp:html\s+-->\s*~is';
	$close = '~\s*<!--\s+wp:html\b(?:(?!-->).)*-->\s*</div>\s*<!--\s+/wp:html\s+-->\s*$~isD';
	if ( preg_match( $open, $inner, $match ) && preg_match( $close, $inner, $after ) ) {
		$lang( $match[1] );
		$inner = substr( $inner, 0, -strlen( $after[0] ) );
		$skip( strlen( $match[0] ) );
	}
	$heading = '~(?:<!--\s+wp:heading\b(?:(?!-->).)*-->\s*)?<(h[1-6])\b[^>]*\bqtrad-title\b[^>]*>(.*?)</\1>(?:\s*<!--\s+/wp:heading\s+-->)?\s*~is';
	$result['titles'] = preg_match_all( $heading, $inner );
	if ( preg_match( '~^\s*' . substr( $heading, 1 ), $inner, $match ) ) {
		$result['title'] = trim( $match[2] );
		$skip( strlen( $match[0] ) );
	}
	$skip( strlen( $inner ) - strlen( ltrim( $inner ) ) );
	return $result + array( 'body' => rtrim( $inner ), 'start' => $start );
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
		return;
	}
	$after = qtrad_readable_parse( $now );
	if ( null === $before || null === $after ) {
		qtrad_readable_ask( $merge, $column, 'markup', '', $row['written'], $now, array( 'discard' ) );
		return;
	}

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
	$known = array_diff_key( $known, $mine, array( '' => true ) );
	$doubt = false;
	foreach ( $after['loose'] as $loose ) {
		foreach ( qtrad_readable_units( $loose ) as $unit ) {
			$doubt = $doubt || isset( $mine[ trim( substr( $loose, $unit[0], $unit[1] - $unit[0] ) ) ] );
		}
	}
	$top = qtrad_readable_end( $above, $after['main'] );
	qtrad_readable_merge_main( $merge, $column, $row, $text, $above, $top, $known, $doubt && $top !== $above );

	// Which accordion is which language.
	$found   = array();
	$unclear = array();
	foreach ( $after['sections'] as $section ) {
		$lang = qtrad_readable_section_language( $section, $old );
		if ( '' === $lang ) {
			$unclear[] = array( 'unknown', '', $section );
		} else {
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
	$choices = array_values( array_unique( array_merge( $choices, qtrad_enabled_languages() ) ) );
	foreach ( $unclear as $one ) {
		$section = $one[2];
		$answer  = qtrad_readable_ask( $merge, $column, $one[0], $one[1], '' !== $one[1] && isset( $old[ $one[1] ] ) ? $old[ $one[1] ]['body'] : '', trim( ( null === $section['title'] ? '' : $section['title'] . "\n\n" ) . $section['body'] ), array_merge( $choices, array( 'discard' ) ) );
		if ( '' === $answer || 'discard' === $answer ) {
			continue;
		}
		if ( isset( $old[ $answer ] ) && ! isset( $found[ $answer ] ) ) {
			$found[ $answer ] = $section;
		} else {
			$chosen[] = array( $answer, $section['body'] );
		}
	}

	$missing = array_keys( array_diff_key( $old, $found ) );
	$twice   = array_filter( $unclear, function ( $one ) { return 'twice' === $one[0]; } );
	$missing = array_values( array_diff( $missing, array_map( function ( $one ) { return $one[1]; }, $twice ) ) );
	if ( $missing && ! $found && ! $after['sections'] ) {
		$names  = implode( ' ', $missing );
		$answer = qtrad_readable_ask( $merge, $column, 'removed', $names, '', '', array( 'keep', 'remove' ) );
		foreach ( 'remove' === $answer ? $missing : array() as $lang ) {
			qtrad_readable_remove_language( $merge, $lang );
		}
	} else {
		foreach ( $missing as $lang ) {
			if ( 'remove' === qtrad_readable_ask( $merge, $column, 'removed', $lang, $old[ $lang ]['body'], '', array( 'keep', 'remove' ) ) ) {
				qtrad_readable_remove_language( $merge, $lang );
			}
		}
	}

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
		$merge['changes'][ $column ][] = qtrad_readable_change( 'all' === $one[0] ? '' : $one[0], PHP_INT_MAX, PHP_INT_MAX, "\n\n" . $one[1], array( 'all' => 'all' === $one[0] ) );
	}
}

/** The white space at the end of the main text is the converter's. */
function qtrad_readable_end( $written, $now ) {
	return rtrim( $now ) === rtrim( $written ) ? $written : rtrim( $now );
}

function qtrad_readable_same_label( $one, $two ) {
	return html_entity_decode( trim( $one ), ENT_QUOTES, 'UTF-8' ) === html_entity_decode( trim( $two ), ENT_QUOTES, 'UTF-8' );
}

/** The one language an accordion names by its class, else by its lang attribute, else by its unchanged text. */
function qtrad_readable_section_language( $section, $old ) {
	$names = array();
	foreach ( $section['attribute'] as $attribute ) {
		foreach ( array_merge( array_keys( $old ), qtrad_enabled_languages() ) as $lang ) {
			if ( strtolower( qtrad_readable_lang_attribute( $lang ) ) === $attribute || $lang === $attribute || ( isset( $old[ $lang ] ) && in_array( $attribute, $old[ $lang ]['attribute'], true ) ) ) {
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
	foreach ( array_keys( $merge['texts'] ) as $column ) {
		foreach ( qtrad_readable_text( qtrad_language_blocks( $merge['texts'][ $column ] ), $lang )['own'] as $range ) {
			$merge['changes'][ $column ][] = qtrad_readable_change( $lang, $range[0], $range[1], '' );
		}
	}
}

/** The heading in an accordion is the title of its language. */
function qtrad_readable_merge_title( &$merge, $lang, $old, $section ) {
	if ( $section['title'] === $old['title'] && 1 >= $section['titles'] ) {
		return;
	}
	if ( null === $old['title'] || null === $section['title'] || '' === $section['title'] || 1 !== $section['titles'] || ! isset( $merge['texts']['post_title'] ) ) {
		if ( 'remove' !== qtrad_readable_ask( $merge, 'post_content', 'title', $lang, (string) $old['title'], (string) $section['title'], null === $section['title'] && isset( $merge['texts']['post_title'] ) ? array( 'keep', 'remove' ) : array( 'discard' ) ) ) {
			return;
		}
		$section['title'] = '';
	}
	$title  = preg_replace_callback( '/' . get_shortcode_regex() . '/', function ( $match ) { return '[' === $match[1] && ']' === $match[6] ? substr( $match[0], 1, -1 ) : $match[0]; }, $section['title'] );
	$stored = qtrad_readable_text( qtrad_language_blocks( $merge['texts']['post_title'] ), $lang );
	$merge['changes']['post_title'][] = qtrad_readable_change( $lang, 0, strlen( $stored['text'] ), $title, array( 'region' => array( 0, strlen( $stored['text'] ) ) ) );
}

/** The text of one accordion. Everything in it belongs to its language. */
function qtrad_readable_merge_section( &$merge, $row, $lang, $old, $new ) {
	if ( $old['body'] === $new['body'] ) {
		return;
	}
	$map    = $row['map']['sections'][ $lang ];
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
				$shift = $start;
				foreach ( $rest as $one ) {
					$shift += $one[1] <= $start ? ( $one[3] - $one[2] ) - ( $one[1] - $one[0] ) : 0;
				}
				$gaps   = array_values( array_filter( $rest, function ( $one ) use ( $start ) { return $one[1] < $start; } ) );
				$body   = ltrim( substr( $new['body'], $shift ) );
				$gaps[] = array( $start, strlen( $old['body'] ), strlen( $new['body'] ) - strlen( $body ), strlen( $new['body'] ), array( true ), array() );
				$blocks = true;
				break 2;
			}
		}
	}

	$short = $intro ? substr( $old['body'], 0, $intro ) : '';
	$moved = 0;
	foreach ( $gaps as $gap ) {
		$put = substr( $new['body'], $gap[2], $gap[3] - $gap[2] );
		if ( $gap[0] < $intro ) {
			$to = $gap[1];
			if ( $to > $intro && '' !== trim( substr( $old['body'], $intro, $to - $intro ) ) || ( $gap[0] === $gap[1] && ! $parts && $gap[0] > 0 ) ) {
				// The short description and the text behind it are no longer told apart.
				$answer = qtrad_readable_ask( $merge, 'post_content', 'part', $lang, substr( $old['body'], $gap[0], $gap[1] - $gap[0] ), $put, array( 'post_excerpt', 'post_content', 'discard' ) );
				if ( '' === $answer || 'discard' === $answer ) {
					continue;
				}
				$short = substr( $short, 0, $gap[0] + $moved ) . ( 'post_excerpt' === $answer ? $put : '' ) . (string) substr( $short, min( $intro, $to ) + $moved );
				$put   = 'post_content' === $answer ? $put : '';
				$gap   = array( $intro, max( $intro, $to ) ) + $gap;
			} else {
				$to     = min( $to, $intro );
				$put    = rtrim( $put );
				$put    = $gap[0] === $gap[1] && $gap[0] > 0 ? "\n\n" . $put : ( $gap[0] === $gap[1] ? $put . "\n\n" : $put );
				$short  = substr( $short, 0, $gap[0] + $moved ) . $put . (string) substr( $short, $to + $moved );
				$moved += strlen( $put ) - ( $to - $gap[0] );
				continue;
			}
		} elseif ( $gap[0] === $gap[1] && $intro && $gap[0] <= $intro + 2 && ! $parts ) {
			$answer = qtrad_readable_ask( $merge, 'post_content', 'part', $lang, '', $put, array( 'post_excerpt', 'post_content', 'discard' ) );
			if ( 'post_excerpt' === $answer ) {
				$short .= "\n\n" . trim( $put );
			}
			if ( 'post_content' !== $answer ) {
				continue;
			}
		}
		qtrad_readable_section_changes( $merge, $row, $lang, $text, $blocks, $old['body'], $parts, $map['left'], $gap, $put );
	}
	if ( $intro && substr( $old['body'], 0, $intro ) !== $short ) {
		if ( ! isset( $merge['texts']['post_excerpt'] ) ) {
			qtrad_readable_ask( $merge, 'post_content', 'part', $lang, substr( $old['body'], 0, $intro ), $short, array( 'discard' ) );
			return;
		}
		$stored = qtrad_readable_text( qtrad_language_blocks( $merge['texts']['post_excerpt'] ), $lang )['text'];
		$merge['changes']['post_excerpt'][] = qtrad_readable_change( $lang, 0, strlen( $stored ), has_blocks( $stored ) ? $short : qtrad_readable_unwrap( trim( $short ) ), array( 'region' => array( 0, strlen( $stored ) ) ) );
	}
}

/** A Custom HTML block around text that was not in a block before. */
function qtrad_readable_unwrap( $text ) {
	return trim( preg_replace( '~<!--\s+wp:html\s+-->\s*(.*?)\s*<!--\s+/wp:html\s+-->~s', '$1', $text ) );
}

/** One changed stretch of an accordion, given back to the parts of the original it shows. */
function qtrad_readable_section_changes( &$merge, $row, $lang, $text, $blocks, $body, $parts, $left, $gap, $put ) {
	$column = 'post_content';
	if ( ! $parts ) {
		// This language had no text of its own here, only a short description. Its text goes to the end.
		$answer = qtrad_readable_ask( $merge, $column, 'new', $lang, '', $put, array( $lang, 'discard' ) );
		if ( $lang === $answer ) {
			$merge['changes'][ $column ][] = qtrad_readable_change( $lang, PHP_INT_MAX, PHP_INT_MAX, "\n\n" . $put );
		}
		return;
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
	foreach ( $words as $change ) {
		// One change over two parts would join what does not stand together in the original.
		$over   = array_filter( $touched, function ( $part ) use ( $gap, $change ) { return $part[0] < $gap[0] + $change[1] && $part[1] > $gap[0] + $change[0]; } );
		$copied = $copied && count( $over ) < 2;
	}
	if ( $copied ) {
		foreach ( $words as $change ) {
			$start = $gap[0] + $change[0];
			$end   = $gap[0] + $change[1];
			$first = true;
			foreach ( $start === $end ? array() : $touched as $part ) {
				if ( $part[0] < $end && $part[1] > $start ) {
					$changes[] = qtrad_readable_change( $lang, $part[2] + max( 0, $start - $part[0] ), $part[3] - max( 0, $part[1] - $end ), $first ? $change[2] : '', $region );
					$first     = false;
				}
			}
			if ( $first && '' !== $change[2] ) {
				$changes[] = qtrad_readable_change( $lang, $place( $start ), $place( $start ), $change[2], $region );
			}
		}
	} else {
		if ( ! $blocks && false !== strpos( $put, '<!-- wp:html' ) ) {
			$put = qtrad_readable_unwrap( $put );
		}
		$ranges = array();
		$rest   = $text;
		foreach ( $touched as $part ) {
			$ranges[] = array( max( $from, $part[2] ), min( $to, $part[3] ) );
		}
		foreach ( array_reverse( $ranges ) as $range ) {
			$rest = substr_replace( $rest, '', $range[0], $range[1] - $range[0] );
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
	if ( '' === trim( $put ) || ! $copied ) {
		// What was left out here stays where it was, but what stood before it is gone.
		$rest = array();
		foreach ( $left as $range ) {
			if ( $range[0] >= $from && $range[0] <= $to + strspn( $text, " \t\r\n", $to ) ) {
				$rest[] = substr( $text, $range[0], $range[1] - $range[0] );
			}
		}
		if ( $rest ) {
			qtrad_readable_ask( $merge, $column, 'left', $lang, substr( $body, $gap[0], $gap[1] - $gap[0] ), implode( "\n\n", $rest ), array( 'discard' ) );
		}
	}
}

/**
 * A post with accordions but no original, a copy for example: made from what the accordions hold.
 *
 * @return array As qtrad_readable_merge().
 */
function qtrad_readable_rebuild( $merge, $current ) {
	$column = 'post_content';
	$parsed = qtrad_readable_parse( $current[ $column ] );
	$stay   = function () use ( &$merge, $current ) { return array( 'fields' => $current, 'questions' => $merge['questions'] ); };
	if ( qtrad_has_lang_tags( $current[ $column ] ) ) {
		return $stay();
	}
	if ( null === $parsed ) {
		qtrad_readable_ask( $merge, $column, 'markup', '', '', $current[ $column ], array( 'discard' ) );
		return $stay();
	}
	$found = array();
	foreach ( $parsed['sections'] as $section ) {
		$found[ qtrad_readable_section_language( $section, array() ) ][] = $section;
	}
	$enabled = qtrad_enabled_languages();
	$main    = qtrad_default_language();
	if ( isset( $found[ $main ] ) ) {
		// The default language has an accordion, so the text on top is in another one.
		$main = qtrad_readable_ask( $merge, $column, 'main', '', '', $parsed['main'], array_values( array_diff( $enabled, array_keys( $found ) ) ) );
		if ( '' === $main ) {
			return $stay();
		}
	}
	$texts  = array( $main => rtrim( $parsed['main'] ) );
	$titles = array( $main => isset( $current['post_title'] ) ? $current['post_title'] : '' );
	foreach ( $found as $lang => $list ) {
		foreach ( $list as $section ) {
			$to = $lang;
			if ( '' === $lang || count( $list ) > 1 ) {
				$to = qtrad_readable_ask( $merge, $column, '' === $lang ? 'unknown' : 'twice', $lang, '', trim( (string) $section['title'] . "\n\n" . $section['body'] ), array_merge( $enabled, array( 'discard' ) ) );
			}
			if ( '' === $to || 'discard' === $to ) {
				continue;
			}
			$body         = preg_match( '~<!--\s+wp:(?!html\s+-->)~', $section['body'] ) ? $section['body'] : qtrad_readable_unwrap( $section['body'] );
			$texts[ $to ] = isset( $texts[ $to ] ) && '' !== $texts[ $to ] ? $texts[ $to ] . "\n\n" . $body : $body;
			if ( null !== $section['title'] && ! isset( $titles[ $to ] ) ) {
				$titles[ $to ] = $section['title'];
			}
		}
	}
	$shared = '';
	foreach ( $parsed['loose'] as $loose ) {
		$to = qtrad_readable_ask( $merge, $column, 'loose', '', '', trim( $loose ), array_merge( $enabled, array( 'all', 'discard' ) ) );
		if ( 'all' === $to ) {
			$shared .= "\n\n" . trim( $loose );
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
	$fields = array( $column => $join( $texts ) . $shared );
	if ( isset( $current['post_title'] ) ) {
		$fields['post_title'] = count( $titles ) > 1 && ! qtrad_has_lang_tags( $current['post_title'] ) ? $join( $titles ) : $current['post_title'];
	}
	foreach ( $fields as $field => $value ) {
		$back = qtrad_language_blocks( $value );
		foreach ( $value === $current[ $field ] ? array() : ( $column === $field ? $texts : $titles ) as $lang => $text ) {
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

	$removed = array();
	$added   = array();
	$regions = array();
	foreach ( $changes as $n => $change ) {
		$reader = isset( $change['by'] ) ? $change['by'] : $change['lang'];
		$owner  = $change['all'] ? '' : $change['lang'];
		$list   = qtrad_readable_ranges( $items, $reader, $change['from'], $change['to'] );
		$spot   = $list ? array( $list[0][0], $list[0][2] ) : qtrad_readable_place( $items, $reader, $change['from'], $total );
		$shared = ! $list && $spot[1] >= 0 && '' === $items[ $spot[1] ]['lang'] && $change['region'];
		foreach ( $list as $range ) {
			$shared    = $shared || '' === $items[ $range[2] ]['lang'];
			$removed[] = array( 'from' => $range[0], 'to' => $range[1], 'lang' => $owner, 'n' => $n, 'all' => $change['all'], 'except' => array() );
		}
		if ( ! empty( $change['everything'] ) && $list ) {
			// Including what other languages have in between.
			$removed[] = array( 'from' => $list[0][0], 'to' => $list[ count( $list ) - 1 ][1], 'lang' => '*', 'n' => $n, 'all' => true, 'except' => array() );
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
						$added[] = array( 'at' => $at, 'item' => $other, 'lang' => $lang ) + $new;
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
	$bytes = implode( '', array_column( $items, 'text' ) );
	// Changed for all languages in the main text, and by one language in its accordion: that language keeps its own change.
	foreach ( $removed as $own ) {
		if ( $own['all'] ) {
			continue;
		}
		foreach ( $removed as $r => $shared ) {
			if ( '' !== $shared['lang'] || ! $shared['all'] || $own['from'] >= $shared['to'] || $own['to'] <= $shared['from'] ) {
				continue;
			}
			$removed[ $r ]['except'][ $own['lang'] ] = true;
			$regions[] = array( min( $own['from'], $shared['from'] ), max( $own['to'], $shared['to'] ) );
			foreach ( $added as $a => $text ) {
				if ( $text['n'] === $shared['n'] ) {
					$added[ $a ]['not'][ $own['lang'] ] = true;
				}
			}
		}
		foreach ( $added as $a => $text ) {
			$within = $text['at'] > $own['from'] && $text['at'] < $own['to'];
			if ( ! $within && ( $text['at'] === $own['from'] || $text['at'] === $own['to'] ) && $changes[ $text['n'] ]['from'] === $changes[ $text['n'] ]['to'] ) {
				// Put in right next to a word that this language has changed.
				$within = 1 !== preg_match( '~\s~', $bytes[ $text['at'] === $own['from'] ? $own['from'] : $own['to'] - 1 ] );
			}
			if ( '' === $text['lang'] && $within ) {
				$added[ $a ]['not'][ $own['lang'] ] = true;
			}
		}
	}

	// The same if that language has put something in the middle of it.
	foreach ( $added as $own ) {
		foreach ( '' === $own['lang'] ? array() : $removed as $r => $shared ) {
			if ( '' !== $shared['lang'] || ! $shared['all'] || $shared['n'] === $own['n'] || $own['at'] <= $shared['from'] || $own['at'] >= $shared['to'] ) {
				continue;
			}
			$removed[ $r ]['except'][ $own['lang'] ] = true;
			$regions[]                               = array( $shared['from'], $shared['to'] );
			foreach ( $added as $a => $text ) {
				if ( $text['n'] === $shared['n'] ) {
					$added[ $a ]['not'][ $own['lang'] ] = true;
				}
			}
		}
	}
	// Text put in front of something comes before the text that replaces it.
	$replaces = function ( $text ) use ( $changes ) { return $changes[ $text['n'] ]['from'] < $changes[ $text['n'] ]['to']; };
	$added    = array_merge( array_filter( $added, function ( $text ) use ( $replaces ) { return ! $replaces( $text ); } ), array_filter( $added, $replaces ) );

	$languages = $found + array_fill_keys( array_filter( array_column( $added, 'lang' ) ), true );
	$pieces    = qtrad_readable_pieces( $items, $removed, $added, $regions, $languages, $total );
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

/** Opening marker, with %s for the language, and closing marker in the format of a stored text. */
function qtrad_readable_markers( $original ) {
	$formats = array( 'comment' => array( '<!--:%s-->', '<!--:-->' ), 'swirly' => array( '{:%s}', '{:}' ), 'bracket' => array( '[:%s]', '[:]' ) );
	$format  = qtrad_detect_format( $original );
	return $formats[ $format ? $format : qtrad_resolve_format( $original, qtrad_setting( 'write_format', 'keep' ) ) ];
}

/** Where a stretch of one language's text is stored: list of array( from, to, item ). */
function qtrad_readable_ranges( $items, $lang, $from, $to ) {
	$list = array();
	$at   = 0;
	foreach ( $items as $i => $item ) {
		if ( '' === $item['text'] || ( '' !== $item['lang'] && $item['lang'] !== $lang ) ) {
			continue;
		}
		$size  = strlen( $item['text'] );
		$start = max( $from, $at );
		$end   = min( $to, $at + $size );
		if ( $start < $end ) {
			$list[] = array( $item['at'] + $start - $at, $item['at'] + $end - $at, $i );
		}
		$at += $size;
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
			$gone = $gone || ! $range['except'] || '' !== $item['lang'];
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
	$enabled = qtrad_enabled_languages();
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
