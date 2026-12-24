<?php
/**
 * What an editor or a program may change. A write names its language, and a language
 * that is not enabled changes nothing. The editors send the texts they changed together
 * with the texts they started from, so a translation somebody else saved meanwhile is
 * kept, and one that both changed is reported instead of overwritten.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function qtrad_register_editing_hooks() {
	// After the language context (10), before LearnDash's own merge (20).
	add_filter( 'rest_request_before_callbacks', 'qtrad_rest_check_write', 12, 3 );
	add_filter( 'rest_request_after_callbacks', 'qtrad_rest_report_stored', 12, 3 );
	add_filter( 'heartbeat_received', 'qtrad_heartbeat_report_stored', 600, 2 );
	add_filter( 'wp_insert_post_empty_content', 'qtrad_form_is_not_empty', 10, 2 );
	add_action( 'admin_notices', 'qtrad_conflict_copy_notice' );
	add_action( 'post_updated', 'qtrad_posted_edits_saved', 1 );
	add_action( 'attachment_updated', 'qtrad_posted_edits_saved', 1 );
}

/** The code of an enabled language in lower case, '' for anything else. */
function qtrad_enabled_code( $lang ) {
	return qtrad_is_enabled( $lang ) ? strtolower( $lang ) : '';
}

/**
 * Change one language of a post's title, content or excerpt.
 *
 * Like wp_update_post() it does not check capabilities.
 *
 * @param int      $post_id Post ID.
 * @param string   $lang    Code of an enabled language.
 * @param string[] $fields  Texts by 'post_title', 'post_content' or 'post_excerpt', without slashes and language markers.
 * @return int|WP_Error Post ID, or why nothing was saved.
 */
function qtrad_update_post_translation( $post_id, $lang, $fields ) {
	$code = qtrad_enabled_code( $lang );
	if ( '' === $code ) {
		return qtrad_invalid_language_error();
	}
	if ( ! get_post( $post_id ) || wp_is_post_revision( $post_id ) ) {
		return new WP_Error( 'qtrad_invalid_post', __( 'There is no such post.', 'qtrad' ) );
	}
	$update = array( 'ID' => (int) $post_id, 'qtrad_language' => $code );
	foreach ( (array) $fields as $column => $text ) {
		if ( ! in_array( $column, array( 'post_title', 'post_content', 'post_excerpt' ), true ) || ! is_string( $text ) || qtrad_has_lang_tags( $text ) ) {
			return new WP_Error( 'qtrad_invalid_text', __( 'A translation is a text without language markers for the title, content or excerpt.', 'qtrad' ) );
		}
		$update[ $column ] = $text;
	}
	return wp_update_post( wp_slash( $update ), true );
}

function qtrad_invalid_language_error() {
	return new WP_Error( 'qtrad_invalid_language', __( 'Nothing was saved: the requested language is not enabled. Use the code of an enabled language.', 'qtrad' ), array( 'status' => 400 ) );
}

/**
 * Language a REST request asks to write: null if it names none, '' if it is not enabled.
 *
 * @return string|null
 */
function qtrad_rest_target( $request ) {
	$lang = $request->get_param( 'qtrad_language' );
	if ( null === $lang && $request->has_param( 'qtrad_language' ) ) {
		return '';
	}
	if ( null === $lang && 'raw' !== qtrad_setting( 'editor_mode', 'lsb' ) ) {
		$lang = $request->get_param( 'lang' );
	}
	return null === $lang ? null : qtrad_enabled_code( $lang );
}

/** Text of a title, content or excerpt parameter, null when it is not sent. */
function qtrad_rest_text( $request, $key ) {
	$value = $request->get_param( $key );
	if ( is_array( $value ) ) {
		$value = isset( $value['raw'] ) ? $value['raw'] : null;
	}
	return is_string( $value ) ? $value : null;
}

/**
 * Changes sent by an editor: by field and language the text it started from ('from'),
 * the texts it sent since then without learning what became of them ('sent') and the new one ('to'). A field without changes is an empty list.
 *
 * @param mixed $edits Array, or JSON without slashes.
 * @return array[]|null Null when it is something else.
 */
