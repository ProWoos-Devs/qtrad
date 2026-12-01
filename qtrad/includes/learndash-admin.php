<?php
/**
 * LearnDash editing. Questions, answers, messages, hints and result texts are
 * edited one language at a time, the one chosen in the editor's language
 * switcher, on the question and quiz screens and in the Quiz Builder. Every
 * save merges into the stored value, so the other languages are kept.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function qtrad_register_learndash_admin_hooks() {
	if ( ! qtrad_learndash_active() ) {
		return;
	}
	add_filter( 'qtrad_editor_post_types', 'qtrad_ld_editor_post_types' );
	add_filter( 'learndash_header_data', 'qtrad_ld_builder_data', 200 );
	// Before LearnDash answers them, at priority 10.
	add_action( 'wp_ajax_learndash_builder_selector_pager', 'qtrad_ld_selector_buffer', 0 );
	add_action( 'wp_ajax_learndash_builder_selector_search', 'qtrad_ld_selector_buffer', 0 );
	add_filter( 'rest_request_before_callbacks', 'qtrad_ld_rest_question_merge', 20, 3 );
	add_filter( 'rest_request_after_callbacks', 'qtrad_ld_rest_question_response', 5, 3 );
	add_action( 'admin_init', 'qtrad_ld_builder_title_language', 1 );
	// Before LearnDash, at priority 50, copies the posted title and text into its question table.
	add_action( 'save_post', 'qtrad_ld_question_post_fields', 20, 2 );
	add_filter( 'qtrad_admin_field_rules', 'qtrad_ld_admin_field_rules', 10, 2 );
	if ( is_admin() && ! wp_doing_ajax() ) {
		add_action( 'admin_enqueue_scripts', 'qtrad_ld_admin_enqueue', 20 );
		add_action( 'admin_notices', 'qtrad_ld_legacy_quiz_notice' );
		qtrad_ld_admin_labels();
	}
}

/** Questions and notifications are not public, but their texts are shown to students. */
function qtrad_ld_editor_post_types( $types ) {
	foreach ( array( 'sfwd-question', 'ld-notification' ) as $type ) {
		if ( post_type_exists( $type ) ) {
			$types[] = $type;
		}
	}
	return $types;
}

/** The text of $value in $lang, empty when it has none: editors see what is missing. */
function qtrad_ld_edit_text( $value, $lang ) {
	if ( ! is_string( $value ) || ! qtrad_has_lang_tags( $value ) ) {
		return $value;
	}
	$texts = qtrad_split( $value, null, false );
	return isset( $texts[ $lang ] ) ? $texts[ $lang ] : '';
}

/**
 * The Quiz Builder gets its questions in the editing language, and its REST
 * address carries that language, so each save merges into it even when the
 * language is switched on the screen before the builder is reloaded.
 */
function qtrad_ld_builder_data( $data ) {
	if ( ! is_array( $data ) || qtrad_setting( 'editor_mode', 'lsb' ) === 'raw' ) {
		return $data;
	}
	$lang = qtrad_admin_language();
	if ( isset( $data['rest']['root'] ) && is_string( $data['rest']['root'] ) ) {
		$data['rest']['root'] = qtrad_ld_rest_root( $data['rest']['root'], $lang );
	}
	// Renames go through admin-ajax.php; they carry the language too.
	if ( isset( $data['ajaxurl'] ) && is_string( $data['ajaxurl'] ) ) {
		$data['ajaxurl'] = add_query_arg( 'qtrad_language', rawurlencode( $lang ), $data['ajaxurl'] );
	}
	if ( isset( $data['outline']['questions'] ) && is_array( $data['outline']['questions'] ) ) {
		foreach ( $data['outline']['questions'] as $index => $question ) {
			$data['outline']['questions'][ $index ] = qtrad_ld_builder_question( $question, $lang );
		}
	}
	$data['qtrad_language'] = $lang;
	return $data;
}

