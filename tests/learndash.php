<?php
// LearnDash checks. LearnDash is commercial: it is never committed, packaged or
// downloaded here. The runner unpacks it from QTRAD_LEARNDASH_ZIP into a
// disposable site; without it this suite does not run.
if (empty($argv[1]) || !is_file($argv[1] . '/.qtrad-disposable')) { fwrite(STDERR, "Supply a disposable site.\n"); exit(2); }
define('WP_CLI', false);
$_SERVER['HTTP_HOST'] = getenv('QTRAD_TEST_HOST') ?: '127.0.0.1:8931';
$_SERVER['REQUEST_URI'] = getenv('QTRAD_TEST_URI') ?: '/';
$_SERVER['HTTP_USER_AGENT'] = 'qTrad tests';
// No mail leaves a test run; wp_mail filters still run, so the language is checked on the way.
$GLOBALS['ld_mails'] = array();
require $argv[1] . '/wp-load.php';
add_filter('pre_wp_mail', function ($return, $atts) { $GLOBALS['ld_mails'][] = $atts; return true; }, PHP_INT_MAX, 2);
if (!defined('LEARNDASH_VERSION') || !function_exists('qtrad_ld_translate_question')) { fwrite(STDERR, "LearnDash and qTrad must both be active.\n"); exit(2); }
global $wpdb;
$cases = array();
function ld_check($name, $expected, $actual) {
    global $cases; $cases[] = array('case' => $name, 'pass' => $expected === $actual, 'expected' => $expected, 'actual' => $actual);
}
function ld_lang($lang) { qtrad_set_language($lang); }
function ld_markers($html) { return (bool) preg_match('/\[:[a-z]{2,3}\]|\[:\]|\{:[a-z]{2,3}\}|<!--:[a-z]{2,3}-->/i', $html); }
function ld_table($name) { return LDLMS_DB::get_table_name($name); }
function ld_raw_rows($ids) {
    global $wpdb;
    $rows = array();
    foreach ($ids as $id) { $rows[$id] = $wpdb->get_row($wpdb->prepare('SELECT title, question, correct_msg, incorrect_msg, tip_msg, answer_data FROM ' . ld_table('quiz_question') . ' WHERE id = %d', $id), ARRAY_A); }
    return $rows;
}

update_option('qtranslate_enabled_languages', array('en', 'de', 'es'));
update_option('qtranslate_default_language', 'en');
update_option('qtrad_settings', array('write_format' => 'keep', 'extra_fields' => '', 'translate_meta' => false, 'translate_options' => 'none'));
qtrad_reset_config();
$GLOBALS['qtrad_translates_values'] = true;

// Fixture: a course with a lesson and a quiz holding one question of each type.
foreach (get_posts(array('post_type' => array('sfwd-courses', 'sfwd-lessons', 'sfwd-quiz', 'sfwd-question', 'sfwd-essays', 'sfwd-certificates', 'post', 'page', 'attachment'), 'post_status' => 'any', 'numberposts' => -1, 'meta_key' => '_qtrad_ld_fixture', 'fields' => 'ids')) as $old) { wp_delete_post($old, true); }
$admin = get_users(array('role' => 'administrator', 'number' => 1, 'fields' => 'ID'));
wp_set_current_user((int) $admin[0]);
$fixture = function ($type, $title, $content = '') {
    $id = wp_insert_post(array('post_type' => $type, 'post_status' => 'publish', 'post_title' => $title, 'post_content' => $content, 'qtrad_language' => 'en'));
    update_post_meta($id, '_qtrad_ld_fixture', 1);
    return $id;
};
$course = $fixture('sfwd-courses', '[:en]Astronomy[:de]Astronomie[:es]Astronomía[:]', '[:en]Course text[:de]Kurstext[:es]Texto del curso[:]');
learndash_update_setting($course, 'course_price_type', 'open');
update_post_meta($course, 'course_sections', wp_json_encode(array(array('order' => 0, 'ID' => 1, 'post_title' => '[:en]Basics[:de]Grundlagen[:es]Fundamentos[:]', 'url' => '', 'edit_link' => '', 'tree' => array(), 'expanded' => false, 'type' => 'section-heading'))));
$profile = $fixture('post', '[:en]Profile[:de]Profil[:es]Perfil[:]', '[ld_profile]');
$lesson = $fixture('sfwd-lessons', '[:en]The sky[:de]Der Himmel[:es]El cielo[:]');
learndash_update_setting($lesson, 'course', $course);
$quiz = $fixture('sfwd-quiz', '[:en]Sky quiz[:de]Himmelsquiz[:es]Prueba del cielo[:]');
learndash_update_setting($quiz, 'course', $course);
learndash_update_setting($quiz, 'lesson', $lesson);
$quiz_model = new WpProQuiz_Model_Quiz();
$quiz_model->setName('[:en]Sky quiz[:de]Himmelsquiz[:es]Prueba del cielo[:]');
$quiz_model->setText('AAZZAAZZ');
$quiz_model->setPostId($quiz);
$quiz_model->setResultGradeEnabled(true);
$quiz_model->setResultText(array('prozent' => array(0, 50), 'activ' => array(1, 1), 'text' => array('[:en]Keep going[:de]Weiter so[:es]Sigue así[:]', '[:en]Well done[:de]Gut gemacht[:es]Bien hecho[:]')));
$quiz_model->setShowPoints(true);
$quiz_mapper = new WpProQuiz_Model_QuizMapper();
$quiz_mapper->save($quiz_model);
$pro_quiz = (int) $quiz_model->getId();
learndash_update_setting($quiz, 'quiz_pro', $pro_quiz);
learndash_update_setting($quiz, 'resultGradeEnabled', true);
$quiz_settings = (array) get_post_meta($quiz, '_sfwd-quiz', true);
$quiz_settings['sfwd-quiz_quiz_materials_enabled'] = 'on';
$quiz_settings['sfwd-quiz_quiz_materials'] = '[:en]Read chapter one[:de]Lies Kapitel eins[:es]Lee el capítulo uno[:]';
update_post_meta($quiz, '_sfwd-quiz', $quiz_settings);
update_post_meta($quiz, 'quiz_pro_id', $pro_quiz);
$category = new WpProQuiz_Model_Category();
$category->setCategoryName('[:en]Weather[:de]Wetter[:es]Tiempo[:]');
(new WpProQuiz_Model_CategoryMapper())->save($category);