function qtrad_parse_edits( $edits ) {
	if ( is_string( $edits ) ) {
		$edits = json_decode( $edits, true );
	}
	if ( ! is_array( $edits ) ) {
		return null;
	}
	$parsed = array();
	foreach ( array( 'title', 'content', 'excerpt' ) as $key ) {
		if ( ! isset( $edits[ $key ] ) || ! is_array( $edits[ $key ] ) ) {
			continue;
		}
		$parsed[ $key ] = array();
		foreach ( $edits[ $key ] as $lang => $edit ) {
			if ( ! is_string( $lang ) || ! preg_match( '/^[a-z]{2,3}$/D', $lang ) || ! isset( $edit['from'], $edit['to'] ) || ! is_string( $edit['from'] ) || ! is_string( $edit['to'] ) ) {
				return null;
			}
			$parsed[ $key ][ $lang ] = array(
				'from' => $edit['from'],
				'to'   => $edit['to'],
				'sent' => isset( $edit['sent'] ) ? array_filter( (array) $edit['sent'], 'is_string' ) : array(),
			);
		}
	}
	return $parsed;
}

/** A submitted text as it may be stored. */
function qtrad_clean_edit( $text, $key ) {
	if ( 'title' === $key ) {
		return sanitize_text_field( $text );
	}
	// Users with unfiltered_html save post content and excerpts as written, as core lets them.
	return current_user_can( 'unfiltered_html' ) ? $text : wp_kses_post( $text );
}

/**
 * Put changed languages into the stored value. A language that is no longer what the
 * editor started from or last sent was changed by somebody else: it stays as stored.
 *
 * @param string $stored Stored value.
 * @param array  $edits  Changes by language, see qtrad_parse_edits().
 * @param string $key    'title', 'content' or 'excerpt'.
 * @param bool   $clean  Whether to sanitize the new texts; WordPress does it itself for REST requests.
 * @param bool   $force  Whether the editor's texts win.
 * @return array 'value' to store and the 'conflicts': languages kept as stored.
 */
function qtrad_merge_edits( $stored, $edits, $key, $clean = true, $force = false ) {
	$texts     = qtrad_split( $stored, null, false );
	$conflicts = array();
	$changed   = false;
	$plain     = function ( $text ) {
		// A language without a "more" tag is read back with those of the others at its end.
		return preg_replace( '/(?:<!--more-->)+$/i', '', str_replace( array( "\r\n", "\r" ), "\n", $text ) );
	};
	$ends      = function ( $text ) {
		return preg_match( '/(?:<!--more-->)+$/i', $text, $match ) ? strlen( $match[0] ) / strlen( '<!--more-->' ) : 0;
	};
	$forms     = function ( $list ) use ( $key, $plain ) {
		$forms = array();
		foreach ( $list as $text ) {
			$forms[] = $plain( $text );
			$forms[] = $plain( qtrad_clean_edit( $text, $key ) );
		}
		return $forms;
	};
	foreach ( $edits as $lang => $edit ) {
		$now   = $plain( isset( $texts[ $lang ] ) ? $texts[ $lang ] : '' );
		$to    = $clean ? qtrad_clean_edit( $edit['to'], $key ) : $edit['to'];
		$sent  = $forms( $edit['sent'] );
		$more  = $ends( $edit['to'] );
		// "More" tags at the end that the editor itself added or removed are a change like any other.
		$moved = array_diff( array_map( $ends, array_merge( array( $edit['from'] ), $edit['sent'] ) ), array( $more ) );
		if ( $now === $plain( $to ) && ( ! $moved || $more === $ends( isset( $texts[ $lang ] ) ? $texts[ $lang ] : '' ) ) ) {
			continue;
		}
		// Changed back before it was saved: only an autosave of the changed text has to go.
		if ( $edit['to'] === $edit['from'] && ! in_array( $now, $sent, true ) ) {
			continue;
		}
		if ( ! $force && ! in_array( $now, array_merge( $forms( array( $edit['from'] ) ), $sent ), true ) ) {
			$conflicts[] = $lang;
			continue;
		}
		$texts[ $lang ] = $to;
		$changed        = true;
		// The languages share these tags: one removed at the end goes from the end of the others too.
		// Not when the text itself was removed or is new: the tag is then that of the others.
		$removed = $moved && '' !== $plain( $to ) && '' !== implode( '', array_map( $plain, array_merge( array( $edit['from'] ), $edit['sent'] ) ) ) ? max( $moved ) - $more : 0;
		if ( 'content' === $key && $removed > 0 ) {
			foreach ( $texts as $code => $text ) {
				if ( $code !== $lang ) {
					$texts[ $code ] = preg_replace( '/(?:<!--more-->){1,' . $removed . '}$/iD', '', $text );
				}
			}
		}
	}
	if ( $changed ) {
		$format = qtrad_resolve_format( $stored, qtrad_setting( 'write_format', 'keep' ) );
		$stored = 'content' === $key ? qtrad_join_content( $texts, $format, qtrad_enabled_languages() ) : qtrad_join( $texts, $format, qtrad_enabled_languages() );
	}
	return array( 'value' => $stored, 'conflicts' => $conflicts );
}