/** A question as the Quiz Builder holds it, in the editing language, each answer with its key. */
function qtrad_ld_builder_question( $question, $lang ) {
	if ( ! is_array( $question ) ) {
		return $question;
	}
	foreach ( array( 'post_title', 'post_content', 'correctMsg', 'incorrectMsg', 'tipMsg' ) as $key ) {
		if ( isset( $question[ $key ] ) ) {
			$question[ $key ] = qtrad_ld_edit_text( $question[ $key ], $lang );
		}
	}
	if ( isset( $question['answers'] ) && is_array( $question['answers'] ) ) {
		foreach ( $question['answers'] as $type => $answers ) {
			foreach ( (array) $answers as $position => $answer ) {
				if ( ! is_array( $answer ) ) {
					continue;
				}
				// The builder keeps this key with the answer and sends it back with every save.
				$question['answers'][ $type ][ $position ]['qtradKey'] = qtrad_ld_answer_key( isset( $answer['answer'] ) ? $answer['answer'] : '', isset( $answer['sortString'] ) ? $answer['sortString'] : '', $lang );
				foreach ( array( 'answer', 'sortString' ) as $key ) {
					if ( isset( $answer[ $key ] ) ) {
						$question['answers'][ $type ][ $position ][ $key ] = qtrad_ld_edit_text( $answer[ $key ], $lang );
					}
				}
			}
		}
	}
	return $question;
}

/**
 * The builder's list of existing questions, and its search, come from
 * admin-ajax.php with the builder's language; LearnDash prints them as JSON
 * without a filter, so the reply is put in that language the same way.
 */
function qtrad_ld_selector_buffer() {
	if ( qtrad_setting( 'editor_mode', 'lsb' ) !== 'raw' ) {
		ob_start( 'qtrad_ld_selector_reply' );
	}
}

