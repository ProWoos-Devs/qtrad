<?php
/**
 * Complianz, the cookie consent plugin. Its own qTranslate integration loads
 * only next to qTranslate-X and qTranslate-XT, so the texts of its banner,
 * its documents and its blocked content are translated here. Its links to the
 * policy pages follow the language of the page, and the visitor's choice
 * counts for all languages of the site.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function qtrad_register_complianz_hooks() {
	add_filter( 'cmplz_cookiebanner_settings', 'qtrad_cmplz_translate' );
	add_filter( 'cmplz_cookiebanner_settings_front_end', 'qtrad_cmplz_front_end_settings', 5 );
	add_filter( 'wpml_translate_single_string', 'qtrad_cmplz_translate_string', 10, 2 );
	add_filter( 'cmplz_cookie_path', 'qtrad_cmplz_cookie_path', 5 );
	// Inside qtrad_rest_language_context(), which reads the lang argument and restores the language afterwards.
	add_filter( 'rest_request_before_callbacks', 'qtrad_cmplz_rest_begin', 11, 3 );
	add_filter( 'rest_request_after_callbacks', 'qtrad_cmplz_rest_end', 9, 3 );
	add_action( 'wp_enqueue_scripts', 'qtrad_cmplz_forget_language_cookies', PHP_INT_MAX );
	if ( qtrad_translates_values() && ! qtrad_option_is_raw( 'cmplz_options' ) ) {
		// In place of the general ones, in case the option is also listed in the settings.
		remove_filter( 'option_cmplz_options', 'qtrad_translate_option', 5 );
		remove_filter( 'pre_update_option_cmplz_options', 'qtrad_filter_update_option', 5 );
		add_filter( 'option_cmplz_options', 'qtrad_cmplz_read_options', 5 );
		add_filter( 'pre_update_option_cmplz_options', 'qtrad_cmplz_update_options', 5 );
	}
}

/** Visitors read translated texts; Complianz's settings screens edit what is stored. */
function qtrad_cmplz_is_public() {
	return qtrad_translates_values() || ( ! empty( $GLOBALS['qtrad_cmplz_rest'] ) && end( $GLOBALS['qtrad_cmplz_rest'] ) );
}

/** Without the language name in front of a missing translation: button texts and addresses are among the values. */
function qtrad_cmplz_translate( $value ) {
	return qtrad_cmplz_is_public() ? qtrad_translate_deep( $value, false ) : $value;
}

function qtrad_cmplz_read_options( $value ) {
	return empty( $GLOBALS['qtrad_raw_options'] ) ? qtrad_translate_deep( $value, false ) : $value;
}

/** What a visitor's page reads translated and writes back keeps its other languages. */
function qtrad_cmplz_update_options( $value ) {
	return qtrad_restore_raw( $value, qtrad_raw_option( 'cmplz_options' ), false );
}

/** Complianz offers each of its texts to WPML's filter, whether WPML is active or not. */
function qtrad_cmplz_translate_string( $value, $domain = '' ) {
	return 'complianz' === $domain ? qtrad_cmplz_translate( $value ) : $value;
}

/**
 * Complianz keeps the policy links for ten minutes per site locale, which is
 * the same in every language, so they are read again for this one. The locale
 * goes with its later requests from the page.
 */
function qtrad_cmplz_front_end_settings( $settings ) {
	if ( ! is_array( $settings ) || ! qtrad_translates_values() ) {
		return $settings;
	}
	if ( isset( $settings['page_links'] ) && class_exists( 'COMPLIANZ' ) && isset( COMPLIANZ::$document ) && is_callable( array( COMPLIANZ::$document, 'get_page_links' ) ) ) {
		$settings['page_links'] = COMPLIANZ::$document->get_page_links();
	}
	if ( isset( $settings['locale'] ) ) {
		$settings['locale'] = 'lang=' . rawurlencode( qtrad_current_language() ) . '&locale=' . rawurlencode( determine_locale() );
	}
	return $settings;
}

/**
 * Two parts of a page come from the REST API once it is open: the checkboxes
 * on the cookie policy page, asked for with the locale above, and content that
 * waited for consent, asked for without a language.
 */