/** What an editor's changes apply to: a new post still holds WordPress's own 'Auto Draft' title, which no editor shows. */
function qtrad_editing_base( $post, $column ) {
	return 'auto-draft' === $post->post_status ? '' : (string) $post->$column;
}

/**
 * What the changes of an editor's REST request give, for the fields it sends.
 *
 * @return array|null 'mode' save, draft (an autosave that changes the draft itself) or copy
 *                    (one kept as a revision), 'values' by column and 'conflicts' by field.
 */
function qtrad_rest_edits( $request ) {
	$edits = $request->get_param( 'qtrad_edits' );
	$post  = null === $edits ? null : get_post( (int) $request->get_param( 'id' ) );
	if ( ! $post || ! current_user_can( 'edit_post', $post->ID ) ) {
		return null;
	}
	$edits = qtrad_parse_edits( $edits );
	if ( null === $edits ) {
		return null;
	}
	$mode = 'save';
	if ( '/autosaves' === substr( $request->get_route(), -10 ) ) {
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		// The condition of WP_REST_Autosaves_Controller::create_item().
		$mode = in_array( $post->post_status, array( 'draft', 'auto-draft' ), true ) && (int) $post->post_author === get_current_user_id() && ! wp_check_post_lock( $post->ID ) ? 'draft' : 'copy';
	}
	$result = array( 'mode' => $mode, 'post' => $post, 'values' => array(), 'conflicts' => array() );
	foreach ( array( 'title' => 'post_title', 'content' => 'post_content', 'excerpt' => 'post_excerpt' ) as $key => $column ) {
		if ( isset( $edits[ $key ] ) && null !== qtrad_rest_text( $request, $key ) ) {
			$merged                      = qtrad_merge_edits( qtrad_editing_base( $post, $column ), $edits[ $key ], $key, false, 'copy' === $mode );
			$result['values'][ $column ] = $merged['value'];
			if ( $merged['conflicts'] ) {
				$result['conflicts'][ $key ] = $merged['conflicts'];
			}
		}
	}
	return $result;
}

/** Refuse a write to a language that is not enabled, and an editor's save that would undo somebody else's. */
function qtrad_rest_check_write( $response, $handler, $request ) {
	if ( is_wp_error( $response ) || ! in_array( $request->get_method(), array( 'POST', 'PUT', 'PATCH' ), true ) ) {
		return $response;
	}
	if ( qtrad_ld_question_route_id( $request ) ) {
		return '' === qtrad_rest_target( $request ) ? qtrad_invalid_language_error() : $response;
	}
	$callback = isset( $handler['callback'] ) ? $handler['callback'] : null;
	if ( ! is_array( $callback ) || ! isset( $callback[0] ) || ! ( $callback[0] instanceof WP_REST_Posts_Controller || $callback[0] instanceof WP_REST_Autosaves_Controller ) ) {
		return $response;
	}
	$media = $callback[0] instanceof WP_REST_Attachments_Controller ? array( 'caption' => 'post_excerpt', 'description' => 'post_content' ) : array();
	if ( '' === qtrad_rest_target( $request ) ) {
		foreach ( array_merge( array( 'title', 'content', 'excerpt' ), array_keys( $media ) ) as $key ) {
			$text = qtrad_rest_text( $request, $key );
			if ( null !== $text && ! qtrad_has_lang_tags( $text ) ) {
				return qtrad_invalid_language_error();
			}
		}
	}
	qtrad_rest_merge_media( $request, $media );
	$edits = qtrad_rest_edits( $request );
	if ( ! $edits || 'save' !== $edits['mode'] || ! $edits['conflicts'] ) {
		return $response;
	}
	return qtrad_conflict_error( $edits );
}

