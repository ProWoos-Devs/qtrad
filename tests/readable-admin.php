<?php
/**
 * Readable content without qTrad: what the Tools page, the Plugins screen, WP-Cron and WP-CLI start.
 * Run only against a disposable WordPress installation:
 * php tests/readable-admin.php /path/to/disposable/wordpress [--prepare-browser]
 * With --prepare-browser it leaves the site ready for tests/readable-admin.cjs instead of cleaning up.
 */
if (empty($argv[1]) || !is_file($argv[1] . '/wp-load.php')) {
    fwrite(STDERR, "Supply a disposable WordPress installation path.\n");
    exit(2);
}
if (!is_file($argv[1] . '/.qtrad-disposable')) {
    fwrite(STDERR, "Not a disposable installation.\n");
    exit(2);
}
define('WP_CLI', true);
define('WP_PLUGIN_DIR', __DIR__ . '/unloaded-plugins');
$_SERVER['HTTP_HOST'] = '127.0.0.1:8931';
$_SERVER['REQUEST_URI'] = '/';
/** Stands in for WP-CLI: collects what a command says. */
class WP_CLI {
    public static $said = array();
    public static function add_command() {}
    public static function line($text = '') { self::$said[] = $text; }
    public static function log($text) { self::$said[] = $text; }
    public static function success($text) { self::$said[] = 'Success: ' . $text; }
    public static function warning($text) { self::$said[] = 'Warning: ' . $text; }
    public static function error($text) { throw new Exception('Error: ' . $text); }
    public static function confirm($text, $assoc_args = array()) { if (empty($assoc_args['yes'])) throw new Exception('Asked: ' . $text); }
}
eval('namespace WP_CLI\\Utils; function format_items($format, $items, $fields) { \\WP_CLI::$said[] = count($items) . " items"; }');
require $argv[1] . '/wp-load.php';
require_once dirname(__DIR__) . '/qtrad/qtrad.php';
require_once dirname(__DIR__) . '/qtrad/includes/class-qtrad-readable-command.php';
add_filter('pre_wp_mail', '__return_true');
global $wpdb;
$results = array();
function check($name, $expected, $actual) {
    $GLOBALS['results'][] = array('case' => $name, 'pass' => $expected === $actual, 'expected' => $expected, 'actual' => $actual);
}
$options = array('qtrad_settings' => array('write_format' => 'bracket'), 'qtranslate_enabled_languages' => array('en', 'de', 'es'), 'qtranslate_default_language' => 'en');
$before = array();
foreach ($options as $name => $value) { $before[$name] = get_option($name); update_option($name, $value); }
qtrad_reset_config();
$mu = $argv[1] . '/wp-content/mu-plugins/qtrad-readable-test.php';
if (is_file($mu)) unlink($mu);
delete_option('qtrad_test_readable'); delete_option('qtrad_readable_run'); delete_option('qtrad_readable_report'); delete_option('qtrad_readable_lock');
// A run for the browser that was stopped can have left the site converted: everything comes back first.
if (qtrad_originals_table_exists()) {
    foreach (array('qtrad_readable_restore', 'qtrad_readable_rebuild_posts') as $back) { $next = 0; do { $report = $back($next); $next = $report ? $report['next'] : 0; } while ($next); }
}
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}qtrad_originals");
// Left by an earlier run for the browser.
$wpdb->query("DELETE FROM {$wpdb->posts} WHERE post_name LIKE 'qtrad-readable-%'");
wp_cache_flush();
wp_clear_scheduled_hook('qtrad_readable_restore_cron');

