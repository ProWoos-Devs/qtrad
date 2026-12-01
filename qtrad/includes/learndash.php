<?php
/**
 * LearnDash LMS. Courses, lessons and quizzes are posts and follow the
 * language like any other post. Quiz questions, answers, messages, hints and
 * result texts live in LearnDash's own tables; they are shown in the
 * visitor's language when LearnDash loads them, so a quiz is also graded
 * against the text the student saw. Enrollment, progress, attempts and
 * certificates stay shared across languages.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function qtrad_learndash_active() {
	return defined( 'LEARNDASH_VERSION' );
}

/** Runs before the request language is set, so LearnDash's own AJAX requests are known in time. */
function qtrad_register_learndash_ajax() {
	if ( qtrad_learndash_active() ) {
		add_filter( 'qtrad_front_ajax_actions', 'qtrad_ld_front_ajax_actions' );
		add_filter( 'qtrad_option_is_raw', 'qtrad_ld_option_is_raw', 10, 2 );
		add_filter( 'rest_pre_dispatch', 'qtrad_ld_rest_route_query', 0, 3 );
		add_filter( 'qtrad_front_ajax_shared_actions', 'qtrad_ld_shared_ajax_actions' );
	}
}

/**
 * The builders' REST address carries the editing language as a query
 * argument (see qtrad_ld_builder_data()), so the query a builder adds to a
 * route, ?force=true when a new step is cancelled, arrives inside the route.
 * It is split back before the route is matched.
 */
function qtrad_ld_rest_route_query( $result, $server, $request ) {
	if ( ! $request instanceof WP_REST_Request || null === $request->get_param( 'qtrad_language' ) || false === strpos( $request->get_route(), '?' ) ) {
		return $result;
	}
	list( $route, $query ) = explode( '?', $request->get_route(), 2 );
	$request->set_route( $route );
	parse_str( $query, $args );
	// The only query LearnDash's builders add.
	if ( isset( $args['force'] ) && is_string( $args['force'] ) && null === $request->get_param( 'force' ) ) {
		$request->set_query_params( array_merge( $request->get_query_params(), array( 'force' => sanitize_key( $args['force'] ) ) ) );
	}
	return $result;
}

/** LearnDash AJAX actions that wp-admin uses as well, such as its quiz statistics screens. */
function qtrad_ld_shared_ajax_actions( $actions ) {
	return array_merge( (array) $actions, array( 'wp_pro_quiz_admin_ajax', 'wp_pro_quiz_admin_ajax_statistic_load_user' ) );
}

/** LearnDash AJAX actions that render for a student: quizzes, statistics, pagers, course grid and essays. */
function qtrad_ld_front_ajax_actions( $actions ) {
	return array_merge(
		(array) $actions,
		array(
			'ld_adv_quiz_pro_ajax',
			'wp_pro_quiz_completed_quiz',
			'wp_pro_quiz_load_quiz_data',
			'wp_pro_quiz_check_lock',
			'wp_pro_quiz_add_toplist',
			'wp_pro_quiz_show_front_toplist',
			'wp_pro_quiz_cookie_save_quiz',
			'wp_pro_quiz_admin_ajax',
			'wp_pro_quiz_admin_ajax_load_data',
			'wp_pro_quiz_admin_ajax_statistic_load_user',
			'learndash_upload_essay',
			'ld_course_list_shortcode_pager',
			'ld_course_navigation_pager',
			'ld_course_progress_pager',
			'ld30_ajax_pager',
			'ld30_ajax_profile_search',
			'ld30_modern_course_accordion_lesson_pagination',
			'ld30_modern_lesson_accordion_topic_pagination',
			'ld_cg_load_more',
			'ld_cg_apply_filter',
		)
	);
}

