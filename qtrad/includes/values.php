<?php
/**
 * Language markers outside the post fields: custom fields, user profile
 * fields, options and text passed through other filters. The stored values
 * stay multilingual; only what a visitor's page reads is in one language.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function qtrad_register_value_hooks() {
	foreach ( qtrad_text_filters() as $hook ) {
		add_filter( $hook, 'qtranxf_useCurrentLanguageIfNotFoundUseDefaultLanguage' );
	}
	if ( qtrad_setting( 'translate_meta', false ) ) {
		// After the filter for the custom fields listed in the settings.
		add_filter( 'get_post_metadata', 'qtrad_filter_meta_all', 11, 5 );
		add_filter( 'get_user_metadata', 'qtrad_filter_meta_all', 11, 5 );
		add_filter( 'update_post_metadata', 'qtrad_filter_update_meta_all', 11, 5 );
		add_filter( 'update_user_metadata', 'qtrad_filter_update_meta_all', 11, 5 );
	}
	add_filter( 'wp_mail', 'qtrad_mail_language', 5 );
	add_action( 'template_redirect', 'qtrad_note_user_language' );
	add_action( 'init', 'qtrad_note_user_language', 20 );
	add_action( 'user_register', 'qtrad_note_new_user_language' );
	add_action( 'added_option', 'qtrad_note_added_option', 10, 2 );
	add_action( 'updated_option', 'qtrad_note_updated_option', 10, 3 );
	if ( qtrad_translates_values() ) {
		foreach ( qtrad_option_names_to_translate() as $name ) {
			add_filter( 'option_' . $name, 'qtrad_translate_option', 5 );
			add_filter( 'pre_update_option_' . $name, 'qtrad_filter_update_option', 5, 3 );
		}
	}
}

/**
 * Only pages rendered for a visitor read translated values. wp-admin, AJAX,
 * REST, cron and WP-CLI keep reading what is stored, since they also write it back.
 */
function qtrad_translates_values() {
	if ( isset( $GLOBALS['qtrad_translates_values'] ) ) {
		return (bool) $GLOBALS['qtrad_translates_values'];
	}
	return ! is_admin() && ! wp_doing_ajax() && ! wp_doing_cron() && ! qtrad_is_rest_request() && ! ( defined( 'WP_CLI' ) && WP_CLI );
}

/** Names from a setting stored as an array or as text separated by spaces. */
function qtrad_name_list( $value, $pattern ) {
	$names = is_array( $value ) ? $value : preg_split( '/[\s,]+/', (string) $value );
	return array_values( array_unique( array_filter( array_map( 'trim', array_filter( $names, 'is_string' ) ), function ( $name ) use ( $pattern ) { return (bool) preg_match( $pattern, $name ); } ) ) );
}

/** Filter hooks whose text is shown in the current language, qTranslate-X's "text field filters". */
function qtrad_text_filters() {
	return qtrad_name_list( qtrad_config( 'text_field_filters' ), '/^[A-Za-z0-9_.:\/\-]+$/D' );
}

/** Option names to translate when only listed options are, with % and _ as SQL LIKE wildcards. */
function qtrad_option_patterns() {
	return qtrad_name_list( qtrad_config( 'filter_options' ), '/^[A-Za-z0-9_.:%\-]+$/D' );
}

/**
 * Options qTrad reads itself, that are no content, or that hold credentials.
 * API keys, secrets, tokens and passwords, including the settings of the
 * WordPress connectors, are never hooked, whatever the Options setting lists.
 */
function qtrad_option_is_raw( $name ) {
	$name = (string) $name;
	if ( in_array( $name, array( 'cron', 'blogname', 'blogdescription', 'rewrite_rules', 'active_plugins' ), true )
		|| (bool) preg_match( '/^(?:qtranslate_|qtrad_|_transient_|_site_transient_|connectors_)/', $name )
		|| (bool) preg_match( '/(?:api_key|apikey|secret|token|password|credential)/i', $name ) ) {
		return true;
	}
	/**
	 * Whether an option keeps its language markers when it is read.
	 *
	 * @param bool   $raw  False here; true keeps the stored value.
	 * @param string $name Option name.
	 */
	return (bool) apply_filters( 'qtrad_option_is_raw', false, $name );
}