function p($text) { return "<!-- wp:paragraph -->\n<p>$text</p>\n<!-- /wp:paragraph -->"; }
function insert($title, $content, $type = 'post') {
    global $wpdb;
    $wpdb->insert($wpdb->posts, array('post_type' => $type, 'post_title' => $title, 'post_content' => $content, 'post_excerpt' => '', 'post_status' => 'publish', 'post_author' => 1, 'post_date' => '2020-01-01 00:00:00', 'post_date_gmt' => '2020-01-01 00:00:00', 'post_modified' => '2020-01-02 00:00:00', 'post_modified_gmt' => '2020-01-02 00:00:00', 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => '', 'post_name' => 'qtrad-readable-' . md5($title . $content . wp_rand())));
    return (int) $wpdb->insert_id;
}
function dump() { global $wpdb; return $wpdb->get_results("SELECT * FROM {$wpdb->posts} ORDER BY ID", ARRAY_A); }
function copies() { global $wpdb; return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}qtrad_originals"); }
function get($id, $field = 'post_content') { return qtrad_readable_stored_post($id)[$field]; }
function edit($id, $from, $to) { global $wpdb; $text = get($id); if (strpos($text, $from) === false) throw new Exception("Not in post $id: $from"); $wpdb->update($wpdb->posts, array('post_content' => str_replace($from, $to, $text)), array('ID' => $id)); clean_post_cache($id); }
function ask($input) { $result = qtrad_readable_request($input + array('_wpnonce' => wp_create_nonce('qtrad_readable'))); return is_wp_error($result) ? $result->get_error_code() : $result; }
function cli($method, $assoc = array()) { WP_CLI::$said = array(); try { (new Qtrad_Readable_Command())->$method(array(), $assoc); } catch (Exception $e) { return $e->getMessage(); } return implode("\n", WP_CLI::$said); }
function phase() { return qtrad_readable_run_state()['phase']; }
function finish($what) { for ($i = 0; $i < 500; $i++) { $result = qtrad_readable_advance($what, 5); if ($result['finished'] || $result['error']) return $result; } return $result; }