function qtrad_register_learndash_hooks() {
	if ( ! qtrad_learndash_active() ) {
		return;
	}
	// A purchase is often recorded in a payment provider's request; its emails are built in the buyer's language.
	add_action( 'learndash_transaction_created', 'qtrad_ld_transaction_language_start', 1 );
	add_action( 'learndash_transaction_created', 'qtrad_ld_transaction_language_end', PHP_INT_MAX );
	// Cloze and assessment answers are parsed for their blanks, also when LearnDash counts their points on save.
	add_filter( 'learndash_quiz_question_answer_preprocess', 'qtrad_ld_answer_preprocess', 5 );
	// The quiz emails put the stored quiz and category names into templates that carry their own markers.
	add_filter( 'learndash_quiz_email_note_user_message', 'qtrad_ld_quiz_email_message', 5, 5 );
	add_filter( 'learndash_quiz_email_note_admin_message', 'qtrad_ld_quiz_email_message', 5, 5 );
	add_filter( 'learndash_quiz_email', 'qtrad_ld_quiz_email_user', 5, 2 );
	add_filter( 'learndash_quiz_email_admin', 'qtrad_ld_quiz_email_admin', 5, 2 );
	add_filter( 'learndash_quiz_completed_email', 'qtrad_ld_quiz_email', 5, 2 );
	add_filter( 'learndash_quiz_completed_email_admin', 'qtrad_ld_quiz_email', 5, 2 );
	// A v3 certificate stores its values when it is issued, in the learner's language.
	add_filter( 'learndash_certificate_v3_token_values', 'qtrad_ld_certificate_tokens', 20, 2 );
	if ( ! qtrad_translates_values() ) {
		return;
	}
	// Quiz questions as LearnDash loads them, for display and for grading alike.
	add_filter( 'learndash_fetch_quiz_questions', 'qtrad_ld_translate_questions', 20 );
	// Hints and quiz result texts are printed through comment_text without a comment.
	add_filter( 'comment_text', 'qtrad_ld_comment_text', 0, 3 );
	// Quiz name, category names and the leaderboard have no loader hook; they are resolved in the finished quiz.
	add_filter( 'learndash_quiz_content', 'qtrad_ld_text', 20 );
	add_filter( 'learndash_question_statistics_data', 'qtrad_ld_statistics_data', 20 );
	foreach ( array( 'learndash_quiz_statistics_questionName', 'learndash_quiz_statistics_questionCorrectMsg', 'learndash_quiz_statistics_questionIncorrectMsg', 'learndash_courseinfo', 'learndash_groupinfo', 'learndash_quizinfo', 'learndash_certificate_content', 'learndash_certificate_document_title', 'learndash_focus_header_text' ) as $hook ) {
		add_filter( $hook, 'qtrad_ld_text', 20 );
	}
	add_filter( 'learndash_course_grid_template_post_attributes', 'qtrad_ld_course_grid_attributes', 20 );
	// Before LearnDash checks, at priority 5, whether the certificate's first block is its builder block.
	add_action( 'wp', 'qtrad_ld_certificate_blocks', 1 );
	add_filter( 'get_post_metadata', 'qtrad_ld_course_sections', 9, 4 );
	add_filter( 'get_post_metadata', 'qtrad_ld_materials', 9, 4 );
	// LearnDash writes its whole settings array back on some visitor requests, such as a free enrollment.
	add_filter( 'update_post_metadata', 'qtrad_ld_materials_update', 9, 5 );
	foreach ( qtrad_ld_translated_options() as $name ) {
		add_filter( 'option_' . $name, 'qtrad_translate_option', 5 );
		add_filter( 'pre_update_option_' . $name, 'qtrad_filter_update_option', 5, 3 );
	}
}

/**
 * LearnDash fills the quiz emails with the stored quiz name and question
 * category names, every language included, inside a template that may carry
 * markers of its own. Markers inside markers are not read as one text, so
 * those names are resolved on their own, in the recipient's language.
 *
 * The message is formatted after it is filled (a plain text message loses its
 * tags), so the names wait there as placeholders, and comment markers, which
 * are tags too, are written as brackets.
 */
