<?php
/**
 * Readable content without qTrad, for everything that is a single value: names and
 * descriptions of terms, custom fields of posts, terms and users, options, the texts of
 * posts that get no accordions (menu items and post types that are not public), and the
 * language switcher in a menu.
 *
 * Such a value keeps its main language, and the others stay in the originals. Arrays and
 * JSON are converted text by text. On the way back a value that was not touched gets its
 * original exactly; an edited text becomes the text of the language that was shown, and
 * the other languages come from the original.
 *
 * Every object has one row in the table of originals, with the kind as the object type.
 * The states and the token are those of readable-store.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The kinds of values, in the order they are worked on.
 *
 * @return array[] By kind: table, id and column; more: further columns that are read; where: a
 *                 condition for candidates; markers: false where the value is found without them.
 */
function qtrad_readable_value_kinds() {
	global $wpdb;
	$types = array_merge( qtrad_readable_post_types(), array( 'revision' ) );
	$types = "post_type NOT IN ('" . implode( "','", array_map( 'esc_sql', $types ) ) . "') AND post_status <> 'auto-draft'";
	$kinds = array(
		'term'        => array( 'table' => $wpdb->terms, 'id' => 'term_id', 'column' => 'name', 'more' => '', 'where' => '' ),
		'taxonomy'    => array( 'table' => $wpdb->term_taxonomy, 'id' => 'term_taxonomy_id', 'column' => 'description', 'more' => 'term_id, taxonomy', 'where' => '' ),
		'termmeta'    => array( 'table' => $wpdb->termmeta, 'id' => 'meta_id', 'column' => 'meta_value', 'more' => 'term_id, meta_key', 'where' => '' ),
		'postmeta'    => array( 'table' => $wpdb->postmeta, 'id' => 'meta_id', 'column' => 'meta_value', 'more' => 'post_id, meta_key', 'where' => "NOT EXISTS (SELECT 1 FROM {$wpdb->posts} owner WHERE owner.ID = post_id AND owner.post_type = 'revision')" ),
		'usermeta'    => array( 'table' => $wpdb->usermeta, 'id' => 'umeta_id', 'column' => 'meta_value', 'more' => 'user_id, meta_key', 'where' => '' ),
		'option'      => array( 'table' => $wpdb->options, 'id' => 'option_id', 'column' => 'option_value', 'more' => 'option_name', 'where' => '' ),
		'posttitle'   => array( 'table' => $wpdb->posts, 'id' => 'ID', 'column' => 'post_title', 'more' => 'post_type', 'where' => $types ),
		'postexcerpt' => array( 'table' => $wpdb->posts, 'id' => 'ID', 'column' => 'post_excerpt', 'more' => 'post_type', 'where' => $types ),
		'postcontent' => array( 'table' => $wpdb->posts, 'id' => 'ID', 'column' => 'post_content', 'more' => 'post_type', 'where' => $types ),
		'switcher'    => array( 'table' => $wpdb->posts, 'id' => 'ID', 'column' => 'post_status', 'more' => 'post_type', 'markers' => false, 'where' => "post_type = 'nav_menu_item' AND post_status = 'publish' AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} link WHERE link.post_id = ID AND link.meta_key = '_menu_item_url' AND link.meta_value LIKE '%qtransLangSw%')" ),
	);
	if ( is_multisite() ) {
		// The users and their fields belong to every site of the network.
		unset( $kinds['usermeta'] );
	}
	return $kinds;
}

/** The name a value goes by: the key of a custom field, the name of an option. Empty for the others. */
function qtrad_readable_value_name( $row ) {
	foreach ( array( 'meta_key', 'option_name' ) as $column ) {
		if ( isset( $row[ $column ] ) ) {
			return (string) $row[ $column ];
		}
	}
	return '';
}

/**
 * Values qTrad keeps for itself, credentials, and what is no content.
 *
 * @param string $kind Kind of value.
 * @param array  $row  The stored row.
 */
function qtrad_readable_value_is_raw( $kind, $row ) {
	$name = qtrad_readable_value_name( $row );
	if ( 'option' === $kind ) {
		// The name and the tagline of the site are raw for the option filters, because qTrad translates them by itself.
		$raw = ! in_array( $name, array( 'blogname', 'blogdescription' ), true ) && qtrad_option_is_raw( $name );
	} else {
		$raw = '' !== $name && ( 0 === strpos( $name, '_qtrad_' ) || 'qtrad_language' === $name || (bool) preg_match( '/(?:api_key|apikey|secret|token|password|credential)/i', $name ) );		// WooCommerce finds the attributes of a variation by their names and values as they are stored.
		$raw = $raw || ( 'postmeta' === $kind && ( '_product_attributes' === $name || '_default_attributes' === $name || ( 0 === strpos( $name, 'attribute_' ) && 'product_variation' === get_post_type( (int) $row['post_id'] ) ) ) );
	}
	/**
	 * Whether a value keeps its language markers when the content is made readable.
	 *
	 * @param bool   $raw  Whether it stays as it is.
	 * @param string $kind term, taxonomy, termmeta, postmeta, usermeta, option, posttitle, postexcerpt, postcontent or switcher.
	 * @param array  $row  The stored row with its ID, value and name.
	 */
	return (bool) apply_filters( 'qtrad_readable_value_is_raw', $raw, $kind, $row );
}

/**
 * The text of the language that is shown without qTrad.
 *
 * @param string   $value   One text with markers.
 * @param string   $default Default language.
 * @param string[] $enabled Enabled languages.
 * @return array|string text and language, or the reason why it stays as it is.
 */
function qtrad_readable_value_text( $value, $default, $enabled ) {
	if ( 1 !== preg_match( '//u', $value ) ) {
		return 'encoding';
	}
	$blocks = qtrad_language_blocks( $value );
	$found  = array();
	qtrad_split_blocks( $blocks, $enabled, $found, false );
	$found = array_values( array_intersect( $enabled, array_keys( array_filter( $found ) ) ) );
	if ( ! $found ) {
		// No language of this site: "{:id}" in an address, "[:to]" in code, or a text in a language that is not enabled.
		return 'languages';
	}
	$main  = in_array( $default, $found, true ) ? $default : $found[0];
	return array( 'text' => qtrad_readable_text( $blocks, $main )['text'], 'language' => $main );
}

/**
 * How a value is stored.
 *
 * @return array|string|null format ('', 'serialized' or 'json' with its flags) and data; the reason when it cannot be
 *                           read and written back exactly; null for a text.
 */
function qtrad_readable_value_decode( $value ) {
	if ( is_serialized( $value ) ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- Stored by WordPress in this form. No object is built.
		$data = @unserialize( $value, array( 'allowed_classes' => false ) );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- To compare with what is stored.
		if ( ( false === $data && 'b:0;' !== $value ) || qtrad_readable_value_has_object( $data ) || serialize( $data ) !== $value ) {
			return 'structured';
		}
		return is_array( $data ) || is_string( $data ) ? array( 'format' => 'serialized', 'data' => $data ) : 'structured';
	}
	$start = substr( ltrim( $value ), 0, 1 );
	if ( '{' === $start || '[' === $start ) {
		$data = json_decode( $value );
		if ( null === $data ) {
			// Square brackets that are no JSON: a text.
			return null;
		}
		foreach ( array( 0, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) as $flags ) {
			if ( wp_json_encode( $data, $flags ) === $value ) {
				return array( 'format' => 'json' . $flags, 'data' => $data );
			}
		}
		return 'structured';
	}
	if ( '"' === $start && null !== json_decode( $value ) ) {
		return 'structured';
	}
	return null;
}

function qtrad_readable_value_encode( $data, $format ) {
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- The form WordPress stores.
	return 'serialized' === $format ? serialize( $data ) : (string) wp_json_encode( $data, (int) substr( $format, 4 ) );
}

/** Whether data from a serialized value holds an object, which cannot be written back as it was. */
function qtrad_readable_value_has_object( $data ) {
	if ( is_object( $data ) ) {
		return true;
	}
	foreach ( is_array( $data ) ? $data : array() as $item ) {
		if ( qtrad_readable_value_has_object( $item ) ) {
			return true;
		}
	}
	return false;
}

/**
 * A value in its main language.
 *
 * @param string   $value   The stored value.
 * @param string   $default Default language.
 * @param string[] $enabled Enabled languages.
 * @param int      $depth   How deep inside other values this one is.
 * @return string The readable value.
 * @throws Qtrad_Readable_Stop With the reason, when the value has to stay as it is.
 */
function qtrad_readable_value_plain( $value, $default, $enabled, $depth = 0 ) {
	if ( ! qtrad_has_lang_tags( $value ) ) {
		return $value;
	}
	$decoded = $depth < 5 ? qtrad_readable_value_decode( $value ) : null;
	if ( is_string( $decoded ) ) {
		throw new Qtrad_Readable_Stop( $decoded );
	}
	if ( null === $decoded ) {
		$text = qtrad_readable_value_text( $value, $default, $enabled );
		if ( is_string( $text ) ) {
			throw new Qtrad_Readable_Stop( $text );
		}
		return $text['text'];
	}
	$walk = function ( $data ) use ( &$walk, $default, $enabled, $depth ) {
		if ( is_string( $data ) ) {
			return qtrad_readable_value_plain( $data, $default, $enabled, $depth + 1 );
		}
		if ( is_array( $data ) || $data instanceof stdClass ) {
			foreach ( $data as $key => $item ) {
				$item = $walk( $item );
				if ( is_array( $data ) ) {
					$data[ $key ] = $item;
				} else {
					$data->$key = $item;
				}
			}
		}
		return $data;
	};
	return qtrad_readable_value_encode( $walk( $decoded['data'] ), $decoded['format'] );
}

/**
 * The readable version of a stored value.
 *
 * @param string $kind Kind of value.
 * @param array  $row  The stored row, its value under 'value'.
 * @return array|string|null value, language and map; the reason why it stays as it is; null when there is nothing to do.
 */