function ld_answer($answer, $correct = false, $sort = '') {
    $a = new WpProQuiz_Model_AnswerTypes();
    $a->setAnswer($answer); $a->setCorrect($correct); $a->setPoints(1); $a->setSortString($sort);
    return $a;
}
$question_specs = array(
    'single' => array(array(ld_answer('[:en]Red[:de]Rot[:es]Rojo[:]'), ld_answer('[:en]Blue[:de]Blau[:es]Azul[:]', true), ld_answer('[:en]Green[:de]Grün[:es]Verde[:]'))),
    'multiple' => array(array(ld_answer('[:en]Sun[:de]Sonne[:es]Sol[:]', true), ld_answer('[:en]Rock[:de]Stein[:es]Piedra[:]'), ld_answer('[:en]Moon[:de]Mond[:es]Luna[:]', true))),
    'free_answer' => array(array(ld_answer("[:en]blue\nlight blue[:de]blau\nhellblau[:es]azul\nceleste[:]", true))),
    'sort_answer' => array(array(ld_answer('[:en]Morning[:de]Morgen[:es]Mañana[:]'), ld_answer('[:en]Noon[:de]Mittag[:es]Mediodía[:]'), ld_answer('[:en]Night[:de]Nacht[:es]Noche[:]'))),
    'matrix_sort_answer' => array(array(ld_answer('[:en]Day[:de]Tag[:es]Día[:]', false, '[:en]Sun[:de]Sonne[:es]Sol[:]'), ld_answer('[:en]Night[:de]Nacht[:es]Noche[:]', false, '[:en]Moon[:de]Mond[:es]Luna[:]'))),
    'cloze_answer' => array(array(ld_answer('[:en]The sky is {blue}.[:de]Der Himmel ist {blau}.[:es]El cielo es {azul}.[:]'))),
    'assessment_answer' => array(array(ld_answer('[:en]Less { [1] [2] [3] } more[:de]Weniger { [1] [2] [3] } mehr[:es]Menos { [1] [2] [3] } más[:]'))),
    'essay' => array(array()),
);
$questions = array();
$sort = 0;
foreach ($question_specs as $type => $spec) {
    $post = $fixture('sfwd-question', '[:en]Question ' . $type . '[:de]Frage ' . $type . '[:es]Pregunta ' . $type . '[:]', '[:en]Q-' . $type . ' in English[:de]F-' . $type . ' auf Deutsch[:es]P-' . $type . ' en español[:]');
    $model = new WpProQuiz_Model_Question();
    $model->setQuizId($pro_quiz);
    $model->setSort(++$sort);
    $model->setTitle(get_post_field('post_title', $post, 'raw'));
    $model->setQuestion(get_post_field('post_content', $post, 'raw'));
    $model->setAnswerType($type);
    $model->setPoints(1);
    $model->setCategoryId($category->getCategoryId());
    $model->setCorrectMsg('[:en]Right ' . $type . '[:de]Richtig ' . $type . '[:es]Correcto ' . $type . '[:]');
    $model->setIncorrectMsg('[:en]Wrong ' . $type . '[:de]Falsch ' . $type . '[:es]Incorrecto ' . $type . '[:]');
    $model->setTipEnabled(true);
    $model->setTipMsg('[:en]Hint ' . $type . '[:de]Tipp ' . $type . '[:es]Pista ' . $type . '[:]');
    if ('essay' === $type) {
        $essay = new WpProQuiz_Model_AnswerTypes(); $essay->setGraded(true); $essay->setGradedType('text'); $essay->setGradingProgression('not-graded-none');
        $model->setAnswerData(array($essay));
    } else {
        $model->setAnswerData($spec[0]);
    }
    $saved = (new WpProQuiz_Model_QuestionMapper())->save($model);
    update_post_meta($post, 'question_pro_id', $saved->getId());
    update_post_meta($post, 'question_type', $type);
    learndash_update_setting($post, 'quiz', $quiz);
    $questions[$type] = array('post' => $post, 'pro' => (int) $saved->getId());
}
$question_ids = array();
foreach ($questions as $q) { $question_ids[$q['post']] = $q['pro']; }
update_post_meta($quiz, 'ld_quiz_questions', $question_ids);
LDLMS_Factory_Post::quiz_questions($quiz)->set_questions($question_ids);
$stored_before = ld_raw_rows(array_values($question_ids));
ld_check('questions are stored with all languages', true, ld_markers((string) $stored_before[$questions['single']['pro']]['answer_data']) && ld_markers((string) $stored_before[$questions['single']['pro']]['correct_msg']));