function qtrad_ld_quiz_email_names( $quiz, $categories = null ) {
	if ( ! is_object( $quiz ) || ! method_exists( $quiz, 'getName' ) ) {
		return array();
	}
	$names = array( (string) $quiz->getName() );
	if ( ! is_array( $categories ) && class_exists( 'WpProQuiz_Model_CategoryMapper' ) ) {
		$categories = ( new WpProQuiz_Model_CategoryMapper() )->fetchByQuiz( $quiz );
	}
	foreach ( (array) $categories as $category ) {
		if ( is_object( $category ) && method_exists( $category, 'getCategoryName' ) ) {
			$names[] = (string) $category->getCategoryName();
		}
	}
	return array_values( array_unique( array_filter( $names, 'qtrad_has_lang_tags' ) ) );
}

function qtrad_ld_quiz_email_placeholder( $name ) {
	return 'qtradldname' . md5( $name );
}

function qtrad_ld_quiz_email_message( $message, $values = array(), $quiz = null, $result = null, $categories = null ) {
	if ( ! is_string( $message ) ) {
		return $message;
	}
	$map = array();
	foreach ( qtrad_ld_quiz_email_names( $quiz, $categories ) as $name ) {
		$map[ $name ] = qtrad_ld_quiz_email_placeholder( $name );
		// Kept for the email filter, which gets the quiz but not these categories.
		$GLOBALS['qtrad_ld_quiz_email_names'][ $name ] = true;
	}
	// One pass, longest name first, so a name that contains another is replaced whole.
	$message = $map ? strtr( $message, $map ) : $message;
	return preg_replace( array( '/<!--:([a-z]{2,3})-->/i', '/<!--:-->/' ), array( '[:$1]', '[:]' ), $message );
}

function qtrad_ld_quiz_email_user( $params, $quiz = null ) {
	return qtrad_ld_quiz_email( $params, $quiz, 'user_mail_html' );
}

function qtrad_ld_quiz_email_admin( $params, $quiz = null ) {
	return qtrad_ld_quiz_email( $params, $quiz, 'admin_mail_html' );
}

function qtrad_ld_quiz_email( $params, $quiz = null, $html_setting = '' ) {
	if ( ! is_array( $params ) ) {
		return $params;
	}
	$names = array_keys( array_merge( array_fill_keys( qtrad_ld_quiz_email_names( $quiz ), true ), isset( $GLOBALS['qtrad_ld_quiz_email_names'] ) ? (array) $GLOBALS['qtrad_ld_quiz_email_names'] : array() ) );
	if ( ! $names ) {
		return $params;
	}
	$lang = qtrad_mail_recipient_language( isset( $params['email'] ) ? $params['email'] : '' );
	if ( '' === $lang ) {
		$lang = qtrad_translates_values() ? qtrad_current_language() : qtrad_default_language();
	}
	$html = true;
	if ( '' !== $html_setting && class_exists( 'LearnDash_Settings_Section' ) ) {
		$settings = LearnDash_Settings_Section::get_section_settings_all( 'LearnDash_Settings_Quizzes_Email' );
		// As LearnDash decides how to format each message: the student's needs 'yes', the admin's any value.
		$html = 'admin_mail_html' === $html_setting ? ! empty( $settings[ $html_setting ] ) : ( isset( $settings[ $html_setting ] ) && 'yes' === $settings[ $html_setting ] );
	}
	$map = array();
	foreach ( $names as $name ) {
		$text         = qtrad_use_language( $name, $lang, false, false, false );
		$map[ $name ] = $text;
		// Formatted as LearnDash formats the message it is in.
		$map[ qtrad_ld_quiz_email_placeholder( $name ) ] = $html ? $text : esc_html( wp_strip_all_tags( wptexturize( $text ) ) );
	}
	foreach ( array( 'subject', 'msg' ) as $key ) {
		if ( isset( $params[ $key ] ) && is_string( $params[ $key ] ) ) {
			// strtr() tries the longest name first, so a name that contains another is replaced whole.
			$params[ $key ] = strtr( $params[ $key ], $map );
		}
	}
	return $params;
}

