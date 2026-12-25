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
 *     @type array    $map        Where the parts of the content come from, see qtrad_readable_content(). Empty without accordions.
 * }
 */
function qtrad_readable_post( $post, $label = '' ) {
	$result = array( 'fields' => array(), 'accordions' => array(), 'disabled' => array(), 'skipped' => array(), 'map' => array() );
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
			$result['map']                    = $content['map'];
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
				$result['map']        = array();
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
	if ( 1 !== preg_match( '//u', $value ) ) {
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
 * The map says where each part comes from, so that edits made without qTrad find their way
 * back. All numbers are byte offsets, 'text' being qtrad_readable_text() of the language:
 *     main      length of the main text in the value
 *     formatted whether paragraphs were added to the main text
 *     sections  by language:
 *         intro  array( start, end ) of the short description in the value, or null
 *         parts  list of array( start, end in the value, start, end in the text, whether copied as is )
 *         left   list of array( start, end in the text, 'once' or 'break' ), left out of the accordion
 *
 * @param array  $fields     qtrad_readable_field() of the three columns.
 * @param bool   $is_product Whether the excerpt, a product's short description, goes into the accordions.
 * @param string $label      Heading above the accordions, empty for "Other languages".
 * @return array|string|null value, accordions and map; the reason when it cannot be done safely; null without accordions.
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
	$has_blocks = has_blocks( $main['text'] );
	$block_mode = $has_blocks;
	$once       = array();
	foreach ( qtrad_readable_once( $main['text'], $main_chunks ) as $range ) {
		$once[ $range[2] ] = true;
	}

	$kept = array();
	$left = array();
	foreach ( $others as $lang ) {
		$kept[ $lang ] = array();
		$left[ $lang ] = array();
		if ( ! in_array( $lang, $own, true ) ) {
			continue;
		}
		$text   = $content['texts'][ $lang ]['text'];
		$chunks = qtrad_readable_chunks( $text );
		if ( null === $chunks ) {
			return 'markup';
		}
		$repeated = array();
		foreach ( qtrad_readable_once( $text, $chunks ) as $range ) {
			if ( isset( $once[ $range[2] ] ) ) {
				$repeated[] = array( $range[0], $range[1], 'once' );
			}
		}
		$before = null;
		foreach ( $chunks as $chunk ) {
			if ( '' === trim( $chunk['text'] ) && 'html' === $chunk['type'] && null !== $before && $before === $chunk['start'] ) {
				// The blank line after a line with a shortcode, which else would be in one paragraph with the next one.
				foreach ( $content['texts'][ $lang ]['own'] as $range ) {
					if ( $range[0] <= $chunk['start'] && $range[1] >= $chunk['start'] + strlen( $chunk['text'] ) ) {
						$kept[ $lang ][] = array( 'type' => 'html', 'pieces' => array( array( $chunk['start'], $chunk['start'] + strlen( $chunk['text'] ), $chunk['text'] ) ), 'left' => array() );
					}
				}
				continue;
			}
			$before = null;
			// Shared parts are in the main text.
			if ( ! qtrad_readable_is_own( $chunk, $content['texts'][ $lang ] ) ) {
				continue;
			}
			$chunk = qtrad_readable_without( $chunk, $repeated );
			array_splice( $left[ $lang ], count( $left[ $lang ] ), 0, $chunk['left'] );
			if ( $chunk['pieces'] ) {
				$kept[ $lang ][] = $chunk;
				$block_mode      = $block_mode || 'block' === $chunk['type'];
				$last            = end( $chunk['pieces'] );
				$before          = 'html' === $chunk['type'] ? $last[1] : null;
			}
		}
	}

	$text      = rtrim( $main['text'] );
	$formatted = $block_mode && ! $has_blocks && '' !== $text;
	if ( $formatted ) {
		// WordPress makes no paragraphs once there is a block in the text.
		$text = rtrim( shortcode_unautop( wpautop( $text ) ) );
	}
	$label = '' === $label ? __( 'Other languages', 'qtrad' ) : $label;
	// A copy of the post has no original. These names tell which language is on top, and what the short description is.
	$names = 'qtrad-translations qtrad-main-' . $content['main'];
	foreach ( array( 'title' => $fields['post_title'], 'excerpt' => $excerpt ) as $name => $field ) {
		// The three texts do not need to have the same languages.
		$names .= $field['found'] && $field['main'] !== $content['main'] ? ' qtrad-' . $name . '-' . $field['main'] : '';
	}
	$value = ( '' === $text ? '' : $text . "\n\n" ) . ( $block_mode
		? "<!-- wp:group {\"className\":\"$names\"} -->\n<div class=\"wp-block-group $names\"><!-- wp:heading -->\n<h2 class=\"wp-block-heading\">" . esc_html( $label ) . "</h2>\n<!-- /wp:heading -->"
		: "<div class=\"$names\">\n<h2>" . esc_html( $label ) . '</h2>' );
	$map   = array( 'main' => strlen( $text ), 'formatted' => $formatted, 'sections' => array() );
	foreach ( $kept as $lang => $chunks ) {
		$intro = in_array( $lang, $excerpt['found'], true ) && $lang !== $excerpt['main'] ? trim( preg_replace( qtrad_readable_breaks(), '', $excerpt['texts'][ $lang ]['text'] ) ) : '';
		if ( ! $chunks && '' === $intro ) {
			continue;
		}
		$intro = '' === $intro ? '' : qtrad_readable_html( $intro, $block_mode );
		$body  = qtrad_readable_body( $chunks, $block_mode );
		if ( null === qtrad_readable_chunks( $intro . "\n\n" . $body['text'] ) ) {
			return 'markup';
		}
		$title   = in_array( $lang, $fields['post_title']['found'], true ) ? $fields['post_title']['texts'][ $lang ]['text'] : '';
		$count   = function ( $text ) { return count( array_filter( qtrad_readable_units( $text ), function ( $unit ) use ( $text ) { return '' !== trim( substr( $text, $unit[0], $unit[1] - $unit[0] ) ); } ) ); };
		$short   = '' === $intro ? '' : $count( $intro ) . '-' . $count( trim( $intro . "\n\n" . $body['text'], "\n" ) );
		$section = qtrad_readable_section( $lang, qtrad_readable_title( $title ), $block_mode, $short );
		$start   = strlen( $value . $section[0] );
		$offset  = $start + ( '' === $intro || '' === $body['text'] ? strlen( $intro ) : strlen( $intro ) + 2 );
		foreach ( $body['parts'] as $i => $part ) {
			$body['parts'][ $i ][0] += $offset;
			$body['parts'][ $i ][1] += $offset;
		}
		$map['sections'][ $lang ] = array( 'intro' => '' === $intro ? null : array( $start, $start + strlen( $intro ) ), 'parts' => $body['parts'], 'left' => $left[ $lang ] );
		$value                   .= $section[0] . trim( $intro . "\n\n" . $body['text'], "\n" ) . $section[1];
	}
	if ( ! $map['sections'] ) {
		return null;
	}
	$value .= $block_mode ? "</div>\n<!-- /wp:group -->" : "\n</div>";
	return array( 'value' => $value, 'accordions' => array_keys( $map['sections'] ), 'map' => $map );
}

/** One accordion: what comes before its text and what comes after. */
function qtrad_readable_section( $lang, $title, $block_mode, $short = '' ) {
	$class = 'qtrad-translation qtrad-lang-' . $lang . ( '' === $short ? '' : ' qtrad-short-' . $short );
	$attrs = 'lang="' . esc_attr( qtrad_readable_lang_attribute( $lang ) ) . '" dir="' . qtrad_language_direction( $lang ) . '"';
	$name  = esc_html( qtrad_language_name( $lang ) );
	if ( ! $block_mode ) {
		return array(
			"\n<details class=\"$class\" $attrs><summary>$name</summary>\n\n" . ( '' === $title ? '' : "<h3 class=\"qtrad-title\">$title</h3>\n\n" ),
			"\n\n</details>",
		);
	}
	// The block editor rejects lang on its own blocks, so two locked HTML blocks carry it.
	$html = '<!-- wp:html {"lock":{"move":true,"remove":true}} -->' . "\n%s\n<!-- /wp:html -->";
	return array(
		"\n\n<!-- wp:details {\"className\":\"$class\"} -->\n<details class=\"wp-block-details $class\"><summary><bdo $attrs>$name</bdo></summary>"
			. sprintf( $html, "<div $attrs>" ) . "\n\n"
			. ( '' === $title ? '' : "<!-- wp:heading {\"level\":3,\"className\":\"qtrad-title\"} -->\n<h3 class=\"wp-block-heading qtrad-title\">$title</h3>\n<!-- /wp:heading -->\n\n" ),
		"\n\n" . sprintf( $html, '</div>' ) . "</details>\n<!-- /wp:details -->",
	);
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

/**
 * The kept parts of a language. In block mode, text outside blocks becomes Custom HTML blocks.
 *
 * @param array[] $chunks From qtrad_readable_without().
 * @return array text; parts as in the map, the first two offsets counting from the start of this text.
 */
function qtrad_readable_body( $chunks, $block_mode ) {
	$body  = '';
	$parts = array();
	$html  = '';
	$from  = 0;
	$to    = 0;
	$flush = function () use ( &$body, &$parts, &$html, &$from, &$to ) {
		if ( '' !== trim( $html ) ) {
			$start   = strlen( $body );
			$body   .= qtrad_readable_html( $html, true );
			$parts[] = array( $start, strlen( $body ), $from, $to, false );
			$body   .= "\n\n";
		}
		$html = '';
	};
	foreach ( $chunks as $chunk ) {
		if ( $block_mode && 'html' === $chunk['type'] ) {
			$from  = '' === $html ? $chunk['pieces'][0][0] : $from;
			$html .= implode( '', array_column( $chunk['pieces'], 2 ) );
			$to    = $chunk['pieces'][ count( $chunk['pieces'] ) - 1 ][1];
			continue;
		}
		$flush();
		foreach ( $chunk['pieces'] as $piece ) {
			$parts[] = array( strlen( $body ), strlen( $body ) + strlen( $piece[2] ), $piece[0], $piece[1], true );
			$body   .= $piece[2];
		}
		$body .= $block_mode ? "\n\n" : '';
	}
	$flush();
	// Without the white space at both ends.
	$skip = strlen( $body ) - strlen( ltrim( $body ) );
	$body = trim( $body );
	$kept = array();
	foreach ( $parts as $part ) {
		$start = max( 0, $skip - $part[0] );
		$end   = max( 0, $part[1] - $skip - strlen( $body ) );
		if ( $part[1] - $part[0] > $start + $end ) {
			$kept[] = array( $part[0] + $start - $skip, $part[1] - $end - $skip, $part[2] + $start, $part[3] - $end, $part[4] );
		}
	}
	return array( 'text' => $body, 'parts' => $kept );
}

function qtrad_readable_html( $html, $block_mode ) {
	// A short description can have blocks of its own. In a text without blocks they would stop WordPress from making paragraphs.
	return $block_mode && ! has_blocks( $html ) ? "<!-- wp:html -->\n" . trim( shortcode_unautop( wpautop( trim( $html ) ) ) ) . "\n<!-- /wp:html -->" : trim( $block_mode ? $html : preg_replace( '~<!--\s+/?wp:(?:(?!-->).)*(?<!/)-->\s*~s', '', $html ) );
}

/** "Read more" and page breaks, which would cut the post inside an accordion. */
function qtrad_readable_breaks() {
	return '~<!--\s+wp:(more|nextpage)\b(?:(?!-->).)*-->.*?<!--\s+/wp:\1\s+-->\s*|<!--(?:more(?:(?!-->).)*|nextpage|noteaser)-->~s';
}

/**
 * A part of a text without breaks and without what is already in the main text.
 *
 * @param array   $chunk    From qtrad_readable_chunks().
 * @param array[] $repeated Ranges of the whole text to leave out: list of array( start, end, 'once' ).
 * @return array type; pieces: list of array( start, end, text ), none if nothing is left; left: ranges left out.
 */
function qtrad_readable_without( $chunk, $repeated ) {
	$text = $chunk['text'];
	$size = strlen( $text );
	$cuts = array();
	$left = array();
	foreach ( $repeated as $range ) {
		$start = $range[0] - $chunk['start'];
		if ( $start >= 0 && $range[1] - $chunk['start'] <= $size ) {
			// With the white space before it, so that no blank lines stay behind.
			$cuts[] = array( strlen( rtrim( substr( $text, 0, $start ) ) ), $range[1] - $chunk['start'] );
			$left[] = $range;
		}
	}
	preg_match_all( qtrad_readable_breaks(), $text, $matches, PREG_OFFSET_CAPTURE );
	foreach ( $matches[0] as $match ) {
		$end    = $match[1] + strlen( $match[0] );
		$inside = false;
		foreach ( $cuts as $cut ) {
			$inside = $inside || ( $match[1] < $cut[1] && $end > $cut[0] );
		}
		if ( ! $inside ) {
			$cuts[] = array( $match[1], $end );
			$left[] = array( $chunk['start'] + $match[1], $chunk['start'] + $match[1] + strlen( rtrim( $match[0] ) ), 'break' );
		}
	}
	sort( $cuts );
	sort( $left );
	$pieces = array();
	$rest   = '';
	$from   = 0;
	$to     = $size;
	if ( 'block' === $chunk['type'] ) {
		$from = $size - strlen( ltrim( $text ) );
		$to   = strlen( rtrim( $text ) );
	}
	foreach ( array_merge( $cuts, array( array( $to, $to ) ) ) as $cut ) {
		if ( $cut[0] > $from ) {
			$piece    = substr( $text, $from, $cut[0] - $from );
			$pieces[] = array( $chunk['start'] + $from, $chunk['start'] + $cut[0], $piece );
			$rest    .= $piece;
		}
		$from = max( $from, $cut[1] );
	}
	// A group or column around nothing but a form has nothing left to show.
	$empty = '' === trim( $rest ) || ( $cuts && '' === trim( preg_replace( '~<!--\s+/?wp:(?:group|columns?)\b(?:(?!-->).)*-->|</?div\b[^>]*>~s', '', $rest ) ) );
	return array( 'type' => $chunk['type'], 'pieces' => $empty ? array() : $pieces, 'left' => $left );
}

/**
 * Blocks that run or show something a page should have once: forms, galleries, carts and lists
 * WordPress puts together itself. The same one in two languages is not repeated in an accordion.
 * All other blocks are, also unknown ones: a repeated element does less harm than a missing text.
 */
function qtrad_readable_once_blocks() {
	/**
	 * Blocks that an accordion leaves out when the main text has the same one.
	 *
	 * @param string[] $names Block names.
	 */
	return (array) apply_filters( 'qtrad_readable_once_blocks', array(
		'core/archives', 'core/calendar', 'core/categories', 'core/comments', 'core/gallery', 'core/latest-comments', 'core/latest-posts', 'core/legacy-widget',
		'core/loginout', 'core/navigation', 'core/page-list', 'core/playlist', 'core/post-comments-form', 'core/query', 'core/rss', 'core/search', 'core/tag-cloud',
		'contact-form-7/contact-form-selector', 'everest-forms/form-selector', 'fluentfom/guten-block', 'formidable/simple-form', 'forminator/forms', 'forminator/polls', 'forminator/quizzes',
		'gravityforms/form', 'jetpack/contact-form', 'jetpack/subscriptions', 'mailchimp-for-wp/form', 'mailpoet/subscription-form-block', 'ninja-forms/form', 'srfm/form', 'wpforms/form-selector',
		'woocommerce/all-products', 'woocommerce/cart', 'woocommerce/checkout', 'woocommerce/classic-shortcode', 'woocommerce/customer-account', 'woocommerce/handpicked-products', 'woocommerce/mini-cart', 'woocommerce/product-best-sellers',
		'qtrad/language-switcher',
	) );
}

/** The same for shortcodes, in a Shortcode block or on a line of their own. */
function qtrad_readable_once_shortcodes() {
	/**
	 * Shortcodes that an accordion leaves out when the main text has the same one.
	 *
	 * @param string[] $names Shortcode names.
	 */
	return (array) apply_filters( 'qtrad_readable_once_shortcodes', array(
		'gallery', 'playlist', 'contact-form', 'contact-form-7', 'everest_form', 'fluentform', 'formidable', 'forminator_form', 'forminator_poll', 'forminator_quiz', 'gravityform',
		'jetpack_subscription_form', 'mailpoet_form', 'mc4wp_form', 'ninja_form', 'ninja_forms', 'sureforms', 'wpforms', 'best_selling_products', 'featured_products', 'product_categories', 'product_category', 'products',
		'recent_products', 'sale_products', 'top_rated_products', 'woocommerce_cart', 'woocommerce_checkout', 'woocommerce_my_account', 'woocommerce_order_tracking', 'qtrad_switcher',
	) );
}

/**
 * Where a text has something of these two lists, at any depth.
 *
 * @return array[] array( start, end, text ), none inside another.
 */
function qtrad_readable_once( $text, $chunks ) {
	$names  = array_flip( qtrad_readable_once_blocks() );
	$ranges = array();
	foreach ( $chunks as $chunk ) {
		$trimmed = trim( $chunk['text'] );
		if ( 'html' === $chunk['type'] && qtrad_readable_is_once_shortcode( $trimmed ) ) {
			$start    = $chunk['start'] + strpos( $chunk['text'], $trimmed );
			$ranges[] = array( $start, $start + strlen( $trimmed ), $trimmed );
		}
	}
	$open = array();
	preg_match_all( qtrad_readable_delimiter(), $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
	foreach ( $matches as $match ) {
		$start = $match[0][1];
		$end   = $start + strlen( $match[0][0] );
		if ( '' === $match[1][0] ) {
			$open[] = array( $start, $end, ( '' === $match[2][0] ? 'core/' : $match[2][0] ) . $match[3][0] );
			if ( empty( $match[5][0] ) ) {
				continue;
			}
		}
		$block = array_pop( $open );
		$inner = substr( $text, $block[1], $start - $block[1] );
		if ( isset( $names[ $block[2] ] ) || ( 'core/shortcode' === $block[2] && qtrad_readable_is_once_shortcode( trim( $inner ) ) ) ) {
			while ( $ranges && $ranges[ count( $ranges ) - 1 ][0] > $block[0] ) {
				array_pop( $ranges );
			}
			$ranges[] = array( $block[0], $end, substr( $text, $block[0], $end - $block[0] ) );
		}
	}
	return $ranges;
}

function qtrad_readable_is_once_shortcode( $text ) {
	$names = qtrad_readable_once_shortcodes();
	return '' !== $text && $names && '[' === $text[0] && '' === trim( preg_replace( '/' . get_shortcode_regex( $names ) . '/', '', $text ) );
}

/** The pattern of WordPress's block parser: closing, namespace, name, attributes, without content. */
function qtrad_readable_delimiter() {
	return '~<!--\s+(/)?wp:([a-z][a-z0-9_-]*/)?([a-z][a-z0-9_-]*)\s+({(?:(?:[^}]+|}+(?=})|(?!}\s+/?-->).)*+)?}\s+)?(/)?-->~s';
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
	$count = preg_match_all( qtrad_readable_delimiter(), $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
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
			if ( ( 0 === $start || "\n" === $html[ $start - 1 ] ) && ( strlen( $html ) === $end || "\n" === $html[ $end - 1 ] ) && qtrad_readable_is_once_shortcode( trim( $match[1][0] ) ) ) {
				array_push( $cuts, $start, $end );
			}
		}
	}
	return $cuts;
}
