<?php
/** Language routing only transforms recognized site origins and content URLs. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function qtrad_home_parts() {
	$parts = wp_parse_url( (string) get_option( 'home' ) );
	$parts = is_array( $parts ) ? $parts : array();
	return array( 'scheme' => isset( $parts['scheme'] ) ? $parts['scheme'] : ( is_ssl() ? 'https' : 'http' ),
		'host' => isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '',
		'port' => isset( $parts['port'] ) ? (int) $parts['port'] : 0,
		'path' => isset( $parts['path'] ) ? untrailingslashit( $parts['path'] ) : '' );
}

function qtrad_relative_path( $path ) {
	$home = qtrad_home_parts();
	$path = '/' . ltrim( (string) $path, '/' );
	$base = $home['path'];
	if ( $base !== '' && ( $path === $base || strpos( $path, $base . '/' ) === 0 ) ) {
		return $path === $base ? '/' : substr( $path, strlen( $base ) );
	}
	return $path;
}

function qtrad_strip_path_language( $path ) {
	if ( preg_match( '#^/([a-z]{2,3})(/|$)#i', $path, $match ) && qtrad_is_enabled( strtolower( $match[1] ) ) ) {
		return substr( $path, strlen( $match[1] ) + 1 ) ?: '/';
	}
	return $path;
}

/**
 * Servers that pass the path in PATH_INFO (PHP's built-in server, some
 * PHP-FPM setups, /index.php/ permalinks) make core prefer it over
 * REQUEST_URI, so the language segment is removed there as well.
 */
function qtrad_strip_path_info_language() {
	if ( empty( $_SERVER['PATH_INFO'] ) || ! is_string( $_SERVER['PATH_INFO'] ) ) {
		return;
	}
	$info = sanitize_text_field( wp_unslash( $_SERVER['PATH_INFO'] ) );
	$stripped = qtrad_strip_path_language( $info );
	if ( $stripped === $info ) {
		return;
	}
	if ( isset( $_SERVER['PHP_SELF'] ) && is_string( $_SERVER['PHP_SELF'] ) ) {
		$self = sanitize_text_field( wp_unslash( $_SERVER['PHP_SELF'] ) );
		if ( substr( $self, -strlen( $info ) ) === $info ) {
			$_SERVER['PHP_SELF'] = wp_slash( substr( $self, 0, -strlen( $info ) ) . $stripped );
		}
	}
	$_SERVER['PATH_INFO'] = wp_slash( $stripped );
}

function qtrad_is_neutral_path( $path ) {
	$path = qtrad_strip_path_language( qtrad_relative_path( $path ) );
	if ( preg_match( '#^/(?:oauth|feed)(?:/|$)|/(?:feed|rss2?|atom|rdf)/?$|^/(?:[a-z0-9_-]*sitemap[a-z0-9_-]*\.(?:xml|xsl)|robots\.txt|favicon\.ico)$|\.(?:css|js|png|gif|jpe?g|svg|webp|tiff?|ico|woff2?|pdf|zip|rar|7z|swf|mpe?g|divx|avi|mp3|mp4|apk)$#i', $path ) ) {
		return true;
	}
	foreach ( array_merge( qtrad_core_paths(), qtrad_login_admin_paths() ) as $neutral ) {
		if ( $path === $neutral || strpos( $path, $neutral . '/' ) === 0 ) {
			return true;
		}
	}
	return qtrad_is_core_script( $path );
}

/**
 * Admin, content, plugin, includes and REST paths as WordPress reports them,
 * so moved directories and WordPress in a subdirectory are covered.
 */
function qtrad_core_paths( $reset = false ) {
	static $paths = array(), $key = null, $busy = false;
	if ( $reset ) {
		$paths = array();
		$key = null;
		return array();
	}
	// The REST prefix is part of the key because themes may filter it after plugins_loaded.
	$current = get_option( 'home' ) . '|' . get_option( 'siteurl' ) . '|' . rest_get_url_prefix();
	if ( $key === $current ) {
		return $paths;
	}
	// URL filters run from here may call home_url(), which asks for these paths again.
	if ( $busy ) {
		return array();
	}
	$busy = true;
	// REST is served under the home URL, as get_rest_url() builds it.
	$found = array( '/' . rest_get_url_prefix(), '/index.php/' . rest_get_url_prefix() );
	// URL => directory on disk; the directory is used when the URL is on another host.
	$urls = array(
		array( admin_url(), '' ),
		array( content_url(), WP_CONTENT_DIR ),
		array( plugins_url(), WP_PLUGIN_DIR ),
		array( includes_url(), '' ),
	);
	if ( defined( 'WPMU_PLUGIN_URL' ) && defined( 'WPMU_PLUGIN_DIR' ) ) {
		$urls[] = array( WPMU_PLUGIN_URL, WPMU_PLUGIN_DIR );
	}
	$hosts = array( qtrad_home_parts()['host'], strtolower( (string) wp_parse_url( site_url(), PHP_URL_HOST ) ) );
	$root  = wp_normalize_path( untrailingslashit( ABSPATH ) );
	$site  = untrailingslashit( (string) wp_parse_url( site_url( '/' ), PHP_URL_PATH ) );
	foreach ( $urls as $entry ) {
		list( $url, $dir ) = $entry;
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( $host === '' || in_array( $host, $hosts, true ) ) {
			$found[] = (string) wp_parse_url( $url, PHP_URL_PATH );
			continue;
		}
		// Served from a CDN: the origin still answers the same directory on this site.
		$dir = wp_normalize_path( untrailingslashit( (string) $dir ) );
		if ( $dir !== '' && strpos( $dir, $root . '/' ) === 0 ) {
			$found[] = $site . substr( $dir, strlen( $root ) );
		}
	}
	$paths = array();
	foreach ( $found as $path ) {
		$path = untrailingslashit( qtrad_strip_path_language( qtrad_relative_path( $path ) ) );
		if ( $path !== '' && $path !== '/' ) {
			$paths[] = $path;
		}
	}
	// With WordPress in a subdirectory, core redirects the admin path typed at the home root (wp_redirect_admin_locations()).
	$base  = qtrad_site_relative_path();
	$admin = untrailingslashit( qtrad_relative_path( (string) wp_parse_url( admin_url(), PHP_URL_PATH ) ) );
	if ( $base !== '' && strpos( $admin, $base . '/' ) === 0 ) {
		$paths[] = substr( $admin, strlen( $base ) );
	}
	$paths = array_values( array_unique( $paths ) );
	$key = $current;
	$busy = false;
	return $paths;
}

