<?php
/**
 * Readable content without qTrad: turns the stored languages of a post into one
 * text without markers. The default language comes first, the others follow in
 * accordions. This file only computes the result; readable-store.php keeps the
 * originals and writes.
 *
 * The main text is what qtrad_split() gives, so it is what visitors see today.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Post types whose content gets accordions; the others only keep the main language. */
function qtrad_readable_accordion_types() {
	return array_values( array_diff( qtrad_editor_post_types(), array( 'attachment' ) ) );
}

/** Post types with converted fields. Menu items are converted together with their menus. */
function qtrad_readable_post_types() {
	return array_values( array_unique( array_merge( array_diff( qtrad_editor_post_types(), array( 'revision', 'nav_menu_item' ) ), array( 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation' ) ) ) );
}

/**
 * The readable version of a post.
 *
 * @param array  $post  Raw row with post_type, post_title, post_content and post_excerpt.
 * @param string $label Heading above the accordions, empty for "Other languages".
 * @return array {
 *     @type array    $fields     Changed fields: column => array( 'value', 'language' ), the language being the one on top.
 *     @type string[] $accordions Languages with an accordion.
 *     @type string[] $disabled   Languages with text that are not enabled. They are not shown.
 *     @type array    $skipped    Fields that stay as they are: column => 'encoding', 'structured', 'markup' or 'markers'.
 * }
 */
function qtrad_readable_post( $post, $label = '' ) {
	$result = array( 'fields' => array(), 'accordions' => array(), 'disabled' => array(), 'skipped' => array() );
	$fields = array();
	foreach ( array( 'post_title', 'post_excerpt', 'post_content' ) as $column ) {
		$fields[ $column ] = qtrad_readable_field( (string) $post[ $column ] );
		foreach ( $fields[ $column ]['disabled'] as $lang ) {
			$result['disabled'][ $lang ] = $lang;
		}
	}
	$result['disabled'] = array_values( $result['disabled'] );

	foreach ( $fields as $column => $field ) {
		if ( $field['error'] ) {
			$result['skipped'][ $column ] = $field['error'];
		} elseif ( $field['marked'] ) {
			$result['fields'][ $column ] = array( 'value' => $field['texts'][ $field['main'] ]['text'], 'language' => $field['main'] );
		}
	}
	if ( ! $fields['post_content']['error'] && in_array( $post['post_type'], qtrad_readable_accordion_types(), true ) ) {
		$content = qtrad_readable_content( $fields, 'product' === $post['post_type'], $label );
		if ( is_string( $content ) ) {
			$result['skipped']['post_content'] = $content;
			unset( $result['fields']['post_content'] );
		} elseif ( $content ) {
			$result['accordions']             = $content['accordions'];
			$result['fields']['post_content'] = array( 'value' => $content['value'], 'language' => $fields['post_content']['main'] );
		}
	}
	foreach ( $result['fields'] as $column => $field ) {
		// Taking the markers out can join what was left and right of them to a new one.
		if ( qtrad_has_lang_tags( $field['value'] ) ) {
			$result['skipped'][ $column ] = 'markers';
			unset( $result['fields'][ $column ] );
			if ( 'post_content' === $column ) {
				$result['accordions'] = array();
			}
		}
	}
	return $result;
}

/**
 * The languages of one field.
 *
 * @return array marked; error; main: language on top; found: enabled languages with
 *               their own text; disabled; texts: language => qtrad_readable_text().
 */
function qtrad_readable_field( $value ) {
	$enabled = qtrad_enabled_languages();
	$default = qtrad_default_language();
	$field   = array( 'marked' => qtrad_has_lang_tags( $value ), 'error' => '', 'main' => $default, 'found' => array(), 'disabled' => array(), 'texts' => array() );
	if ( ! $field['marked'] ) {
		$field['texts'][ $default ] = array( 'text' => $value, 'own' => array() );
		return $field;
	}
	if ( ! mb_check_encoding( $value, 'UTF-8' ) ) {
		$field['error'] = 'encoding';
		return $field;
	}
	$start = substr( ltrim( $value ), 0, 1 );
	if ( is_serialized( $value ) || ( in_array( $start, array( '{', '[', '"' ), true ) && null !== json_decode( $value ) ) ) {
		$field['error'] = 'structured';
		return $field;
	}
	$blocks = qtrad_language_blocks( $value );
	qtrad_split_blocks( $blocks, $enabled, $found, false );
	$found             = array_keys( array_filter( $found ) );
	$field['found']    = array_values( array_intersect( $enabled, $found ) );
	$field['disabled'] = array_values( array_diff( $found, $enabled ) );
	if ( $field['found'] && ! in_array( $default, $field['found'], true ) ) {
		$field['main'] = $field['found'][0];
	}
	foreach ( array_unique( array_merge( array( $field['main'] ), $field['found'] ) ) as $lang ) {
		$field['texts'][ $lang ] = qtrad_readable_text( $blocks, $lang );
	}
	return $field;
}

/**
 * The text of a language with its shared parts, and where its own parts are.
 *
 * @param string[] $blocks From qtrad_language_blocks().
 * @return array text; own: list of array( start, end ).
 */
function qtrad_readable_text( $blocks, $lang ) {
	$text    = '';
	$own     = array();
	$current = '';
	foreach ( $blocks as $block ) {
		if ( preg_match( '/^(?:<!--:|\[:|\{:)([a-z]{2,3})?(?:-->|\]|\})$/iD', $block, $match ) ) {
			$current = isset( $match[1] ) ? strtolower( $match[1] ) : '';
			continue;
		}
		if ( $current === $lang ) {
			$own[] = array( strlen( $text ), strlen( $text ) + strlen( $block ) );
		}
		if ( '' === $current || $current === $lang ) {
			$text .= $block;
		}
	}
	return array( 'text' => $text, 'own' => $own );
}

/**
 * Main text and accordions.
 *
 * @param array $fields     qtrad_readable_field() of the three columns.
 * @param bool  $is_product Whether the excerpt, a product's short description, goes into the accordions.
 * @return array|string|null value and accordions; the reason when it cannot be done safely; null without accordions.
 */
function qtrad_readable_content( $fields, $is_product, $label ) {
	$content = $fields['post_content'];
	$excerpt = $is_product && ! $fields['post_excerpt']['error'] ? $fields['post_excerpt'] : array( 'found' => array(), 'main' => '' );
	$main    = $content['texts'][ $content['main'] ];
	$own     = array_diff( $content['found'], array( $content['main'] ) );
	$others  = array();
	foreach ( qtrad_enabled_languages() as $lang ) {
		if ( in_array( $lang, $own, true ) || ( in_array( $lang, $excerpt['found'], true ) && $lang !== $excerpt['main'] ) ) {
			$others[] = $lang;
		}
	}
	if ( ! $others ) {
		return null;
	}

	$main_chunks = qtrad_readable_chunks( $main['text'] );
	if ( null === $main_chunks ) {
		return 'markup';
	}
	$has_blocks  = has_blocks( $main['text'] );
	$block_mode  = $has_blocks;
	$known       = array();
	$known_inner = qtrad_readable_inner_blocks( $main['text'] );
	foreach ( $main_chunks as $chunk ) {
		$known[ trim( $chunk['text'] ) ] = true;
	}

	$kept = array();
	foreach ( $others as $lang ) {
		$kept[ $lang ] = array();
		if ( ! in_array( $lang, $own, true ) ) {
			continue;
		}
		$chunks = qtrad_readable_chunks( $content['texts'][ $lang ]['text'] );
		if ( null === $chunks ) {
			return 'markup';
		}
		foreach ( $chunks as $chunk ) {
			$text = trim( $chunk['text'] );
			// Shared parts are in the main text. So is a block or shortcode that is the same there: a form or gallery would run once per language.
			if ( ! qtrad_readable_is_own( $chunk, $content['texts'][ $lang ] )
				|| ( isset( $known[ $text ] ) && ( 'block' === $chunk['type'] || qtrad_readable_is_shortcode( $text ) ) ) ) {
				continue;
			}
			if ( 'block' === $chunk['type'] ) {
				foreach ( $known_inner as $inner ) {
					$chunk['text'] = preg_replace( '~\s*' . preg_quote( $inner, '~' ) . '~', '', $chunk['text'] );
				}
			}
			$chunk['text'] = qtrad_readable_without_breaks( $chunk['text'] );
			if ( '' !== trim( $chunk['text'] ) ) {
				$kept[ $lang ][] = $chunk;
				$block_mode      = $block_mode || 'block' === $chunk['type'];
			}
		}
	}

	$sections = '';
	$shown    = array();
	foreach ( $kept as $lang => $chunks ) {
		$intro = in_array( $lang, $excerpt['found'], true ) && $lang !== $excerpt['main'] ? trim( qtrad_readable_without_breaks( $excerpt['texts'][ $lang ]['text'] ) ) : '';
		if ( ! $chunks && '' === $intro ) {
			continue;
		}
		$title = in_array( $lang, $fields['post_title']['found'], true ) ? $fields['post_title']['texts'][ $lang ]['text'] : '';
		$body  = ( '' === $intro ? '' : qtrad_readable_html( $intro, $block_mode ) . "\n\n" ) . qtrad_readable_body( $chunks, $block_mode );
		if ( null === qtrad_readable_chunks( $body ) ) {
			return 'markup';
		}
		$sections .= qtrad_readable_section( $lang, qtrad_readable_title( $title ), trim( $body ), $block_mode );
		$shown[]   = $lang;
	}
	if ( ! $shown ) {
		return null;
	}
	$text = rtrim( $main['text'] );
	if ( $block_mode && ! $has_blocks && '' !== $text ) {
		// WordPress makes no paragraphs once there is a block in the text.
		$text = rtrim( shortcode_unautop( wpautop( $text ) ) );
	}
	$label = '' === $label ? __( 'Other languages', 'qtrad' ) : $label;
	$group = $block_mode
		? "<!-- wp:group {\"className\":\"qtrad-translations\"} -->\n<div class=\"wp-block-group qtrad-translations\"><!-- wp:heading -->\n<h2 class=\"wp-block-heading\">" . esc_html( $label ) . "</h2>\n<!-- /wp:heading -->" . $sections . "</div>\n<!-- /wp:group -->"
		: "<div class=\"qtrad-translations\">\n<h2>" . esc_html( $label ) . '</h2>' . $sections . "\n</div>";
	return array( 'value' => ( '' === $text ? '' : $text . "\n\n" ) . $group, 'accordions' => $shown );
}

/** One accordion. */
function qtrad_readable_section( $lang, $title, $body, $block_mode ) {
	$class = 'qtrad-translation qtrad-lang-' . $lang;
	$attrs = 'lang="' . esc_attr( qtrad_readable_lang_attribute( $lang ) ) . '" dir="' . qtrad_language_direction( $lang ) . '"';
	$name  = esc_html( qtrad_language_name( $lang ) );
	if ( ! $block_mode ) {
		return "\n<details class=\"$class\" $attrs><summary>$name</summary>\n\n"
			. ( '' === $title ? '' : "<h3 class=\"qtrad-title\">$title</h3>\n\n" ) . $body . "\n\n</details>";
	}
	// The block editor rejects lang on its own blocks, so two locked HTML blocks carry it.
	$html = '<!-- wp:html {"lock":{"move":true,"remove":true}} -->' . "\n%s\n<!-- /wp:html -->";
	return "\n\n<!-- wp:details {\"className\":\"$class\"} -->\n<details class=\"wp-block-details $class\"><summary><bdo $attrs>$name</bdo></summary>"
		. sprintf( $html, "<div $attrs>" ) . "\n\n"
		. ( '' === $title ? '' : "<!-- wp:heading {\"level\":3,\"className\":\"qtrad-title\"} -->\n<h3 class=\"wp-block-heading qtrad-title\">$title</h3>\n<!-- /wp:heading -->\n\n" )
		. $body . "\n\n" . sprintf( $html, '</div>' ) . "</details>\n<!-- /wp:details -->";
}

/** The language code, or the locale where a site uses a code of its own. */
function qtrad_readable_lang_attribute( $lang ) {
	$locales = qtrad_config( 'locale' );
	$locale  = isset( $locales[ $lang ] ) ? str_replace( '_', '-', $locales[ $lang ] ) : $lang;
	return strtolower( (string) strtok( $locale, '-' ) ) === $lang ? $lang : $locale;
}

/** A title as the text of a heading. */
function qtrad_readable_title( $title ) {
	$inline = array_fill_keys( array( 'abbr', 'b', 'br', 'code', 'del', 'em', 'i', 'ins', 'mark', 's', 'small', 'span', 'strong', 'sub', 'sup' ), array() );
	$title  = force_balance_tags( wp_kses( trim( preg_replace( '/\s+/', ' ', $title ) ), $inline ) );
	// Shortcodes run in the content, not in titles. WordPress prints [[this]] as [this].
	return preg_replace_callback( '/' . get_shortcode_regex() . '/', function ( $match ) { return '[' === $match[1] && ']' === $match[6] ? $match[0] : '[' . $match[0] . ']'; }, $title );
}

/** The kept parts of a language. In block mode, text outside blocks becomes Custom HTML blocks. */
function qtrad_readable_body( $chunks, $block_mode ) {
	$body = '';
	$html = '';
	foreach ( $chunks as $chunk ) {
		if ( ! $block_mode || 'html' === $chunk['type'] ) {
			$html .= $chunk['text'];
			continue;
		}
		$body .= ( '' === trim( $html ) ? '' : qtrad_readable_html( $html, true ) . "\n\n" ) . trim( $chunk['text'] ) . "\n\n";
		$html  = '';
	}
	return $body . ( '' === trim( $html ) ? '' : qtrad_readable_html( $html, $block_mode ) );
}

function qtrad_readable_html( $html, $block_mode ) {
	return $block_mode ? "<!-- wp:html -->\n" . trim( shortcode_unautop( wpautop( trim( $html ) ) ) ) . "\n<!-- /wp:html -->" : trim( $html );
}

/** "Read more" and page breaks would cut the post inside an accordion. */
function qtrad_readable_without_breaks( $text ) {
	return preg_replace( array( '~<!--\s+wp:(more|nextpage)\b(?:(?!-->).)*-->.*?<!--\s+/wp:\1\s+-->\s*~s', '~<!--(?:more(?:(?!-->).)*|nextpage|noteaser)-->~s' ), '', $text );
}

function qtrad_readable_is_shortcode( $text ) {
	return '' !== $text && false !== strpos( $text, '[' ) && '' === trim( preg_replace( '/' . get_shortcode_regex() . '/', '', $text ) );
}

/** Whether a part of a text has something only this language has. */
function qtrad_readable_is_own( $chunk, $text ) {
	$end = $chunk['start'] + strlen( $chunk['text'] );
	foreach ( $text['own'] as $range ) {
		$from = max( $range[0], $chunk['start'] );
		$to   = min( $range[1], $end );
		if ( $from < $to && '' !== trim( substr( $text['text'], $from, $to - $from ) ) ) {
			return true;
		}
	}
	return false;
}

/** Blocks inside other blocks that run code rather than hold text: shortcodes and those without saved markup. */
function qtrad_readable_inner_blocks( $text ) {
	preg_match_all( '~<!--\s+wp:shortcode\s+-->.*?<!--\s+/wp:shortcode\s+-->|<!--\s+wp:(?:(?!-->).)*/-->~s', $text, $matches );
	return array_values( array_unique( $matches[0] ) );
}

/**
 * Cut a text into its outermost parts: blocks, and in text outside blocks elements,
 * paragraphs and lines that are a shortcode. Joined, the parts are the text again.
 *
 * @return array[]|null type 'block' or 'html', start and text. Null if a block or element is not closed, or closed twice.
 */
function qtrad_readable_chunks( $text ) {
	$chunks = array();
	$depth  = array();
	$from   = 0;
	// The delimiter pattern of WordPress's block parser.
	$count = preg_match_all( '~<!--\s+(/)?wp:([a-z][a-z0-9_-]*/)?([a-z][a-z0-9_-]*)\s+({(?:(?:[^}]+|}+(?=})|(?!}\s+/?-->).)*+)?}\s+)?(/)?-->~s', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
	if ( false === $count || null === qtrad_readable_boundaries( $text ) ) {
		return null;
	}
	foreach ( $matches as $match ) {
		$start  = $match[0][1];
		$end    = $start + strlen( $match[0][0] );
		$name   = $match[2][0] . $match[3][0];
		$closes = '' !== $match[1][0];
		if ( ! $closes && ! $depth ) {
			if ( ! qtrad_readable_add_html( $chunks, $text, $from, $start ) ) {
				return null;
			}
			$from = $start;
		}
		if ( $closes ) {
			if ( array_pop( $depth ) !== $name ) {
				return null;
			}
		} elseif ( empty( $match[5][0] ) ) {
			$depth[] = $name;
		}
		if ( ! $depth ) {
			$chunks[] = array( 'type' => 'block', 'start' => $from, 'text' => substr( $text, $from, $end - $from ) );
			$from     = $end;
		}
	}
	return ! $depth && qtrad_readable_add_html( $chunks, $text, $from, strlen( $text ) ) ? $chunks : null;
}

function qtrad_readable_add_html( &$chunks, $text, $from, $to ) {
	if ( $from === $to ) {
		return true;
	}
	$html       = substr( $text, $from, $to - $from );
	$boundaries = qtrad_readable_boundaries( $html );
	// An element may begin in one place outside the blocks and end in another. Then the text between them stays whole.
	$boundaries = null === $boundaries ? array() : $boundaries;
	$start      = 0;
	foreach ( array_merge( $boundaries, array( strlen( $html ) ) ) as $end ) {
		if ( $end > $start ) {
			$chunks[] = array( 'type' => 'html', 'start' => $from + $start, 'text' => substr( $html, $start, $end - $start ) );
			$start    = $end;
		}
	}
	return true;
}

/**
 * Offsets where a text can be cut without cutting an element or a paragraph.
 *
 * @return int[]|null Null if an element is not closed, or closed twice.
 */
function qtrad_readable_boundaries( $html ) {
	static $void = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr' );
	// HTML lets these stay open.
	static $optional = array( 'p', 'li', 'dt', 'dd', 'tr', 'td', 'th', 'thead', 'tbody', 'tfoot', 'colgroup', 'option', 'optgroup', 'rt', 'rp' );
	static $block    = array( 'address', 'article', 'aside', 'blockquote', 'details', 'div', 'dl', 'fieldset', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'iframe', 'main', 'nav', 'ol', 'p', 'pre', 'section', 'table', 'ul', 'video' );

	$count = preg_match_all( '~<!--.*?(?:-->|$)|<(script|style|textarea)\b[^>]*>.*?</\1\s*>|<(/?)([a-z][a-z0-9:-]*)((?:[^>"\']|"[^"]*"|\'[^\']*\')*+)>~Dis', $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
	if ( false === $count ) {
		return null;
	}
	$open  = array();
	$cuts  = array();
	$plain = 0;
	foreach ( $tags as $tag ) {
		$start = $tag[0][1];
		$end   = $start + strlen( $tag[0][0] );
		if ( ! $open ) {
			$cuts = array_merge( $cuts, qtrad_readable_text_boundaries( $html, $plain, $start ) );
		}
		$plain = $end;
		if ( ! isset( $tag[3] ) || $tag[3][1] < 0 ) {
			if ( 0 === strpos( $tag[0][0], '<!--' ) && '-->' !== substr( $tag[0][0], -3 ) ) {
				return null;
			}
			continue;
		}
		$name     = strtolower( $tag[3][0] );
		$closes   = '' !== $tag[2][0];
		$is_block = in_array( $name, $block, true );
		if ( ! $closes && ! $open && $is_block ) {
			$cuts[] = $start;
		}
		if ( ! in_array( $name, $void, true ) && ! in_array( $name, $optional, true ) ) {
			if ( ! $closes ) {
				// Drawings may close their shapes in the tag itself.
				if ( '/' !== substr( rtrim( $tag[4][0] ), -1 ) ) {
					$open[] = $name;
				}
			} elseif ( array_pop( $open ) !== $name ) {
				return null;
			}
		}
		if ( ! $open && $is_block && ( $closes || 'hr' === $name ) ) {
			$cuts[] = $end;
		}
	}
	if ( $open ) {
		return null;
	}
	$cuts = array_unique( array_merge( $cuts, qtrad_readable_text_boundaries( $html, $plain, strlen( $html ) ) ) );
	sort( $cuts );
	return $cuts;
}

/** Cuts after blank lines, and around lines that are nothing but a shortcode. */
function qtrad_readable_text_boundaries( $html, $from, $to ) {
	$cuts = array();
	$text = substr( $html, $from, $to - $from );
	if ( preg_match_all( '~\n[ \t\r]*\n\s*~', $text, $matches, PREG_OFFSET_CAPTURE ) ) {
		foreach ( $matches[0] as $match ) {
			$cuts[] = $from + $match[1] + strlen( $match[0] );
		}
	}
	if ( false !== strpos( $text, '[' ) && preg_match_all( '~^[ \t]*(\[.+\])[ \t\r]*(?:\n|\z)~m', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
		foreach ( $matches as $match ) {
			$start = $from + $match[0][1];
			$end   = $start + strlen( $match[0][0] );
			if ( ( 0 === $start || "\n" === $html[ $start - 1 ] ) && ( strlen( $html ) === $end || "\n" === $html[ $end - 1 ] ) && qtrad_readable_is_shortcode( $match[1][0] ) ) {
				array_push( $cuts, $start, $end );
			}
		}
	}
	return $cuts;
}