/** Settings that students see as labels: custom labels and the registration form. */
function qtrad_ld_translated_options() {
	return array( 'learndash_settings_custom_labels', 'learndash_settings_registration_fields' );
}

/**
 * Email settings keep their language markers until the email is sent, so
 * every recipient gets their own language; see qtrad_mail_language().
 */
function qtrad_ld_option_is_raw( $raw, $name ) {
	return $raw || (bool) preg_match( '/^learndash_settings_(?:emails_|quizzes_email$|payments_emails_)/', (string) $name );
}

/** Text in the current language without a language prefix: grading compares it, and LearnDash skips empty answers. */
function qtrad_ld_text( $text ) {
	if ( ! is_string( $text ) || ! qtrad_has_lang_tags( $text ) ) {
		return $text;
	}
	return qtrad_use_language( $text, qtrad_current_language(), false, false, false );
}

/** Copies, so a question object LearnDash may save later keeps every language. */
function qtrad_ld_translate_questions( $questions ) {
	if ( is_array( $questions ) ) {
		foreach ( $questions as $key => $question ) {
			if ( is_object( $question ) && class_exists( 'WpProQuiz_Model_Question' ) && $question instanceof WpProQuiz_Model_Question ) {
				$questions[ $key ] = clone $question;
				qtrad_ld_translate_question( $questions[ $key ] );
			}
		}
	}
	return $questions;
}

/**
 * The blanks of a cloze or assessment answer in one language: the visitor's
 * where values are translated, else the default language, so the points
 * LearnDash counts on save match what a student can earn.
 */
function qtrad_ld_answer_preprocess( $text ) {
	if ( ! is_string( $text ) || ! qtrad_has_lang_tags( $text ) ) {
		return $text;
	}
	return qtrad_use_language( $text, qtrad_translates_values() ? qtrad_current_language() : qtrad_default_language(), false, false, false );
}

/**
 * The question title stays as stored: students do not see it, and essay
 * submissions copy it into the title of their post, which is translated
 * wherever that post is shown.
 */
function qtrad_ld_translate_question( $question ) {
	if ( ! is_object( $question ) || ! class_exists( 'WpProQuiz_Model_Question' ) || ! $question instanceof WpProQuiz_Model_Question ) {
		return;
	}
	foreach ( array( 'Question', 'CorrectMsg', 'IncorrectMsg', 'TipMsg' ) as $field ) {
		$value = $question->{'get' . $field}();
		if ( qtrad_has_lang_tags( $value ) ) {
			$question->{'set' . $field}( qtrad_ld_text( $value ) );
		}
	}
	$answers = $question->getAnswerData();
	if ( is_array( $answers ) ) {
		$question->setAnswerData( qtrad_ld_translate_answers( $answers ) );
	}
}

/**
 * Copies, so the objects LearnDash may save stay untouched. Answers keep
 * their order: single, multiple, sort and matrix questions are graded by
 * position, free text and cloze against the current language's text.
 */
function qtrad_ld_translate_answers( $answers ) {
	foreach ( $answers as $key => $answer ) {
		if ( ! is_object( $answer ) || ! $answer instanceof WpProQuiz_Model_AnswerTypes ) {
			continue;
		}
		$copy = clone $answer;
		$copy->setAnswer( qtrad_ld_text( (string) $answer->getAnswer() ) );
		$copy->setSortString( qtrad_ld_text( (string) $answer->getSortString() ) );
		$answers[ $key ] = $copy;
	}
	return $answers;
}

function qtrad_ld_comment_text( $text, $comment = null, $args = null ) {
	return null === $comment ? qtrad_ld_text( $text ) : $text;
}