function qtrad_readable_value( $kind, $row ) {
	$default = qtrad_default_language();
	$enabled = array_values( qtrad_enabled_languages() );
	$map     = array( 'languages' => $enabled, 'name' => qtrad_readable_value_name( $row ) );
	foreach ( array( 'post_id', 'term_id', 'user_id' ) as $owner ) {
		if ( isset( $row[ $owner ] ) && isset( $row['meta_key'] ) ) {
			// A plugin that deletes a field and adds it again gives it a new ID.
			$map['owner'] = (int) $row[ $owner ];
		}
	}
	if ( 'switcher' === $kind ) {
		return 'publish' === $row['value'] ? array( 'value' => 'draft', 'language' => $default, 'map' => $map ) : null;
	}
	$value = (string) $row['value'];
	if ( ! qtrad_has_lang_tags( $value ) ) {
		return null;
	}
	if ( qtrad_readable_value_is_raw( $kind, $row ) ) {
		// qTrad's own values and temporary ones are not worth a line in the report.
		return preg_match( '/^(?:_?qtrad_|qtranslate_|_transient_|_site_transient_)/', $map['name'] ) ? null : 'raw';
	}
	try {
		$plain = qtrad_readable_value_plain( $value, $default, $enabled );
	} catch ( Qtrad_Readable_Stop $stop ) {
		return $stop->getMessage();
	}
	if ( qtrad_has_lang_tags( $plain ) ) {
		// Taking the markers out can join what was left and right of them to a new one.
		return 'markers';
	}
	return $plain === $value ? null : array( 'value' => $plain, 'language' => $default, 'map' => $map );
}

/* Reading and writing one value. */

/** The definition of a kind, null for an unknown one. */
function qtrad_readable_value_kind( $kind ) {
	$kinds = qtrad_readable_value_kinds();
	return isset( $kinds[ $kind ] ) ? $kinds[ $kind ] : null;
}

/** Columns of a kind as read: id, value, and the further ones. */
function qtrad_readable_value_columns( $def ) {
	return "{$def['id']} AS id, {$def['column']} AS value" . ( '' === $def['more'] ? '' : ', ' . $def['more'] );
}

/**
 * Stored values with language markers, in ID order.
 *
 * @return array[]|false
 */
function qtrad_readable_value_candidates( $kind, $after, $limit ) {
	global $wpdb;
	$def = qtrad_readable_value_kind( $kind );
	if ( ! $def ) {
		return array();
	}
	$column = $def['column'];
	$where  = isset( $def['markers'] ) && ! $def['markers'] ? '' : " AND ( INSTR($column, '[:') OR INSTR($column, '{:') OR INSTR($column, '<!--:') )";
	$where .= '' === $def['where'] ? '' : ' AND ' . $def['where'];
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Reads the stored, unfiltered values. Table, columns and condition come from qtrad_readable_value_kinds().
	$rows = $wpdb->get_results( 'SELECT ' . qtrad_readable_value_columns( $def ) . " FROM {$def['table']} WHERE " . $wpdb->prepare( "{$def['id']} > %d", $after ) . $where . $wpdb->prepare( " ORDER BY {$def['id']} LIMIT %d", $limit ), ARRAY_A );
	return '' === $wpdb->last_error ? $rows : false;
}

/**
 * One stored value, past every cache and filter. Null without one.
 *
 * @throws Qtrad_Readable_Stop When it cannot be read.
 */
function qtrad_readable_value_stored( $def, $id ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table and columns come from qtrad_readable_value_kinds().
	$row = $wpdb->get_row( 'SELECT ' . qtrad_readable_value_columns( $def ) . " FROM {$def['table']} WHERE " . $wpdb->prepare( "{$def['id']} = %d", $id ), ARRAY_A );
	if ( '' !== $wpdb->last_error ) {
		throw new Qtrad_Readable_Stop( 'database' );
	}
	if ( $row ) {
		$row['value'] = (string) $row['value'];
	}
	return $row;
}

/** Condition that a value is still exactly this text. */
function qtrad_readable_value_where( $def, $text ) {
	global $wpdb;
	$charset = preg_match( '/^[a-z0-9]+$/D', (string) $wpdb->charset ) ? $wpdb->charset : 'utf8mb4';
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A column from qtrad_readable_value_kinds() and the name of a character set.
	return $wpdb->prepare( " AND CAST(CONVERT({$def['column']} USING $charset) AS BINARY) = CAST(%s AS BINARY)", $text );
}

/** Whether every character of a value gets through the connection, which can have a smaller character set than the table. */
function qtrad_readable_value_can_read( $def, $id ) {
	global $wpdb;
	$charset = (string) $wpdb->charset;
	if ( 'utf8mb4' === $charset || ! preg_match( '/^[a-z0-9]+$/D', $charset ) ) {
		return true;
	}
	$column = $def['column'];
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table and column come from qtrad_readable_value_kinds(), with the name of a character set.
	$same = $wpdb->get_var( "SELECT CAST(CONVERT(CONVERT($column USING $charset) USING utf8mb4) AS BINARY) = CAST(CONVERT($column USING utf8mb4) AS BINARY) FROM {$def['table']} WHERE " . $wpdb->prepare( "{$def['id']} = %d", $id ) );
	if ( '' !== $wpdb->last_error ) {
		throw new Qtrad_Readable_Stop( 'database' );
	}
	return '1' === (string) $same;
}

/**
 * Replace a value in one statement, only if it is still what it was and the row with the
 * original still belongs to this run. No hooks, no new modified date.
 *
 * @return int 0 or 1. After a lost connection it can be 0 although the value was written.
 */
function qtrad_readable_value_replace( $kind, $def, $id, $old, $new, $token ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table and columns come from qtrad_readable_value_kinds().
	$changed = qtrad_originals_query( $wpdb->prepare( "UPDATE {$def['table']} SET {$def['column']} = %s WHERE {$def['id']} = %d", $new, $id ) . qtrad_readable_value_where( $def, $old ) . $wpdb->prepare( " AND EXISTS (SELECT 1 FROM {$wpdb->prefix}qtrad_originals copies WHERE copies.object_type = %s AND copies.object_id = %d AND copies.token = %s LOCK IN SHARE MODE)", $kind, $id, $token ) );
	if ( $changed ) {
		$stored = qtrad_readable_value_stored( $def, $id );
		if ( $stored && $stored['value'] !== $new && 'switcher' !== $kind ) {
			if ( ! qtrad_readable_value_is_cut( $stored['value'], $new, $def ) ) {
				// Saved by somebody at this very moment. That is an edit, and it stays.
				qtrad_readable_value_clean( $kind, $def, $id );
				return 0;
			}
			// The column is too short for it, or cannot hold one of its characters, and the server has cut it. Back to what was there.
			qtrad_originals_query( $wpdb->prepare( "UPDATE {$def['table']} SET {$def['column']} = %s WHERE {$def['id']} = %d", $old, $id ) . qtrad_readable_value_where( $def, $stored['value'] ) );
			qtrad_readable_value_clean( $kind, $def, $id );
			throw new Qtrad_Readable_Stop( 'large' );
		}
		qtrad_readable_value_clean( $kind, $def, $id );
	}
	return $changed;
}

/** Whether a text is what the server makes of another it cannot hold: its beginning, or with "?" for characters. */
function qtrad_readable_value_is_cut( $stored, $sent, $def = array() ) {
	global $wpdb;
	if ( '' === $stored || $stored === $sent ) {
		// An empty text is what somebody has saved. No column cuts a text down to nothing.
		return false;
	}
	$one = preg_split( '//u', $stored, -1, PREG_SPLIT_NO_EMPTY );
	$two = preg_split( '//u', $sent, -1, PREG_SPLIT_NO_EMPTY );
	if ( ! is_array( $one ) || ! is_array( $two ) || count( $one ) > count( $two ) ) {
		return false;
	}
	foreach ( $one as $index => $character ) {
		if ( $character !== $two[ $index ] && '?' !== $character ) {
			return false;
		}
	}
	if ( count( $one ) === count( $two ) ) {
		return true;
	}
	// Shorter: cut only when it fills its column. Anything else is the beginning of the text as somebody has saved it.
	$limit = isset( $def['table'], $def['column'] ) ? $wpdb->get_col_length( $def['table'], $def['column'] ) : false;
	if ( ! is_array( $limit ) || empty( $limit['length'] ) ) {
		return true;
	}
	$size = 'byte' === $limit['type'] ? strlen( $stored ) : count( $one );
	return $size <= $limit['length'] && $size > $limit['length'] - ( 'byte' === $limit['type'] ? 4 : 1 );
}

/**
 * Whether two pieces of decoded data are the same. Objects of JSON data by their content, in any order of their
 * names; everything else exactly, so that "007" is not 7 and null is not 0.
 */
function qtrad_readable_value_same( $one, $two ) {
	if ( $one instanceof stdClass && $two instanceof stdClass ) {
		$one = get_object_vars( $one );
		$two = get_object_vars( $two );
		if ( count( $one ) !== count( $two ) ) {
			return false;
		}
		foreach ( $one as $key => $item ) {
			if ( ! array_key_exists( $key, $two ) || ! qtrad_readable_value_same( $item, $two[ $key ] ) ) {
				return false;
			}
		}
		return true;
	}
	if ( is_array( $one ) && is_array( $two ) ) {
		if ( array_keys( $one ) !== array_keys( $two ) ) {
			return false;
		}
		foreach ( $one as $key => $item ) {
			if ( ! qtrad_readable_value_same( $item, $two[ $key ] ) ) {
				return false;
			}
		}
		return true;
	}
	return $one === $two;
}

/**
 * The row a value lives in now, when a plugin has deleted it and added it again with the same text: the same name
 * and owner, the readable text, no copy of its own, and only one like it.
 *
 * @param array $row The copy.
 * @return int ID of the row, 0 without one.
 * @throws Qtrad_Readable_Stop When the database cannot be read.
 */
function qtrad_readable_value_successor( $kind, $def, $row ) {
	$ids = qtrad_readable_value_successors( $kind, $def, $row );
	return 1 === count( $ids ) ? $ids[0] : 0;
}