/** Path of the WordPress directory relative to the home path, '' when they match. Cached per home and site URL. */
function qtrad_site_relative_path( $reset = false ) {
	static $path = '', $key = null, $busy = false;
	if ( $reset ) {
		$key = null;
		return '';
	}
	$current = get_option( 'home' ) . '|' . get_option( 'siteurl' );
	if ( $key === $current ) {
		return $path;
	}
	if ( $busy ) {
		return '';
	}
	$busy = true;
	$found = untrailingslashit( qtrad_relative_path( (string) wp_parse_url( site_url( '/' ), PHP_URL_PATH ) ) );
	$path = $found === '/' ? '' : $found;
	$key = $current;
	$busy = false;
	return $path;
}

/**
 * A PHP file of WordPress's own directory, such as the login, cron or comment
 * endpoints, but not the front controller. With WordPress in a subdirectory the
 * same name at the home root counts too, as core redirects the login page from there.
 */
function qtrad_is_core_script( $path ) {
	if ( ! preg_match( '/\.php$/i', $path ) ) {
		return false;
	}
	$base = qtrad_site_relative_path();
	$file = $base !== '' && strpos( $path, $base . '/' ) === 0 ? substr( $path, strlen( $base ) + 1 ) : substr( $path, 1 );
	if ( ! preg_match( '/^[a-z0-9_.-]+\.php$/i', $file ) || 'index.php' === strtolower( $file ) ) {
		return false;
	}
	return is_file( ABSPATH . $file );
}

/**
 * Admin and login paths as WordPress reports them, which covers plugins that
 * move the login page. Available after init, once those plugins have loaded.
 */
function qtrad_login_admin_paths( $reset = false ) {
	static $paths = null, $busy = false;
	if ( $reset ) {
		$paths = null;
		return array();
	}
	if ( $paths !== null ) {
		return $paths;
	}
	if ( $busy || ! did_action( 'init' ) ) {
		return array();
	}
	$busy = true;
	$found = array();
	foreach ( array( wp_login_url(), admin_url() ) as $url ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$path = untrailingslashit( qtrad_strip_path_language( qtrad_relative_path( $path ) ) );
		if ( $path !== '' && $path !== '/' ) {
			$found[] = $path;
		}
	}
	$busy = false;
	$paths = array_values( array_unique( $found ) );
	return $paths;
}

/** Requests from scripts (XMLHttpRequest, GraphQL) get no redirect and no language cookie. */
function qtrad_is_api_request() {
	foreach ( array( 'HTTP_X_REQUESTED_WITH', 'HTTP_REQUESTED_WITH' ) as $header ) {
		if ( isset( $_SERVER[ $header ] ) && is_string( $_SERVER[ $header ] ) && 'xmlhttprequest' === strtolower( sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) ) ) ) {
			return true;
		}
	}
	return function_exists( 'is_graphql_http_request' ) && is_graphql_http_request();
}

/** Request URI as received, unslashed and stripped of characters a URL cannot contain. */
function qtrad_request_uri() {
	return isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
}

function qtrad_request_host() {
	return isset( $_SERVER['HTTP_HOST'] ) && is_string( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
}

/** Hosts qTrad itself may redirect to: the home host plus configured language origins. */
function qtrad_allowed_redirect_hosts( $hosts ) {
	foreach ( qtrad_allowed_origins() as $origin ) {
		$hosts[] = $origin['host'];
	}
	return array_unique( $hosts );
}

function qtrad_is_rest_request() {
	if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) { return true; }
	if ( isset( $_GET['rest_route'] ) ) { return true; } // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request routing.
	$uri = qtrad_request_uri();
	$path = qtrad_strip_path_language( qtrad_relative_path( (string) wp_parse_url( $uri, PHP_URL_PATH ) ) );
	$prefix = rest_get_url_prefix();
	return (bool) preg_match( '#^/(?:index\.php/)?' . preg_quote( $prefix, '#' ) . '(?:/|$)#', $path );
}

function qtrad_browser_language() {
	$header = isset( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) && is_string( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ) : '';
	$ranked = array();
	foreach ( explode( ',', $header ) as $i => $entry ) {
		if ( ! preg_match( '/^\s*([a-z]{2,8}(?:-[a-z0-9]{1,8})*)\s*(?:;\s*q=(0(?:\.[0-9]{1,3})?|1(?:\.0{1,3})?))?\s*$/iD', $entry, $match ) ) { continue; }
		$q = isset( $match[2] ) ? (float) $match[2] : 1;
		if ( $q > 0 ) { $ranked[] = array( 'tag' => strtolower( $match[1] ), 'q' => $q, 'i' => $i ); }
	}
	usort( $ranked, function ( $a, $b ) { return $a['q'] === $b['q'] ? $a['i'] - $b['i'] : ( $a['q'] < $b['q'] ? 1 : -1 ); } );
	$locales = qtrad_config( 'locale' );
	foreach ( $ranked as $row ) {
		foreach ( qtrad_enabled_languages() as $code ) {
			if ( isset( $locales[ $code ] ) && strtolower( str_replace( '_', '-', $locales[ $code ] ) ) === $row['tag'] ) { return $code; }
		}
		$code = explode( '-', $row['tag'] )[0];
		if ( qtrad_is_enabled( $code ) ) { return $code; }
	}
	return '';
}

function qtrad_cookie_front() {
	$lang = isset( $_COOKIE['qtrans_front_language'] ) && is_string( $_COOKIE['qtrans_front_language'] ) ? strtolower( sanitize_key( wp_unslash( $_COOKIE['qtrans_front_language'] ) ) ) : '';
	return qtrad_is_enabled( $lang ) ? $lang : '';
}