/** WordPress reads a caption and a description after rest_pre_insert_attachment, so they are merged here. */
function qtrad_rest_merge_media( $request, $media ) {
	$lang = qtrad_rest_target( $request );
	if ( '' === $lang || ( null === $lang && 'raw' === qtrad_setting( 'editor_mode', 'lsb' ) ) ) {
		return;
	}
	$post = $media && $request->get_param( 'id' ) ? get_post( (int) $request->get_param( 'id' ) ) : null;
	foreach ( $media as $key => $column ) {
		$text = qtrad_rest_text( $request, $key );
		if ( null !== $text ) {
			$request->set_param( $key, qtrad_merge_field( $text, $post ? $post->$column : '', null === $lang ? qtrad_current_language() : $lang, 'post_content' === $column ? 'content' : 'text' ) );
		}
	}
}

function qtrad_conflict_error( $edits ) {
	return new WP_Error(
		'qtrad_translation_conflict',
		/* translators: %s: list such as "Title (Deutsch), Content (Deutsch)" */
		sprintf( __( 'Nothing was saved, because these texts were changed elsewhere after you opened the editor: %s.', 'qtrad' ), qtrad_conflict_list( $edits['conflicts'] ) ),
		array( 'status' => 409, 'conflicts' => $edits['conflicts'], 'stored' => qtrad_stored_texts( $edits['post'] ) )
	);
}

/** Readable list of fields and languages. */
function qtrad_conflict_list( $conflicts ) {
	$names = array( 'title' => __( 'Title', 'qtrad' ), 'content' => __( 'Content', 'qtrad' ), 'excerpt' => __( 'Excerpt', 'qtrad' ) );
	$list  = array();
	foreach ( $conflicts as $key => $langs ) {
		foreach ( $langs as $lang ) {
			$list[] = $names[ $key ] . ' (' . qtrad_language_name( $lang ) . ')';
		}
	}
	return implode( ', ', $list );
}

function qtrad_stored_texts( $post ) {
	return array( 'title' => qtrad_editing_base( $post, 'post_title' ), 'content' => qtrad_editing_base( $post, 'post_content' ), 'excerpt' => qtrad_editing_base( $post, 'post_excerpt' ) );
}

/** Tell the editor what is stored now: its next changes start from there. */
function qtrad_rest_report_stored( $response, $handler, $request ) {
	if ( ! $response instanceof WP_REST_Response || $response->is_error() || null === $request->get_param( 'qtrad_edits' ) || ! in_array( $request->get_method(), array( 'POST', 'PUT', 'PATCH' ), true ) ) {
		return $response;
	}
	$id   = (int) $request->get_param( 'id' );
	$data = $response->get_data();
	// An autosave kept as a revision leaves the post as it was.
	if ( ! $id || ! is_array( $data ) || ! isset( $data['id'] ) || (int) $data['id'] !== $id || ! current_user_can( 'edit_post', $id ) ) {
		return $response;
	}
	$data['qtrad_stored']    = qtrad_stored_texts( get_post( $id ) );
	$data['qtrad_conflicts'] = (object) ( isset( $GLOBALS['qtrad_draft_conflicts'][ $id ] ) ? $GLOBALS['qtrad_draft_conflicts'][ $id ] : array() );
	$response->set_data( $data );
	return $response;
}

/** The same for the classic editor, when its autosave changed the draft itself. */
function qtrad_heartbeat_report_stored( $response, $data ) {
	$id = isset( $data['wp_autosave']['qtrad_edits'], $data['wp_autosave']['post_id'] ) ? (int) $data['wp_autosave']['post_id'] : 0;
	if ( $id && ! empty( $response['wp_autosave']['success'] ) && isset( $GLOBALS['qtrad_draft_conflicts'][ $id ] ) && current_user_can( 'edit_post', $id ) ) {
		$response['qtrad_stored']    = qtrad_stored_texts( get_post( $id ) );
		$response['qtrad_conflicts'] = (object) $GLOBALS['qtrad_draft_conflicts'][ $id ];
	}
	return $response;
}