function qtrad_option_names_to_translate() {
	$mode = qtrad_setting( 'translate_options', 'none' );
	if ( 'all' !== $mode && 'list' !== $mode ) {
		return array();
	}
	$options = wp_load_alloptions();
	$names   = array();
	$stored  = qtrad_marked_option_index();
	if ( 'all' === $mode ) {
		// Autoloaded options are in memory already, so this costs no query; the others come from the index.
		foreach ( $options as $name => $value ) {
			if ( qtrad_value_has_markers( $value ) ) {
				$names[] = (string) $name;
			}
		}
		$names = array_merge( $names, $stored );
	} else {
		$options = array_merge( $options, array_fill_keys( $stored, '' ) );
		foreach ( qtrad_option_patterns() as $pattern ) {
			if ( false === strpos( $pattern, '%' ) ) {
				$names[] = $pattern;
				continue;
			}
			$regex = '/^' . str_replace( array( '%', '_' ), array( '.*', '.' ), preg_quote( $pattern, '/' ) ) . '$/D';
			foreach ( array_keys( $options ) as $name ) {
				if ( preg_match( $regex, (string) $name ) ) {
					$names[] = (string) $name;
				}
			}
		}
	}
	return array_values( array_unique( array_filter( $names, function ( $name ) { return ! qtrad_option_is_raw( $name ); } ) ) );
}

function qtrad_value_has_markers( $value ) {
	if ( ! is_string( $value ) ) {
		$value = maybe_serialize( $value );
	}
	return is_string( $value ) && ( false !== strpos( $value, '[:' ) || false !== strpos( $value, '<!--:' ) || false !== strpos( $value, '{:' ) ) && qtrad_has_lang_tags( $value );
}

/**
 * Names of options that are not autoloaded and hold language markers. They are
 * not in memory, so they are found once by one query and kept up to date when
 * an option is added or changed.
 */
function qtrad_marked_option_index() {
	$index = get_option( 'qtrad_marked_options', false );
	if ( is_array( $index ) ) {
		return array_values( array_filter( $index, 'is_string' ) );
	}
	global $wpdb;
	$like = array( '%' . $wpdb->esc_like( '[:' ) . '%', '%' . $wpdb->esc_like( '<!--:' ) . '%', '%' . $wpdb->esc_like( '{:' ) . '%' );
	// One-time scan; no core API finds options by value. Autoload values: yes/no before WordPress 6.6, on/off/auto* since.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE autoload NOT IN ('yes', 'on', 'auto', 'auto-on') AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND ( option_value LIKE %s OR option_value LIKE %s OR option_value LIKE %s ) LIMIT 500", $wpdb->esc_like( '_transient_' ) . '%', $wpdb->esc_like( '_site_transient_' ) . '%', $like[0], $like[1], $like[2] ) );
	$names = array_values( array_filter( array_map( 'strval', (array) $names ), function ( $name ) { return ! qtrad_option_is_raw( $name ); } ) );
	update_option( 'qtrad_marked_options', $names, true );
	return $names;
}

/** Keep the index current when an option with markers is saved. */
function qtrad_note_marked_option( $name, $value ) {
	if ( ! is_string( $name ) || qtrad_option_is_raw( $name ) || 'qtrad_marked_options' === $name ) {
		return;
	}
	$index = get_option( 'qtrad_marked_options', false );
	if ( is_array( $index ) && ! in_array( $name, $index, true ) && qtrad_value_has_markers( $value ) ) {
		$index[] = $name;
		update_option( 'qtrad_marked_options', $index, true );
	}
}

function qtrad_note_added_option( $name, $value ) {
	qtrad_note_marked_option( $name, $value );
}

function qtrad_note_updated_option( $name, $old_value, $value ) {
	qtrad_note_marked_option( $name, $value );
}

/** Strings with language markers, anywhere in nested arrays, in the current language. */
function qtrad_translate_deep( $value, $show_prefix = null ) {
	if ( is_string( $value ) ) {
		if ( ! qtrad_has_lang_tags( $value ) ) {
			return $value;
		}
		if ( is_serialized( $value ) ) {
			$inner = maybe_unserialize( $value );
			return is_array( $inner ) ? maybe_serialize( qtrad_translate_deep( $inner, $show_prefix ) ) : $value;
		}
		return qtrad_use_language( $value, qtrad_current_language(), false, false, $show_prefix );
	}
	if ( is_array( $value ) ) {
		foreach ( $value as $key => $item ) {
			$value[ $key ] = qtrad_translate_deep( $item, $show_prefix );
		}
	}
	return $value;
}

/**
 * Undo the translation of everything that was not changed: where a new value
 * equals the stored one as shown in the current language, the stored
 * multilingual value is kept. Code that reads a translated value and writes
 * it back then leaves the other languages in place. $show_prefix must match
 * the read path, as for qtrad_translate_deep().
 */