function qtrad_set_front_cookie( $lang ) {
	if ( headers_sent() || wp_doing_ajax() || wp_doing_cron() || qtrad_is_rest_request() || qtrad_is_api_request() || qtrad_cookie_front() === $lang ) { return; }
	$path = defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/';
	setcookie( 'qtrans_front_language', $lang, array( 'expires' => time() + YEAR_IN_SECONDS, 'path' => $path, 'domain' => COOKIE_DOMAIN, 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
	$_COOKIE['qtrans_front_language'] = $lang;
}

function qtrad_assemble_url( $parts ) {
	$url = $parts['scheme'] . '://' . $parts['host'];
	$port = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
	if ( $port && ! ( ( $parts['scheme'] === 'http' && $port === 80 ) || ( $parts['scheme'] === 'https' && $port === 443 ) ) ) { $url .= ':' . $port; }
	$url .= isset( $parts['path'] ) && $parts['path'] !== '' ? $parts['path'] : '/';
	if ( isset( $parts['query'] ) && $parts['query'] !== '' ) { $url .= '?' . $parts['query']; }
	if ( isset( $parts['fragment'] ) && $parts['fragment'] !== '' ) { $url .= '#' . $parts['fragment']; }
	return $url;
}

function qtrad_domain_parts( $domain ) {
	if ( ! is_string( $domain ) ) { return false; }
	$parts = wp_parse_url( 'http://' . trim( $domain ) );
	if ( ! is_array( $parts ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['path'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) { return false; }
	if ( ! preg_match( '/^(?:[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?|\[[a-f0-9:]+\])$/iD', $parts['host'] ) || ( isset( $parts['port'] ) && ( $parts['port'] < 1 || $parts['port'] > 65535 ) ) ) { return false; }
	return array( 'host' => strtolower( $parts['host'] ), 'port' => isset( $parts['port'] ) ? (int) $parts['port'] : 0 );
}

function qtrad_allowed_origins() {
	$home = qtrad_home_parts();
	$origins = array( $home );
	if ( (int) qtrad_config( 'url_mode' ) === QTRAD_URL_DOMAIN ) {
		foreach ( qtrad_enabled_languages() as $lang ) { $origin = $home; $origin['host'] = $lang . '.' . $home['host']; $origins[] = $origin; }
	}
	if ( (int) qtrad_config( 'url_mode' ) === QTRAD_URL_DOMAINS ) {
		foreach ( (array) qtrad_config( 'domains' ) as $domain ) {
			$origin = qtrad_domain_parts( $domain );
			if ( $origin ) { $origin['scheme'] = $home['scheme']; $origins[] = $origin; }
		}
	}
	return $origins;
}

function qtrad_effective_port( $parts ) {
	return ! empty( $parts['port'] ) ? (int) $parts['port'] : ( isset( $parts['scheme'] ) && $parts['scheme'] === 'https' ? 443 : 80 );
}

function qtrad_is_local_url( $parts ) {
	if ( ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) { return false; }
	$home = qtrad_home_parts();
	if ( $home['path'] !== '' && $parts['path'] !== $home['path'] && strpos( $parts['path'], $home['path'] . '/' ) !== 0 ) { return false; }
	foreach ( qtrad_allowed_origins() as $origin ) {
		if ( strcasecmp( $parts['host'], $origin['host'] ) === 0 && qtrad_effective_port( $parts ) === qtrad_effective_port( $origin ) ) { return true; }
	}
	return false;
}

function qtrad_parse_local_url( $url ) {
	$home = qtrad_home_parts();
	if ( $url === '' ) {
		$uri = isset( $GLOBALS['qtrad_original_uri'] ) ? $GLOBALS['qtrad_original_uri'] : qtrad_request_uri();
		$parts = wp_parse_url( $uri );
		// Host input is accepted only if it is a configured origin.
		$incoming = qtrad_request_host() !== '' ? qtrad_domain_parts( qtrad_request_host() ) : false;
		if ( $incoming ) {
			$incoming['scheme'] = is_ssl() ? 'https' : 'http';
			foreach ( qtrad_allowed_origins() as $origin ) {
				if ( $incoming['host'] === $origin['host'] && qtrad_effective_port( $incoming ) === qtrad_effective_port( $origin ) ) { $home['host'] = $origin['host']; $home['port'] = $origin['port']; break; }
			}
		}
		return array_merge( $home, array( 'path' => isset( $parts['path'] ) ? $parts['path'] : '/', 'query' => isset( $parts['query'] ) ? $parts['query'] : '', 'fragment' => '' ) );
	}
	$parts = wp_parse_url( $url );
	if ( ! is_array( $parts ) ) { return false; }
	$absolute = isset( $parts['host'] );
	$path = isset( $parts['path'] ) ? $parts['path'] : '/';
	if ( ! $absolute && $path !== '/' && substr( $path, 0, 1 ) !== '/' ) {
		$current = qtrad_parse_local_url( '' );
		$path = trailingslashit( dirname( $current['path'] ) ) . $path;
	}
	return array( 'scheme' => isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : $home['scheme'],
		'host' => $absolute ? strtolower( $parts['host'] ) : $home['host'],
		'port' => isset( $parts['port'] ) ? (int) $parts['port'] : ( $absolute ? 0 : $home['port'] ),
		'path' => $path, 'query' => isset( $parts['query'] ) ? $parts['query'] : '', 'fragment' => isset( $parts['fragment'] ) ? $parts['fragment'] : '' );
}

/** Remove only lang, preserving duplicate keys and unrelated encoded bytes. */
function qtrad_strip_query_lang( $query ) {
	$parts = explode( '&', str_replace( '&amp;', '&', $query ) );
	return implode( '&', array_filter( $parts, function ( $part ) { return rawurldecode( explode( '=', $part, 2 )[0] ) !== 'lang'; } ) );
}

/**
 * WordPress adds page numbers, feeds and the closing slash to the end of an
 * address that already carries the language: /page/?lang=de/2/. Move what was
 * added to its place and the language to the end, where qtrad_url_for_language()
 * puts it: /page/2/?lang=de. Other addresses come back unchanged.
 */
function qtrad_repair_query_url( $url ) {
	if ( ! is_string( $url ) || false === strpos( $url, 'lang=' ) ) {
		return $url;
	}
	// paginate_links() marks the number with %#%, and turns an escaped ampersand of its base into a fragment.
	$plain = str_replace( array( '%#%', '&#038;', '#038;', '&amp;' ), array( '__qtrad_number__', '&', '&', '&' ), $url );
	if ( ! preg_match( '~^([^?#]*)\?((?:[^#]*?&)?)lang=([a-z]{2,3})(?=[/?&]|%2F)([^&#]*)([^#]*)(#.*)?$~is', $plain, $match ) || ! qtrad_is_enabled( strtolower( $match[3] ) ) ) {
		return $url;
	}
	$parts = qtrad_parse_local_url( $match[1] );
	if ( ! $parts || ! qtrad_is_local_url( $parts ) ) {
		return $url;
	}
	// add_query_arg() has encoded what was added before it ran: a path and at most one argument.
	$encoded = 0 === stripos( $match[4], '%2F' );
	$added   = explode( '?', $encoded ? urldecode( $match[4] ) : $match[4], 2 );
	if ( $encoded ) {
		$added[0] = str_replace( '%2F', '/', rawurlencode( $added[0] ) );
		if ( isset( $added[1] ) ) {
			$added[1] = implode( '=', array_map( 'urlencode', explode( '=', $added[1], 2 ) ) );
		}
	}
	$path  = '' !== $added[0] ? rtrim( $match[1], '/' ) . '/' . ltrim( $added[0], '/' ) : $match[1];
	$query = array_filter( array( trim( $match[2], '&' ), isset( $added[1] ) ? $added[1] : '', qtrad_strip_query_lang( trim( $match[5], '&' ) ), 'lang=' . $match[3] ), 'strlen' );
	return str_replace( '__qtrad_number__', '%#%', $path . '?' . implode( '&', $query ) . ( isset( $match[6] ) ? $match[6] : '' ) );
}

/**
 * On a site in a subdirectory get_pagenum_link() looks for /blog/de/ in the
 * request, where the language is already removed, and adds /blog/ again.
 */
function qtrad_repair_pagenum_link( $url ) {
	$home = qtrad_home_parts()['path'];
	if ( ! is_string( $url ) || '' === $home || QTRAD_URL_PATH !== (int) qtrad_config( 'url_mode' ) ) {
		return $url;
	}
	$doubled = $home . '/' . qtrad_current_language() . $home . '/';
	$parts   = qtrad_parse_local_url( $url );
	if ( ! $parts || ! qtrad_is_local_url( $parts ) || 0 !== strpos( $parts['path'] . '/', $doubled ) ) {
		return $url;
	}
	$parts['path'] = $home . '/' . qtrad_current_language() . '/' . (string) substr( $parts['path'], strlen( $doubled ) );
	return qtrad_assemble_url( $parts );
}

/** The same for the links between the pages of a post, which WordPress filters as HTML. */
function qtrad_repair_query_link( $html ) {
	if ( ! is_string( $html ) || false === strpos( $html, 'lang=' ) ) {
		return $html;
	}
	return preg_replace_callback(
		'~(\shref=")([^"]*)(")~i',
		function ( $match ) {
			$url   = wp_specialchars_decode( str_replace( '&#038;', '&', $match[2] ) );
			$fixed = qtrad_repair_query_url( $url );
			return $fixed === $url ? $match[0] : $match[1] . esc_url( $fixed ) . $match[3];
		},
		$html
	);
}

/**
 * Path URLs need the web server to rewrite. Plain permalinks and /index.php/
 * permalinks (the same test as WP_Rewrite::using_index_permalinks()) work
 * without it, so those sites get query URLs.
 */
function qtrad_path_urls_served() {
	$structure = (string) get_option( 'permalink_structure', '' );
	return $structure !== '' && ! preg_match( '#^/*index\.php#', $structure );
}

function qtrad_url_for_language( $url, $lang, $show_language ) {
	$parts = qtrad_parse_local_url( $url );
	if ( ! $parts || ! qtrad_is_local_url( $parts ) ) { return $url; }
	$home = qtrad_home_parts();
	$mode = (int) qtrad_config( 'url_mode' );
	if ( $mode === QTRAD_URL_PATH && ! qtrad_path_urls_served() ) { $mode = QTRAD_URL_QUERY; }
	$parts['query'] = qtrad_strip_query_lang( $parts['query'] );
	$rel = qtrad_strip_path_language( qtrad_relative_path( $parts['path'] ) );
	$parts['path'] = $home['path'] . $rel;
	$parts['host'] = $home['host'];
	$parts['port'] = $home['port'];
	if ( $mode === QTRAD_URL_DOMAINS ) {
		$domains = (array) qtrad_config( 'domains' );
		$domain = isset( $domains[ $lang ] ) ? qtrad_domain_parts( $domains[ $lang ] ) : false;
		if ( $domain ) { $parts['host'] = $domain['host']; $parts['port'] = $domain['port']; }
		elseif ( $lang !== qtrad_default_language() || $show_language ) { $parts['query'] .= ( $parts['query'] !== '' ? '&' : '' ) . 'lang=' . rawurlencode( $lang ); }
	} elseif ( $show_language ) {
		if ( $mode === QTRAD_URL_PATH ) { $parts['path'] = $home['path'] . '/' . $lang . $rel; }
		elseif ( $mode === QTRAD_URL_DOMAIN ) { $parts['host'] = $lang . '.' . $home['host']; }
		else { $parts['query'] .= ( $parts['query'] !== '' ? '&' : '' ) . 'lang=' . rawurlencode( $lang ); }
	}
	return qtrad_assemble_url( $parts );
}

function qtrad_convert_url( $url = '', $lang = '', $forceadmin = false, $show_default = null ) {
	if ( is_string( $url ) && preg_match( '~^(?:https?:)?//[^/]*@~i', $url ) ) { return $url; }
	if ( is_admin() && ! $forceadmin && ! qtrad_is_front_ajax() ) { return $url; }
	if ( ! is_string( $url ) ) { return ''; }
	if ( $url !== '' && ( $url[0] === '#' || $url[0] === '?' || preg_match( '/^(?!https?:)[a-z][a-z0-9+.-]*:/i', $url ) ) ) { return $url; }
	$lang = $lang === '' ? qtrad_current_language() : strtolower( $lang );
	if ( ! qtrad_is_enabled( $lang ) ) { return ''; }
	if ( $url === '' ) {
		// The current page may have another slug in the target language.
		$url = qtrad_slugs_current_url( $lang );
	}
	$parts = qtrad_parse_local_url( $url );
	if ( ! $parts || ! qtrad_is_local_url( $parts ) || qtrad_is_neutral_path( $parts['path'] ) ) { return $url !== '' ? $url : ( $parts ? qtrad_assemble_url( $parts ) : '' ); }
	$show = ! qtrad_config( 'hide_default_language' ) || $lang !== qtrad_default_language() || $show_default === true;
	return qtrad_url_for_language( $url, $lang, $show );
}

function qtrad_normalize_request() {
	if ( is_admin() ) { qtrad_set_language( qtrad_default_language() ); return; }
	if ( wp_doing_ajax() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) { qtrad_set_language( qtrad_default_language() ); return; }
	// A script that loads WordPress without an HTTP request (a command-line script, a sandbox
	// such as WordPress Playground) has no address or host to send to a language; never redirect it.
	if ( ! isset( $_SERVER['REQUEST_URI'] ) || '' === $_SERVER['REQUEST_URI'] || '' === qtrad_request_host() ) { qtrad_set_language( qtrad_default_language() ); return; }
	$uri = qtrad_request_uri();
	$GLOBALS['qtrad_original_uri'] = $uri;
	$parts = qtrad_parse_local_url( '' );
	// Addresses such as /page/?lang=de/2/ were published by earlier versions and are still built by code that extends a permalink.
	$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	if ( in_array( $method, array( 'GET', 'HEAD' ), true ) && preg_match( '~(?:^|&)lang=([a-z]{2,3})[/?]~i', $parts['query'], $match ) && ! qtrad_is_rest_request() && ! qtrad_is_api_request() && ! qtrad_is_neutral_path( $parts['path'] ) ) {
		$requested = qtrad_assemble_url( $parts );
		$repaired  = qtrad_repair_query_url( $requested );
		if ( $repaired !== $requested ) {
			add_filter( 'allowed_redirect_hosts', 'qtrad_allowed_redirect_hosts' );
			wp_safe_redirect( qtrad_convert_url( $repaired, $match[1] ), 302, 'qTrad' );
			exit;
		}
	}
	$rel = qtrad_relative_path( $parts['path'] );
	$bare = qtrad_strip_path_language( $rel );
	$mode = (int) qtrad_config( 'url_mode' );
	$lang = '';
	$explicit = false;
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only language selection from a public URL.
	$query_lang = isset( $_GET['lang'] ) && is_string( $_GET['lang'] ) ? sanitize_key( wp_unslash( $_GET['lang'] ) ) : '';
	if ( qtrad_is_enabled( $query_lang ) ) { $lang = $query_lang; $explicit = true; }
	if ( ! $lang && $bare !== $rel && preg_match( '#^/([a-z]{2,3})(/|$)#i', $rel, $match ) ) { $lang = strtolower( $match[1] ); $explicit = true; }
	if ( ! $lang && $mode === QTRAD_URL_DOMAIN && preg_match( '/^([a-z]{2,3})\./', $parts['host'], $match ) && qtrad_is_enabled( $match[1] ) ) { $lang = $match[1]; $explicit = true; }
	if ( ! $lang && $mode === QTRAD_URL_DOMAINS ) {
		foreach ( (array) qtrad_config( 'domains' ) as $code => $domain ) {
			$origin = qtrad_domain_parts( $domain );
			if ( $origin && $origin['host'] === $parts['host'] && qtrad_effective_port( $origin + array( 'scheme' => $parts['scheme'] ) ) === qtrad_effective_port( $parts ) && qtrad_is_enabled( $code ) ) { $lang = $code; $explicit = true; break; }
		}
	}
	if ( $bare !== $rel ) {
		$_SERVER['REQUEST_URI'] = wp_slash( qtrad_home_parts()['path'] . $bare . ( $parts['query'] !== '' ? '?' . $parts['query'] : '' ) );
		qtrad_strip_path_info_language();
	}
	if ( qtrad_is_rest_request() || qtrad_is_neutral_path( $parts['path'] ) || qtrad_is_sitemap_request() ) { qtrad_set_language( qtrad_is_sitemap_request() ? qtrad_default_language() : ( $lang ?: qtrad_default_language() ) ); return; }
	$is_home = $bare === '/';
	$negotiated = false;
	if ( ! $lang && $is_home ) {
		$lang = qtrad_cookie_front();
		if ( ! $lang && qtrad_config( 'detect_browser_language' ) ) { $lang = qtrad_browser_language(); }
		$negotiated = $lang !== '';
	}
	qtrad_set_language( $lang ?: qtrad_default_language() );
	$lang = qtrad_current_language();
	if ( $explicit || $negotiated ) { qtrad_set_front_cookie( $lang ); }
	$target = qtrad_url_for_language( '', $lang, ! qtrad_config( 'hide_default_language' ) || $lang !== qtrad_default_language() );
	global $q_config; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- qTranslate's public configuration global.
	$q_config['url_info'] = array_merge( $parts, array( 'url' => $target, 'original_url' => qtrad_assemble_url( $parts ), 'wp-path' => $bare, 'language' => $lang, 'doing_front_end' => true ) );
	$current = ( is_ssl() ? 'https' : 'http' ) . '://' . qtrad_request_host() . $uri;
	if ( $is_home && ! $explicit ) {
		// The default-language 200 response is personalized too, not just redirects.
		nocache_headers();
		header( 'Vary: Accept-Language, Cookie', false );
	}
	if ( in_array( $method, array( 'GET', 'HEAD' ), true ) && $current !== $target && ! qtrad_is_api_request() ) {
		// Target host can only come from qtrad_allowed_origins() or the canonical home.
		add_filter( 'allowed_redirect_hosts', 'qtrad_allowed_redirect_hosts' );
		wp_safe_redirect( $target, 302, 'qTrad' );
		exit;
	}
	$_SERVER['REQUEST_URI'] = wp_slash( qtrad_home_parts()['path'] . $bare . ( qtrad_strip_query_lang( $parts['query'] ) !== '' ? '?' . qtrad_strip_query_lang( $parts['query'] ) : '' ) );
}

/**
 * WP::parse_request() strips the path of home_url() from the request URI.
 * Normalization already removed the language segment, so the home path must
 * stay unlocalized while core parses, or subdirectory installs 404.
 */
function qtrad_parse_request_start( $parse ) {
	if ( $parse ) {
		$GLOBALS['qtrad_parsing_request'] = true;
	}
	return $parse;
}

function qtrad_parse_request_end() {
	unset( $GLOBALS['qtrad_parsing_request'] );
}

function qtrad_filter_home_url( $url, $path = '' ) {
	if ( ( ( is_admin() || wp_doing_ajax() ) && ! qtrad_is_front_ajax() ) || wp_doing_cron() || qtrad_is_rest_request() || ! empty( $GLOBALS['qtrad_seo_neutral_url'] ) || ! empty( $GLOBALS['qtrad_parsing_request'] ) || qtrad_is_sitemap_request() ) {
		return $url;
	}
	$path = (string) $path;
	if ( $path !== '' && qtrad_is_neutral_path( '/' . ltrim( $path, '/' ) ) ) {
		return $url;
	}
	$url_path = (string) wp_parse_url( $url, PHP_URL_PATH );
	if ( qtrad_is_neutral_path( $url_path ) ) {
		return $url;
	}
	return qtrad_convert_url( $url, qtrad_current_language(), false, null );
}

function qtrad_filter_redirect_canonical( $redirect, $requested ) {
	if ( ! $redirect ) {
		return $redirect;
	}
	$redirect = qtrad_repair_query_url( $redirect );
	$parts    = qtrad_parse_local_url( $redirect );
	foreach ( $parts && ! $parts['port'] ? qtrad_allowed_origins() : array() as $origin ) {
		// Core builds the addresses of numbered pages and feeds without the port of the site.
		if ( $origin['port'] && $parts['host'] === $origin['host'] ) {
			$parts['port'] = $origin['port'];
			$redirect      = qtrad_assemble_url( $parts );
			break;
		}
	}
	$strip = function ( $url ) {
		return qtrad_url_for_language( $url, qtrad_default_language(), false );
	};
	if ( $strip( $redirect ) === $strip( $requested ) ) {
		return false;
	}
	return qtrad_convert_url( $redirect, qtrad_current_language(), false, null );
}

function qtrad_filter_language_attributes( $output ) {
	if ( is_admin() ) {
		return $output;
	}
	$lang   = qtrad_current_language();
	$locales = qtrad_config( 'locale' );
	$locale = ( is_array( $locales ) && ! empty( $locales[ $lang ] ) ) ? $locales[ $lang ] : $lang;
	$html   = str_replace( '_', '-', $locale );
	$dir    = qtrad_language_direction( $lang );
	$xml = strpos( $output, 'xml:lang=' ) !== false;
	$output = preg_replace( '/(?:^|\s+)(?:(?:xml:)?lang|dir)=(["\']).*?\1/i', '', $output );
	return trim( $output ) . ' lang="' . esc_attr( $html ) . '"' . ( $xml ? ' xml:lang="' . esc_attr( $html ) . '"' : '' ) . ' dir="' . esc_attr( $dir ) . '"';
}

function qtrad_flag_url( $lang ) {
	$flags = qtrad_config( 'flag' );
	$file  = ( is_array( $flags ) && ! empty( $flags[ $lang ] ) ) ? basename( $flags[ $lang ] ) : '';
	// Resolve predecessor PNG settings without rewriting shared options.
	$aliases = array( 'arle.png' => 'arab.svg', 'galego.png' => 'es-ga.svg', 'catalonia.png' => 'es-ct.svg', 'basque.png' => 'es-pv.svg', 'wales.png' => 'gb-wls.svg' );
	if ( isset( $aliases[ $file ] ) ) {
		$file = $aliases[ $file ];
	} elseif ( preg_match( '/^[a-z]{2}\.png$/D', $file ) && is_file( QTRAD_DIR . 'flags/' . substr( $file, 0, -4 ) . '.svg' ) ) {
		$file = substr( $file, 0, -4 ) . '.svg';
	}
	if ( $file === '' || ! file_exists( QTRAD_DIR . 'flags/' . $file ) ) {
		return '';
	}
	return plugins_url( 'flags/' . $file, QTRAD_FILE );
}

function qtrad_post_available_languages( $post ) {
	if ( ! $post ) { return array(); }
	$text = qtrad_has_lang_tags( $post->post_content ) ? $post->post_content : $post->post_title;
	if ( ! qtrad_has_lang_tags( $text ) ) { return qtrad_enabled_languages(); }
	$found = array();
	qtrad_split_blocks( qtrad_language_blocks( $text ), qtrad_enabled_languages(), $found );
	return array_values( array_filter( qtrad_enabled_languages(), function ( $lang ) use ( $found ) { return ! empty( $found[ $lang ] ); } ) );
}

function qtrad_head_links() {
	qtrad_seo_head_links();
}

/** Cache exact codec availability when a post changes; existing posts need no migration. */
function qtrad_index_languages( $post_id, $post ) {
	if ( $post->post_type === 'revision' ) { return; }
	$value = qtrad_language_index_value( $post );
	qtrad_language_index_save( $post_id, qtrad_language_index_missing( $value ) );
	update_post_meta( $post_id, '_qtrad_available_languages', $value );
}

function qtrad_hide_untranslated_where( $where, $query ) {
	if ( is_admin() || ! qtrad_config( 'hide_untranslated' ) || ! ( $query instanceof WP_Query ) || $query->is_singular() || $query->get( 'qtrad_seo_sitemap' ) || $query->get( 'qtrad_language_probe' ) || qtrad_is_sitemap_request() || ! empty( $GLOBALS['qtrad_seo_sitemap_build'] ) ) { return $where; }
	return $where . qtrad_available_language_where( qtrad_current_language() );
}

/** SQL availability shared by archive filtering and language-neutral sitemaps. */
function qtrad_available_language_where( $lang ) {
	global $wpdb;
	if ( qtrad_language_index_ready() ) {
		$table = qtrad_language_index_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table name.
		return $wpdb->prepare( " AND NOT EXISTS (SELECT 1 FROM {$table} qtrad_missing WHERE qtrad_missing.post_id = {$wpdb->posts}.ID AND qtrad_missing.language = %s)", $lang );
	}
	$marker = '(\\[:[a-z]{2,3}\\]|<!--:[a-z]{2,3}-->|\\{:[a-z]{2,3}\\})';
	// Exclude whitespace and immediately following markers, including empty blocks.
	$content = '(\\[:' . $lang . '\\][[:space:]]*([^[:space:]\\[]|\\[[^:])|<!--:' . $lang . '-->[[:space:]]*([^[:space:]<]|<[^!]|<![^-]|<!-[^-]|<!--[^:])|\\{:' . $lang . '\\}[[:space:]]*([^[:space:]{}]|\\{[^:]))';
	// The text checked is the content when it has language markers, otherwise the title. $lang is an enabled two- or three-letter code.
	return $wpdb->prepare(
		" AND (EXISTS (SELECT 1 FROM {$wpdb->postmeta} qtrad_available WHERE qtrad_available.post_id = {$wpdb->posts}.ID AND qtrad_available.meta_key = '_qtrad_available_languages' AND (qtrad_available.meta_value = '*' OR qtrad_available.meta_value LIKE %s))
		OR (NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} qtrad_index WHERE qtrad_index.post_id = {$wpdb->posts}.ID AND qtrad_index.meta_key = '_qtrad_available_languages')
		AND ((CASE WHEN {$wpdb->posts}.post_content REGEXP %s THEN {$wpdb->posts}.post_content ELSE {$wpdb->posts}.post_title END) NOT REGEXP %s
		OR (CASE WHEN {$wpdb->posts}.post_content REGEXP %s THEN {$wpdb->posts}.post_content ELSE {$wpdb->posts}.post_title END) REGEXP %s)))",
		'%|' . $lang . '|%',
		$marker,
		$marker,
		$marker,
		$content
	);
}

function qtrad_filter_get_term( $term ) {
	if ( ! is_object( $term ) || ! isset( $term->name ) || qtrad_skip_term_translate( $term ) ) {
		return $term;
	}
	$term = clone $term;
	$translations = isset( $term->term_id ) ? get_term_meta( $term->term_id, '_qtrad_translations', true ) : array();
	$language = qtrad_current_language();
	$term->name = is_array( $translations ) && isset( $translations[ $language ] ) && $translations[ $language ] !== '' ? $translations[ $language ] : qtrad_translate_term_name( $term->name );
	if ( isset( $term->description ) ) {
		$term->description = qtrad_use_current( $term->description );
	}
	return $term;
}

function qtrad_filter_get_terms( $terms ) {
	if ( ! is_array( $terms ) ) {
		return $terms;
	}
	foreach ( $terms as $index => $term ) {
		$terms[ $index ] = qtrad_filter_get_term( $term );
	}
	return $terms;
}

function qtrad_skip_term_translate( $term ) {
	if ( defined( 'QTRAD_RAW_TERMS' ) && QTRAD_RAW_TERMS ) {
		return true;
	}
	if ( ! is_admin() ) {
		return false;
	}
	return ! wp_doing_ajax();
}

/**
 * Core splits <!--nextpage--> pages from the raw multilingual content before
 * the_content runs, which leaves language blocks cut across pages. Select the
 * language on the whole content first, then split it again.
 */
function qtrad_filter_content_pagination( $pages ) {
	if ( ! is_array( $pages ) ) {
		return $pages;
	}
	$content = implode( '<!--nextpage-->', $pages );
	if ( ! qtrad_has_lang_tags( $content ) ) {
		return $pages;
	}
	return explode( '<!--nextpage-->', qtrad_use_current( $content, true, false ) );
}

function qtrad_register_front_filters() {
	$title = 'qtranxf_useCurrentLanguageIfNotFoundUseDefaultLanguage';
	$body  = 'qtranxf_useCurrentLanguageIfNotFoundShowAvailable';
	foreach ( array( 'the_content', 'the_excerpt', 'category_description', 'term_description' ) as $filter ) {
		add_filter( $filter, $body, 0 );
	}
	add_filter( 'content_pagination', 'qtrad_filter_content_pagination', 0 );
	foreach (
		array(
			'the_title',
			'widget_title',
			'widget_text',
			'widget_block_content',
			'nav_menu_item_title',
			'wp_nav_menu_items',
			'single_post_title',
			'list_cats',
			'single_cat_title',
			'single_tag_title',
			'document_title_parts',
		) as $filter
	) {
		add_filter( $filter, $title, 0 );
	}
	if ( ! is_admin() || qtrad_is_front_ajax() ) {
		// Block themes show excerpts through get_the_excerpt() without the_excerpt.
		add_filter( 'get_the_excerpt', $body, 0 );
		add_filter( 'option_blogname', $title, 0 );
		add_filter( 'option_blogdescription', $title, 0 );
	}
	add_filter( 'home_url', 'qtrad_filter_home_url', 0, 2 );
	foreach (
		array(
			'user_trailingslashit',
			'author_link',
			'get_pagenum_link',
			'paginate_links',
			'get_comments_pagenum_link',
			'get_comment_link',
			'get_canonical_url',
			'post_comments_feed_link',
			'category_feed_link',
			'tag_feed_link',
			'taxonomy_feed_link',
			'author_feed_link',
			'post_type_archive_feed_link',
			'search_feed_link',
			'post_embed_url',
			'trackback_url',
		) as $filter
	) {
		add_filter( $filter, 'qtrad_repair_query_url', 0 );
	}
	add_filter( 'get_pagenum_link', 'qtrad_repair_pagenum_link', 1 );
	add_filter( 'wp_link_pages_link', 'qtrad_repair_query_link', 0 );
	add_filter( 'do_parse_request', 'qtrad_parse_request_start', PHP_INT_MAX );
	add_action( 'parse_request', 'qtrad_parse_request_end', 0 );
	add_filter( 'redirect_canonical', 'qtrad_filter_redirect_canonical', 10, 2 );
	add_filter( 'language_attributes', 'qtrad_filter_language_attributes' );
	add_filter( 'determine_locale', 'qtrad_filter_locale' );
	add_action( 'wp_head', 'qtrad_head_links', 2 );
	add_filter( 'get_term', 'qtrad_filter_get_term' );
	add_filter( 'get_terms', 'qtrad_filter_get_terms' );
	if ( qtrad_config( 'hide_untranslated' ) ) {
		add_filter( 'posts_where_request', 'qtrad_hide_untranslated_where', 10, 2 );
	}
	add_filter( 'body_class', 'qtrad_body_class' );
}

function qtrad_filter_locale( $locale ) {
	if ( is_admin() && ! qtrad_is_front_ajax() ) {
		return $locale;
	}
	$locales = qtrad_config( 'locale' );
	$lang    = qtrad_current_language();
	if ( is_array( $locales ) && ! empty( $locales[ $lang ] ) ) {
		return $locales[ $lang ];
	}
	return $locale;
}

function qtrad_body_class( $classes ) {
	$classes[] = 'qtrad-lang-' . sanitize_html_class( qtrad_current_language() );
	return $classes;
}

/**
 * Language a local front-end address is shown in: its lang query argument,
 * its path prefix or its language domain. Empty for other addresses, and for
 * an address in the default language that carries no language at all.
 */
function qtrad_url_language( $url ) {
	$parts = is_string( $url ) && '' !== $url ? qtrad_parse_local_url( $url ) : false;
	if ( ! $parts || ! qtrad_is_local_url( $parts ) ) {
		return '';
	}
	parse_str( (string) $parts['query'], $query );
	if ( isset( $query['lang'] ) && is_string( $query['lang'] ) && qtrad_is_enabled( $query['lang'] ) ) {
		return strtolower( $query['lang'] );
	}
	$rel = qtrad_relative_path( $parts['path'] );
	if ( qtrad_strip_path_language( $rel ) !== $rel && preg_match( '#^/([a-z]{2,3})(?:/|$)#i', $rel, $match ) && qtrad_is_enabled( $match[1] ) ) {
		return strtolower( $match[1] );
	}
	$mode = (int) qtrad_config( 'url_mode' );
	if ( QTRAD_URL_DOMAIN === $mode && preg_match( '/^([a-z]{2,3})\./i', $parts['host'], $match ) && qtrad_is_enabled( $match[1] ) ) {
		return strtolower( $match[1] );
	}
	if ( QTRAD_URL_DOMAINS === $mode ) {
		foreach ( (array) qtrad_config( 'domains' ) as $code => $domain ) {
			$origin = qtrad_domain_parts( $domain );
			if ( $origin && 0 === strcasecmp( $origin['host'], $parts['host'] ) && qtrad_is_enabled( $code ) ) {
				return strtolower( $code );
			}
		}
	}
	return '';
}

/**
 * AJAX requests that render for a visitor, such as an LMS checking quiz
 * answers, take the language of the page that sent them. Integrations list
 * their actions with the qtrad_front_ajax_actions filter. A request sent from
 * wp-admin keeps the admin language.
 */
function qtrad_front_ajax_language() {
	unset( $GLOBALS['qtrad_front_ajax'] );
	if ( ! wp_doing_ajax() ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- Read-only routing; the handler checks its own nonce.
	$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
	/**
	 * AJAX actions that render for a visitor in the language of the page that sent them.
	 *
	 * @param string[] $actions AJAX action names.
	 */
	$actions = (array) apply_filters( 'qtrad_front_ajax_actions', array() );
	if ( '' === $action || ! in_array( $action, $actions, true ) ) {
		return;
	}
	// The visitor's page names its language in the address (assets/js/front-ajax.js); that wins over referrer and cookie.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing; the handler checks its own nonce.
	$page_lang = isset( $_GET[ QTRAD_PAGE_LANGUAGE_ARG ] ) && is_string( $_GET[ QTRAD_PAGE_LANGUAGE_ARG ] ) ? strtolower( sanitize_key( wp_unslash( $_GET[ QTRAD_PAGE_LANGUAGE_ARG ] ) ) ) : '';
	if ( qtrad_is_enabled( $page_lang ) ) {
		$GLOBALS['qtrad_front_ajax']         = true;
		$GLOBALS['qtrad_translates_values'] = true;
		qtrad_set_language( $page_lang );
		return;
	}
	$referer = wp_get_raw_referer();
	/**
	 * Visitor AJAX actions that wp-admin sends as well; they count as visitor
	 * requests only when a front-end page sent them.
	 *
	 * @param string[] $actions AJAX action names.
	 */
	if ( ! $referer && in_array( $action, (array) apply_filters( 'qtrad_front_ajax_shared_actions', array() ), true ) ) {
		return;
	}
	$parts   = $referer ? qtrad_parse_local_url( $referer ) : false;
	if ( $parts && in_array( $parts['path'], array( '', '/' ), true ) ) {
		// A strict referrer policy sends only the origin; on a subdirectory install that is the site's address too.
		$parts['path'] = qtrad_home_parts()['path'] . '/';
	}
	if ( $parts && ! qtrad_is_local_url( $parts ) ) {
		return;
	}
	$admin = (string) wp_parse_url( admin_url(), PHP_URL_PATH );
	if ( $parts && '' !== $admin && 0 === strpos( $parts['path'], $admin ) ) {
		return;
	}
	$lang = qtrad_referring_page_language( $parts );
	$GLOBALS['qtrad_front_ajax']         = true;
	$GLOBALS['qtrad_translates_values'] = true;
	qtrad_set_language( '' !== $lang ? $lang : qtrad_default_language() );
}

/**
 * Language of the page a visitor's background request came from.
 *
 * @param array|false $parts The referring address on this site, or false without one.
 * @return string Empty when nothing tells.
 */
function qtrad_referring_page_language( $parts ) {
	$lang = $parts ? qtrad_url_language( qtrad_assemble_url( $parts ) ) : '';
	if ( '' === $lang ) {
		// Without a referring address, or with only the site's address (a strict referrer policy sends no more), the
		// visitor's language cookie tells. Another address without a language is in the hidden default language.
		$home = rtrim( qtrad_home_parts()['path'], '/' );
		$bare = ! $parts || rtrim( $parts['path'], '/' ) === $home;
		$lang = ! $bare && qtrad_config( 'hide_default_language' ) ? qtrad_default_language() : qtrad_cookie_front();
	}
	return (string) $lang;
}

/** Whether this request renders for a visitor: a front-end page or a visitor's AJAX request. */
function qtrad_is_front_ajax() {
	return ! empty( $GLOBALS['qtrad_front_ajax'] );
}