$first = (int) $wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->posts}");
$body = function($en, $de, $es) { return '[:en]' . p($en) . "\n\n" . p($en . ' second') . '[:de]' . p($de) . "\n\n" . p($de . ' zweitens') . '[:es]' . p($es) . "\n\n" . p($es . ' segundo') . '[:]'; };
$one = insert('[:en]Lighthouse[:de]Leuchtturm[:es]Faro[:]', $body('The way', 'Der Weg', 'El camino'));
$two = insert('[:en]Harbor[:de]Hafen[:es]Puerto[:]', $body('The boats', 'Die Boote', 'Los barcos'), 'page');
$three = insert('[:en]Market[:de]Markt[:es]Mercado[:]', $body('The stalls', 'Die Stände', 'Los puestos'));
for ($i = 0; $i < 120; $i++) insert("[:en]Filler {$i}[:de]Füller {$i}[:]", "[:en]" . p("Text $i") . "[:de]" . p("Inhalt $i") . "[:]");
$plain = insert('Plain', p('No languages here'));
$start = dump();
$admin = get_users(array('role' => 'administrator', 'number' => 1, 'fields' => 'ID'));
$admin = (int) $admin[0];
$guest = wp_insert_user(array('user_login' => 'qtrad_reader_' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber'));

// Who may ask, and the gate.
wp_set_current_user($guest);
check('A subscriber is refused', 'qtrad_forbidden', ask(array('op' => 'preview')));
wp_set_current_user($admin);
check('Without a nonce nothing happens', 'qtrad_nonce', ask(array('op' => 'preview', '_wpnonce' => '')));
check('With the nonce of another action nothing happens', 'qtrad_nonce', ask(array('op' => 'start', '_wpnonce' => wp_create_nonce('qtrad_readable_delete_all'))));
check('The gate is closed: no page', false, qtrad_readable_page_shown());
check('The gate is closed: every request that converts is refused', array('qtrad_gate', 'qtrad_gate', 'qtrad_gate', 'qtrad_gate', 'qtrad_gate'), array(ask(array('op' => 'preview')), ask(array('op' => 'start')), ask(array('op' => 'convert')), ask(array('op' => 'undo')), ask(array('op' => 'undo_go'))));
check('The gate is closed: starting and undoing by function are refused too', array('gate', 'gate'), array(qtrad_readable_begin(), qtrad_readable_begin_undo()));
check('The gate is closed: WP-CLI run and undo are refused', array('Error: This is not available.', 'Error: This is not available.'), array(cli('run'), cli('undo')));
check('The gate is closed: requests about originals find none', 'qtrad_nothing', ask(array('op' => 'restore')));
check('The gate is closed: nothing was written', array($start, false, false), array(dump(), qtrad_originals_table_exists(), get_option('qtrad_readable_run')));
check('The gate is closed: saving a post is not refused', false, qtrad_readable_refuses($one));

add_filter('qtrad_readable_available', '__return_true');
check('The gate is open: the page is there', true, qtrad_readable_page_shown());
check('An unknown request', 'qtrad_invalid', ask(array('op' => 'nonsense')));

// Preview.
add_post_meta($one, '_product_attributes', wp_slash(array('x' => array('name' => '[:en]Size[:de]Größe[:]', 'value' => '[:en]Small[:de]Klein[:]', 'is_variation' => 1))));
$result = ask(array('op' => 'preview', 'again' => 1));
for ($i = 0; $i < 100 && !is_string($result) && !$result['finished']; $i++) $result = ask(array('op' => 'preview'));
$preview = qtrad_readable_report()['preview'];
check('The preview ends, counts the posts and changes nothing', array(true, true, true, $start, false), array($result['finished'], $preview['done'], $preview['posts'] >= 123, dump(), qtrad_originals_table_exists()));
check('The preview names a post with an accordion as its example', true, in_array('de', qtrad_readable_post(qtrad_readable_stored_post($preview['example']))['accordions'], true));
ob_start(); qtrad_readable_page(); $html = ob_get_clean();
check('The preview says what keeps its markers: the attributes of products', array(true, true), array(in_array('product_attributes', array_column($preview['unchanged'], 0), true), false !== strpos($html, 'WooCommerce product attributes: 1 fields')));
delete_post_meta($one, '_product_attributes');

// A run in steps.
check('A run starts', '', qtrad_readable_begin('More <b>languages</b>'));
check('A second start is refused', 'phase', qtrad_readable_begin());
$phases = array();
$cursors = 0;
for ($i = 0; $i < 500; $i++) {
    $was = qtrad_readable_run_state();
    $result = qtrad_readable_advance_once('convert');
    $phases[$was['phase']] = isset($phases[$was['phase']]) ? $phases[$was['phase']] + 1 : 1;
    $cursors += qtrad_readable_run_state()['cursor'] ? 1 : 0;
    if ('save' === $was['phase'] && 'save' !== $result['phase']) $saved = array(dump(), copies() >= 246);
    if ($result['finished'] || $result['error']) break;
}
check('It goes through saving, writing and checking, in several batches each, and keeps its place between them', array(array('save', 'write', 'verify'), true, true, 'ready', ''), array(array_keys($phases), min($phases) >= 1 && $phases['save'] >= 3 && $phases['write'] >= 3, $cursors >= 4, phase(), $result['error']));
check('After the first step all originals are saved and no post has changed', array($start, true), $saved);
check('The posts are readable, with the heading that was asked for, without its tags', array(false, true, true, 'Lighthouse'), array(qtrad_has_lang_tags(get($one)), false !== strpos(get($one), 'More languages</h2>'), false !== strpos(get($one), 'qtrad-lang-de'), get($one, 'post_title')));
$figures = qtrad_readable_report()['convert'];
check('The report counts what was written, and no post with markers is left but those listed as skipped', array(true, true), array($figures['write'] >= 123, $figures['left_count'] <= $figures['skipped_count']));
check('While the site is converted a single post cannot be answered or brought back by a request', array('qtrad_phase', 'qtrad_phase', 'qtrad_phase', 'qtrad_phase'), array(ask(array('op' => 'answer', 'post' => $one, 'key' => 'x', 'answer' => 'discard')), ask(array('op' => 'same', 'post' => $one)), ask(array('op' => 'not_same', 'post' => $one)), ask(array('op' => 'rebuild', 'post' => $one))));
add_option('audit_admin_late', '[:en]Late[:de]Spät[:]');
$late = qtrad_readable_step('verify', array('kind' => 'option', 'after' => 0));
while ($late && $late['cursor'] && 'option' === $late['cursor']['kind'] && !$late['report']['left']) $late = qtrad_readable_step('verify', $late['cursor']);
check('The last check also finds an option saved with its languages after the run had passed it', true, $late && in_array((int) $wpdb->get_var("SELECT option_id FROM {$wpdb->options} WHERE option_name = 'audit_admin_late'"), $late['report']['left'], true));
delete_option('audit_admin_late');
check('Going on when nothing is left to do', array('ready', true), array_values(array_intersect_key(ask(array('op' => 'convert')), array('phase' => 1, 'finished' => 1))));
check('Another request at the same moment waits: the lock is not given twice, and only its holder gives it back', array('busy', '', ''), (function() { $lock = qtrad_readable_lock(60); $two = qtrad_readable_lock(60); $result = qtrad_readable_advance('convert'); qtrad_readable_unlock($two); $held = qtrad_readable_lock(60); qtrad_readable_unlock($lock); return array($result['error'], $two, $held); })());

// Saving converted posts.
qtrad_readable_refusal_hooks();
$refused = apply_filters('rest_pre_insert_post', (object) array('ID' => $one), new WP_REST_Request('POST', '/wp/v2/posts/' . $one));
$page = apply_filters('rest_pre_insert_page', (object) array('ID' => $two), new WP_REST_Request('POST', '/wp/v2/pages/' . $two));
$free = apply_filters('rest_pre_insert_post', (object) array('ID' => $plain), new WP_REST_Request('POST', '/wp/v2/posts/' . $plain));
$new = apply_filters('rest_pre_insert_post', (object) array('post_title' => 'New'), new WP_REST_Request('POST', '/wp/v2/posts'));
check('A converted post and page cannot be saved through the REST API, with status 409', array('qtrad_readable_converted', 409, 'qtrad_readable_converted'), array(is_wp_error($refused) ? $refused->get_error_code() : '', is_wp_error($refused) ? $refused->get_error_data()['status'] : 0, is_wp_error($page) ? $page->get_error_code() : ''));
check('A post without languages and a new post can be saved', array(false, false), array(is_wp_error($free), is_wp_error($new)));
check('The form of the editor and Quick Edit are watched too', array(true, true), array(false !== has_action('load-post.php', 'qtrad_readable_refuse_form'), false !== has_action('wp_ajax_inline-save', 'qtrad_readable_refuse_quick')));

// Undo without edits.
check('Deleting everything is refused during a run', 'qtrad_phase', (function() { qtrad_readable_set_state(array('phase' => 'write')); $result = ask(array('op' => 'delete_all', 'confirm' => 1, '_wpnonce' => wp_create_nonce('qtrad_readable_delete_all'))); qtrad_readable_set_state(array('phase' => 'ready')); return $result; })());
$result = ask(array('op' => 'undo'));
for ($i = 0; $i < 100 && !is_string($result) && !$result['finished']; $i++) $result = ask(array('op' => 'undo_go'));
check('Undo puts every post back as it was, removes the copies and ends the run', array($start, 0, '', false), array(dump(), copies(), phase(), get_option('qtrad_readable_run')));
check('Saving is not refused any more', false, qtrad_readable_refuses($one));

// WP-CLI.
$said = cli('run', array('label' => 'Sprachen'));
check('WP-CLI run converts the site', array(true, 'ready', true), array(false !== strpos($said, 'Success: The content is readable.'), phase(), false !== strpos(get($one), 'Sprachen</h2>')));
check('WP-CLI status', true, (bool) preg_match('/^Phase: ready\nSaved originals: \d+ fields not restored yet, 0 entries waiting/', cli('status')));
check('WP-CLI run again is refused', 0, strpos(cli('run'), 'Error: '));
check('WP-CLI delete-originals --all is refused while converted', 0, strpos(cli('delete_originals', array('all' => true, 'yes' => true)), 'Error: '));
$said = cli('undo');
check('WP-CLI undo puts everything back', array($start, 0, true), array(dump(), copies(), false !== strpos($said, 'Phase: none')));

// Edited while qTrad was off, then activated again.
qtrad_readable_begin();
finish('convert');
$converted = dump();
edit($one, 'Der Weg zweitens', 'Der Weg zum Leuchtturm');
$text = get($two);
$from = strpos($text, '<!-- wp:details {"className":"qtrad-translation qtrad-lang-es"');
$to = strpos($text, '<!-- /wp:details -->', $from) + strlen('<!-- /wp:details -->');
$wpdb->update($wpdb->posts, array('post_content' => substr($text, 0, $from) . substr($text, $to)), array('ID' => $two));
$wpdb->update($wpdb->posts, array('post_content' => get($three) . "\n\n" . p('Opening hours 9 to 5')), array('ID' => $three));
clean_post_cache($two); clean_post_cache($three);
check('Undo after edits: the edited posts are left to the way back', true, (function() use ($one, $two, $three) { qtrad_readable_begin_undo(); $result = finish('undo'); return 'restore' === $result['phase'] && qtrad_has_lang_tags(get($one, 'post_title')) === false; })());
delete_option('qtrad_readable_run');
wp_clear_scheduled_hook('qtrad_readable_restore_cron');
update_option('qtrad_language_index', array('ready' => true));
qtrad_readable_on_activation();
check('Activation finds the readable posts: the way back starts, with an event for WP-Cron, and the index waits', array('restore', true, false), array(phase(), (bool) wp_next_scheduled('qtrad_readable_restore_cron'), qtrad_language_index_due()));
check('A new conversion cannot start meanwhile', 'phase', qtrad_readable_begin());
for ($i = 0; $i < 50 && qtrad_readable_is_restoring(); $i++) qtrad_readable_cron();
$state = qtrad_readable_run_state();
check('WP-Cron brings the translations back: two posts wait for decisions, the index starts anew', array('review', 2, false, false), array($state['phase'], $state['open'], get_option('qtrad_language_index'), (bool) wp_next_scheduled('qtrad_readable_restore_cron')));
check('The edit in the German accordion is in German only', array(true, false, $start[array_search((string) $one, array_column($start, 'ID'))]['post_title']), array(false !== strpos(get($one), 'Der Weg zum Leuchtturm'), false !== strpos(get($one), 'Der Weg zweitens'), get($one, 'post_title')));
$questions = qtrad_readable_questions($two);
check('The deleted accordion is asked about, and the Spanish text is back until then', array('removed', 'es', array('keep', 'remove', 'discard'), true), array($questions[0]['reason'], $questions[0]['language'], $questions[0]['answers'], false !== strpos(get($two), 'Los barcos')));
check('Words for every part of the question', array(true, true, true), array(false !== strpos(qtrad_readable_question_words($questions[0])[0], 'Español'), 'Remove this language from the post' === qtrad_readable_answer_words($questions[0], 'remove'), 'Keep this language' === qtrad_readable_answer_words($questions[0], 'keep')));
check('An answer that is not offered, and a key that does not exist', array('answer_invalid', 'answer_invalid', 2), array(ask(array('op' => 'answer', 'post' => $two, 'key' => $questions[0]['key'], 'answer' => 'all', 'confirm' => 1))['message'], ask(array('op' => 'answer', 'post' => $two, 'key' => 'nokey', 'answer' => 'keep'))['message'], qtrad_readable_run_state()['open']));
check('M11 answered "remove": Spanish is gone from the post, one entry is left', array('answer_done', false, true, 1), array(ask(array('op' => 'answer', 'post' => $two, 'key' => $questions[0]['key'], 'answer' => 'remove'))['message'], false !== strpos(get($two), 'Los barcos'), false !== strpos(get($two), 'Die Boote'), qtrad_readable_run_state()['open']));
$questions = qtrad_readable_questions($three);
check('Text below the accordions is asked about, with all languages as one answer', array('loose', true, false), array($questions[0]['reason'], in_array('all', $questions[0]['answers'], true), false !== strpos(get($three), 'Opening hours')));
$result = ask(array('op' => 'answer', 'post' => $three, 'key' => $questions[0]['key'], 'answer' => 'all'));
check('"All languages" is shown first and not written', array('confirm', $three . ':' . $questions[0]['key'], false, 1), array($result['message'], $result['preview'], false !== strpos(get($three), 'Opening hours'), qtrad_readable_run_state()['open']));
$shown = qtrad_readable_answer_preview($three, $questions[0]['key'], 'all');
$come = array();
foreach ($shown['post_content'] as $lang => $texts) $come[$lang] = qtrad_readable_lines_apart($texts[0], $texts[1]);
ksort($come);
check('The preview shows the new line for each language, and no line that goes', array('de' => array(array(), array('Opening hours 9 to 5')), 'en' => array(array(), array('Opening hours 9 to 5')), 'es' => array(array(), array('Opening hours 9 to 5'))), $come);
check('A preview for an answer that is not offered', null, qtrad_readable_answer_preview($three, $questions[0]['key'], 'keep'));
$result = ask(array('op' => 'answer', 'post' => $three, 'key' => $questions[0]['key'], 'answer' => 'all', 'confirm' => 1));
check('Confirmed: the line is in all three languages, nothing is open, the run has ended', array('answer_done', 3, 0, ''), array($result['message'], count(array_filter(array('en', 'de', 'es'), function($lang) use ($three) { return false !== strpos(qtrad_use_language(get($three), $lang), 'Opening hours 9 to 5'); })), qtrad_readable_run_state()['open'], phase()));
check('The whole line around a few words', 'Opening hours 9 to 5', qtrad_readable_context(qtrad_readable_stored_post($three), array('field' => 'post_content', 'old' => '', 'new' => '9 to 5')));

// M12 and deleting the copies.
$wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals");
$wpdb->query("DELETE FROM {$wpdb->posts} WHERE ID > $first");
foreach ($start as $post) if ($post['ID'] > $first) $wpdb->insert($wpdb->posts, $post);
wp_cache_flush();
delete_option('qtrad_readable_run');
qtrad_readable_begin();
finish('convert');
$text = get($one);
$wpdb->update($wpdb->posts, array('post_content' => rtrim(substr($text, 0, strpos($text, '<!-- wp:group {"className":"qtrad-translations')))), array('ID' => $one));
clean_post_cache($one);
qtrad_readable_on_activation();
finish('restore');
$questions = qtrad_readable_questions($one);
check('M12 all accordions deleted: one question for the post, and everything is back until then', array(1, 'removed', true, true, 1), array(count($questions), $questions[0]['reason'], false !== strpos(get($one), 'Der Weg'), false !== strpos(get($one), 'El camino'), qtrad_readable_run_state()['open']));
$count = qtrad_originals_count();
check('The copies are counted: one entry waits', array(0, 1, 0), array($count['waiting'], $count['questions'], $count['damaged']));
check('Deleting what nobody needs keeps the copies with the question', array('deleted', true, 1), array(ask(array('op' => 'delete'))['message'], copies() >= 1, qtrad_readable_run_state()['open']));
$kept = copies();
check('Deleting everything needs its own nonce', array('qtrad_nonce', $kept), array(ask(array('op' => 'delete_all', 'confirm' => 1)), copies()));
check('Deleting everything needs the confirmation', array('qtrad_confirm', $kept), array(ask(array('op' => 'delete_all', '_wpnonce' => wp_create_nonce('qtrad_readable_delete_all'))), copies()));
check('WP-CLI delete-originals keeps them too, and --all asks', array(true, true, $kept), array(false !== strpos(cli('delete_originals'), 'Kept: 0 fields not restored yet, 1 entries waiting for a decision'), 0 === strpos(cli('delete_originals', array('all' => true)), 'Asked: '), copies()));
check('M12 answered "keep": the languages stay, nothing is open', array('answer_done', true, 0, ''), array(ask(array('op' => 'answer', 'post' => $one, 'key' => $questions[0]['key'], 'answer' => 'keep'))['message'], false !== strpos(get($one), 'El camino'), copies(), phase()));
check('After all that every post is as it was', $start, dump());

// What could not be restored: a damaged original, and a post that has got the ID of another.
qtrad_readable_begin();
finish('convert');
$wpdb->query($wpdb->prepare("UPDATE {$wpdb->prefix}qtrad_originals SET original = CONCAT(original, 'x') WHERE object_id = %d AND field = 'post_content'", $one));
$wpdb->query($wpdb->prepare("UPDATE {$wpdb->posts} SET post_type = 'page', post_date = '2021-05-05 00:00:00', post_title = 'Someone else', post_content = 'Another text' WHERE ID = %d", $three));
clean_post_cache($three);
qtrad_readable_on_activation();
finish('restore');
$listed = array();
foreach (qtrad_readable_report()['restore']['skipped'] as $skipped) $listed[$skipped[0]] = array($skipped[1], $skipped[2], $skipped[3]);
check('A damaged original and a post with the ID of another are listed, and the run ends in the review', array(array('post_content', 'damaged', 'post'), array('', 'other', 'post'), 'review', false), array(isset($listed[$one]) ? $listed[$one] : null, isset($listed[$three]) ? $listed[$three] : null, phase(), qtrad_has_lang_tags(get($one))));
$count = qtrad_originals_count();
check('The damaged original is counted', 1, $count['damaged']);
ob_start(); qtrad_readable_page(); $html = ob_get_clean();
check('The page lists both with what can be done, and offers to delete only after a second step', array(1, 1, 1, 1, 0), array(substr_count($html, 'Rebuild from the accordions'), substr_count($html, 'It is the same post: restore it'), substr_count($html, 'It is another post: remove the old originals'), substr_count($html, 'Delete all originals…'), substr_count($html, 'qtrad_readable_delete_all')));
$_GET['delete'] = 1; ob_start(); qtrad_readable_page(); $html = ob_get_clean(); unset($_GET['delete']);
check('The second step has its own form, a box to tick and the number of what can be lost', array(1, 1, true), array(substr_count($html, 'name="op" value="delete_all"'), substr_count($html, 'name="confirm" value="1" required'), (bool) preg_match('/the translations of \d+ fields and entries can be lost/', $html)));
check('Rebuilt from the accordions: the post has its languages again, the damaged original is gone', array('rebuild_done', true, true, 0), array(ask(array('op' => 'rebuild', 'post' => $one))['message'], false !== strpos(get($one), '[:de]'), false !== strpos(get($one), 'El camino'), qtrad_originals_count()['damaged']));
check('"Another post": the old originals go, the post is not touched', array('not_same', 'Another text', array()), array(ask(array('op' => 'not_same', 'post' => $three))['message'], get($three), qtrad_originals_rows('post', $three)));
check('Asked again it fails without harm', 'failed', ask(array('op' => 'not_same', 'post' => $three))['message']);
check('Nothing is left, and the run has ended', array(0, ''), array(copies(), phase()));
$wpdb->query("DELETE FROM {$wpdb->posts} WHERE ID > $first");
foreach ($start as $post) if ($post['ID'] > $first) $wpdb->insert($wpdb->posts, $post);
wp_cache_flush();

// The second confirmation deletes.
qtrad_readable_begin();
finish('convert');
$text = get($one);
$wpdb->update($wpdb->posts, array('post_content' => rtrim(substr($text, 0, strpos($text, '<!-- wp:group {"className":"qtrad-translations')))), array('ID' => $one));
clean_post_cache($one);
qtrad_readable_on_activation();
finish('restore');
$result = ask(array('op' => 'delete_all', 'confirm' => 1, '_wpnonce' => wp_create_nonce('qtrad_readable_delete_all')));
check('With nonce and confirmation all copies go, and the state with them', array('deleted_all', 1, 0, false, false), array($result['message'], $result['count']['questions'], copies(), get_option('qtrad_readable_run'), get_option('qtrad_readable_report')));

// After review 36: a request that waited for the lock works from where the run is now.
$stale = function($phase) { global $wpdb; qtrad_readable_run_state(); if (null === $phase) { $wpdb->delete($wpdb->options, array('option_name' => 'qtrad_readable_run')); } else { $wpdb->update($wpdb->options, array('option_value' => serialize(array('phase' => $phase, 'cursor' => null, 'label' => '', 'open' => 0))), array('option_name' => 'qtrad_readable_run')); } };
qtrad_readable_begin();
$stale(null);
$result = qtrad_readable_advance('convert');
check('A run that ended elsewhere while this request waited: it stops and writes nothing', array('phase', true, 0, false), array($result['error'], $result['finished'], copies(), (bool) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = 'qtrad_readable_run'")));
wp_cache_flush();
qtrad_readable_begin();
$stale('undo');
$result = qtrad_readable_advance('convert');
wp_cache_flush();
check('An undo started elsewhere while this request waited: the undo stays', array('phase', 'undo'), array($result['error'], phase()));
finish('undo');
// After review 39: the cron event for the way back is on the list again before the work begins, so that a request
// that dies in a post is not the last one.
qtrad_readable_begin_restore(); wp_clear_scheduled_hook('qtrad_readable_restore_cron'); $r39_seen = null;
$r39_watch = function($query) use (&$r39_seen) { if (null === $r39_seen && false !== strpos($query, 'qtrad_readable_lock')) $r39_seen = (bool) wp_next_scheduled('qtrad_readable_restore_cron'); return $query; };
add_filter('query', $r39_watch); qtrad_readable_cron(); remove_filter('query', $r39_watch);
check('The cron event is scheduled again before the first step of its run, and gone when the way back has ended', array(true, false), array($r39_seen, (bool) wp_next_scheduled('qtrad_readable_restore_cron')));
wp_cache_flush();
// After review 37: a batch that took longer than its lock.
qtrad_readable_begin(); wp_cache_flush(); $r37_was = get_option('qtrad_readable_run');
$result = qtrad_readable_advance_once('convert', 'the-lock-of-another-request');
wp_cache_flush();
check('A batch that comes back after its lock went to another request: it says so and writes neither where the run is nor its figures', array('busy', $r37_was, false), array($result['error'], get_option('qtrad_readable_run'), isset(qtrad_readable_report()['convert'])));
qtrad_readable_begin_undo(); finish('undo');
check('  and it ends', '', phase());
qtrad_readable_begin();
check('During a run the originals cannot be deleted, and starting or undoing waits for the batch under way', array('qtrad_phase', 'busy', 'save'), (function() { $deleted = ask(array('op' => 'delete')); $lock = qtrad_readable_lock(60); $busy = qtrad_readable_locked('qtrad_readable_begin_undo', 0); qtrad_readable_unlock($lock); return array($deleted, $busy, phase()); })());
check('Undo through the page takes the lock first and runs', array('', ''), (function() { $result = ask(array('op' => 'undo')); for ($i = 0; $i < 50 && is_array($result) && !$result['finished'] && '' === $result['error']; $i++) { $result = ask(array('op' => 'undo_go')); } return array(is_array($result) ? $result['error'] : $result, phase()); })());
check('The reason for a field kept by its name is a sentence', true, 'raw' !== qtrad_readable_say('raw'));

// Clean up, or leave the site to the browser.
$wpdb->query("DROP TABLE {$wpdb->prefix}qtrad_originals");
$wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE post_id > $first");
$wpdb->query("DELETE FROM {$wpdb->posts} WHERE ID > $first");
delete_option('qtrad_readable_run'); delete_option('qtrad_readable_report'); delete_option('qtrad_language_index');
wp_clear_scheduled_hook('qtrad_readable_restore_cron');
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user($guest);
wp_cache_flush();
$fixture = null;
if (in_array('--prepare-browser', $argv, true)) {
    file_put_contents($mu, "<?php\n// Disposable test fixture only; never distributed with qTrad.\nadd_filter('qtrad_readable_available', function(\$open) { return get_option('qtrad_test_readable') ? true : \$open; });\n");
    update_option('qtrad_test_readable', 1);
    $fixture = array(
        'one' => insert('[:en]Lighthouse[:de]Leuchtturm[:es]Faro[:]', $body('The way', 'Der Weg', 'El camino')),
        'two' => insert('[:en]Harbor[:de]Hafen[:es]Puerto[:]', $body('The boats', 'Die Boote', 'Los barcos'), 'page'),
        'three' => insert('[:en]Market[:de]Markt[:es]Mercado[:]', $body('The stalls', 'Die Stände', 'Los puestos')),
        'four' => insert('[:en]Square[:de]Platz[:es]Plaza[:]', $body('The fountain', 'Der Brunnen', 'La fuente')),
    );
    for ($i = 0; $i < 60; $i++) insert("[:en]Filler {$i}[:de]Füller {$i}[:]", "[:en]" . p("Text $i") . "[:de]" . p("Inhalt $i") . "[:]");
    wp_cache_flush();
} else {
    foreach ($before as $name => $value) false === $value ? delete_option($name) : update_option($name, $value);
}

$failed = array_filter($results, function($r) { return !$r['pass']; });
echo json_encode(array('environment' => array('wordpress' => get_bloginfo('version'), 'php' => PHP_VERSION), 'fixture' => $fixture, 'passed' => count($results) - count($failed), 'total' => count($results), 'cases' => $results), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), "\n";
exit($failed ? 1 : 0);