// A student enrolled in the course.
$student = username_exists('qtrad_ld_student') ?: wp_create_user('qtrad_ld_student', 'qtrad-ld-student-only', 'student@example.invalid');
wp_set_password('qtrad-ld-student-only', $student);
ld_update_course_access($student, $course);
// An editor for the browser checks of the question screen, and an image for its "add media" button.
$editor = username_exists('qtrad_ld_editor') ?: wp_create_user('qtrad_ld_editor', 'qtrad-ld-editor-only', 'editor@example.invalid');
wp_set_password('qtrad-ld-editor-only', $editor);
(new WP_User($editor))->set_role('administrator');
$upload = wp_upload_bits('qtrad-ld-media.png', null, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
$media = empty($upload['error']) ? wp_insert_attachment(array('post_mime_type' => 'image/png', 'post_title' => 'qTrad media', 'post_status' => 'inherit'), $upload['file']) : 0;
if ($media) { update_post_meta($media, '_qtrad_ld_fixture', 1); }
ld_check('media library has an image for the answer media button', true, (bool) $media);
wp_set_current_user($student);

$expected = array(
    'en' => array('Q-single in English', 'Blue', 'Sun', 'Morning', 'Day', 'Moon', 'The sky is', 'Less', 'Hint single', 'Keep going', 'Well done'),
    'de' => array('F-single auf Deutsch', 'Blau', 'Sonne', 'Morgen', 'Tag', 'Mond', 'Der Himmel ist', 'Weniger', 'Tipp single', 'Weiter so', 'Gut gemacht'),
    'es' => array('P-single en español', 'Azul', 'Sol', 'Mañana', 'Día', 'Luna', 'El cielo es', 'Menos', 'Pista single', 'Sigue así', 'Bien hecho'),
);
$rendered = array();
foreach (array('en', 'de', 'es') as $lang) {
    ld_lang($lang);
    $GLOBALS['post'] = get_post($quiz); setup_postdata($GLOBALS['post']);
    $html = do_shortcode('[ld_quiz quiz_id="' . $quiz . '" course_id="' . $course . '"]');
    $rendered[$lang] = $html;
    ld_check("quiz in $lang has no language marker", false, ld_markers($html));
    $missing = array();
    foreach ($expected[$lang] as $text) { if (false === strpos($html, $text)) { $missing[] = $text; } }
    ld_check("quiz in $lang shows its own texts", array(), $missing);
    $other = array();
    foreach ($expected as $code => $texts) { if ($code !== $lang && false !== strpos($html, $texts[0])) { $other[] = $code; } }
    ld_check("quiz in $lang shows no other language", array(), $other);
}
wp_reset_postdata();
ld_check('rendering left the stored questions unchanged', $stored_before, ld_raw_rows(array_values($question_ids)));

// Grading through LearnDash's own path, in each language.
function ld_grade($lang, $responses) {
    global $quiz, $pro_quiz, $course;
    ld_lang($lang);
    // An AJAX request has no current post.
    $GLOBALS['post'] = null;
    $user = get_current_user_id();
    $data = array('quizId' => $pro_quiz, 'quiz' => $quiz, 'course_id' => $course, 'quiz_nonce' => wp_create_nonce('sfwd-quiz-nonce-' . $quiz . '-' . $pro_quiz . '-' . $user), 'responses' => $responses);
    $quiz_pro = new LD_QuizPro();
    $json = json_decode($quiz_pro->checkAnswers($data), true);
    return is_array($json) ? $json : array();
}
$answers = array(
    'en' => array('free' => 'Blue', 'cloze' => 'blue'),
    'de' => array('free' => 'hellblau', 'cloze' => 'blau'),
    'es' => array('free' => 'azul', 'cloze' => 'azul'),
);
foreach ($answers as $lang => $typed) {
    $result = ld_grade($lang, array(
        $questions['single']['pro'] => array('response' => array(false, true, false)),
        $questions['multiple']['pro'] => array('response' => array(true, false, true)),
        $questions['free_answer']['pro'] => array('response' => $typed['free']),
        $questions['sort_answer']['pro'] => array('response' => LD_QuizPro::datapos_array($questions['sort_answer']['pro'], 3)),
        $questions['matrix_sort_answer']['pro'] => array('response' => LD_QuizPro::datapos_array($questions['matrix_sort_answer']['pro'], 2)),
        $questions['cloze_answer']['pro'] => array('response' => array($typed['cloze'])),
        $questions['assessment_answer']['pro'] => array('response' => 2),
    ));
    $correct = array();
    foreach (array('single', 'multiple', 'free_answer', 'sort_answer', 'matrix_sort_answer', 'cloze_answer', 'assessment_answer') as $type) {
        $correct[$type] = isset($result[$questions[$type]['pro']]['c']) ? (bool) $result[$questions[$type]['pro']]['c'] : null;
    }
    ld_check("answers in $lang are graded correct", array('single' => true, 'multiple' => true, 'free_answer' => true, 'sort_answer' => true, 'matrix_sort_answer' => true, 'cloze_answer' => true, 'assessment_answer' => true), $correct);
    $message = isset($result[$questions['single']['pro']]['e']['AnswerMessage']) ? $result[$questions['single']['pro']]['e']['AnswerMessage'] : '';
    ld_check("correct message in $lang has no marker and is its own", array(false, true), array(ld_markers($message), false !== strpos($message, array('en' => 'Right single', 'de' => 'Richtig single', 'es' => 'Correcto single')[$lang])));
}
$wrong = ld_grade('es', array(
    $questions['free_answer']['pro'] => array('response' => 'blue'),
    $questions['cloze_answer']['pro'] => array('response' => array('blau')),
    $questions['single']['pro'] => array('response' => array(true, false, false)),
));
ld_check('another language\'s answer is wrong in Spanish', array(false, false, false), array((bool) $wrong[$questions['free_answer']['pro']]['c'], (bool) $wrong[$questions['cloze_answer']['pro']]['c'], (bool) $wrong[$questions['single']['pro']]['c']));
$message = isset($wrong[$questions['single']['pro']]['e']['AnswerMessage']) ? $wrong[$questions['single']['pro']]['e']['AnswerMessage'] : '';
ld_check('incorrect message in Spanish', true, false !== strpos($message, 'Incorrecto single') && !ld_markers($message));
$free_c = isset($wrong[$questions['free_answer']['pro']]['e']['c']) ? (array) $wrong[$questions['free_answer']['pro']]['e']['c'] : array();
ld_check('free text shows the Spanish correct answers', array('azul', 'celeste'), array_values(array_map('strval', $free_c)));
ld_check('grading left the stored questions unchanged', $stored_before, ld_raw_rows(array_values($question_ids)));

// A student's statistics: LearnDash hands each question's stored texts and answers to learndash_question_statistics_data.
ld_lang('de');
$stored_single = (new WpProQuiz_Model_QuestionMapper())->fetch($questions['single']['pro']);
$statistics = apply_filters('learndash_question_statistics_data', array('questionName' => $stored_single->getQuestion(), 'questionCorrectMsg' => $stored_single->getCorrectMsg(), 'questionIncorrectMsg' => $stored_single->getIncorrectMsg(), 'questionAnswerData' => $stored_single->getAnswerData()), $quiz_model, array());
ld_check('statistics in German', array('F-single auf Deutsch', 'Richtig single', 'Falsch single', array('Rot', 'Blau', 'Grün')), array($statistics['questionName'], $statistics['questionCorrectMsg'], $statistics['questionIncorrectMsg'], array_map(function ($a) { return $a->getAnswer(); }, $statistics['questionAnswerData'])));
ld_check('statistics leave the stored answers untouched', '[:en]Red[:de]Rot[:es]Rojo[:]', $stored_single->getAnswerData()[0]->getAnswer());

// Course pieces outside the quiz.
ld_lang('de');
ld_check('section headings in German', 'Grundlagen', json_decode(get_post_meta($course, 'course_sections', true), true)[0]['post_title']);
ld_check('quiz materials in German', 'Lies Kapitel eins', learndash_get_setting($quiz, 'quiz_materials'));
// LearnDash saves its whole settings array on some visitor requests, such as a free enrollment.
learndash_update_setting($quiz, 'repeats', '3');
$GLOBALS['qtrad_raw_meta'] = true;
$raw_quiz_settings = get_post_meta($quiz, '_sfwd-quiz', true);
unset($GLOBALS['qtrad_raw_meta']);
ld_check('a visitor-side save of LearnDash settings keeps every language of the materials', array('[:en]Read chapter one[:de]Lies Kapitel eins[:es]Lee el capítulo uno[:]', '3'), array($raw_quiz_settings['sfwd-quiz_quiz_materials'], (string) $raw_quiz_settings['sfwd-quiz_repeats']));
$changed_settings = get_post_meta($quiz, '_sfwd-quiz', true);
$changed_settings['sfwd-quiz_quiz_materials'] = 'Neu';
update_post_meta($quiz, '_sfwd-quiz', $changed_settings);
$GLOBALS['qtrad_raw_meta'] = true;
ld_check('a changed material is saved as given', 'Neu', get_post_meta($quiz, '_sfwd-quiz', true)['sfwd-quiz_quiz_materials']);
$raw_quiz_settings['sfwd-quiz_quiz_materials'] = '[:en]Read chapter one[:de]Lies Kapitel eins[:es]Lee el capítulo uno[:]';
update_post_meta($quiz, '_sfwd-quiz', $raw_quiz_settings);
unset($GLOBALS['qtrad_raw_meta']);
ld_lang('es');
ld_check('[courseinfo] course title in Spanish', 'Astronomía', do_shortcode('[courseinfo show="course_title" course_id="' . $course . '"]'));
// LearnDash accepts its settings only from its own form; the test writes the stored value directly.
remove_all_filters('pre_update_option_learndash_settings_custom_labels', 30);
update_option('learndash_settings_custom_labels', array_merge((array) get_option('learndash_settings_custom_labels', array()), array('quiz' => '[:en]Test[:de]Prüfung[:es]Examen[:]')));
ld_check('custom label in Spanish', 'Examen', LearnDash_Custom_Label::get_label('quiz'));
ld_lang('de');
ld_check('custom label in German', 'Prüfung', LearnDash_Custom_Label::get_label('quiz'));
$GLOBALS['qtrad_raw_options'] = true;
ld_check('custom label stays stored with all languages', '[:en]Test[:de]Prüfung[:es]Examen[:]', get_option('learndash_settings_custom_labels')['quiz']);
unset($GLOBALS['qtrad_raw_options']);

// Certificates: a legacy (v1) and a block-based (v2) one, each for a course the student completed.
$certificates = array();
$cert_text = array('en' => 'Certificate of completion', 'de' => 'Abschlusszertifikat', 'es' => 'Certificado de finalización');
// Block-based certificates need a background image.
$upload = wp_upload_bits('qtrad-ld-certificate.png', null, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4//8/AAX+Av4N70a4AAAAAElFTkSuQmCC'));
$background = wp_insert_attachment(array('post_mime_type' => 'image/png', 'post_title' => 'Certificate background', 'post_status' => 'inherit'), $upload['file']);
update_post_meta($background, '_qtrad_ld_fixture', 1);
$blocks = function ($title) use ($background) { return '<!-- wp:learndash/ld-certificate-builder {"id":' . $background . '} --><div class="wp-block-learndash-ld-certificate-builder"><!-- wp:heading --><h2 class="wp-block-heading">' . $title . '</h2><!-- /wp:heading --><!-- wp:paragraph --><p>[courseinfo show="course_title"]</p><!-- /wp:paragraph --></div><!-- /wp:learndash/ld-certificate-builder -->'; };
foreach (array('v1' => '[:en]' . $cert_text['en'] . '[:de]' . $cert_text['de'] . '[:es]' . $cert_text['es'] . '[:] [courseinfo show="course_title"]', 'v2' => '[:en]' . $blocks($cert_text['en']) . '[:de]' . $blocks($cert_text['de']) . '[:es]' . $blocks($cert_text['es']) . '[:]') as $engine => $content) {
    wp_set_current_user((int) $admin[0]);
    $cert = $fixture('sfwd-certificates', '[:en]Certificate ' . $engine . '[:de]Zertifikat ' . $engine . '[:es]Certificado ' . $engine . '[:]', $content);
    if ('v2' === $engine) { update_post_meta($cert, 'ld_certificate_builder_on', '1'); }
    $cert_course = $fixture('sfwd-courses', '[:en]Stars ' . $engine . '[:de]Sterne ' . $engine . '[:es]Estrellas ' . $engine . '[:]');
    learndash_update_setting($cert_course, 'course_price_type', 'open');
    learndash_update_setting($cert_course, 'certificate', $cert);
    $cert_lesson = $fixture('sfwd-lessons', '[:en]Lesson ' . $engine . '[:de]Lektion ' . $engine . '[:es]Lección ' . $engine . '[:]');
    learndash_update_setting($cert_lesson, 'course', $cert_course);
    learndash_course_add_child_to_parent($cert_course, $cert_lesson, $cert_course);
    ld_update_course_access($student, $cert_course);
    wp_set_current_user($student);
    learndash_process_mark_complete($student, $cert_lesson, false, $cert_course);
    $link = learndash_get_course_certificate_link($cert_course, $student);
    ld_check("student completed the $engine certificate course", true, '' !== $link);
    $certificates[$engine] = array('course' => $cert_course, 'course_path' => qtrad_strip_path_language(qtrad_relative_path((string) wp_parse_url(get_permalink($cert_course), PHP_URL_PATH))), 'title' => array('en' => 'Stars ' . $engine, 'de' => 'Sterne ' . $engine, 'es' => 'Estrellas ' . $engine), 'path' => qtrad_strip_path_language(qtrad_relative_path((string) wp_parse_url($link, PHP_URL_PATH))) . ((string) wp_parse_url($link, PHP_URL_QUERY) !== '' ? '?' . wp_parse_url($link, PHP_URL_QUERY) : ''));
}
require_once QTRAD_DIR . 'includes/class-qtrad-learndash-block-parser.php';
$parser = new Qtrad_LearnDash_Block_Parser();
ld_lang('de');
$parsed = $parser->parse('[:en]' . $blocks($cert_text['en']) . '[:de]' . $blocks($cert_text['de']) . '[:]');
ld_check('block-based certificate content is parsed in German', array(1, 'Abschlusszertifikat'), array(count(array_filter($parsed, function ($b) { return null !== $b['blockName']; })), isset($parsed[0]['innerBlocks'][0]['innerHTML']) ? trim(wp_strip_all_tags($parsed[0]['innerBlocks'][0]['innerHTML'])) : null));
update_user_meta($student, 'qtrad_language', 'es');
$context = (object) array('learner' => get_user_by('id', $student));
ld_check('v3 certificate values are kept in the learner\'s language', array('course.title' => 'Astronomía', 'learner.full_name' => 'Ana'), qtrad_ld_certificate_tokens(array('course.title' => '[:en]Astronomy[:de]Astronomie[:es]Astronomía[:]', 'learner.full_name' => 'Ana'), $context));
wp_set_current_user($student);

// Editing: the Quiz Builder saves one language through LearnDash's REST API; the other languages are kept.
wp_set_current_user((int) $admin[0]);
unset($GLOBALS['qtrad_translates_values']);
// A question of its own, so the quiz the HTTP checks answer stays as seeded.
$builder_post = $fixture('sfwd-question', '[:en]Question single[:de]Frage single[:es]Pregunta single[:]', '[:en]Q-single in English[:de]F-single auf Deutsch[:es]P-single en español[:]');
$builder_model = new WpProQuiz_Model_Question();
$builder_model->setQuizId($pro_quiz);
$builder_model->setTitle(get_post_field('post_title', $builder_post, 'raw'));
$builder_model->setQuestion(get_post_field('post_content', $builder_post, 'raw'));
$builder_model->setAnswerType('single');
$builder_model->setCorrectMsg('[:en]Right single[:de]Richtig single[:es]Correcto single[:]');
$builder_model->setAnswerData($question_specs['single'][0]);
$builder_model = (new WpProQuiz_Model_QuestionMapper())->save($builder_model);
update_post_meta($builder_post, 'question_pro_id', $builder_model->getId());
$single = array('post' => $builder_post, 'pro' => (int) $builder_model->getId());
function ld_builder_save($post, $lang, $params) {
    $request = new WP_REST_Request('POST', '/' . LEARNDASH_REST_API_NAMESPACE . '/v1/sfwd-questions/' . $post);
    $request->set_param('qtrad_language', $lang);
    foreach ($params as $key => $value) { $request->set_param($key, $value); }
    return rest_do_request($request);
}
function ld_builder_answer($text) { return array('_answer' => $text, '_html' => false, '_points' => 1, '_correct' => false, '_sortString' => '', '_sortStringHtml' => false, '_graded' => false, '_gradingProgression' => 'not-graded-none', '_gradedType' => 'text', '_type' => 'answer'); }
$response = ld_builder_save($single['post'], 'de', array('_correctMsg' => 'Richtig, gut gemacht'));
ld_check('builder saves a message in German only', '[:en]Right single[:de]Richtig, gut gemacht[:es]Correcto single[:]', ld_raw_rows(array($single['pro']))[$single['pro']]['correct_msg']);
ld_check('builder reads back the German message', 'Richtig, gut gemacht', $response->get_data()['_correctMsg']);
$moved = array(ld_builder_answer('Grün'), ld_builder_answer('Rot'), ld_builder_answer('Dunkelblau'));
$moved[2]['_correct'] = true;
$response = ld_builder_save($single['post'], 'de', array('_answerData' => $moved));
$saved = array_map(function ($answer) { return $answer->getAnswer(); }, (new WpProQuiz_Model_QuestionMapper())->fetch($single['pro'])->getAnswerData());
ld_check('builder answers moved and edited in German keep the other languages', array('[:en]Green[:de]Grün[:es]Verde[:]', '[:en]Red[:de]Rot[:es]Rojo[:]', '[:en]Blue[:de]Dunkelblau[:es]Azul[:]'), $saved);
ld_check('builder reads back German answers', array('Grün', 'Rot', 'Dunkelblau'), array_map(function ($a) { return $a['_answer']; }, $response->get_data()['_answerData']));
$response = ld_builder_save($single['post'], 'es', array('_answerData' => array(ld_builder_answer('Verde'), ld_builder_answer('Azul'))));
$saved = array_map(function ($answer) { return $answer->getAnswer(); }, (new WpProQuiz_Model_QuestionMapper())->fetch($single['pro'])->getAnswerData());
ld_check('builder deletes an answer in Spanish', array('[:en]Green[:de]Grün[:es]Verde[:]', '[:en]Blue[:de]Dunkelblau[:es]Azul[:]'), $saved);
$response = ld_builder_save($single['post'], 'es', array('_question' => 'P-single editada'));
ld_check('builder question text in Spanish keeps the other languages', '[:en]Q-single in English[:de]F-single auf Deutsch[:es]P-single editada[:]', get_post_field('post_content', $single['post'], 'raw'));
update_user_meta((int) $admin[0], 'qtrad_edit_language', 'de');
$outline = array('questions' => array(array('post_title' => '[:en]A[:de]B[:]', 'correctMsg' => '[:en]Yes[:de]Ja[:]', 'answers' => array('single' => array(array('answer' => '[:en]One[:de]Eins[:]', 'sortString' => ''))))));
$data = qtrad_ld_builder_data(array('rest' => array('root' => rest_url()), 'outline' => $outline));
ld_check('builder data in the editing language', array('B', 'Ja', 'Eins', true), array($data['outline']['questions'][0]['post_title'], $data['outline']['questions'][0]['correctMsg'], $data['outline']['questions'][0]['answers']['single'][0]['answer'], false !== strpos($data['rest']['root'], 'qtrad_language=de&rest_route=/')));
// A rename in a builder goes through LearnDash's own handler, which also copies a question's title into its table.
foreach (array('includes/admin/class-learndash-admin-builder.php', 'includes/admin/classes-builders/class-learndash-admin-quiz-builder-metabox.php') as $file) { require_once LEARNDASH_LMS_PLUGIN_DIR . $file; }
function ld_builder_rename($post, $type, $title) {
    global $quiz;
    $_POST = wp_slash(array('action' => 'learndash_builder_selector_step_title', 'builder_query_args' => array('post_id' => $post, 'post_type' => $type, 'new_title' => $title)));
    add_filter('wp_doing_ajax', '__return_true');
    qtrad_ld_builder_title_language();
    remove_filter('wp_doing_ajax', '__return_true');
    $builder = Learndash_Admin_Metabox_Quiz_Builder::add_instance();
    $builder->builder_init($quiz);
    ob_start();
    try { $builder->learndash_builder_selector_step_title($_POST['builder_query_args']); } catch (Throwable $e) {}
    ob_end_clean();
    $_POST = array();
}
add_filter('wp_die_ajax_handler', function () { return function () { throw new RuntimeException('wp_die'); }; });
add_filter('wp_die_handler', function () { return function () { throw new RuntimeException('wp_die'); }; });
ld_builder_rename($single['post'], 'sfwd-question', 'Neue Frage');
ld_check('a question renamed in the builder keeps its other languages, also in LearnDash\'s table', array('[:en]Question single[:de]Neue Frage[:es]Pregunta single[:]', '[:en]Question single[:de]Neue Frage[:es]Pregunta single[:]'), array(get_post_field('post_title', $single['post'], 'raw'), (new WpProQuiz_Model_QuestionMapper())->fetch((int) get_post_meta($single['post'], 'question_pro_id', true))->getTitle()));
ld_check('the renamed question keeps its slug from the default language', 'question-single', get_post_field('post_name', $single['post'], 'raw'));
$placeholder = $fixture('sfwd-question', 'Question');
ld_builder_rename($placeholder, 'sfwd-question', 'Einführung');
ld_check('a new step named in German replaces the placeholder title, in German', array('<!--:de-->Einführung<!--:-->', 'einfuhrung'), array(get_post_field('post_title', $placeholder, 'raw'), get_post_field('post_name', $placeholder, 'raw')));
// A label missing in the editing language is shown as "(English) Task"; that is a new step's label too.
$GLOBALS['qtrad_raw_options'] = true;
$raw_labels = get_option('learndash_settings_custom_labels');
unset($GLOBALS['qtrad_raw_options']);
update_option('learndash_settings_custom_labels', array_merge((array) $raw_labels, array('question' => '[:en]Task[:de]Aufgabe[:]')));
$prefixed = $fixture('sfwd-question', '(English) Task');
$_GET = array('qtrad_language' => 'es');
ld_builder_rename($prefixed, 'sfwd-question', 'Tarea uno');
$_GET = array();
ld_check('a new step named with a prefixed label is replaced, in Spanish', '<!--:es-->Tarea uno<!--:-->', get_post_field('post_title', $prefixed, 'raw'));
update_option('learndash_settings_custom_labels', $raw_labels);
$placeholder_en = $fixture('sfwd-question', 'Question');
$_GET = array('qtrad_language' => 'en');
ld_builder_rename($placeholder_en, 'sfwd-question', 'Introduction');
$_GET = array();
ld_check('a new step named in the default language gets a plain title', array('Introduction', 'introduction'), array(get_post_field('post_title', $placeholder_en, 'raw'), get_post_field('post_name', $placeholder_en, 'raw')));
$https = qtrad_ld_rest_root(set_url_scheme(rest_url(), 'https'), 'de');
ld_check('the builder REST address keeps the scheme WordPress gave', 0, strpos($https, 'https://'));
ld_check('a REST address on another host is left alone', 'https://api.example.invalid/wp-json/', qtrad_ld_rest_root('https://api.example.invalid/wp-json/', 'de'));
// The builders add their own query to a REST address that carries the language.
$split = new WP_REST_Request('DELETE', '/ldlms/v1/sfwd-lessons/12?force=true');
$split->set_query_params(array('qtrad_language' => 'de'));
qtrad_ld_rest_route_query(null, rest_get_server(), $split);
ld_check('a builder route with its own query is split', array('/ldlms/v1/sfwd-lessons/12', 'true'), array($split->get_route(), $split->get_param('force')));
// A rename follows the language the builder was loaded in, even after the editing language changed elsewhere.
update_user_meta((int) $admin[0], 'qtrad_edit_language', 'de');
$_GET = array('qtrad_language' => 'es');
ld_builder_rename($single['post'], 'sfwd-question', 'Nueva pregunta');
$_GET = array();
ld_check('a builder rename uses the builder\'s language', '[:en]Question single[:de]Neue Frage[:es]Nueva pregunta[:]', get_post_field('post_title', $single['post'], 'raw'));
// A title from before qTrad keeps its text in the default language when it is renamed in another one.
$legacy = $fixture('sfwd-question', 'Capital of France');
ld_builder_rename($legacy, 'sfwd-question', 'Hauptstadt');
ld_check('a plain title renamed in German keeps its English', '<!--:en-->Capital of France<!--:--><!--:de-->Hauptstadt<!--:-->', get_post_field('post_title', $legacy, 'raw'));
delete_user_meta((int) $admin[0], 'qtrad_edit_language');

$plain_get = rest_do_request(new WP_REST_Request('GET', '/' . LEARNDASH_REST_API_NAMESPACE . '/v1/sfwd-questions/' . $single['post']));
ld_check('other API clients read questions with every language', true, ld_markers((string) $plain_get->get_data()['_correctMsg']));

// Answers that are empty in the editing language: the key the builder was loaded with keeps them apart.
$two = $fixture('sfwd-question', '[:en]Two[:de]Zwei[:]', '[:en]Two languages[:de]Zwei Sprachen[:]');
$two_model = new WpProQuiz_Model_Question();
$two_model->setQuizId($pro_quiz);
$two_model->setAnswerType('single');
$two_model->setAnswerData(array(ld_answer('[:en]A[:de]A1[:]'), ld_answer('[:en]B[:de]B1[:]', true), ld_answer('[:en]C[:de]C1[:]')));
$two_model = (new WpProQuiz_Model_QuestionMapper())->save($two_model);
update_post_meta($two, 'question_pro_id', $two_model->getId());
$keyed = function ($stored, $spanish) {
    $out = array();
    foreach ($spanish as $index => $text) { $item = ld_builder_answer($text); $item['_qtradKey'] = qtrad_ld_answer_key($stored[$index], '', 'es'); $out[] = $item; }
    return $out;
};
$stored_two = array('[:en]A[:de]A1[:]', '[:en]B[:de]B1[:]', '[:en]C[:de]C1[:]');
ld_builder_save($two, 'es', array('_answerData' => $keyed($stored_two, array('', 'B-es', ''))));
$two_answers = function () use ($two_model) { return array_map(function ($a) { return $a->getAnswer(); }, (new WpProQuiz_Model_QuestionMapper())->fetch($two_model->getId())->getAnswerData()); };
ld_check('a Spanish answer typed where the others have no Spanish stays with its answer', array('[:en]A[:de]A1[:]', '[:en]B[:de]B1[:es]B-es[:]', '[:en]C[:de]C1[:]'), $two_answers());
$stored_two = $two_answers();
ld_builder_save($two, 'es', array('_answerData' => array_values(array_slice($keyed($stored_two, array('', 'B-es', '')), 1))));
ld_check('deleting the first of answers without Spanish deletes that one', array('[:en]B[:de]B1[:es]B-es[:]', '[:en]C[:de]C1[:]'), $two_answers());
ld_builder_save($two, 'es', array('_answerData' => array(ld_builder_answer('B-es'), ld_builder_answer('C-es'))));
ld_check('without keys an edit pairs by position', array('[:en]B[:de]B1[:es]B-es[:]', '[:en]C[:de]C1[:es]C-es[:]'), $two_answers());

// The question screen posts one language; LearnDash copies what was posted into its table.
$_POST = array('post_ID' => (string) $single['post'], 'post_title' => 'F', 'post_content' => 'F', 'content' => 'F');
qtrad_ld_question_post_fields($single['post'], get_post($single['post']));
ld_check('LearnDash gets the saved question with every language', array(get_post_field('post_title', $single['post'], 'raw'), get_post_field('post_content', $single['post'], 'raw')), array(wp_unslash($_POST['post_title']), wp_unslash($_POST['post_content'])));
$_POST = array();
// Even if LearnDash's table holds one language, a builder edit merges into the post's text.
$wpdb->update(ld_table('quiz_question'), array('question' => 'P-single editada'), array('id' => $single['pro']));
ld_builder_save($single['post'], 'en', array('_question' => 'Q-single edited'));
ld_check('builder question edit merges into the post, not LearnDash\'s copy', '[:en]Q-single edited[:de]F-single auf Deutsch[:es]P-single editada[:]', get_post_field('post_content', $single['post'], 'raw'));

// The builder's list of existing questions comes in the builder's language, each answer with its key.
$picker = (new Learndash_Admin_Metabox_Quiz_Builder())->build_selector_rows_json(new WP_Query(array('post_type' => 'sfwd-question', 'p' => $single['post'], 'post_status' => 'any')));
$_GET['qtrad_language'] = 'es';
$picked = json_decode(qtrad_ld_selector_reply(wp_json_encode(array('selector_pager' => array(), 'selector_rows' => $picker))), true);
unset($_GET['qtrad_language']);
$picked_row = isset($picked['selector_rows'][0]) ? $picked['selector_rows'][0] : array();
ld_check('builder picker rows are in the builder language with answer keys', array(false, 'Azul', true),
    array(ld_markers(wp_json_encode($picked_row)), isset($picked_row['answers']['classic_answer'][1]['answer']) ? $picked_row['answers']['classic_answer'][1]['answer'] : null, !empty($picked_row['answers']['classic_answer'][1]['qtradKey'])));

// Cloze points count the blanks of one language.
$cloze_post = $questions['cloze_answer']['post'];
ld_builder_save($cloze_post, 'en', array('_answerPointsActivated' => true, '_answerData' => array(array_merge(ld_builder_answer('The sky is {blue}.'), array('_answerType' => 'cloze_answer')))));
$cloze_model = (new WpProQuiz_Model_QuestionMapper())->fetch($questions['cloze_answer']['pro']);
ld_check('cloze points count the blanks of one language', array(1.0, true), array((float) $cloze_model->getPoints(), false !== strpos($cloze_model->getAnswerData()[0]->getAnswer(), '{blau}')));
delete_user_meta((int) $admin[0], 'qtrad_edit_language');
$GLOBALS['qtrad_translates_values'] = true;
wp_set_current_user($student);

// Emails go out in the recipient's language.
update_user_meta($student, 'qtrad_language', 'es');
ld_lang('de');
$GLOBALS['ld_mails'] = array();
wp_mail('student@example.invalid', '[:en]Results[:de]Ergebnisse[:es]Resultados[:]', '[:en]Your quiz[:de]Dein Quiz[:es]Tu prueba[:]');
ld_check('email to a student goes out in their language', array('Resultados', 'Tu prueba'), isset($GLOBALS['ld_mails'][0]) ? array($GLOBALS['ld_mails'][0]['subject'], $GLOBALS['ld_mails'][0]['message']) : null);
// LearnDash's quiz email puts the stored quiz and category names into a template with markers of its own.
$email_quiz = $quiz_mapper->fetch($pro_quiz);
$email_quiz->setUserEmailNotification(true);
$email_quiz->setEmailNotification(WpProQuiz_Model_Quiz::QUIZ_EMAIL_NOTE_NONE);
$email_categories = (new WpProQuiz_Model_CategoryMapper())->fetchByQuiz($email_quiz);
$email_note = new ReflectionMethod('WpProQuiz_Controller_Quiz', 'emailNote');
$email_note->setAccessible(true);
$email_cases = array(
    'HTML' => array('yes', '[:en]Done: $quizname[:de]Fertig: $quizname[:es]Terminado: $quizname[:]', '[:en]You completed "$quizname" ($categories).[:de]Du hast "$quizname" abgeschlossen ($categories).[:es]Has completado "$quizname" ($categories).[:]'),
    'plain text' => array('no', '[:en]Done: $quizname[:de]Fertig: $quizname[:es]Terminado: $quizname[:]', '[:en]You completed "$quizname".[:de]Du hast "$quizname" abgeschlossen.[:es]Has completado "$quizname".[:]'),
    'plain text with comment markers' => array('no', '<!--:en-->Done: $quizname<!--:--><!--:de-->Fertig: $quizname<!--:--><!--:es-->Terminado: $quizname<!--:-->', '<!--:en-->You completed $quizname.<!--:--><!--:de-->Du hast $quizname abgeschlossen.<!--:--><!--:es-->Has completado $quizname.<!--:-->'),
);
foreach ($email_cases as $label => $email_case) {
    LearnDash_Settings_Section::set_section_setting('LearnDash_Settings_Quizzes_Email', 'user_mail_html', $email_case[0]);
    LearnDash_Settings_Section::set_section_setting('LearnDash_Settings_Quizzes_Email', 'user_mail_subject', $email_case[1]);
    LearnDash_Settings_Section::set_section_setting('LearnDash_Settings_Quizzes_Email', 'user_mail_message', $email_case[2]);
    $GLOBALS['ld_mails'] = array();
    $email_note->invoke(new WpProQuiz_Controller_Quiz(), $email_quiz, array('result' => 100, 'points' => 3, 'cats' => array($category->getCategoryId() => 100)), $email_categories);
    $mail = isset($GLOBALS['ld_mails'][0]) ? $GLOBALS['ld_mails'][0] : array('subject' => '', 'message' => '');
    $body = html_entity_decode(wp_strip_all_tags($mail['message']), ENT_QUOTES, 'UTF-8');
    ld_check("quiz email ($label) names the quiz once, in the student's language", array('Terminado: Prueba del cielo', 1, false, false, true),
        array($mail['subject'], substr_count($body, 'Prueba del cielo'), false !== strpos($body . $mail['subject'], 'Sky quiz') || false !== strpos($body . $mail['subject'], 'Himmelsquiz'), ld_markers($mail['message']) || false !== strpos($mail['message'], 'qtradldname'), false !== strpos($body, 'Has completado')));
    if ('HTML' === $label) {
        ld_check('quiz email category names in the student\'s language', array(true, false), array(false !== strpos($body, 'Tiempo'), false !== strpos($body, 'Wetter') || false !== strpos($body, 'Weather')));
    }
}
// A category name that contains the whole stored quiz name is still replaced whole.
$overlap_quiz = clone $email_quiz;
$overlap_quiz->setName('[:en]Sky[:de]Himmel[:]');
$overlap_category = new WpProQuiz_Model_Category();
$overlap_category->setCategoryName('[:en]Sky[:de]Himmel[:][:es]Cielo[:]');
$overlap_message = qtrad_ld_quiz_email_message('[:en]Category: ' . $overlap_category->getCategoryName() . '[:es]Categoría: ' . $overlap_category->getCategoryName() . '[:]', array(), $overlap_quiz, null, array($overlap_category));
$overlap_params = qtrad_ld_quiz_email(array('email' => get_userdata($student)->user_email, 'subject' => 'x', 'msg' => $overlap_message), $overlap_quiz, 'user_mail_html');
$GLOBALS['ld_mails'] = array();
wp_mail($overlap_params['email'], $overlap_params['subject'], $overlap_params['msg']);
ld_check('quiz email with a category name containing the quiz name', 'Categoría: Cielo', isset($GLOBALS['ld_mails'][0]) ? $GLOBALS['ld_mails'][0]['message'] : null);
ld_check('quiz email settings keep their markers when read', true, qtrad_option_is_raw('learndash_settings_quizzes_email') && qtrad_option_is_raw('learndash_settings_emails_course_purchase_success') && !qtrad_option_is_raw('learndash_settings_custom_labels'));

// With every custom field translated, section headings still fall back one by one.
update_option('qtrad_settings', array('write_format' => 'keep', 'extra_fields' => '', 'translate_meta' => true, 'translate_options' => 'none'));
qtrad_reset_config();
qtrad_register_value_hooks();
$sections_course = $fixture('sfwd-courses', 'Sections');
update_post_meta($sections_course, 'course_sections', wp_json_encode(array(array('order' => 0, 'ID' => 1, 'post_title' => '[:en]Intro[:de]Einführung[:]', 'type' => 'section-heading'), array('order' => 1, 'ID' => 2, 'post_title' => '[:en]End[:de]Ende[:es]Fin[:]', 'type' => 'section-heading'))));
$GLOBALS['qtrad_translates_values'] = true;
ld_lang('es');
$headings = json_decode((string) get_post_meta($sections_course, 'course_sections', true), true);
ld_check('section headings with every custom field translated: each one falls back on its own', array('Intro', 'Fin'), is_array($headings) ? array_column($headings, 'post_title') : null);
$GLOBALS['qtrad_raw_meta'] = true;
$with_other = get_post_meta($quiz, '_sfwd-quiz', true);
unset($GLOBALS['qtrad_raw_meta']);
$with_other['sfwd-quiz_qtrad_test_label'] = '[:en]Start[:de]Starten[:es]Empezar[:]';
update_post_meta($quiz, '_sfwd-quiz', $with_other);
$read = get_post_meta($quiz, '_sfwd-quiz', true);
ld_check('with every custom field translated, materials and other settings are both shown in Spanish', array('Lee el capítulo uno', 'Empezar'), array($read['sfwd-quiz_quiz_materials'], $read['sfwd-quiz_qtrad_test_label']));
// The HTTP checks run with the default settings.
update_option('qtrad_settings', array('write_format' => 'keep', 'extra_fields' => '', 'translate_meta' => false, 'translate_options' => 'none'));

$failed = array_values(array_filter($cases, function ($case) { return !$case['pass']; }));
// Paths below the home address, without a language.
$relative = function ($url) { return qtrad_strip_path_language(qtrad_relative_path((string) wp_parse_url($url, PHP_URL_PATH))); };
ld_lang('en');
$fixtures = array('quiz' => $quiz, 'pro_quiz' => $pro_quiz, 'course' => $course, 'quiz_path' => $relative(get_permalink($quiz)), 'course_path' => $relative(get_permalink($course)), 'student' => 'qtrad_ld_student', 'password' => 'qtrad-ld-student-only', 'questions' => array_map(function ($q) { return $q['pro']; }, $questions), 'certificates' => $certificates, 'profile_path' => $relative(get_permalink($profile)), 'editor' => 'qtrad_ld_editor', 'editor_password' => 'qtrad-ld-editor-only', 'question_posts' => array_map(function ($q) { return $q['post']; }, $questions));
echo wp_json_encode(array('passed' => !$failed, 'total' => count($cases), 'failed' => $failed, 'learndash' => LEARNDASH_VERSION, 'fixtures' => $fixtures, 'cases' => $cases), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
exit($failed ? 1 : 0);