/**
 * The rows that can have taken the place of a value: up to two. With two, nobody can say which one it is.
 *
 * @return int[]
 * @throws Qtrad_Readable_Stop When the database cannot be read.
 */
function qtrad_readable_value_successors( $kind, $def, $row ) {
	global $wpdb;
	$map  = json_decode( $row['map'], true );
	$name = is_array( $map ) && isset( $map['name'] ) ? (string) $map['name'] : '';
	if ( '' === $name || ! in_array( $kind, array( 'option', 'postmeta', 'termmeta', 'usermeta' ), true ) || ( 'option' !== $kind && empty( $map['owner'] ) ) ) {
		return array();
	}
	// Only a row added since: one that was there already, with the same text, never had these languages.
	$top   = isset( $map['top'] ) ? (int) $map['top'] : (int) $row['object_id'];
	$owner = array( 'postmeta' => 'post_id', 'termmeta' => 'term_id', 'usermeta' => 'user_id' );
	$where = 'option' === $kind ? $wpdb->prepare( 'option_name = %s', $name ) : $wpdb->prepare( "meta_key = %s AND {$owner[ $kind ]} = %d", $name, $map['owner'] );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table and columns come from qtrad_readable_value_kinds().
	$ids = $wpdb->get_col( "SELECT {$def['id']} FROM {$def['table']} WHERE $where" . $wpdb->prepare( " AND {$def['id']} > %d", $top ) . qtrad_readable_value_where( $def, $row['written'] ) . $wpdb->prepare( " AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}qtrad_originals copies WHERE copies.object_type = %s AND copies.object_id = {$def['id']}) LIMIT 2", $kind ) );
	if ( '' !== $wpdb->last_error ) {
		throw new Qtrad_Readable_Stop( 'database' );
	}
	return array_map( 'intval', $ids );
}

/**
 * Hand the copy of a value that is gone to the row that has taken its place.
 *
 * @return int ID of that row, 0 when there is none.
 * @throws Qtrad_Readable_Stop When another run takes over, or on a database error.
 */
function qtrad_readable_value_follow( $kind, $def, $row ) {
	global $wpdb;
	$id = qtrad_readable_value_successor( $kind, $def, $row );
	if ( ! $id ) {
		return 0;
	}
	$hash = qtrad_originals_map_hash( array( 'object_id' => $id ) + $row );
	if ( ! qtrad_originals_query( $wpdb->prepare( "UPDATE IGNORE {$wpdb->prefix}qtrad_originals SET object_id = %d, map_hash = %s WHERE id = %d AND token = %s", $id, $hash, $row['id'], $row['token'] ) ) ) {
		qtrad_originals_check( array( $row ) );
		return 0;
	}
	return $id;
}

/** After a value was written past WordPress: nothing may go on showing the old one. */
function qtrad_readable_value_clean( $kind, $def, $id ) {
	$row = null;
	try {
		$row = qtrad_readable_value_stored( $def, $id );
	} catch ( Qtrad_Readable_Stop $stop ) {
		// Without the row only the caches that need no name are cleared.
		$row = null;
	}
	switch ( $kind ) {
		case 'term':
		case 'taxonomy':
			// Not clean_term_cache(): it deletes the option with the hierarchy of the taxonomy, which comes back with another ID.
			$term = 'term' === $kind ? $id : ( $row ? (int) $row['term_id'] : 0 );
			if ( $term ) {
				wp_cache_delete( $term, 'terms' );
			}
			if ( $row && isset( $row['taxonomy'] ) ) {
				wp_cache_delete( 'all_ids', $row['taxonomy'] );
				wp_cache_delete( 'get', $row['taxonomy'] );
			}
			wp_cache_set( 'last_changed', microtime(), 'terms' );
			break;
		case 'termmeta':
		case 'postmeta':
		case 'usermeta':
			$type  = substr( $kind, 0, 4 );
			$owner = $type . '_id';
			if ( $row ) {
				wp_cache_delete( (int) $row[ $owner ], $type . '_meta' );
				wp_cache_set( 'last_changed', microtime(), $type . 's' );
			}
			break;
		case 'option':
			if ( $row ) {
				wp_cache_delete( $row['option_name'], 'options' );
			}
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			break;
		default:
			clean_post_cache( $id );
	}
}

/**
 * Remove the copy of a value, as long as it belongs to this run.
 *
 * @param string|false|null $text What the value must be at this moment; false: it must be gone; null: no condition.
 * @throws Qtrad_Readable_Stop 'edited' when it is not so.
 */
function qtrad_readable_value_forget( $def, $row, $text ) {
	global $wpdb;
	$only = '';
	if ( null !== $text ) {
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table and column come from qtrad_readable_value_kinds().
		$only = ' AND ' . ( false === $text ? 'NOT ' : '' ) . "EXISTS (SELECT 1 FROM {$def['table']} WHERE " . $wpdb->prepare( "{$def['id']} = %d", $row['object_id'] ) . ( false === $text ? '' : qtrad_readable_value_where( $def, $text ) ) . ' LOCK IN SHARE MODE)';
	}
	if ( ! qtrad_originals_query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}qtrad_originals WHERE id = %d AND token = %s", $row['id'], $row['token'] ) . $only ) && qtrad_originals_check( array( $row ) ) ) {
		throw new Qtrad_Readable_Stop( 'edited' );
	}
}

/** The row of a value after this run has taken it over, null without one. */
function qtrad_readable_value_claim( $kind, $id ) {
	$rows = qtrad_originals_claim( $kind, $id );
	return $rows ? reset( $rows ) : null;
}

/* Converting. */

/**
 * Save the original of a value and read it back. The site does not change.
 *
 * @param string $kind Kind of value.
 * @param array  $row  The stored row, as qtrad_readable_value_candidates() gives it.
 * @return string Empty when saved; 'none' when there is nothing to do; else the reason why the value stays as it is.
 * @throws Qtrad_Readable_Stop When another run takes over, or on a database error.
 */
function qtrad_readable_value_save( $kind, $row ) {
	global $wpdb;
	$def = qtrad_readable_value_kind( $kind );
	$id  = (int) $row['id'];
	$new = qtrad_readable_value( $kind, $row );
	if ( ! is_array( $new ) ) {
		return null === $new ? 'none' : $new;
	}
	$old = qtrad_readable_value_claim( $kind, $id );
	if ( $old && ( 'saved' !== $old['state'] || $row['value'] === $old['written'] ) ) {
		// An older original waits to be restored.
		return 'pending';
	}
	if ( ! qtrad_readable_fits( array( $row['value'], $new['value'], $new['value'] ), 1.5 ) ) {
		return 'large';
	}
	if ( ! qtrad_readable_value_can_read( $def, $id ) ) {
		return 'charset';
	}
	$token = bin2hex( random_bytes( 16 ) );
	if ( $old ) {
		$token = $old['token'];
		qtrad_readable_value_forget( $def, $old, null );
	}
	$field = $def['column'];
	if ( isset( $new['map']['owner'] ) || 'option' === $kind ) {
		// The newest row at this moment: what takes the place of this value later has a higher ID.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table and column come from qtrad_readable_value_kinds().
		$new['map']['top'] = (int) $wpdb->get_var( "SELECT MAX({$def['id']}) FROM {$def['table']}" );
		if ( '' !== $wpdb->last_error ) {
			throw new Qtrad_Readable_Stop( 'database' );
		}
	}
	qtrad_originals_insert( $kind, $id, array( $field => $row['value'] ) + ( isset( $row['post_type'] ) ? array( 'post_type' => $row['post_type'] ) : array() ), array( $field => array( 'value' => $new['value'], 'language' => $new['language'] ) ), array( $field => $new['map'] ), 'saved', $token );
	$rows = qtrad_originals_rows( $kind, $id );
	$copy = isset( $rows[ $field ] ) ? $rows[ $field ] : null;
	if ( $copy && $copy['token'] !== $token ) {
		return 'busy';
	}
	return $copy && 1 === count( $rows ) && $copy['original'] === $row['value'] && $copy['written'] === $new['value'] && qtrad_original_is_intact( $copy ) ? '' : 'damaged';
}

/**
 * Write the readable version of a value.
 *
 * @return string Empty when written, the reason when not.
 * @throws Qtrad_Readable_Stop When another run takes over, or on a database error.
 */
function qtrad_readable_value_write( $kind, $id ) {
	$def = qtrad_readable_value_kind( $kind );
	for ( $try = 0; $try < 3; $try++ ) {
		$row = qtrad_readable_value_claim( $kind, $id );
		if ( ! $row ) {
			return 'unmarked';
		}
		if ( ! qtrad_original_is_intact( $row ) ) {
			return 'damaged';
		}
		if ( ! in_array( $row['state'], array( 'saved', 'writing', 'written' ), true ) ) {
			return 'pending';
		}
		$stored = qtrad_readable_value_stored( $def, $id );
		if ( ! $stored ) {
			return 'deleted';
		}
		if ( $stored['value'] === $row['written'] ) {
			// Written by a run that was stopped, perhaps before it could clear the cache.
			qtrad_readable_value_clean( $kind, $def, $id );
			qtrad_originals_set_state( array( $row['field'] => $row ), 'written' );
			return '';
		}
		if ( 'written' === $row['state'] ) {
			return 'pending';
		}
		if ( $stored['value'] === $row['original'] ) {
			$rows = qtrad_originals_set_state( array( $row['field'] => $row ), 'writing' );
			if ( qtrad_readable_value_replace( $kind, $def, $id, $row['original'], $row['written'], $row['token'] ) ) {
				qtrad_originals_set_state( $rows, 'written' );
				return '';
			}
			// Somebody was faster, or it was written before the connection was lost. Only if that was an edit of the value
			// with its languages, and nothing may have been written before it, can the copy be replaced.
			$stored = qtrad_readable_value_stored( $def, $id );
			if ( 'saved' === $row['state'] && $stored && $stored['value'] !== $row['written'] && ( 'switcher' === $kind || qtrad_has_lang_tags( $stored['value'] ) ) ) {
				qtrad_originals_set_state( $rows, 'saved' );
			}
			continue;
		}
		if ( 'writing' === $row['state'] ) {
			// It may have been written before the interruption and edited after it.
			return 'edited';
		}
		// Edited since its original was saved: that one is replaced.
		$reason = qtrad_readable_value_save( $kind, $stored );
		if ( '' !== $reason ) {
			if ( 'none' === $reason ) {
				// It has no languages any more.
				$row = qtrad_readable_value_claim( $kind, $id );
				if ( $row ) {
					qtrad_readable_value_forget( $def, $row, $stored['value'] );
				}
				return 'edited';
			}
			return $reason;
		}
	}
	return 'edited';
}