function qtrad_ld_selector_reply( $output ) {
	$data = json_decode( (string) $output, true );
	if ( ! is_array( $data ) || ! isset( $data['selector_rows'] ) || ! is_array( $data['selector_rows'] ) ) {
		return $output;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- LearnDash checks its own request; this only picks the language of its reply.
	$lang = isset( $_GET['qtrad_language'] ) && is_string( $_GET['qtrad_language'] ) ? sanitize_key( wp_unslash( $_GET['qtrad_language'] ) ) : '';
	$lang = qtrad_is_enabled( $lang ) ? $lang : qtrad_admin_language();
	foreach ( $data['selector_rows'] as $index => $row ) {
		if ( is_array( $row ) && isset( $row['type'] ) && 'sfwd-question' === $row['type'] ) {
			$data['selector_rows'][ $index ] = qtrad_ld_builder_question( $row, $lang );
		}
	}
	$json = wp_json_encode( $data );
	return false === $json ? $output : $json;
}

/**
 * The REST address with the language as a query argument, on the scheme and
 * host of the address WordPress gave (which may force HTTPS for wp-admin).
 * An address a filter moved to another host is left as it is; its saves then
 * merge into the user's editing language.
 */
function qtrad_ld_rest_root( $root, $lang ) {
	$given = wp_parse_url( $root );
	$home  = wp_parse_url( home_url( '/' ) );
	if ( ! is_array( $given ) || ! is_array( $home ) || empty( $given['host'] ) || empty( $home['host'] ) || 0 !== strcasecmp( $given['host'], $home['host'] ) ) {
		return $root;
	}
	$base = set_url_scheme( home_url( '/index.php' ), isset( $given['scheme'] ) ? $given['scheme'] : null );
	return $base . '?qtrad_language=' . rawurlencode( $lang ) . '&rest_route=/';
}

/** Route of a single question in LearnDash's REST API version 1, which the Quiz Builder uses. */
function qtrad_ld_question_route_id( $request ) {
	if ( ! $request instanceof WP_REST_Request || ! defined( 'LEARNDASH_REST_API_NAMESPACE' ) ) {
		return 0;
	}
	$pattern = '#^/' . preg_quote( LEARNDASH_REST_API_NAMESPACE, '#' ) . '/v1/sfwd-questions/(\d+)$#';
	if ( ! preg_match( $pattern, $request->get_route() ) ) {
		return 0;
	}
	// LearnDash saves the question its id parameter names.
	return absint( $request->get_param( 'id' ) );
}

function qtrad_ld_request_language( $request ) {
	$lang = $request->get_param( 'qtrad_language' );
	return is_string( $lang ) && qtrad_is_enabled( $lang ) ? strtolower( $lang ) : qtrad_admin_language();
}

/** The stored question behind a question post, as LearnDash's own tables hold it. */
function qtrad_ld_stored_question( $post_id ) {
	$pro_id = (int) get_post_meta( (int) $post_id, 'question_pro_id', true );
	if ( ! $pro_id || ! class_exists( 'WpProQuiz_Model_QuestionMapper' ) ) {
		return null;
	}
	$question = ( new WpProQuiz_Model_QuestionMapper() )->fetch( $pro_id );
	return $question instanceof WpProQuiz_Model_Question && $question->getId() ? $question : null;
}

/**
 * A Quiz Builder save carries one language; it is merged into the stored
 * texts. The question's title and text are those of its post, which LearnDash
 * shows and which the post editor keeps complete.
 */
function qtrad_ld_rest_question_merge( $response, $handler, $request ) {
	$id = qtrad_ld_question_route_id( $request );
	if ( is_wp_error( $response ) || ! $id || ! in_array( $request->get_method(), array( 'POST', 'PUT', 'PATCH' ), true ) || qtrad_setting( 'editor_mode', 'lsb' ) === 'raw' ) {
		return $response;
	}
	$stored = qtrad_ld_stored_question( $id );
	if ( ! $stored ) {
		return $response;
	}
	$lang = qtrad_ld_request_language( $request );
	$map  = array(
		'_title'        => get_post_field( 'post_title', $id, 'raw' ),
		'_question'     => get_post_field( 'post_content', $id, 'raw' ),
		'_correctMsg'   => $stored->getCorrectMsg(),
		'_incorrectMsg' => $stored->getIncorrectMsg(),
		'_tipMsg'       => $stored->getTipMsg(),
	);
	foreach ( $map as $param => $previous ) {
		$value = $request->get_param( $param );
		if ( is_string( $value ) ) {
			$request->set_param( $param, qtrad_merge_field( $value, (string) $previous, $lang, '_question' === $param ? 'content' : 'text' ) );
		}
	}
	$answers = $request->get_param( '_answerData' );
	if ( is_string( $answers ) ) {
		$answers = json_decode( $answers, true );
	}
	if ( is_array( $answers ) ) {
		$request->set_param( '_answerData', qtrad_ld_merge_answers( $answers, $stored->getAnswerData(), $lang ) );
	}
	return $response;
}

/**
 * Identifies a stored answer during one editing session: the builder edits
 * one language, so the answer's texts in the other languages do not change.
 */
function qtrad_ld_answer_key( $answer, $sort, $lang ) {
	$parts = array();
	foreach ( array( $answer, $sort ) as $text ) {
		$texts = qtrad_split( (string) $text, null, false );
		unset( $texts[ $lang ] );
		ksort( $texts );
		$parts[] = $texts;
	}
	return md5( (string) wp_json_encode( $parts ) );
}

/**
 * The builder sends every answer of a question after each change: an edit, a
 * new answer, a deletion or a move. Each one is paired with its stored answer,
 * first by the key it was loaded with, then by its text in the editing
 * language at the same position or elsewhere; an edited text pairs with the
 * stored answer left over. The other languages stay with the right answer.
 */
function qtrad_ld_merge_answers( $incoming, $stored, $lang ) {
	$stored = is_array( $stored ) ? array_values( $stored ) : array();
	$texts  = array();
	foreach ( $stored as $index => $answer ) {
		$texts[ $index ] = $answer instanceof WpProQuiz_Model_AnswerTypes
			? array( 'answer' => (string) $answer->getAnswer(), 'sort' => (string) $answer->getSortString() )
			: array( 'answer' => '', 'sort' => '' );
		$texts[ $index ]['key']  = qtrad_ld_answer_key( $texts[ $index ]['answer'], $texts[ $index ]['sort'], $lang );
		$texts[ $index ]['shown'] = array( qtrad_ld_edit_text( $texts[ $index ]['answer'], $lang ), qtrad_ld_edit_text( $texts[ $index ]['sort'], $lang ) );
	}
	$counts = array_count_values( array_column( $texts, 'key' ) );
	$items  = array();
	foreach ( array_keys( $incoming ) as $position => $key ) {
		if ( is_array( $incoming[ $key ] ) ) {
			$items[ $position ] = array(
				'key'   => $key,
				'id'    => isset( $incoming[ $key ]['_qtradKey'] ) && is_string( $incoming[ $key ]['_qtradKey'] ) ? $incoming[ $key ]['_qtradKey'] : '',
				'shown' => array( isset( $incoming[ $key ]['_answer'] ) ? (string) $incoming[ $key ]['_answer'] : '', isset( $incoming[ $key ]['_sortString'] ) ? (string) $incoming[ $key ]['_sortString'] : '' ),
			);
		}
	}
	$match = array();
	$used  = array();
	$pair  = function ( $position, $index ) use ( &$match, &$used ) {
		$match[ $position ] = $index;
		$used[ $index ]     = true;
	};
	// A key two stored answers share does not tell them apart.
	foreach ( $items as $position => $item ) {
		foreach ( $texts as $index => $text ) {
			if ( '' !== $item['id'] && ! isset( $used[ $index ] ) && $text['key'] === $item['id'] && 1 === $counts[ $text['key'] ] ) {
				$pair( $position, $index );
				break;
			}
		}
	}
	foreach ( $items as $position => $item ) {
		if ( ! isset( $match[ $position ] ) && isset( $texts[ $position ] ) && ! isset( $used[ $position ] ) && $texts[ $position ]['shown'] === $item['shown'] ) {
			$pair( $position, $position );
		}
	}
	foreach ( $items as $position => $item ) {
		if ( isset( $match[ $position ] ) ) {
			continue;
		}
		foreach ( $texts as $index => $text ) {
			if ( ! isset( $used[ $index ] ) && $text['shown'] === $item['shown'] ) {
				$pair( $position, $index );
				break;
			}
		}
	}
	// The builder sends one change at a time, so what is left is an edited answer and its stored one.
	$unused = array_values( array_diff( array_keys( $texts ), array_keys( $used ) ) );
	foreach ( $items as $position => $item ) {
		if ( ! isset( $match[ $position ] ) && $unused ) {
			$pair( $position, array_shift( $unused ) );
		}
	}
	foreach ( $items as $position => $item ) {
		$key      = $item['key'];
		$previous = isset( $match[ $position ] ) ? $texts[ $match[ $position ] ] : array( 'answer' => '', 'sort' => '' );
		unset( $incoming[ $key ]['_qtradKey'] );
		foreach ( array( '_answer' => 'answer', '_sortString' => 'sort' ) as $param => $field ) {
			if ( isset( $incoming[ $key ][ $param ] ) && is_string( $incoming[ $key ][ $param ] ) ) {
				$incoming[ $key ][ $param ] = qtrad_merge_field( $incoming[ $key ][ $param ], $previous[ $field ], $lang );
			}
		}
	}
	return $incoming;
}

/** What the Quiz Builder reads back is shown in the language it edits; other API clients get the stored texts. */
function qtrad_ld_rest_question_response( $response, $handler, $request ) {
	if ( ! qtrad_ld_question_route_id( $request ) || ! $response instanceof WP_REST_Response || null === $request->get_param( 'qtrad_language' ) || qtrad_setting( 'editor_mode', 'lsb' ) === 'raw' ) {
		return $response;
	}
	$lang = qtrad_ld_request_language( $request );
	$data = $response->get_data();
	if ( ! is_array( $data ) ) {
		return $response;
	}
	foreach ( array( '_title', '_question', '_correctMsg', '_incorrectMsg', '_tipMsg' ) as $key ) {
		if ( isset( $data[ $key ] ) ) {
			$data[ $key ] = qtrad_ld_edit_text( $data[ $key ], $lang );
		}
	}
	if ( isset( $data['_answerData'] ) && is_array( $data['_answerData'] ) ) {
		foreach ( $data['_answerData'] as $index => $answer ) {
			foreach ( array( '_answer', '_sortString' ) as $key ) {
				if ( is_array( $answer ) && isset( $answer[ $key ] ) ) {
					$data['_answerData'][ $index ][ $key ] = qtrad_ld_edit_text( $answer[ $key ], $lang );
				}
			}
		}
	}
	$response->set_data( $data );
	return $response;
}

/**
 * The question screen posts the title and text of the language being edited;
 * qTrad merges them into the post, and LearnDash copies what was posted into
 * its question table. LearnDash gets the complete post values instead.
 */
function qtrad_ld_question_post_fields( $post_id, $post ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Core checked the nonce before save_post; this only replaces posted text with the saved post's own.
	if ( ! $post instanceof WP_Post || 'sfwd-question' !== $post->post_type || ! isset( $_POST['post_ID'] ) || absint( $_POST['post_ID'] ) !== (int) $post_id ) {
		return;
	}
	$_POST['post_title']   = wp_slash( $post->post_title );
	$_POST['post_content'] = wp_slash( $post->post_content );
	$_POST['content']      = wp_slash( $post->post_content );
}

/**
 * A step renamed in a builder keeps its other languages. LearnDash saves the
 * posted title to the post and, for a question, to its question table, so
 * the posted title becomes the merged one before LearnDash reads it, in the
 * language the builder was loaded in. The label a new step starts with is
 * not kept; the typed title takes its place in that language.
 */
function qtrad_ld_builder_title_language() {
	// phpcs:disable WordPress.Security.NonceVerification -- LearnDash checks its own request; this only completes the posted title for a user who may edit the post.
	$action  = isset( $_POST['action'] ) && is_string( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
	$post_id = isset( $_POST['builder_query_args']['post_id'] ) && is_scalar( $_POST['builder_query_args']['post_id'] ) ? absint( wp_unslash( $_POST['builder_query_args']['post_id'] ) ) : 0;
	$type    = isset( $_POST['builder_query_args']['post_type'] ) && is_string( $_POST['builder_query_args']['post_type'] ) ? sanitize_key( wp_unslash( $_POST['builder_query_args']['post_type'] ) ) : '';
	$title   = isset( $_POST['builder_query_args']['new_title'] ) && is_string( $_POST['builder_query_args']['new_title'] ) ? sanitize_text_field( wp_unslash( $_POST['builder_query_args']['new_title'] ) ) : '';
	$lang    = isset( $_GET['qtrad_language'] ) && is_string( $_GET['qtrad_language'] ) ? sanitize_key( wp_unslash( $_GET['qtrad_language'] ) ) : '';
	// phpcs:enable
	if ( ! wp_doing_ajax() || 'learndash_builder_selector_step_title' !== $action || qtrad_setting( 'editor_mode', 'lsb' ) === 'raw' ) {
		return;
	}
	if ( ! $post_id || '' === $title || qtrad_has_lang_tags( $title ) || ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}
	$stored = (string) get_post_field( 'post_title', $post_id, 'raw' );
	if ( '' === $stored || ( ! qtrad_has_lang_tags( $stored ) && qtrad_ld_is_step_placeholder( $stored, $type ) ) ) {
		// A new step's first title belongs to the language it is typed in.
		$stored = '';
	}
	$_POST['builder_query_args']['new_title'] = wp_slash( qtrad_merge_field( $title, $stored, qtrad_is_enabled( $lang ) ? $lang : qtrad_admin_language() ) );
}

/** Whether a title is the label LearnDash gives a step it has just added, in any language. */
function qtrad_ld_is_step_placeholder( $title, $post_type ) {
	$keys = array( 'sfwd-lessons' => 'lesson', 'sfwd-topic' => 'topic', 'sfwd-quiz' => 'quiz', 'sfwd-question' => 'question' );
	if ( ! isset( $keys[ $post_type ] ) || ! class_exists( 'LearnDash_Custom_Label' ) ) {
		return false;
	}
	$labels = array( LearnDash_Custom_Label::get_label( $keys[ $post_type ] ) );
	$stored = qtrad_raw_option( 'learndash_settings_custom_labels' );
	if ( is_array( $stored ) && ! empty( $stored[ $keys[ $post_type ] ] ) && is_string( $stored[ $keys[ $post_type ] ] ) ) {
		$labels = array_merge( $labels, array_values( qtrad_split( $stored[ $keys[ $post_type ] ], null, true ) ) );
	}
	$labels = array_map( 'trim', array_filter( $labels, 'is_string' ) );
	// A label missing in the editing language is shown with the name of the language it is in.
	foreach ( $labels as $label ) {
		foreach ( qtrad_enabled_languages() as $code ) {
			$labels[] = '(' . qtrad_language_name( $code ) . ') ' . $label;
		}
	}
	return in_array( trim( html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ) ), $labels, true );
}

/** One input per language for LearnDash's custom labels, registration labels and email subjects. */
function qtrad_ld_admin_field_rules( $rules, $screen_id ) {
	$rules['admin_page_learndash_lms_advanced']     = array(
		'selector'    => 'input[type="text"][name^="learndash_settings_custom_labels["]',
		'namePattern' => '',
		'always'      => true,
	);
	$rules['admin_page_learndash_lms_registration'] = array(
		'selector'    => 'input[type="text"][name^="learndash_settings_registration_fields["]',
		'namePattern' => '_label\]$',
		'always'      => false,
	);
	$rules['admin_page_learndash_lms_emails']       = array(
		'selector'    => 'input[type="text"][name$="[subject]"]',
		'namePattern' => '\[subject\]$',
		'always'      => false,
	);
	return $rules;
}

/**
 * LearnDash builds its menus and screen titles from the custom labels, which
 * wp-admin shows in the editing language. The settings screen that edits
 * them reads what is stored.
 */
function qtrad_ld_admin_labels() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen check.
	$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
	if ( in_array( $page, array( 'learndash_lms_advanced', 'learndash_lms_registration' ), true ) || 'options.php' === $GLOBALS['pagenow'] ) {
		return;
	}
	foreach ( qtrad_ld_translated_options() as $name ) {
		add_filter( 'option_' . $name, 'qtrad_translate_option', 5 );
		add_filter( 'pre_update_option_' . $name, 'qtrad_filter_update_option', 5, 3 );
	}
}