/** A student's statistics show the question as it reads in the current language. */
function qtrad_ld_statistics_data( $data ) {
	if ( ! is_array( $data ) ) {
		return $data;
	}
	foreach ( array( 'questionName', 'questionCorrectMsg', 'questionIncorrectMsg', 'questionTipMsg', 'categoryName' ) as $key ) {
		if ( isset( $data[ $key ] ) ) {
			$data[ $key ] = qtrad_ld_text( $data[ $key ] );
		}
	}
	if ( isset( $data['questionAnswerData'] ) && is_array( $data['questionAnswerData'] ) ) {
		$data['questionAnswerData'] = qtrad_ld_translate_answers( $data['questionAnswerData'] );
	}
	return $data;
}

/** The course grid reads post titles directly. */
function qtrad_ld_course_grid_attributes( $attributes ) {
	if ( ! is_array( $attributes ) ) {
		return $attributes;
	}
	foreach ( $attributes as $key => $value ) {
		if ( is_string( $value ) ) {
			$attributes[ $key ] = qtrad_ld_text( $value );
		}
	}
	return $attributes;
}

/**
 * Section headings of a course are JSON in one meta value; each heading falls
 * back on its own. Runs before qTrad's general custom field filters, which
 * would read the whole JSON as one text.
 */
function qtrad_ld_course_sections( $value, $object_id, $meta_key, $single ) {
	if ( 'course_sections' !== $meta_key || null !== $value || ! empty( $GLOBALS['qtrad_raw_meta'] ) ) {
		return $value;
	}
	$stored = qtrad_raw_post_meta( $object_id, $meta_key );
	$stored = is_array( $stored ) && isset( $stored[0] ) ? $stored[0] : null;
	if ( ! is_string( $stored ) || ! qtrad_has_lang_tags( $stored ) ) {
		return $value;
	}
	$sections = json_decode( $stored, true );
	if ( ! is_array( $sections ) ) {
		return $value;
	}
	foreach ( $sections as $key => $section ) {
		if ( is_array( $section ) && isset( $section['post_title'] ) ) {
			$sections[ $key ]['post_title'] = qtrad_ld_text( $section['post_title'] );
		}
	}
	return array( wp_json_encode( $sections ) );
}

function qtrad_ld_transaction_language_start( $transaction_id ) {
	$GLOBALS['qtrad_ld_transaction'][] = array( 'language' => qtrad_current_language(), 'locale' => false );
	$transaction = class_exists( 'LearnDash\\Core\\Models\\Transaction' ) ? \LearnDash\Core\Models\Transaction::find( (int) $transaction_id ) : null;
	$user        = $transaction ? $transaction->get_user() : null;
	if ( ! $user || empty( $user->ID ) ) {
		return;
	}
	$lang = qtrad_user_language( $user->ID );
	if ( $lang === qtrad_current_language() ) {
		return;
	}
	$locales = qtrad_config( 'locale' );
	$state   = array_pop( $GLOBALS['qtrad_ld_transaction'] );
	if ( ! empty( $locales[ $lang ] ) && function_exists( 'switch_to_locale' ) ) {
		$state['locale'] = switch_to_locale( $locales[ $lang ] );
	}
	$GLOBALS['qtrad_ld_transaction'][] = $state;
	qtrad_set_language( $lang );
}

function qtrad_ld_transaction_language_end() {
	if ( empty( $GLOBALS['qtrad_ld_transaction'] ) ) {
		return;
	}
	$state = array_pop( $GLOBALS['qtrad_ld_transaction'] );
	if ( $state['locale'] ) {
		restore_previous_locale();
	}
	qtrad_set_language( $state['language'] );
}