/** Put the original of a value back where nothing was edited since. Returns and throws as qtrad_readable_value_write(). */
function qtrad_readable_value_undo( $kind, $id ) {
	$def = qtrad_readable_value_kind( $kind );
	$row = qtrad_readable_value_claim( $kind, $id );
	if ( ! $row ) {
		return 'unmarked';
	}
	if ( ! qtrad_original_is_intact( $row ) ) {
		return 'damaged';
	}
	if ( ! in_array( $row['state'], array( 'saved', 'writing', 'written' ), true ) ) {
		return 'pending';
	}
	$stored = qtrad_readable_value_stored( $def, $id );
	if ( ! $stored ) {
		$moved = qtrad_readable_value_follow( $kind, $def, $row );
		return $moved ? qtrad_readable_value_undo( $kind, $moved ) : 'deleted';
	}
	$goal = $row['original'];
	if ( $stored['value'] === $row['written'] ) {
		qtrad_readable_value_replace( $kind, $def, $id, $row['written'], $row['original'], $row['token'] );
		$stored = qtrad_readable_value_stored( $def, $id );
	} elseif ( 'saved' === $row['state'] && $stored && ( 'switcher' === $kind || qtrad_has_lang_tags( $stored['value'] ) || ! qtrad_has_lang_tags( $row['original'] ) ) ) {
		// Never written, only edited since.
		$goal = $stored['value'];
	}
	if ( ! $stored || $stored['value'] !== $goal ) {
		return 'edited';
	}
	qtrad_readable_value_clean( $kind, $def, $id );
	qtrad_readable_value_forget( $def, $row, $goal );
	return '';
}

/* Coming back. */

/**
 * Whether a list has its items in a row, without keys of their own.
 *
 * @param array $data An array.
 */
function qtrad_readable_value_is_list( $data ) {
	return array() === $data || array_keys( $data ) === range( 0, count( $data ) - 1 );
}

/** A text of its own to tell two items of a list apart, null without one. */
function qtrad_readable_value_item_id( $item ) {
	$item = $item instanceof stdClass ? get_object_vars( $item ) : $item;
	foreach ( is_array( $item ) ? array( 'id', '_id', 'ID', 'key', 'uid', 'slug', 'name' ) : array() as $key ) {
		if ( isset( $item[ $key ] ) && ( is_string( $item[ $key ] ) || is_int( $item[ $key ] ) ) && '' !== (string) $item[ $key ] ) {
			return $key . ':' . $item[ $key ];
		}
	}
	return null;
}

/**
 * Put a new text for one language into a value with markers. Every other language reads as before.
 *
 * @return string|null Null when that cannot be done safely.
 */
function qtrad_readable_value_put( $original, $lang, $text ) {
	if ( preg_match( '/<!--:(?:[a-z]{2,3})?-->|\[:(?:[a-z]{2,3})?\]|\{:(?:[a-z]{2,3})?\}/i', $text ) ) {
		return null;
	}
	$blocks = qtrad_language_blocks( $original );
	$found  = array();
	$texts  = qtrad_split_blocks( $blocks, array(), $found, false );
	$before = array();
	foreach ( array_keys( $texts ) as $code ) {
		$before[ $code ] = qtrad_readable_text( $blocks, $code )['text'];
	}
	$mine   = qtrad_readable_text( $blocks, $lang );
	$result = null;
	if ( 1 === count( $mine['own'] ) && array( 0, strlen( $mine['text'] ) ) === $mine['own'][0] && '' !== $text ) {
		// One part and nothing shared: only this part changes, and every other byte stays.
		$current = '';
		foreach ( $blocks as $index => $block ) {
			if ( preg_match( '/^(?:<!--:|\[:|\{:)([a-z]{2,3})?(?:-->|\]|\})$/iD', $block, $match ) ) {
				$current = isset( $match[1] ) ? strtolower( $match[1] ) : '';
			} elseif ( $current === $lang ) {
				$blocks[ $index ] = $text;
				$result           = implode( '', $blocks );
				break;
			}
		}
	}
	if ( null === $result ) {
		$all          = $before;
		$all[ $lang ] = $text;
		$format       = qtrad_detect_format( $original );
		$result       = qtrad_join( $all, $format ? $format : 'bracket', array_keys( $all ), true );
	}
	// Read it as qTrad will: the new text for this language, and for every other one what it had.
	$blocks = qtrad_language_blocks( $result );
	if ( qtrad_readable_text( $blocks, $lang )['text'] !== $text ) {
		return null;
	}
	foreach ( $before as $code => $was ) {
		if ( $code !== $lang && qtrad_readable_text( $blocks, $code )['text'] !== $was ) {
			return null;
		}
	}
	return $result;
}

/**
 * Merge an edit made without qTrad into the original of a value.
 *
 * @param string   $original The value before it was made readable.
 * @param string   $written  Its readable version.
 * @param string   $current  What is stored now.
 * @param string   $default  Default language when it was made readable.
 * @param string[] $enabled  Enabled languages then.
 * @return array value; asked: whether somebody has to decide, the value being the original then.
 */
function qtrad_readable_value_merge( $original, $written, $current, $default, $enabled ) {
	if ( $current === $written ) {
		return array( 'value' => $original, 'asked' => false );
	}
	// A large value whose merge once ended the whole request, by the time limit or the memory limit, is not merged
	// again: the original stays and somebody is asked. Every value after it would wait forever else.
	$long  = strlen( $original ) + strlen( $current ) > 50000;
	$note  = 'v' . md5( $original . "\0" . $current );
	$tried = $long ? (array) get_option( 'qtrad_readable_slow', array() ) : array();
	if ( isset( $tried[ $note ] ) ) {
		unset( $tried[ $note ] );
		if ( $tried ) {
			update_option( 'qtrad_readable_slow', $tried, false );
		} else {
			delete_option( 'qtrad_readable_slow' );
		}
		return array( 'value' => $original, 'asked' => true );
	}
	if ( $long ) {
		update_option( 'qtrad_readable_slow', $tried + array( $note => time() ), false );
	}
	try {
		return array( 'value' => qtrad_readable_value_merged( $original, $written, $current, $default, $enabled, 0 ), 'asked' => false );
	} catch ( Qtrad_Readable_Stop $stop ) {
		return array( 'value' => $original, 'asked' => true );
	} finally {
		if ( $long ) {
			$tried = (array) get_option( 'qtrad_readable_slow', array() );
			unset( $tried[ $note ] );
			if ( $tried ) {
				update_option( 'qtrad_readable_slow', $tried, false );
			} else {
				delete_option( 'qtrad_readable_slow' );
			}
		}
	}
}

/**
 * The same for one text, or for a value inside another.
 *
 * @throws Qtrad_Readable_Stop When the language of an edit is not certain.
 */
function qtrad_readable_value_merged( $original, $written, $current, $default, $enabled, $depth ) {
	if ( $current === $written ) {
		return $original;
	}
	if ( ! qtrad_has_lang_tags( $original ) ) {
		return $current;
	}
	if ( qtrad_has_lang_tags( $current ) ) {
		// An import, or an older version put back. Which one counts is not certain.
		throw new Qtrad_Readable_Stop( 'marked' );
	}
	$decoded = $depth < 5 ? qtrad_readable_value_decode( $original ) : null;
	if ( null === $decoded ) {
		$text   = qtrad_readable_value_text( $original, $default, $enabled );
		// Data where a text was is no edit of that text.
		$result = is_array( $text ) && null === qtrad_readable_value_decode( $current ) ? qtrad_readable_value_put( $original, $text['language'], $current ) : null;
		if ( null === $result ) {
			throw new Qtrad_Readable_Stop( 'asked' );
		}
		return $result;
	}
	$now = qtrad_readable_value_decode( $current );
	$was = qtrad_readable_value_decode( $written );
	if ( ! is_array( $decoded ) || ! is_array( $now ) || ! is_array( $was ) || $now['format'] !== $decoded['format'] || $was['format'] !== $decoded['format'] ) {
		throw new Qtrad_Readable_Stop( 'asked' );
	}
	// The readable texts of everything in it that has languages. One of them standing in the place of another one
	// afterwards is an exchange, or typed again by chance, and nobody can tell whose translations those are.
	// Also how often each text stood anywhere in it and stands in it now: a text that is gone from its place but still
	// there as often as before has gone to another place.
	// One count for the whole value, also for data that stands in it as text: a value inside another one looks at the same places.
	$outer = empty( $GLOBALS['qtrad_readable_value_texts'] );
	if ( $outer ) {
		// And every text that stands at a place now where it did not stand before, also inside data that is stored as text.
		$before = array();
		$after  = array();
		qtrad_readable_value_paths( $was['data'], '', $before );
		qtrad_readable_value_paths( $now['data'], '', $after );
		$fresh = array();
		foreach ( $after as $path => $text ) {
			if ( ! isset( $before[ $path ] ) || $before[ $path ] !== $text ) {
				$fresh[ $text ] = true;
			}
		}
		// And how often each text stood and stands: rows of a list are found by what they call themselves, so a text can
		// stay at its place in the list while its row has become another one.
		$GLOBALS['qtrad_readable_value_texts'][] = array( qtrad_readable_value_texts( $decoded['data'], $was['data'] ), $fresh, array_count_values( $before ), array_count_values( $after ) );
	}
	try {
		$merged = qtrad_readable_value_merged_data( $decoded['data'], $was['data'], $now['data'], $default, $enabled, $depth );
	} finally {
		if ( $outer ) {
			array_pop( $GLOBALS['qtrad_readable_value_texts'] );
		}
	}
	return qtrad_readable_value_encode( $merged, $decoded['format'] );
}