/** WordPress refuses a form without texts, but it sees only the language on screen. */
function qtrad_form_is_not_empty( $empty, $postarr ) {
	$post  = $empty && ! empty( $postarr['ID'] ) ? get_post( (int) $postarr['ID'] ) : null;
	$edits = $post ? qtrad_posted_edits( $post->ID, $postarr ) : null;
	foreach ( null === $edits ? array() : array( 'title' => 'post_title', 'content' => 'post_content', 'excerpt' => 'post_excerpt' ) as $key => $column ) {
		$merged = qtrad_merge_edits( qtrad_editing_base( $post, $column ), isset( $edits[ $key ] ) ? $edits[ $key ] : array(), $key );
		if ( '' !== $merged['value'] ) {
			return false;
		}
	}
	return $empty;
}

/** A form's changes are saved once: what other plugins then write to the post in the same request stays. */
function qtrad_posted_edits_saved( $post_id ) {
	$GLOBALS['qtrad_posted_edits_saved'][ (int) $post_id ] = true;
}

/** The classic editor's changes in this request, if they are for this post. */
function qtrad_posted_edits( $post_id, $postarr ) {
	// WordPress hands the fields of the form on in $postarr as well.
	if ( ! isset( $_POST['qtrad_edits'] ) ) {
		// The classic editor's autosave, checked by wp_autosave().
		return isset( $postarr['qtrad_edits'] ) ? qtrad_parse_edits( wp_unslash( $postarr['qtrad_edits'] ) ) : null;
	}
	$post_id = (int) $post_id;
	if ( ! isset( $_POST['qtrad_field_post_id'], $_POST['qtrad_field_nonce'] ) || ! is_string( $_POST['qtrad_field_nonce'] )
		|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['qtrad_field_nonce'] ) ), 'qtrad_field_' . $post_id )
		|| absint( $_POST['qtrad_field_post_id'] ) !== $post_id || ! current_user_can( 'edit_post', $post_id )
		|| empty( $_POST['qtrad_js'] ) || ! is_string( $_POST['qtrad_edits'] ) || isset( $GLOBALS['qtrad_posted_edits_saved'][ $post_id ] ) ) {
		return null;
	}
	return qtrad_parse_edits( wp_unslash( $_POST['qtrad_edits'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON; qtrad_merge_edits() sanitizes its texts.
}

function qtrad_conflict_copy_key( $post_id ) {
	return 'qtrad_unsaved_' . get_current_user_id() . '_' . (int) $post_id;
}

/** Keep the texts of a classic form that were not saved, for the notice on the next screen. */
function qtrad_keep_conflict_copy( $post_id, $copies ) {
	if ( $copies ) {
		set_transient( qtrad_conflict_copy_key( $post_id ), $copies, DAY_IN_SECONDS );
	} else {
		delete_transient( qtrad_conflict_copy_key( $post_id ) );
	}
}

/** The user's unsaved texts, until the post is saved again. */
function qtrad_conflict_copy_notice() {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	$post   = $screen && 'post' === $screen->base ? get_post() : null;
	$copies = $post && current_user_can( 'edit_post', $post->ID ) ? get_transient( qtrad_conflict_copy_key( $post->ID ) ) : null;
	if ( ! is_array( $copies ) ) {
		return;
	}
	echo '<div class="notice notice-error"><p>' . esc_html__( 'These translations were not saved, because somebody else changed them after you opened the editor. The newer texts are shown below. To use yours instead, copy them into the editor and save again.', 'qtrad' ) . '</p>';
	foreach ( $copies as $key => $texts ) {
		foreach ( $texts as $lang => $text ) {
			$id = 'qtrad-unsaved-' . $key . '-' . $lang;
			echo '<p><label for="' . esc_attr( $id ) . '">' . esc_html( qtrad_conflict_list( array( $key => array( $lang ) ) ) ) . '</label><br /><textarea id="' . esc_attr( $id ) . '" class="large-text" rows="' . ( 'title' === $key ? 1 : 6 ) . '" readonly>' . esc_textarea( $text ) . '</textarea></p>';
		}
	}
	echo '</div>';
}