/** Answers, messages, hints and result texts follow the editor's language switcher. */
function qtrad_ld_admin_enqueue() {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( qtrad_setting( 'editor_mode', 'lsb' ) === 'raw' || ! $screen || 'post' !== $screen->base || ! in_array( $screen->post_type, array( 'sfwd-question', 'sfwd-quiz' ), true ) || ! wp_script_is( 'qtrad-editor', 'enqueued' ) ) {
		return;
	}
	wp_enqueue_script( 'qtrad-learndash', plugins_url( 'assets/js/learndash.js', QTRAD_FILE ), array( 'qtrad-codec', 'qtrad-editor' ), QTRAD_VERSION, true );
	$names = array();
	foreach ( qtrad_enabled_languages() as $lang ) {
		$names[ $lang ] = qtrad_language_name( $lang );
	}
	wp_localize_script(
		'qtrad-learndash',
		'qtradLearnDashConfig',
		array(
			'enabled'      => qtrad_enabled_languages(),
			'names'        => $names,
			'editLang'     => qtrad_admin_language(),
			'forceMarkers' => (bool) qtrad_setting( 'force_markers', false ),
			'builderLang'  => qtrad_admin_language(),
			'reloadUrl'    => wp_nonce_url( add_query_arg( 'qtrad_lang', '__LANG__' ), 'qtrad_language' ),
			/* translators: 1: language the Quiz Builder shows, 2: language now selected */
			'builderNote'  => __( 'The questions in the Quiz Builder are shown in %1$s. Save your changes, then reload this screen to edit them in %2$s.', 'qtrad' ),
			/* translators: %s: language name */
			'reloadLabel'  => __( 'Reload in %s', 'qtrad' ),
		)
	);
}

/**
 * LearnDash loads quiz questions through a hook only with the Quiz Builder on
 * and its question data upgraded. Without both, questions show every language.
 */
function qtrad_ld_legacy_quiz_notice() {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || ! current_user_can( 'manage_options' ) || ( 'sfwd-quiz' !== $screen->post_type && false === strpos( (string) $screen->id, 'learndash_lms' ) ) ) {
		return;
	}
	$builder  = class_exists( 'LearnDash_Settings_Section' ) && 'yes' === LearnDash_Settings_Section::get_section_setting( 'LearnDash_Settings_Quizzes_Builder', 'enabled' );
	$upgraded = function_exists( 'learndash_is_data_upgrade_quiz_questions_updated' ) && true === learndash_is_data_upgrade_quiz_questions_updated();
	if ( $builder && $upgraded ) {
		return;
	}
	echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'qTrad shows quiz questions and answers in the visitor\'s language only when the LearnDash Quiz Builder is enabled and LearnDash\'s question data upgrade has run (LearnDash LMS > Settings > Advanced > Data Upgrades). Until then, quizzes show every language.', 'qtrad' ) . '</p></div>';
}