/**
 * A text that is the same for two values exactly when qtrad_readable_value_same() says so: objects by what they hold
 * in any order, arrays with their keys in order, everything else with its type.
 */
function qtrad_readable_value_hash( $value ) {
	if ( $value instanceof stdClass ) {
		$vars = get_object_vars( $value );
		ksort( $vars, SORT_STRING );
		return 'o{' . implode( ',', array_map( function ( $key, $item ) { return strlen( $key ) . ':' . $key . '=' . qtrad_readable_value_hash( $item ); }, array_map( 'strval', array_keys( $vars ) ), $vars ) ) . '}';
	}
	if ( is_array( $value ) ) {
		return 'a{' . implode( ',', array_map( function ( $key, $item ) { return ( is_int( $key ) ? 'i' : 's' . strlen( $key ) . ':' ) . $key . '=' . qtrad_readable_value_hash( $item ); }, array_keys( $value ), $value ) ) . '}';
	}
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Only to tell values apart, never stored.
	return is_string( $value ) ? 's' . strlen( $value ) . ':' . $value : serialize( $value );
}

/**
 * Whether a readable text that is gone from its place stands at a place now where it did not stand before, or is
 * still there as often as it was. A copy of it that was there all the time does not count by itself.
 */
function qtrad_readable_value_went( $text ) {
	$known = empty( $GLOBALS['qtrad_readable_value_texts'] ) ? null : end( $GLOBALS['qtrad_readable_value_texts'] );
	if ( ! $known || '' === trim( $text ) ) {
		return false;
	}
	return isset( $known[1][ $text ] ) || ( isset( $known[3][ $text ] ) && $known[3][ $text ] >= ( isset( $known[2][ $text ] ) ? $known[2][ $text ] : 0 ) );
}

/**
 * Every text in data by its place: the keys that lead to it, also into data that is stored as text.
 *
 * @param string[] $paths Filled: place => text.
 */
function qtrad_readable_value_paths( $data, $place, &$paths, $depth = 0 ) {
	if ( is_string( $data ) ) {
		$paths[ $place ] = $data;
		$inner           = $depth < 5 ? qtrad_readable_value_decode( $data ) : null;
		if ( is_array( $inner ) ) {
			qtrad_readable_value_paths( $inner['data'], md5( $place . "\0#" ), $paths, $depth + 1 );
		}
		return;
	}
	foreach ( $data instanceof stdClass ? get_object_vars( $data ) : ( is_array( $data ) ? $data : array() ) as $key => $item ) {
		// As a hash, so that a place deep inside does not need a longer name than one on top.
		qtrad_readable_value_paths( $item, md5( $place . "\0" . $key ), $paths, $depth );
	}
}

/**
 * How often each readable text stands in data, counting only texts whose original has languages.
 *
 * @return int[]
 */
function qtrad_readable_value_texts( $original, $written, &$texts = array(), $depth = 0 ) {
	if ( is_string( $original ) ) {
		if ( is_string( $written ) && qtrad_has_lang_tags( $original ) ) {
			$texts[ $written ] = ( isset( $texts[ $written ] ) ? $texts[ $written ] : 0 ) + 1;
			$inner             = $depth < 5 ? array( qtrad_readable_value_decode( $original ), qtrad_readable_value_decode( $written ) ) : array( null, null );
			if ( is_array( $inner[0] ) && is_array( $inner[1] ) ) {
				qtrad_readable_value_texts( $inner[0]['data'], $inner[1]['data'], $texts, $depth + 1 );
			}
		}
		return $texts;
	}
	$old = $original instanceof stdClass ? get_object_vars( $original ) : $original;
	$was = $written instanceof stdClass ? get_object_vars( $written ) : $written;
	foreach ( is_array( $old ) && is_array( $was ) ? $old : array() as $key => $item ) {
		if ( array_key_exists( $key, $was ) ) {
			qtrad_readable_value_texts( $item, $was[ $key ], $texts, $depth );
		}
	}
	return $texts;
}