function qtrad_restore_raw( $new, $raw, $show_prefix = null ) {
	if ( is_string( $raw ) ) {
		return is_string( $new ) && qtrad_has_lang_tags( $raw ) && ! qtrad_has_lang_tags( $new ) && qtrad_translate_deep( $raw, $show_prefix ) === $new ? $raw : $new;
	}
	if ( is_array( $raw ) && is_array( $new ) ) {
		foreach ( $new as $key => $item ) {
			if ( array_key_exists( $key, $raw ) ) {
				$new[ $key ] = qtrad_restore_raw( $item, $raw[ $key ], $show_prefix );
			}
		}
	}
	return $new;
}

function qtrad_translate_option( $value ) {
	return empty( $GLOBALS['qtrad_raw_options'] ) ? qtrad_translate_deep( $value ) : $value;
}

/** Stored value of an option that visitors' pages read translated. */
function qtrad_raw_option( $name ) {
	$previous = ! empty( $GLOBALS['qtrad_raw_options'] );
	$GLOBALS['qtrad_raw_options'] = true;
	try {
		return get_option( $name );
	} finally {
		$GLOBALS['qtrad_raw_options'] = $previous;
	}
}

function qtrad_filter_update_option( $value, $old_value, $option ) {
	return qtrad_restore_raw( $value, qtrad_raw_option( $option ) );
}

/**
 * Custom fields qTrad reads raw itself, or whose value is no text. WooCommerce
 * matches attribute names and values as stored, so those stay raw and are
 * translated where they are shown.
 */
function qtrad_meta_key_is_raw( $key, $object_id = 0 ) {
	if ( '_menu_item_url' === $key || '_product_attributes' === $key || 0 === strpos( $key, '_qtrad_' ) ) {
		return true;
	}
	return 0 === strpos( $key, 'attribute_' ) && $object_id && 'product_variation' === get_post_type( $object_id );
}

/** ACF marks its fields with a reference row; their values are typed, so a fallback carries no language-name prefix. */
function qtrad_meta_prefix( $rows, $key ) {
	return isset( $rows[ '_' . $key ][0] ) && is_string( $rows[ '_' . $key ][0] ) && 0 === strpos( $rows[ '_' . $key ][0], 'field_' ) ? false : null;
}

/** Stored rows of all custom fields of a post or user, from the object cache. */
function qtrad_meta_rows( $type, $object_id ) {
	$cache = wp_cache_get( $object_id, $type . '_meta' );
	if ( ! is_array( $cache ) ) {
		$cache = update_meta_cache( $type, array( $object_id ) );
		$cache = is_array( $cache ) && isset( $cache[ $object_id ] ) && is_array( $cache[ $object_id ] ) ? $cache[ $object_id ] : array();
	}
	return $cache;
}

/** Any custom field of a post or user that holds language markers is read in the current language. */
function qtrad_filter_meta_all( $value, $object_id, $meta_key, $single, $type = 'post' ) {
	if ( null !== $value || ! empty( $GLOBALS['qtrad_raw_meta'] ) || ! qtrad_translates_values() ) {
		return $value;
	}
	$rows = qtrad_meta_rows( $type, $object_id );
	if ( '' === $meta_key || null === $meta_key ) {
		$changed = false;
		foreach ( $rows as $key => $values ) {
			if ( ! is_array( $values ) || qtrad_meta_key_is_raw( (string) $key, $object_id ) ) {
				continue;
			}
			foreach ( $values as $index => $raw ) {
				if ( is_string( $raw ) && qtrad_has_lang_tags( $raw ) ) {
					// Without a key WordPress returns the rows as stored, serialized where they are arrays.
					$rows[ $key ][ $index ] = maybe_serialize( qtrad_translate_deep( maybe_unserialize( $raw ), qtrad_meta_prefix( $rows, (string) $key ) ) );
					$changed                = true;
				}
			}
		}
		if ( ! $changed ) {
			return $value;
		}
		return $single ? array( $rows ) : $rows;
	}
	if ( ! is_string( $meta_key ) || empty( $rows[ $meta_key ] ) || ! is_array( $rows[ $meta_key ] ) || qtrad_meta_key_is_raw( $meta_key, $object_id ) ) {
		return $value;
	}
	$marked = false;
	foreach ( $rows[ $meta_key ] as $raw ) {
		if ( is_string( $raw ) && qtrad_has_lang_tags( $raw ) ) {
			$marked = true;
			break;
		}
	}
	if ( ! $marked ) {
		return $value;
	}
	$translated = array();
	foreach ( $rows[ $meta_key ] as $raw ) {
		$translated[] = qtrad_translate_deep( maybe_unserialize( $raw ), qtrad_meta_prefix( $rows, $meta_key ) );
	}
	return $single ? array( $translated[0] ) : $translated;
}