function qtrad_cmplz_rest_begin( $response, $handler, $request ) {
	// One entry per request, since rendered content can make REST requests of its own.
	$public = $request instanceof WP_REST_Request && preg_match( '#^/complianz/v1/(?:manage_consent_html|consent-area/.+?)/?$#D', $request->get_route() );
	$GLOBALS['qtrad_cmplz_rest'][] = $public;
	if ( ! $public ) {
		return $response;
	}
	$lang = $request->get_param( 'lang' );
	if ( ! is_string( $lang ) || ! qtrad_is_enabled( $lang ) ) {
		$referer = wp_get_raw_referer();
		$parts   = $referer ? qtrad_parse_local_url( $referer ) : false;
		$lang    = qtrad_referring_page_language( $parts && qtrad_is_local_url( $parts ) ? $parts : false );
		if ( '' !== $lang ) {
			qtrad_set_language( $lang );
		}
	}
	if ( qtrad_cmplz_translated_area( $request ) ) {
		// Complianz's own result is replaced below, so its shortcodes do not run, or they would run twice.
		add_filter( 'pre_do_shortcode_tag', '__return_empty_string', PHP_INT_MAX );
	}
	return $response;
}

function qtrad_cmplz_rest_end( $response, $handler, $request ) {
	$public = ! empty( $GLOBALS['qtrad_cmplz_rest'] ) && end( $GLOBALS['qtrad_cmplz_rest'] );
	$post   = $public ? qtrad_cmplz_translated_area( $request ) : null;
	if ( $post ) {
		remove_filter( 'pre_do_shortcode_tag', '__return_empty_string', PHP_INT_MAX );
	}
	if ( $public && ! is_wp_error( $response ) ) {
		$result = $response instanceof WP_REST_Response ? $response->get_data() : $response;
		if ( is_string( $result ) ) {
			if ( $post ) {
				$block_id = sanitize_title( $request->get_param( 'block_id' ) );
				$result   = qtrad_cmplz_consented_content( qtrad_translate_deep( $post->post_content, false ), $block_id );
				if ( null === $result ) {
					// Only in the text of another language.
					$result = (string) qtrad_cmplz_consented_content( $post->post_content, $block_id );
				}
				$result = do_shortcode( qtrad_translate_deep( $result, false ) );
			}
			$result = qtrad_translate_deep( $result, false );
			if ( $response instanceof WP_REST_Response ) {
				$response->set_data( $result );
			} else {
				$response = $result;
			}
		}
	}
	if ( ! empty( $GLOBALS['qtrad_cmplz_rest'] ) ) {
		array_pop( $GLOBALS['qtrad_cmplz_rest'] );
	}
	return $response;
}

/** The post a request for consented content is about, when it has more than one language. */
function qtrad_cmplz_translated_area( $request ) {
	$post = false === strpos( $request->get_route(), '/consent-area/' ) ? null : get_post( (int) $request->get_param( 'post_id' ) );
	return $post && qtrad_has_lang_tags( $post->post_content ) ? $post : null;
}

/**
 * Complianz looks for a consent area in the stored content and takes the first
 * with the ID, which is the first language's when translations share IDs. This
 * looks the same way in the text it is given. Complianz has checked by then
 * that the visitor may read the post.
 *
 * @param string $content  Post content.
 * @param string $block_id ID of the consent area.
 * @return string|null Null when the content has no such area.
 */
function qtrad_cmplz_consented_content( $content, $block_id ) {
	if ( has_block( 'complianz/consent-area', $content ) ) {
		$queue = parse_blocks( $content );
		while ( $queue ) {
			$block = array_shift( $queue );
			if ( 'complianz/consent-area' === $block['blockName'] && isset( $block['attrs']['blockId'] ) && $block_id === $block['attrs']['blockId'] ) {
				return isset( $block['attrs']['consentedContent'] ) ? (string) $block['attrs']['consentedContent'] : '';
			}
			$queue = array_merge( $queue, $block['innerBlocks'] );
		}
		return null;
	}
	$id = 'default' === $block_id ? '' : '[^\]]*?id=["\']' . preg_quote( $block_id, '/' ) . '["\']';
	return preg_match( '/\[cmplz-consent-area' . $id . '[^\]]*\](.*?)\[\/cmplz-consent-area\]/is', $content, $match ) ? $match[1] : null;
}