/** Whether data holds a text with markers. */
function qtrad_readable_value_data_is_marked( $data ) {
	if ( is_string( $data ) ) {
		return qtrad_has_lang_tags( $data );
	}
	foreach ( is_array( $data ) || $data instanceof stdClass ? $data : array() as $item ) {
		if ( qtrad_readable_value_data_is_marked( $item ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Merge decoded data, text by text, matched by its key.
 *
 * @throws Qtrad_Readable_Stop When the language of an edit is not certain.
 */
function qtrad_readable_value_merged_data( $original, $written, $current, $default, $enabled, $depth ) {
	if ( qtrad_readable_value_same( $current, $written ) ) {
		return $original;
	}
	if ( ! qtrad_readable_value_data_is_marked( $original ) ) {
		return $current;
	}
	if ( is_string( $original ) ) {
		if ( ! is_string( $current ) || ! is_string( $written ) ) {
			throw new Qtrad_Readable_Stop( 'asked' );
		}
		$texts = empty( $GLOBALS['qtrad_readable_value_texts'] ) ? array() : end( $GLOBALS['qtrad_readable_value_texts'] )[0];
		if ( ( '' !== trim( $current ) && isset( $texts[ $current ] ) ) || qtrad_readable_value_went( $written ) ) {
			// Not the text this place had, but the one of another place with languages; or the text this place had stands
			// somewhere else now. The original stays, and somebody is asked.
			throw new Qtrad_Readable_Stop( 'asked' );
		}
		return qtrad_readable_value_merged( $original, $written, $current, $default, $enabled, $depth + 1 );
	}
	$is_object = $original instanceof stdClass;
	if ( $is_object !== ( $current instanceof stdClass ) || $is_object !== ( $written instanceof stdClass ) || ( ! $is_object && ( ! is_array( $current ) || ! is_array( $written ) ) ) ) {
		throw new Qtrad_Readable_Stop( 'asked' );
	}
	$old = $is_object ? get_object_vars( $original ) : $original;
	$was = $is_object ? get_object_vars( $written ) : $written;
	$now = $is_object ? get_object_vars( $current ) : $current;
	$numbered = function ( $data ) { return ! array_filter( array_keys( $data ), 'is_string' ); };
	$moved    = function ( $was, $now ) {
		$places = array();
		foreach ( $was as $place => $candidate ) {
			$places[ qtrad_readable_value_hash( $candidate ) ][] = $place;
		}
		foreach ( $now as $key => $item ) {
			$hash = qtrad_readable_value_hash( $item );
			if ( isset( $places[ $hash ] ) && ( count( $places[ $hash ] ) > 1 || $places[ $hash ][0] !== $key ) && ! ( array_key_exists( $key, $was ) && qtrad_readable_value_same( $item, $was[ $key ] ) ) ) {
				return true;
			}
		}
		return false;
	};
	if ( ! $is_object && qtrad_readable_value_is_list( $old ) && qtrad_readable_value_is_list( $now ) ) {
		$result = qtrad_readable_value_merged_list( $old, $was, $now, $default, $enabled, $depth );
	} elseif ( ! $is_object && $old && $now && $numbered( $old ) && $numbered( $now ) && array_keys( $old ) === array_keys( $was ) && array_keys( $old ) !== array_keys( $now ) && ( qtrad_readable_value_is_list( $now ) || max( array_keys( $old ) ) - min( array_keys( $old ) ) + 1 === count( $old ) || $moved( $was, $now ) ) ) {
		// Numbers in a row that are not the same ones any more: a list that was counted again. Its items are found as in
		// a list. Numbers with gaps that do not come back from zero are IDs, and those stay with their items, unless an
		// item that was not edited is under another number now.
		$result = array_combine( array_keys( $now ), qtrad_readable_value_merged_list( array_values( $old ), array_values( $was ), array_values( $now ), $default, $enabled, $depth ) );
	} else {
		// By key. What was added without qTrad stays, and what was removed stays away, unless its text stands somewhere else now.
		foreach ( array_diff_key( $old, $now ) as $key => $item ) {
			foreach ( array_key_exists( $key, $was ) && qtrad_readable_value_data_is_marked( $item ) ? array_keys( qtrad_readable_value_texts( $item, $was[ $key ] ) ) : array() as $text ) {
				if ( qtrad_readable_value_went( (string) $text ) ) {
					throw new Qtrad_Readable_Stop( 'asked' );
				}
			}
		}
		$result = array();
		foreach ( $now as $key => $item ) {
			$result[ $key ] = array_key_exists( $key, $old ) && array_key_exists( $key, $was ) ? qtrad_readable_value_merged_data( $old[ $key ], $was[ $key ], $item, $default, $enabled, $depth ) : $item;
		}
	}
	return $is_object ? (object) $result : $result;
}

/**
 * Merge a list without keys. An item is the one it was when it is unchanged and there is only one like it, or
 * when it says by itself which one it is. Position alone is not enough.
 *
 * @throws Qtrad_Readable_Stop When an item with translations cannot be found again.
 */
function qtrad_readable_value_merged_list( $old, $was, $now, $default, $enabled, $depth ) {
	$result = array();
	$taken  = array();
	$open   = array();
	// By what each item is, so that a long list is not compared item with item.
	$places = array();
	$counts = array();
	$hashes = array();
	foreach ( $was as $place => $candidate ) {
		$places[ qtrad_readable_value_hash( $candidate ) ][] = $place;
	}
	foreach ( $now as $index => $item ) {
		$hashes[ $index ]            = qtrad_readable_value_hash( $item );
		$counts[ $hashes[ $index ] ] = ( isset( $counts[ $hashes[ $index ] ] ) ? $counts[ $hashes[ $index ] ] : 0 ) + 1;
	}
	foreach ( $now as $index => $item ) {
		$like  = isset( $places[ $hashes[ $index ] ] ) ? $places[ $hashes[ $index ] ] : array();
		$twins = $counts[ $hashes[ $index ] ];
		if ( 1 === count( $like ) && 1 === $twins && array_key_exists( $like[0], $old ) ) {
			$result[ $index ]  = $old[ $like[0] ];
			$taken[ $like[0] ] = true;
		} else {
			$open[] = $index;
		}
	}
	$left = array_diff_key( $old, $taken );
	if ( $open && qtrad_readable_value_data_is_marked( $left ) ) {
		// Edited or new items, and items with translations that were not found: by what they call themselves.
		$names = array();
		foreach ( $left as $place => $item ) {
			// As it is called without qTrad: a name can have languages.
			$name = qtrad_readable_value_item_id( array_key_exists( $place, $was ) ? $was[ $place ] : $item );
			if ( null === $name || isset( $names[ $name ] ) ) {
				if ( qtrad_readable_value_data_is_marked( $item ) ) {
					throw new Qtrad_Readable_Stop( 'asked' );
				}
				continue;
			}
			$names[ $name ] = $place;
		}
		$seen = array();
		foreach ( $open as $index ) {
			$name = qtrad_readable_value_item_id( $now[ $index ] );
			if ( null !== $name && isset( $seen[ $name ] ) ) {
				throw new Qtrad_Readable_Stop( 'asked' );
			}
			$seen[ (string) $name ] = true;
			if ( null !== $name && isset( $names[ $name ] ) && array_key_exists( $names[ $name ], $was ) ) {
				$result[ $index ] = qtrad_readable_value_merged_data( $old[ $names[ $name ] ], $was[ $names[ $name ] ], $now[ $index ], $default, $enabled, $depth );
				unset( $left[ $names[ $name ] ] );
			} elseif ( null === $name ) {
				// It could be an edited item that had translations.
				throw new Qtrad_Readable_Stop( 'asked' );
			} else {
				$result[ $index ] = $now[ $index ];
				$new              = true;
			}
		}
		if ( ! empty( $new ) && qtrad_readable_value_data_is_marked( $left ) ) {
			// A new item, and an item with translations that is gone: it can be that one under another name.
			throw new Qtrad_Readable_Stop( 'asked' );
		}
	} else {
		foreach ( $open as $index ) {
			$result[ $index ] = $now[ $index ];
		}
	}
	foreach ( $left as $place => $item ) {
		// An item with languages that is gone from the list, while its text stands at a place where it did not stand before.
		foreach ( array_key_exists( $place, $was ) && qtrad_readable_value_data_is_marked( $item ) ? array_keys( qtrad_readable_value_texts( $item, $was[ $place ] ) ) : array() as $text ) {
			if ( qtrad_readable_value_went( (string) $text ) ) {
				throw new Qtrad_Readable_Stop( 'asked' );
			}
		}
	}
	ksort( $result );
	return array_values( $result );
}

/** The question about a value, as the review list keeps it. */
function qtrad_readable_value_question( $row, $reason, $old, $new ) {
	return array( 'key' => substr( hash( 'sha256', $row['object_type'] . ',' . $row['object_id'] . ',' . $reason . ',' . $old . ',' . $new ), 0, 16 ), 'field' => $row['field'], 'reason' => $reason, 'language' => '', 'old' => $old, 'new' => $new, 'answers' => array( 'replace', 'discard' ), 'answer' => '', 'site' => array( 'home' => get_option( 'home' ), 'siteurl' => get_option( 'siteurl' ) ) );
}

/**
 * Restore one value.
 *
 * @return array|false state: 'done', 'review' (a question waits), 'unmarked', 'damaged', 'deleted', 'large', 'edited' or 'busy'. False on a database error.
 */
function qtrad_readable_value_restore( $kind, $id ) {
	try {
		return array( 'state' => qtrad_readable_value_try_restore( $kind, $id ) );
	} catch ( Qtrad_Readable_Stop $stop ) {
		return 'database' === $stop->getMessage() ? false : array( 'state' => $stop->getMessage() );
	}
}

function qtrad_readable_value_try_restore( $kind, $id ) {
	global $wpdb;
	$def = qtrad_readable_value_kind( $kind );
	if ( ! $def ) {
		// A kind this site does not have any more, the custom fields of users in a network for example.
		return 'unmarked';
	}
	for ( $try = 0; $try < 3; $try++ ) {
		$row = qtrad_readable_value_claim( $kind, $id );
		if ( ! $row ) {
			return 'unmarked';
		}
		if ( ! qtrad_original_is_intact( $row ) ) {
			return 'damaged';
		}
		$stored = qtrad_readable_value_stored( $def, $id );
		if ( ! $stored ) {
			$moved = qtrad_readable_value_follow( $kind, $def, $row );
			if ( $moved ) {
				return qtrad_readable_value_try_restore( $kind, $moved );
			}
			// Perhaps it is only being imported. The copy goes with "Delete originals".
			return 'deleted';
		}
		$current = $stored['value'];
		$bare = 'switcher' !== $kind && qtrad_has_lang_tags( $row['original'] ) && ! qtrad_has_lang_tags( $current );
		if ( ( 'saved' === $row['state'] && $current !== $row['written'] && ! $bare ) || ( $current === $row['original'] && in_array( $row['state'], array( 'saved', 'writing', 'written' ), true ) ) ) {
			// Never changed, or the original is there already.
			qtrad_readable_value_forget( $def, $row, $current );
			return 'done';
		}
		if ( 'review' === $row['state'] ) {
			return 'review';
		}
		if ( 'answering' === $row['state'] ) {
			// Stopped while an answer was written: it is finished now.
			foreach ( (array) json_decode( $row['questions'], true ) as $question ) {
				if ( '' !== $question['answer'] ) {
					$state = qtrad_readable_value_answer( $kind, $id, $question['key'], $question['answer'] );
					if ( false === $state ) {
						throw new Qtrad_Readable_Stop( 'database' );
					}
					return 'edited' === $state ? 'review' : $state;
				}
			}
			return 'review';
		}
		if ( 'restoring' === $row['state'] ) {
			// Not the beginning of it only: a column that was too short for it.
			$cut = qtrad_readable_value_is_cut( $current, $row['restored'], $def );
			if ( $cut && 'switcher' !== $kind ) {
				// Stopped between writing it and reading it back. What was there comes back, as it would have then.
				qtrad_originals_query( $wpdb->prepare( "UPDATE {$def['table']} SET {$def['column']} = %s WHERE {$def['id']} = %d", $row['edited'], $id ) . qtrad_readable_value_where( $def, $current ) );
				qtrad_readable_value_clean( $kind, $def, $id );
				throw new Qtrad_Readable_Stop( 'large' );
			}
			if ( $current === $row['restored'] || ( $current !== $row['edited'] && ! $cut && qtrad_has_lang_tags( $row['restored'] ) && qtrad_has_lang_tags( $current ) ) ) {
				// Written before the run was stopped, and perhaps edited since with its languages.
				return qtrad_readable_value_finish( $kind, $def, $row, $current );
			}
		}
		if ( ! qtrad_readable_fits( array( $row['original'], $row['written'], $current ) ) ) {
			return 'large';
		}
		$map     = json_decode( $row['map'], true );
		$enabled = isset( $map['languages'] ) && is_array( $map['languages'] ) ? array_values( array_filter( $map['languages'], 'is_string' ) ) : array_values( qtrad_enabled_languages() );
		if ( 'switcher' === $kind ) {
			// Put back only where nobody has changed the item since.
			$merged = array( 'value' => $current === $row['written'] ? $row['original'] : $current, 'asked' => false );
		} else {
			$merged = qtrad_readable_value_merge( $row['original'], $row['written'], $current, $row['language'], $enabled );
		}
		$questions = array();
		if ( $merged['asked'] ) {
			if ( qtrad_has_lang_tags( $current ) ) {
				// What is there has languages of its own. It stays, and the original waits beside it.
				$merged['value'] = $current;
				$questions[]     = qtrad_readable_value_question( $row, 'marked', $current, $row['original'] );
			} else {
				$questions[] = qtrad_readable_value_question( $row, 'value', $row['original'], $current );
			}
		}
		$row = array( 'edited' => $current, 'restored' => $merged['value'], 'questions' => qtrad_readable_json( $questions ), 'state' => 'restoring' ) + $row;
		qtrad_originals_save_review( $row );
		if ( $merged['value'] === $current || qtrad_readable_value_replace( $kind, $def, $id, $current, $merged['value'], $row['token'] ) ) {
			return qtrad_readable_value_finish( $kind, $def, $row, $merged['value'] );
		}
		// Somebody saved it at this moment, and that value is merged instead.
	}
	return 'edited';
}

/** After a value was restored: its copy goes, or stays with its question. */
function qtrad_readable_value_finish( $kind, $def, $row, $value ) {
	qtrad_readable_value_clean( $kind, $def, (int) $row['object_id'] );
	$questions = json_decode( $row['questions'], true );
	if ( is_array( $questions ) && array_filter( $questions, function ( $question ) { return '' === $question['answer']; } ) ) {
		qtrad_originals_save_review( array( 'state' => 'review' ) + $row );
		return 'review';
	}
	qtrad_readable_value_forget( $def, $row, $value );
	return 'done';
}

/** @return array[]|false The questions about a value, answered ones included. */
function qtrad_readable_value_questions( $kind, $id ) {
	try {
		$rows = qtrad_originals_rows( $kind, $id );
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
 * Answer the question about a value.
 *
 * @param string $kind   Kind of value.
 * @param int    $id     ID of the value.
 * @param string $key    Key of the question.
 * @param string $answer 'replace': the text under 'new' takes the place of the one under 'old'; 'discard': it is dropped.
 * @return string|false 'done'; 'invalid', 'damaged', 'busy', 'deleted', or 'edited' when the value has been changed since,
 *                      which leaves the question open. False on a database error.
 */
function qtrad_readable_value_answer( $kind, $id, $key, $answer ) {
	try {
		$def = qtrad_readable_value_kind( $kind );
		$row = $def ? qtrad_readable_value_claim( $kind, $id ) : null;
		if ( ! $row || ! in_array( $answer, array( 'replace', 'discard' ), true ) ) {
			return 'invalid';
		}
		if ( ! qtrad_original_is_intact( $row ) ) {
			return 'damaged';
		}
		$questions = json_decode( $row['questions'], true );
		$question  = null;
		foreach ( is_array( $questions ) ? $questions : array() as $index => $one ) {
			if ( $one['key'] === $key && ( '' === $one['answer'] || $one['answer'] === $answer ) ) {
				$question = $index;
			}
		}
		if ( null === $question || ! in_array( $row['state'], array( 'review', 'answering' ), true ) ) {
			return 'invalid';
		}
		$stored = qtrad_readable_value_stored( $def, $id );
		if ( ! $stored ) {
			return 'deleted';
		}
		$old  = $questions[ $question ]['old'];
		$new  = $questions[ $question ]['new'];
		// "Discard" keeps what is there, whatever it is by now.
		$goal = 'replace' === $answer ? $new : $stored['value'];
		// The answer first, so that a run that is stopped here can finish it.
		$questions[ $question ]['answer'] = $answer;
		$row                              = array( 'questions' => qtrad_readable_json( $questions ), 'state' => 'answering' ) + $row;
		if ( $stored['value'] !== $goal ) {
			if ( $stored['value'] !== $old ) {
				return 'edited';
			}
			qtrad_originals_save_review( $row );
			if ( ! qtrad_readable_value_replace( $kind, $def, $id, $old, $goal, $row['token'] ) ) {
				$questions[ $question ]['answer'] = '';
				qtrad_originals_save_review( array( 'questions' => qtrad_readable_json( $questions ), 'state' => 'review' ) + $row );
				return 'edited';
			}
		} else {
			qtrad_originals_save_review( $row );
		}
		qtrad_readable_value_clean( $kind, $def, $id );
		qtrad_readable_value_forget( $def, $row, $goal );
		return 'done';
	} catch ( Qtrad_Readable_Stop $stop ) {
		return 'database' === $stop->getMessage() ? false : $stop->getMessage();
	}
}

/* Batches. */

/**
 * What a conversion of the values of one kind would do. Changes nothing.
 *
 * @return array|false next: ID to go on after, 0 at the end; values: how many change; skipped: list of array( ID, name, reason ).
 */
function qtrad_readable_values_preview( $kind, $after = 0, $limit = 50 ) {
	return qtrad_readable_values_first( $kind, $after, $limit, false );
}

/**
 * First pass: save the originals of a batch of values. The site does not change.
 *
 * @return array|false As qtrad_readable_values_preview(), with the values saved.
 */
function qtrad_readable_values_save( $kind, $after = 0, $limit = 50 ) {
	return qtrad_readable_values_first( $kind, $after, $limit, true );
}

function qtrad_readable_values_first( $kind, $after, $limit, $save ) {
	$rows = qtrad_readable_value_candidates( $kind, $after, $limit );
	if ( false === $rows ) {
		return false;
	}
	$report = array( 'next' => 0, 'values' => 0, 'skipped' => array() );
	foreach ( $rows as $row ) {
		$row['value'] = (string) $row['value'];
		try {
			if ( $save ) {
				$reason = qtrad_readable_value_save( $kind, $row );
			} else {
				$new    = qtrad_readable_value( $kind, $row );
				$reason = is_array( $new ) ? ( qtrad_readable_fits( array( $row['value'], $new['value'], $new['value'] ), 1.5 ) ? '' : 'large' ) : ( null === $new ? 'none' : $new );
			}
		} catch ( Qtrad_Readable_Stop $stop ) {
			$reason = $stop->getMessage();
			if ( 'database' === $reason && ! qtrad_readable_goes_on() ) {
				return false;
			}
		}
		if ( '' === $reason ) {
			++$report['values'];
		} elseif ( 'none' !== $reason ) {
			$report['skipped'][] = array( (int) $row['id'], qtrad_readable_value_name( $row ), $reason );
		}
	}
	$report['next'] = count( $rows ) === (int) $limit ? (int) $row['id'] : 0;
	return $report;
}

/**
 * IDs of the values of one kind with a copy.
 *
 * @param string[]|false $states In one of these states; false: all.
 * @return int[]|false
 */
function qtrad_readable_values_with_copies( $kind, $states, $after, $limit ) {
	global $wpdb;
	$in = '';
	foreach ( $states ? $states : array() as $state ) {
		$in .= ( '' === $in ? '' : ',' ) . $wpdb->prepare( '%s', $state );
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table. The states are prepared above.
	$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT object_id FROM {$wpdb->prefix}qtrad_originals WHERE object_type = %s AND object_id > %d", $kind, $after ) . ( false === $states ? '' : " AND state IN ($in)" ) . $wpdb->prepare( ' ORDER BY object_id LIMIT %d', $limit ) );
	return '' === $wpdb->last_error ? array_map( 'intval', $ids ) : false;
}

/**
 * Second pass: write the readable versions of a batch of values, or go on after an interruption.
 *
 * @return array|false next; written; skipped: list of array( ID, '', reason ).
 */
function qtrad_readable_values_write( $kind, $after = 0, $limit = 50 ) {
	return qtrad_readable_values_batch( $kind, array( 'saved', 'writing' ), 'qtrad_readable_value_write', $after, $limit );
}

/** Put the originals of a batch of values back where nothing was edited since. */
function qtrad_readable_values_undo( $kind, $after = 0, $limit = 50 ) {
	return qtrad_readable_values_batch( $kind, array( 'saved', 'writing', 'written' ), 'qtrad_readable_value_undo', $after, $limit );
}

function qtrad_readable_values_batch( $kind, $states, $callback, $after, $limit ) {
	$ids = qtrad_readable_values_with_copies( $kind, $states, $after, $limit );
	if ( false === $ids ) {
		return false;
	}
	$report = array( 'next' => 0, 'written' => 0, 'skipped' => array() );
	foreach ( $ids as $id ) {
		try {
			$reason = call_user_func( $callback, $kind, $id );
		} catch ( Qtrad_Readable_Stop $stop ) {
			$reason = $stop->getMessage();
		}
		if ( 'database' === $reason && ! qtrad_readable_goes_on() ) {
			return false;
		}
		if ( '' === $reason ) {
			++$report['written'];
		} else {
			$report['skipped'][] = array( $id, '', $reason );
		}
	}
	$report['next'] = count( $ids ) === (int) $limit ? $id : 0;
	return $report;
}

/**
 * Restore a batch of values.
 *
 * @return array|false next; restored; review: values with a question; skipped: list of array( ID, '', state ).
 */
function qtrad_readable_values_restore( $kind, $after = 0, $limit = 50 ) {
	$ids = qtrad_readable_values_with_copies( $kind, array( 'saved', 'writing', 'written', 'restoring', 'answering' ), $after, $limit );
	if ( false === $ids ) {
		return false;
	}
	$report = array( 'next' => 0, 'restored' => 0, 'review' => 0, 'skipped' => array() );
	foreach ( $ids as $id ) {
		$result = qtrad_readable_value_restore( $kind, $id );
		if ( false === $result ) {
			if ( ! qtrad_readable_goes_on() ) {
				return false;
			}
			$result = array( 'state' => 'database' );
		}
		if ( 'done' === $result['state'] ) {
			++$report['restored'];
		} elseif ( 'review' === $result['state'] ) {
			++$report['review'];
		} else {
			$report['skipped'][] = array( $id, '', $result['state'] );
		}
	}
	$report['next'] = count( $ids ) === (int) $limit ? $id : 0;
	return $report;
}

/**
 * What would be lost with the copies of the values.
 *
 * @param bool $delete Whether to remove the copies nobody needs.
 * @return array|false waiting: values not restored yet; questions: open ones; damaged; other: copies nobody needs any more.
 */
function qtrad_readable_values_count( $delete = false ) {
	global $wpdb;
	$count = array( 'waiting' => 0, 'questions' => 0, 'damaged' => 0, 'other' => 0 );
	$after = 0;
	do {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}qtrad_originals WHERE object_type <> 'post' AND id > %d ORDER BY id LIMIT 50", $after ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			return false;
		}
		foreach ( $rows as $row ) {
			$after = (int) $row['id'];
			$def   = qtrad_readable_value_kind( $row['object_type'] );
			if ( ! qtrad_original_is_intact( $row ) ) {
				++$count['damaged'];
				continue;
			}
			try {
				$stored = $def ? qtrad_readable_value_stored( $def, (int) $row['object_id'] ) : null;
			} catch ( Qtrad_Readable_Stop $stop ) {
				return false;
			}
			try {
				$moved = ! $stored && $def && qtrad_readable_value_successors( $row['object_type'], $def, $row );
			} catch ( Qtrad_Readable_Stop $stop ) {
				return false;
			}
			if ( $moved ) {
				++$count['waiting'];
			} elseif ( ! $stored || ( 'saved' === $row['state'] && $stored['value'] !== $row['written'] && ( 'switcher' === $row['object_type'] || ! qtrad_has_lang_tags( $row['original'] ) || qtrad_has_lang_tags( $stored['value'] ) ) ) ) {
				++$count['other'];
				if ( $delete ) {
					try {
						$mine = qtrad_originals_claim( $row['object_type'], (int) $row['object_id'] );
						$mine = $mine ? reset( $mine ) : null;
						if ( $mine && $def ) {
							qtrad_readable_value_forget( $def, $mine, $stored ? $stored['value'] : false );
						}
					} catch ( Qtrad_Readable_Stop $stop ) {
						if ( 'database' === $stop->getMessage() ) {
							return false;
						}
						// Edited or taken over at this moment: the copy stays.
						--$count['other'];
						++$count['waiting'];
					}
				}
			} elseif ( in_array( $row['state'], array( 'review', 'answering' ), true ) ) {
				$questions           = json_decode( $row['questions'], true );
				$count['questions'] += is_array( $questions ) ? count( array_filter( $questions, function ( $question ) { return '' === $question['answer']; } ) ) : 0;
				$count['waiting']   += 'answering' === $row['state'] ? 1 : 0;
			} else {
				++$count['waiting'];
			}
		}
	} while ( $rows );
	return $count;
}

/**
 * What has language markers and is not made readable: revisions, and the tables of other plugins.
 * For the report before converting. Changes nothing.
 *
 * @return array[]|false List of array( what, rows ): 'revisions', or the name of a table. Rows is null for a
 *                       table that is too large to be looked through here.
 */
function qtrad_readable_unchanged() {
	global $wpdb;
	$list = array();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A count for the report.
	$revisions = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision' AND ( INSTR(post_title, '[:') OR INSTR(post_title, '{:') OR INSTR(post_title, '<!--:') OR INSTR(post_content, '[:') OR INSTR(post_content, '{:') OR INSTR(post_content, '<!--:') OR INSTR(post_excerpt, '[:') OR INSTR(post_excerpt, '{:') OR INSTR(post_excerpt, '<!--:') )" );
	if ( '' !== $wpdb->last_error ) {
		return false;
	}
	if ( $revisions ) {
		$list[] = array( 'revisions', $revisions );
	}
	// WooCommerce finds a variation by the stored name of its attribute, so these keep their markers.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A count for the report.
	$attributes = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_type <> 'revision' AND ( m.meta_key IN ('_product_attributes', '_default_attributes') OR ( m.meta_key LIKE 'attribute\\_%' AND p.post_type = 'product_variation' ) ) AND ( INSTR(m.meta_value, '[:') OR INSTR(m.meta_value, '{:') OR INSTR(m.meta_value, '<!--:') )" );
	if ( '' !== $wpdb->last_error ) {
		return false;
	}
	if ( $attributes ) {
		$list[] = array( 'product_attributes', $attributes );
	}
	$known = array_merge( array_values( $wpdb->tables( 'all' ) ), array( $wpdb->prefix . 'qtrad_originals', $wpdb->prefix . 'qtrad_missing_translations', $wpdb->prefix . 'qtrad_slugs' ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The tables of this site.
	$tables = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ), ARRAY_A );
	if ( '' !== $wpdb->last_error ) {
		return false;
	}
	foreach ( $tables as $table ) {
		$name = (string) $table['Name'];
		if ( in_array( $name, $known, true ) || ! preg_match( '/^[A-Za-z0-9_]+$/D', $name ) || ( is_multisite() && $wpdb->prefix === $wpdb->base_prefix && preg_match( '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '(\d+)_/', $name, $site ) && get_site( (int) $site[1] ) ) ) {
			// Known, unsafe to name, or of another site of the network: the first site's prefix is the beginning of theirs.
			continue;
		}
		$where = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A table name from the database, letters, digits and underscores only.
		foreach ( (array) $wpdb->get_results( "SHOW COLUMNS FROM `$name`", ARRAY_A ) as $column ) {
			if ( preg_match( '/char|text/i', (string) $column['Type'] ) && preg_match( '/^[A-Za-z0-9_]+$/D', (string) $column['Field'] ) ) {
				$field   = '`' . $column['Field'] . '`';
				$where[] = "INSTR($field, '[:') OR INSTR($field, '{:') OR INSTR($field, '<!--:')";
			}
		}
		if ( ! $where ) {
			continue;
		}
		if ( (int) $table['Rows'] > 500000 || (float) $table['Data_length'] > 268435456 ) {
			$list[] = array( $name, null );
			continue;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Names from the database, checked above.
		$rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$name` WHERE " . implode( ' OR ', $where ) );
		if ( $rows ) {
			$list[] = array( $name, $rows );
		}
	}
	return $list;
}

/* The runs of the Tools page and of WP-CLI. */

add_filter( 'qtrad_readable_object_kinds', 'qtrad_readable_values_object_kinds' );

/** The kinds of single values follow the posts in every run. */
function qtrad_readable_values_object_kinds( $kinds ) {
	foreach ( array_keys( qtrad_readable_value_kinds() ) as $kind ) {
		if ( ! in_array( $kind, (array) $kinds, true ) ) {
			$kinds[] = $kind;
			if ( ! has_filter( 'qtrad_readable_step_' . $kind, 'qtrad_readable_values_step' ) ) {
				add_filter( 'qtrad_readable_step_' . $kind, 'qtrad_readable_values_step', 10, 3 );
			}
		}
	}
	return $kinds;
}

/**
 * One batch of a run for a kind of single values, as qtrad_readable_step() wants it.
 *
 * @param array|false|null $report Null: not handled yet.
 * @param string           $action preview, save, write, verify, undo, restore or rebuild.
 * @param int              $after  ID to go on after.
 * @return array|false|null
 */
function qtrad_readable_values_step( $report, $action, $after ) {
	$kind = substr( (string) current_filter(), strlen( 'qtrad_readable_step_' ) );
	if ( null !== $report || ! qtrad_readable_value_kind( $kind ) ) {
		return $report;
	}
	if ( in_array( $action, array( 'save', 'write', 'undo', 'restore' ), true ) && ! qtrad_originals_create_table() ) {
		return false;
	}
	switch ( $action ) {
		case 'preview':
			$report = qtrad_readable_values_preview( $kind, $after );
			return $report ? array( 'changed' => $report['values'], 'posts' => 0, 'fields' => $report['values'], 'accordions' => array(), 'disabled' => array() ) + $report : false;
		case 'save':
			$report = qtrad_readable_values_save( $kind, $after );
			return $report ? array( 'changed' => $report['values'] ) + $report : false;
		case 'write':
		case 'undo':
			$report = 'write' === $action ? qtrad_readable_values_write( $kind, $after ) : qtrad_readable_values_undo( $kind, $after );
			return $report ? array( 'changed' => $report['written'] ) + $report : false;
		case 'restore':
			$report = qtrad_readable_values_restore( $kind, $after );
			// The questions are counted from the table, and listed by qtrad_readable_values_review().
			return $report ? array( 'changed' => $report['restored'], 'review' => array() ) + $report : false;
		case 'verify':
			// What would still be converted: saved with its languages after the run had passed it.
			$rows = qtrad_readable_value_candidates( $kind, $after, 50 );
			if ( false === $rows ) {
				return false;
			}
			$left = array();
			foreach ( $rows as $row ) {
				$row['value'] = (string) $row['value'];
				if ( is_array( qtrad_readable_value( $kind, $row ) ) ) {
					$left[] = (int) $row['id'];
				}
			}
			return array( 'next' => 50 === count( $rows ) ? (int) $row['id'] : 0, 'left' => $left );
		default:
			// Nothing to rebuild.
			return array( 'next' => 0 );
	}
}

/**
 * Whether a single value has a copy.
 *
 * @param string[]|false $states In one of these states; false: in any.
 */
function qtrad_readable_values_any( $states ) {
	global $wpdb;
	$in = '';
	foreach ( $states ? $states : array() as $state ) {
		$in .= ( '' === $in ? '' : ',' ) . $wpdb->prepare( '%s', $state );
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table. The states are prepared above.
	return (bool) $wpdb->get_var( "SELECT 1 FROM {$wpdb->prefix}qtrad_originals WHERE object_type <> 'post'" . ( false === $states ? '' : " AND state IN ($in)" ) . ' LIMIT 1' );
}

/**
 * The single values with an open question.
 *
 * @return array[]|false List of kind, id, name and question.
 */
function qtrad_readable_values_review( $limit = 20 ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}qtrad_originals WHERE object_type <> 'post' AND state = 'review' ORDER BY id LIMIT %d", $limit ), ARRAY_A );
	if ( '' !== $wpdb->last_error ) {
		return false;
	}
	$list = array();
	foreach ( $rows as $row ) {
		$map = json_decode( $row['map'], true );
		foreach ( qtrad_original_is_intact( $row ) ? (array) json_decode( $row['questions'], true ) : array() as $question ) {
			if ( '' === $question['answer'] ) {
				$list[] = array( 'kind' => $row['object_type'], 'id' => (int) $row['object_id'], 'name' => isset( $map['name'] ) ? (string) $map['name'] : '', 'question' => $question );
			}
		}
	}
	return $list;
}

/**
 * What keeps its language markers, in words. Entries of qtrad_readable_unchanged().
 *
 * @param array $entry Name and number of rows, null when the table was too large to count.
 * @return string
 */
function qtrad_readable_unchanged_words( $entry ) {
	if ( 'revisions' === $entry[0] ) {
		/* translators: %d: number of revisions */
		return sprintf( __( 'Revisions: %d older versions of posts keep their language markers.', 'qtrad' ), $entry[1] );
	}
	if ( 'product_attributes' === $entry[0] ) {
		/* translators: %d: number of fields */
		return sprintf( __( 'WooCommerce product attributes: %d fields with names and values of attributes keep their language markers, because WooCommerce finds the variations of a product by them. Without qTrad the product pages show these markers.', 'qtrad' ), $entry[1] );
	}
	if ( null === $entry[1] ) {
		/* translators: %s: name of a database table */
		return sprintf( __( 'Table %s of another plugin: too large to look through here. Texts with language markers in it stay as they are.', 'qtrad' ), $entry[0] );
	}
	/* translators: 1: name of a database table, 2: number of rows */
	return sprintf( __( 'Table %1$s of another plugin: %2$d rows with language markers stay as they are.', 'qtrad' ), $entry[0], $entry[1] );
}

/** What a kind of single value is called. */
function qtrad_readable_value_kind_name( $kind ) {
	$names = array(
		'term'        => __( 'Name of a term', 'qtrad' ),
		'taxonomy'    => __( 'Description of a term', 'qtrad' ),
		'termmeta'    => __( 'Custom field of a term', 'qtrad' ),
		'postmeta'    => __( 'Custom field of a post', 'qtrad' ),
		'usermeta'    => __( 'Custom field of a user', 'qtrad' ),
		'option'      => __( 'Option', 'qtrad' ),
		'posttitle'   => __( 'Title of a menu item or other entry', 'qtrad' ),
		'postexcerpt' => __( 'Excerpt of a menu item or other entry', 'qtrad' ),
		'postcontent' => __( 'Text of a menu item or other entry', 'qtrad' ),
		'switcher'    => __( 'Language switcher in a menu', 'qtrad' ),
	);
	return isset( $names[ $kind ] ) ? $names[ $kind ] : $kind;
}