/** Titles and names a v3 certificate keeps, in the language of the learner it is issued to. */
function qtrad_ld_certificate_tokens( $values, $context = null ) {
	if ( ! is_array( $values ) ) {
		return $values;
	}
	$learner = is_object( $context ) && isset( $context->learner ) && $context->learner instanceof WP_User ? $context->learner : null;
	$lang    = $learner ? qtrad_user_language( $learner->ID ) : qtrad_current_language();
	foreach ( $values as $key => $value ) {
		if ( is_string( $value ) && qtrad_has_lang_tags( $value ) ) {
			$values[ $key ] = qtrad_use_language( $value, $lang, false, false, false );
		}
	}
	return $values;
}

/**
 * Block-based (v2) certificates parse the certificate's stored blocks
 * themselves, without the_content, also to tell whether a certificate is
 * block-based at all; on a certificate's own address they are parsed in the
 * current language.
 */
function qtrad_ld_certificate_blocks() {
	if ( function_exists( 'is_singular' ) && is_singular( 'sfwd-certificates' ) && class_exists( 'WP_Block_Parser' ) ) {
		require_once QTRAD_DIR . 'includes/class-qtrad-learndash-block-parser.php';
		add_filter( 'block_parser_class', 'qtrad_ld_block_parser_class' );
	}
}

function qtrad_ld_block_parser_class() {
	return 'Qtrad_LearnDash_Block_Parser';
}

/**
 * Course, lesson, topic, quiz and group materials live in LearnDash's settings
 * meta (_sfwd-quiz and so on), which LearnDash prints without the_content.
 */
function qtrad_ld_settings_meta_keys() {
	return array( '_sfwd-courses', '_sfwd-lessons', '_sfwd-topic', '_sfwd-quiz', '_groups' );
}

function qtrad_ld_materials( $value, $object_id, $meta_key, $single ) {
	// With every custom field translated, qTrad's general filter translates the whole settings array.
	if ( null !== $value || ! empty( $GLOBALS['qtrad_raw_meta'] ) || qtrad_setting( 'translate_meta', false ) || ! in_array( $meta_key, qtrad_ld_settings_meta_keys(), true ) ) {
		return $value;
	}
	$stored = qtrad_raw_post_meta( $object_id, $meta_key );
	// One row, as the save below expects.
	if ( ! is_array( $stored ) || 1 !== count( $stored ) || ! is_array( $stored[0] ) ) {
		return $value;
	}
	$changed = false;
	foreach ( $stored[0] as $key => $setting ) {
		if ( is_string( $key ) && '_materials' === substr( $key, -10 ) && is_string( $setting ) && qtrad_has_lang_tags( $setting ) ) {
			$stored[0][ $key ] = qtrad_use_current( $setting );
			$changed           = true;
		}
	}
	return $changed ? ( $single ? array( $stored[0] ) : $stored ) : $value;
}

/**
 * When LearnDash saves the settings array it read in the visitor's language,
 * the materials it did not change keep every language.
 */
function qtrad_ld_materials_update( $check, $object_id, $meta_key, $meta_value, $prev_value ) {
	static $busy = false;
	if ( null !== $check || $busy || ! is_array( $meta_value ) || ! in_array( $meta_key, qtrad_ld_settings_meta_keys(), true ) ) {
		return $check;
	}
	$stored = qtrad_raw_post_meta( $object_id, $meta_key );
	if ( ! is_array( $stored ) || 1 !== count( $stored ) || ! is_array( $stored[0] ) ) {
		return $check;
	}
	$restored = $meta_value;
	foreach ( $stored[0] as $key => $setting ) {
		if ( is_string( $key ) && '_materials' === substr( $key, -10 ) && isset( $restored[ $key ] ) ) {
			$restored[ $key ] = qtrad_restore_raw( $restored[ $key ], $setting );
		}
	}
	if ( $restored === $meta_value ) {
		return $check;
	}
	$busy = true;
	try {
		// WordPress has unslashed the value before this filter.
		return (bool) update_metadata( 'post', $object_id, $meta_key, wp_slash( $restored ), $prev_value );
	} finally {
		$busy = false;
	}
}