/**
 * A visitor's page that writes back a custom field it read translated would
 * drop the other languages. Unchanged parts keep their stored value.
 */
function qtrad_filter_update_meta_all( $check, $object_id, $meta_key, $meta_value, $prev_value, $type = '' ) {
	static $busy = false;
	if ( null !== $check || $busy || ! is_string( $meta_key ) || qtrad_meta_key_is_raw( $meta_key, $object_id ) || ! qtrad_translates_values() ) {
		return $check;
	}
	$type = $type ? $type : ( 'update_user_metadata' === current_filter() ? 'user' : 'post' );
	$rows = qtrad_meta_rows( $type, $object_id );
	if ( empty( $rows[ $meta_key ] ) || ! is_array( $rows[ $meta_key ] ) || 1 !== count( $rows[ $meta_key ] ) || ! is_string( $rows[ $meta_key ][0] ) || ! qtrad_has_lang_tags( $rows[ $meta_key ][0] ) ) {
		return $check;
	}
	// WordPress has unslashed the value before this filter.
	$restored = qtrad_restore_raw( $meta_value, maybe_unserialize( $rows[ $meta_key ][0] ), qtrad_meta_prefix( $rows, $meta_key ) );
	if ( $restored === $meta_value ) {
		return $check;
	}
	$busy = true;
	try {
		return (bool) update_metadata( $type, $object_id, $meta_key, wp_slash( $restored ), $prev_value );
	} finally {
		$busy = false;
	}
}

/**
 * The language a logged-in visitor last read the site in, kept for emails
 * sent later from other requests. Written only when it changes.
 */
function qtrad_note_user_language() {
	if ( ! is_user_logged_in() || ! qtrad_translates_values() || ( 'init' === current_action() && ! qtrad_is_front_ajax() ) ) {
		return;
	}
	$lang = qtrad_current_language();
	if ( get_user_meta( get_current_user_id(), 'qtrad_language', true ) !== $lang ) {
		update_user_meta( get_current_user_id(), 'qtrad_language', $lang );
	}
}

/** A visitor who registers on a page in some language gets their emails in it. */
function qtrad_note_new_user_language( $user_id ) {
	if ( qtrad_translates_values() ) {
		update_user_meta( (int) $user_id, 'qtrad_language', qtrad_current_language() );
	}
}

/** A user's language: the one they last read the site in, else their profile language, else the default. */
function qtrad_user_language( $user_id ) {
	$lang = get_user_meta( (int) $user_id, 'qtrad_language', true );
	if ( qtrad_is_enabled( $lang ) ) {
		return $lang;
	}
	$locale = (string) get_user_meta( (int) $user_id, 'locale', true );
	if ( '' !== $locale ) {
		foreach ( (array) qtrad_config( 'locale' ) as $code => $code_locale ) {
			if ( $code_locale === $locale && qtrad_is_enabled( $code ) ) {
				return $code;
			}
		}
	}
	return qtrad_default_language();
}

/** Language of the person an email goes to, when it goes to one known user. */
function qtrad_mail_recipient_language( $to ) {
	$list = array_values( array_filter( array_map( 'trim', is_array( $to ) ? $to : explode( ',', (string) $to ) ) ) );
	if ( 1 === count( $list ) ) {
		$address = preg_match( '/<([^>]+)>/', $list[0], $match ) ? $match[1] : $list[0];
		$user    = is_email( $address ) ? get_user_by( 'email', $address ) : false;
		if ( $user ) {
			return qtrad_user_language( $user->ID );
		}
	}
	return '';
}

/**
 * Language markers still in an email's subject or body are resolved to the
 * recipient's language, or to the request's language when the email goes
 * to several people or to an address without an account.
 */
function qtrad_mail_language( $args ) {
	if ( ! is_array( $args ) ) {
		return $args;
	}
	$marked = false;
	foreach ( array( 'subject', 'message' ) as $key ) {
		$marked = $marked || ( isset( $args[ $key ] ) && is_string( $args[ $key ] ) && qtrad_has_lang_tags( $args[ $key ] ) );
	}
	if ( ! $marked ) {
		return $args;
	}
	$lang = qtrad_mail_recipient_language( isset( $args['to'] ) ? $args['to'] : '' );
	if ( '' === $lang ) {
		$lang = qtrad_translates_values() ? qtrad_current_language() : qtrad_default_language();
	}
	foreach ( array( 'subject', 'message' ) as $key ) {
		if ( isset( $args[ $key ] ) && is_string( $args[ $key ] ) ) {
			$args[ $key ] = qtrad_use_language( $args[ $key ], $lang, false, false, false );
		}
	}
	return $args;
}