/** Path of the site without a language, so that a choice made under /de/ also counts under /es/. */
function qtrad_cmplz_cookie_path( $path ) {
	return '/' === $path ? $path : trailingslashit( qtrad_home_parts()['path'] );
}

/**
 * Choices stored under a language path before 1.14.9 would hide a newer one
 * from the browser. They are removed when a visitor opens a page in that
 * language. Nothing tells which choice is newer, so a denial among them is
 * kept, for the whole site, and a consent is not: without another choice the
 * visitor is asked again. Cookies of other sites on the same host are visible
 * too; only what was stored under the language path counts.
 */
function qtrad_cmplz_forget_language_cookies() {
	if ( QTRAD_URL_PATH !== (int) qtrad_config( 'url_mode' ) || ! wp_script_is( 'cmplz-cookiebanner', 'enqueued' ) ) {
		return;
	}
	$path = trailingslashit( qtrad_home_parts()['path'] ) . qtrad_current_language() . '/';
	// A site may still set the language path itself, with Complianz's filter.
	$current = class_exists( 'COMPLIANZ' ) && isset( COMPLIANZ::$banner_loader ) && is_callable( array( COMPLIANZ::$banner_loader, 'get_cookie_path' ) ) ? COMPLIANZ::$banner_loader->get_cookie_path() : $path;
	if ( $current === $path ) {
		return;
	}
	// After the script tag, not before: Complianz adds "defer" to a tag that comes first.
	wp_add_inline_script(
		'cmplz-cookiebanner',
		'(function(old,root){' .
		'var set=window.complianz||{},prefix=set.prefix||"cmplz_",gone=[],denied=false,services=null;' .
		'function all(){return document.cookie.split(";").map(function(c){return c.trim();}).filter(function(c){return 0===c.indexOf("cmplz_");});}' .
		'function name(c){return c.slice(0,c.indexOf("="));}' .
		'function parse(v){try{return JSON.parse(v)||{};}catch(e){return {};}}' .
		'function store(n,v){var d=String(set.cookie_domain||"");document.cookie=n+"="+v+";SameSite=Lax"+("https:"===location.protocol?";secure":"")' .
		'+";expires="+new Date(Date.now()+864e5*(Number(set.cookie_expiry)||365)).toUTCString()' .
		'+(1===Number(set.set_cookies_on_root)&&d.length>3&&d.indexOf("localhost")<0?";domain="+d:"")+";path="+root;}' .
		'var before=all();if(!before.length){return;}' .
		'before.forEach(function(c){document.cookie=name(c)+"=;expires=Thu, 01 Jan 1970 00:00:00 GMT;path="+old;});' .
		'var left=all(),rest=left.slice();' .
		'before.forEach(function(c){var i=rest.indexOf(c);if(i<0){gone.push(c);}else{rest.splice(i,1);}});' .
		'gone.forEach(function(c){var n=name(c),v=c.slice(n.length+1);' .
		'if("deny"===v){denied=true;store(n,v);}if(prefix+"consented_services"===n){services=parse(v);}});' .
		// A single service stays allowed only if it was in both places; one denied in either stays denied.
		'if(services||denied){services=services||{};var n=prefix+"consented_services",now={},next={},k;' .
		'left.some(function(c){if(name(c)===n){now=parse(c.slice(n.length+1));return true;}});' .
		'for(k in now){if(false===now[k]||true===services[k]){next[k]=now[k];}}' .
		'for(k in services){if(false===services[k]){next[k]=false;}}' .
		'if(JSON.stringify(now)!==JSON.stringify(next)){store(n,JSON.stringify(next));}}' .
		'})(' . wp_json_encode( $path ) . ',' . wp_json_encode( $current ) . ');',
		'after'
	);
}
