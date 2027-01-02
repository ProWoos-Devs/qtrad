<?php
/**
 * Readable content without qTrad, single values: terms, custom fields, options, menu
 * items and the language switcher in a menu. Conversion, round trip, merge, undo,
 * interruptions and damaged copies.
 * Run only against a disposable WordPress installation:
 * php tests/readable-values.php /path/to/disposable/wordpress
 */
if (empty($argv[1]) || !is_file($argv[1] . '/wp-load.php')) {
    fwrite(STDERR, "Supply a disposable WordPress installation path.\n");
    exit(2);
}
define('WP_CLI', true);
define('WP_PLUGIN_DIR', __DIR__ . '/unloaded-plugins');
$_SERVER['HTTP_HOST'] = '127.0.0.1:8931';
$_SERVER['REQUEST_URI'] = '/';
require $argv[1] . '/wp-load.php';
require_once dirname(__DIR__) . '/qtrad/qtrad.php';
add_filter('pre_wp_mail', function() { $GLOBALS['mails'] = ($GLOBALS['mails'] ?? 0) + 1; return true; });
global $wpdb;
$results = array();
function check($name, $expected, $actual) {
    $GLOBALS['results'][] = array('case' => $name, 'pass' => $expected === $actual, 'expected' => $expected, 'actual' => $actual);
}
$options = array('qtranslate_enabled_languages' => array('en', 'de', 'es'), 'qtranslate_default_language' => 'en', 'qtranslate_language_names' => array(), 'qtranslate_locales' => array(), 'qtranslate_term_name' => array());
$before = array();
foreach ($options as $name => $value) { $before[$name] = get_option($name); update_option($name, $value); }
qtrad_reset_config();
qtrad_originals_create_table();
$wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals");
$en = array('en', 'de', 'es');
function T($en, $de, $es = null) { return '[:en]' . $en . '[:de]' . $de . (null === $es ? '' : '[:es]' . $es) . '[:]'; }

/* Pure functions. */

check('Text: the default language', array('text' => 'Hello', 'language' => 'en'), qtrad_readable_value_text(T('Hello', 'Hallo', 'Hola'), 'en', $en));
check('Text: shared parts stay', array('text' => 'Price: ten €', 'language' => 'en'), qtrad_readable_value_text('Price: [:en]ten[:de]zehn[:] €', 'en', $en));
check('Text: without the default language the first enabled one with text', array('text' => 'Hallo', 'language' => 'de'), qtrad_readable_value_text('[:de]Hallo[:es]Hola[:]', 'en', $en));
check('Text: comment markers', array('text' => 'Hello', 'language' => 'en'), qtrad_readable_value_text('<!--:en-->Hello<!--:--><!--:de-->Hallo<!--:-->', 'en', $en));
check('Text: swirly markers', array('text' => 'Hello', 'language' => 'en'), qtrad_readable_value_text('{:en}Hello{:de}Hallo{:}', 'en', $en));
check('Text: without a language of this site it stays as it is', 'languages', qtrad_readable_value_text('[:fr]Bonjour[:]', 'en', $en));
check('Text: broken encoding stays', 'encoding', qtrad_readable_value_text("[:en]a\xff[:de]b[:]", 'en', $en));

$plain = function($value) use ($en) { try { return qtrad_readable_value_plain($value, 'en', $en); } catch (Qtrad_Readable_Stop $stop) { return array($stop->getMessage()); } };
$array = array('title' => T('Hello', 'Hallo'), 'n' => 5, 'deep' => array('text' => T("It's \"quoted\" \\ 😀", 'Zitat'), 'flag' => true, 'none' => null), 'list' => array(T('One', 'Eins'), 'plain'));
check('Serialized: text by text, other values identical', serialize(array('title' => 'Hello', 'n' => 5, 'deep' => array('text' => "It's \"quoted\" \\ 😀", 'flag' => true, 'none' => null), 'list' => array('One', 'plain'))), $plain(serialize($array)));
check('Serialized inside serialized', serialize(array('inner' => serialize(array('a' => 'Hello')))), $plain(serialize(array('inner' => serialize(array('a' => T('Hello', 'Hallo')))))));
check('Serialized with an object stays', array('structured'), $plain(serialize(array('o' => (object) array('a' => T('Hello', 'Hallo'))))));
check('Serialized that cannot be read stays', array('structured'), $plain('a:1:{s:1:"a";s:99:"' . T('Hello', 'Hallo') . '";}'));
foreach (array(0, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) as $flags) {
    $data = array(array('id' => 'a1', 'settings' => array('title' => T('Grüße / "Hi" 😀', 'Hallo'), 'empty' => new stdClass(), 'list' => array(), 'url' => 'https://example.org/a/b'), 'elements' => array(array('id' => 'b2', 'text' => T('<p>One</p>', '<p>Eins</p>')))));
    $want = $data; $want[0]['settings']['title'] = 'Grüße / "Hi" 😀'; $want[0]['elements'][0]['text'] = '<p>One</p>';
    check("JSON with flags $flags: text by text, empty objects and lists, slashes and emoji as they were", json_encode($want, $flags), $plain(json_encode($data, $flags)));
}
check('JSON with spaces that cannot be written back the same stays', array('structured'), $plain('{ "a": "' . T('Hello', 'Hallo') . '" }'));
check('Square brackets that are no JSON are a text', 'Hello', $plain('[:en]Hello[:de]Hallo[:]'));
check('A text in quotes that is JSON stays', array('structured'), $plain('"' . T('Hello', 'Hallo') . '"'));
check('Markers joined by taking others out stay', 'markers', qtrad_readable_value('option', array('id' => 1, 'option_name' => 'x', 'value' => '[:[:de]y[:]en]z')));

check('Put: one part, every other byte stays', '[:en]New[:de]Hallo[:es]Hola[:]', qtrad_readable_value_put(T('Hello', 'Hallo', 'Hola'), 'en', 'New'));
check('Put: comment markers', '<!--:en-->New<!--:--><!--:de-->Hallo<!--:-->', qtrad_readable_value_put('<!--:en-->Hello<!--:--><!--:de-->Hallo<!--:-->', 'en', 'New'));
check('Put: the second language', '[:de]Neu[:es]Hola[:]', qtrad_readable_value_put('[:de]Hallo[:es]Hola[:]', 'de', 'Neu'));
$put = qtrad_readable_value_put('Price: [:en]ten[:de]zehn[:] €', 'en', 'Cost: 11 €');
check('Put: with shared parts, every language reads as it should', array('Cost: 11 €', 'Price: zehn €'), array(qtrad_use_language($put, 'en'), qtrad_use_language($put, 'de')));
$put = qtrad_readable_value_put('[:en]Hello[:de]Hallo[:fr]Bonjour[:]', 'en', 'New');
check('Put: a disabled language stays stored', '[:en]New[:de]Hallo[:fr]Bonjour[:]', $put);
check('Put: a text with a marker in it is refused', null, qtrad_readable_value_put(T('Hello', 'Hallo'), 'en', 'a [:] b'));
$put = qtrad_readable_value_put(T('Hello', 'Hallo'), 'en', '');
check('Put: emptied', array('', 'Hallo'), array(qtrad_readable_text(qtrad_language_blocks($put), 'en')['text'], qtrad_use_language($put, 'de')));

$merge = function($original, $current) use ($plain, $en) { return qtrad_readable_value_merge($original, $plain($original), $current, 'en', $en); };
check('M1: untouched', array('value' => T('Hello', 'Hallo'), 'asked' => false), $merge(T('Hello', 'Hallo'), 'Hello'));
check('M17: an edited text goes to the language that was shown', array('value' => T('Hi', 'Hallo'), 'asked' => false), $merge(T('Hello', 'Hallo'), 'Hi'));
check('M3: a value with markers is asked about', array('value' => T('Hello', 'Hallo'), 'asked' => true), $merge(T('Hello', 'Hallo'), T('A', 'B')));
$old = serialize($array);
$now = $array; $now['title'] = 'Hi'; $now['n'] = 6; $now['new'] = 'added'; unset($now['deep']['flag']); $now['deep']['text'] = 'Edited';
foreach (array('title', 'list') as $key) { $now[$key] = 'title' === $key ? 'Hi' : array('One', 'plain'); }
$want = $array; $want['title'] = T('Hi', 'Hallo'); $want['n'] = 6; $want['new'] = 'added'; unset($want['deep']['flag']); $want['deep']['text'] = T('Edited', 'Zitat');
check('M18: by key, added and removed items stay so', array('value' => serialize($want), 'asked' => false), $merge($old, serialize($now)));
$list = array('items' => array(T('One', 'Eins'), T('Two', 'Zwei'), T('Three', 'Drei')));
check('M18: a list with one item removed and the others in another order', array('value' => serialize(array('items' => array(T('Three', 'Drei'), T('One', 'Eins')))), 'asked' => false), $merge(serialize($list), serialize(array('items' => array('Three', 'One')))));
check('M18: a new item in a list whose others are unchanged', array('value' => serialize(array('items' => array(T('One', 'Eins'), 'New', T('Two', 'Zwei'), T('Three', 'Drei')))), 'asked' => false), $merge(serialize($list), serialize(array('items' => array('One', 'New', 'Two', 'Three')))));
check('M18: an edited item of a list without keys is asked about', array('value' => serialize($list), 'asked' => true), $merge(serialize($list), serialize(array('items' => array('One', 'Zwo', 'Three')))));
$twins = array('items' => array(T('Same', 'Eins'), T('Same', 'Zwei')));
check('M18: two items that read the same are asked about when one is gone', array('value' => serialize($twins), 'asked' => true), $merge(serialize($twins), serialize(array('items' => array('Same')))));
$named = array(array('id' => 'a', 'text' => T('One', 'Eins')), array('id' => 'b', 'text' => T('Two', 'Zwei')));
check('M18: items that say which one they are', array('value' => json_encode(array(array('id' => 'b', 'text' => T('Zwo', 'Zwei')), array('id' => 'c', 'text' => 'New'), array('id' => 'a', 'text' => T('One', 'Eins')))), 'asked' => false), $merge(json_encode($named), json_encode(array(array('id' => 'b', 'text' => 'Zwo'), array('id' => 'c', 'text' => 'New'), array('id' => 'a', 'text' => 'One')))));
check('M18: JSON that became a text is asked about', array('value' => json_encode($named), 'asked' => true), $merge(json_encode($named), 'plain'));
check('M22: the language recorded counts, not the default of today', array('value' => T('Hello', 'Hallo!'), 'asked' => false), qtrad_readable_value_merge(T('Hello', 'Hallo'), 'Hallo', 'Hallo!', 'de', $en));

/* On the database. */

function dump() {
    global $wpdb;
    $out = array();
    foreach (array(array($wpdb->terms, 'term_id'), array($wpdb->term_taxonomy, 'term_taxonomy_id'), array($wpdb->termmeta, 'meta_id'), array($wpdb->postmeta, 'meta_id'), array($wpdb->usermeta, 'umeta_id'), array($wpdb->posts, 'ID')) as $table) {
        $out[$table[0]] = hash('sha256', serialize($wpdb->get_results("SELECT * FROM {$table[0]} ORDER BY {$table[1]}", ARRAY_A)));
    }
    foreach ($wpdb->get_results("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient%' AND option_name NOT LIKE '\\_site\\_transient%' AND option_name NOT IN ('cron', 'qtrad_marked_options') ORDER BY option_name", ARRAY_A) as $option) { $out['option ' . $option['option_name']] = substr(hash('sha256', $option['option_value']), 0, 8); }
    return $out;
}
function value($kind, $id) { $row = qtrad_readable_value_stored(qtrad_readable_value_kind($kind), $id); return $row ? $row['value'] : null; }
function copyrow($kind, $id) { $rows = qtrad_originals_rows($kind, $id); return $rows ? reset($rows) : null; }
function all($function, $kind) {
    $report = array(); $after = 0;
    do { $part = call_user_func($function, $kind, $after, 3); if (false === $part) return false; foreach ($part as $key => $item) { if ('next' !== $key) $report[$key] = is_array($item) ? array_merge($report[$key] ?? array(), $item) : ($report[$key] ?? 0) + $item; } $after = $part['next']; } while ($after);
    return $report;
}
function everything($function) { $out = array(); foreach (array_keys(qtrad_readable_value_kinds()) as $kind) { $out[$kind] = all($function, $kind); if (false === $out[$kind]) return false; } return $out; }
function meta_id($table, $column, $owner, $key) { global $wpdb; return (int) $wpdb->get_var($wpdb->prepare("SELECT " . ('usermeta' === $table ? 'umeta_id' : 'meta_id') . " FROM {$wpdb->$table} WHERE $column = %d AND meta_key = %s", $owner, $key)); }

register_post_type('audit_hidden', array('public' => false));
function clean_up() {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ($wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_title = 'Audit values' OR post_type = 'audit_hidden'") as $id) wp_delete_post((int) $id, true);
    $menu = get_term_by('name', 'Audit values menu', 'nav_menu');
    if ($menu) wp_delete_nav_menu($menu->term_id);
    $term = get_term_by('slug', 'audit-values-news', 'category');
    if ($term) wp_delete_term($term->term_id, 'category');
    foreach (array('audit-values-cat' => 'category', 'audit-values-long' => 'post_tag') as $slug => $tax) { $term = get_term_by('slug', $slug, $tax); if ($term) wp_delete_term($term->term_id, $tax); }
    $user = get_user_by('login', 'audit_values_user');
    if ($user) wp_delete_user($user->ID);
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name IN ('audit_values_option', 'audit_values_again', 'widget_audit_values', 'audit_values_api_key', 'qtrad_audit_own', 'audit_values_list')");
    wp_cache_flush();
}
clean_up();
if (qtrad_has_lang_tags($wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'blogname'"))) { $wpdb->update($wpdb->options, array('option_value' => 'Test site'), array('option_name' => 'blogname')); wp_cache_flush(); }
// What the site has already, from other suites.
$base = array();
foreach (array_keys(qtrad_readable_value_kinds()) as $kind) { $base[$kind] = 0; $after = 0; do { $part = qtrad_readable_values_preview($kind, $after, 50); $base[$kind] += $part['values']; $after = $part['next']; } while ($after); }
$total = array_sum($base) + 17;
$more = function($counts) use ($base) { foreach ($counts as $kind => $count) $counts[$kind] -= $base[$kind]; return $counts; };
$ids = array();
$term = wp_insert_term(T('News', 'Nachrichten', 'Noticias'), 'category', array('description' => T('About news', 'Über Nachrichten'), 'slug' => 'audit-values-news'));
$ids['term'] = (int) $term['term_id']; $ids['taxonomy'] = (int) $term['term_taxonomy_id'];
add_term_meta($ids['term'], 'audit_term_field', T('Term field', 'Begriffsfeld'));
$ids['termmeta'] = meta_id('termmeta', 'term_id', $ids['term'], 'audit_term_field');
$post = wp_insert_post(array('post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Audit values', 'post_content' => 'Plain'));
add_post_meta($post, 'audit_field', wp_slash(T('Field', 'Feld', 'Campo')));
add_post_meta($post, 'audit_array', wp_slash($array));
add_post_meta($post, '_elementor_data', wp_slash(json_encode($named)));
add_post_meta($post, '_yoast_wpseo_title', wp_slash(T('SEO title', 'SEO-Titel')));
add_post_meta($post, '_qtrad_own', wp_slash(T('own', 'eigen')));
add_post_meta($post, 'audit_api_key', wp_slash(T('k1', 'k2')));
add_post_meta($post, 'audit_plain', 'No markers');
add_post_meta($post, '_product_attributes', wp_slash(array('x' => array('name' => T('Size', 'Größe'), 'value' => T('Small', 'Klein'), 'is_variation' => 1))));
$ids['attributes'] = meta_id('postmeta', 'post_id', $post, '_product_attributes');
foreach (array('audit_field' => 'postmeta', 'audit_array' => 'array', '_elementor_data' => 'json', '_yoast_wpseo_title' => 'seo', '_qtrad_own' => 'own', 'audit_api_key' => 'secret') as $key => $name) { $ids[$name] = meta_id('postmeta', 'post_id', $post, $key); }
$revision = wp_insert_post(array('post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => $post, 'post_title' => 'Audit values', 'post_content' => 'Plain', 'post_name' => $post . '-revision-v1'));
add_metadata('post', $revision, 'audit_field', wp_slash(T('Old field', 'Altes Feld')));
$wpdb->update($wpdb->posts, array('post_title' => T('Audit values', 'Audit Werte')), array('ID' => $revision));
$ids['revisionmeta'] = meta_id('postmeta', 'post_id', $revision, 'audit_field');
$user = wp_insert_user(array('user_login' => 'audit_values_user', 'user_pass' => wp_generate_password(), 'user_email' => 'audit-values@example.org'));
update_user_meta($user, 'description', wp_slash(T('Bio', 'Biografie')));
$ids['usermeta'] = meta_id('usermeta', 'user_id', $user, 'description');
$names = array('blogname' => T('Site', 'Seite', 'Sitio'), 'audit_values_option' => T('Option', 'Einstellung'), 'widget_audit_values' => array(2 => array('title' => T('Widget', 'Kasten'), 'text' => T('Text', 'Text DE')), '_multiwidget' => 1), 'audit_values_api_key' => T('k1', 'k2'), 'qtrad_audit_own' => T('own', 'eigen'));
$oldname = get_option('blogname');
$GLOBALS['qtrad_raw_options'] = true;
foreach ($names as $name => $text) { update_option($name, $text, 'audit_values_option' === $name ? false : true); $ids['option:' . $name] = (int) $wpdb->get_var($wpdb->prepare("SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", $name)); }
$GLOBALS['qtrad_raw_options'] = false;
$menu = wp_create_nav_menu('Audit values menu');
$ids['item'] = wp_update_nav_menu_item($menu, 0, array('menu-item-title' => T('Home', 'Start', 'Inicio'), 'menu-item-url' => 'https://example.org/', 'menu-item-status' => 'publish', 'menu-item-type' => 'custom', 'menu-item-attr-title' => T('Go home', 'Zur Startseite'), 'menu-item-description' => T('The front page', 'Die Startseite')));
$ids['switcher'] = wp_update_nav_menu_item($menu, 0, array('menu-item-title' => 'Language', 'menu-item-url' => '#qtransLangSwLM', 'menu-item-status' => 'publish', 'menu-item-type' => 'custom'));
$wpdb->update($wpdb->posts, array('post_title' => T('Home', 'Start', 'Inicio'), 'post_excerpt' => T('Go home', 'Zur Startseite'), 'post_content' => T('The front page', 'Die Startseite')), array('ID' => $ids['item']));
$ids['hidden'] = wp_insert_post(array('post_type' => 'audit_hidden', 'post_status' => 'publish', 'post_title' => 'x', 'post_content' => 'x'));
$wpdb->update($wpdb->posts, array('post_title' => T('Hidden', 'Versteckt'), 'post_content' => T('Hidden text', 'Versteckter Text')), array('ID' => $ids['hidden']));
clean_post_cache($ids['item']); clean_post_cache($ids['hidden']);
$modified = $wpdb->get_var($wpdb->prepare("SELECT post_modified FROM {$wpdb->posts} WHERE ID = %d", $ids['item']));
wp_cache_flush();

$start = dump();
$fired = 0;
foreach (array('updated_option', 'updated_postmeta', 'updated_post_meta', 'edited_term', 'edited_terms', 'save_post', 'post_updated', 'updated_term_meta', 'updated_user_meta', 'wp_update_nav_menu_item') as $hook) { add_action($hook, function() use (&$fired) { $fired++; }); }

$preview = everything('qtrad_readable_values_preview');
check('Preview: what changes, by kind', array('term' => 1, 'taxonomy' => 1, 'termmeta' => 1, 'postmeta' => 4, 'usermeta' => 1, 'option' => 3, 'posttitle' => 2, 'postexcerpt' => 1, 'postcontent' => 2, 'switcher' => 1), $more(array_map(function($report) { return $report['values']; }, $preview)));
check('Preview: credentials and the attributes of products are listed and stay, qTrad\'s own values and those of revisions are not touched (C10)', array(array(array($ids['secret'], 'audit_api_key', 'raw'), array($ids['attributes'], '_product_attributes', 'raw')), array(array($ids['option:audit_values_api_key'], 'audit_values_api_key', 'raw'))), array($preview['postmeta']['skipped'], $preview['option']['skipped']));
check('Preview: nothing changed', array($start, 0), array(dump(), (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}qtrad_originals")));

$saved = everything('qtrad_readable_values_save');
check('Saving the originals: as many as the preview said, and the site is as before', array(array_map(function($report) { return $report['values']; }, $preview), $start, 17), array(array_map(function($report) { return $report['values']; }, $saved), dump(), (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}qtrad_originals WHERE state = 'saved'") - array_sum($base)));
$row = copyrow('postmeta', $ids['postmeta']);
check('A copy: original, readable version, language, name and languages, with its checksums', array(T('Field', 'Feld', 'Campo'), 'Field', 'en', 'audit_field', $en, true), array($row['original'], $row['written'], $row['language'], json_decode($row['map'], true)['name'], json_decode($row['map'], true)['languages'], qtrad_original_is_intact($row)));
check('Saving again replaces nothing that is the same and adds nothing', array($total, $total), array(array_sum(array_map(function($report) { return $report['values']; }, everything('qtrad_readable_values_save'))), (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}qtrad_originals")));

// Edited between saving and writing (I2): the edit wins, and its original is the new one.
$wpdb->update($wpdb->postmeta, array('meta_value' => T('SEO title 2', 'SEO-Titel 2')), array('meta_id' => $ids['seo']));
$written = everything('qtrad_readable_values_write');
check('Writing: every value', array($total, array()), array(array_sum(array_map(function($report) { return $report['written']; }, $written)), array_merge(...array_values(array_map(function($report) { return $report['skipped']; }, $written)))));
check('I2: a value edited after its original was saved is written from the edit', array('SEO title 2', T('SEO title 2', 'SEO-Titel 2')), array(value('postmeta', $ids['seo']), copyrow('postmeta', $ids['seo'])['original']));
wp_cache_flush();
$GLOBALS['qtrad_raw_options'] = true; $GLOBALS['qtrad_raw_meta'] = true;
$readable = array(
    'term' => get_term($ids['term'])->name, 'description' => value('taxonomy', $ids['taxonomy']), 'termmeta' => value('termmeta', $ids['termmeta']),
    'field' => value('postmeta', $ids['postmeta']), 'array' => unserialize(value('postmeta', $ids['array'])), 'json' => json_decode(value('postmeta', $ids['json']), true),
    'own' => value('postmeta', $ids['own']), 'secret' => value('postmeta', $ids['secret']), 'revision' => value('postmeta', $ids['revisionmeta']), 'bio' => value('usermeta', $ids['usermeta']),
    'blogname' => value('option', $ids['option:blogname']), 'option' => value('option', $ids['option:audit_values_option']), 'widget' => unserialize(value('option', $ids['option:widget_audit_values'])),
    'key' => value('option', $ids['option:audit_values_api_key']), 'qtrad' => value('option', $ids['option:qtrad_audit_own']),
    'item' => array(value('posttitle', $ids['item']), value('postexcerpt', $ids['item']), value('postcontent', $ids['item'])), 'hidden' => array(value('posttitle', $ids['hidden']), value('postcontent', $ids['hidden'])),
    'switcher' => value('switcher', $ids['switcher']),
);
$GLOBALS['qtrad_raw_options'] = false; $GLOBALS['qtrad_raw_meta'] = false;
check('C8, C9, C10: the readable values', array(
    'term' => 'News', 'description' => 'About news', 'termmeta' => 'Term field', 'field' => 'Field',
    'array' => array('title' => 'Hello', 'n' => 5, 'deep' => array('text' => "It's \"quoted\" \\ 😀", 'flag' => true, 'none' => null), 'list' => array('One', 'plain')),
    'json' => array(array('id' => 'a', 'text' => 'One'), array('id' => 'b', 'text' => 'Two')),
    'own' => T('own', 'eigen'), 'secret' => T('k1', 'k2'), 'revision' => T('Old field', 'Altes Feld'), 'bio' => 'Bio', 'blogname' => 'Site', 'option' => 'Option',
    'widget' => array(2 => array('title' => 'Widget', 'text' => 'Text'), '_multiwidget' => 1), 'key' => T('k1', 'k2'), 'qtrad' => T('own', 'eigen'),
    'item' => array('Home', 'Go home', 'The front page'), 'hidden' => array('Hidden', 'Hidden text'), 'switcher' => 'draft',
), $readable);
check('C11: no save hooks, no mail, no new modified date', array(0, 0, $modified), array($fired, $GLOBALS['mails'] ?? 0, $wpdb->get_var($wpdb->prepare("SELECT post_modified FROM {$wpdb->posts} WHERE ID = %d", $ids['item']))));
check('The caches show the new values', array('Option', 'Field', 'News', 'Home'), array(get_option('audit_values_option'), get_post_meta($post, 'audit_field', true), get_term($ids['term'])->name, get_post($ids['item'])->post_title));
check('The switcher is out of the menu, the other item stays', array(array('Home')), array(array_map(function($item) { return $item->title; }, wp_get_nav_menu_items($menu))));
check('Writing again: nothing left to do', 0, array_sum(array_map(function($report) { return $report['written'] + count($report['skipped']); }, everything('qtrad_readable_values_write'))));
check('Saving again while the copies wait: nothing is replaced', array($total, 'written'), array((int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}qtrad_originals"), copyrow('term', $ids['term'])['state']));
$converted = dump();

// Undo (R1 by way of undo).
$wpdb->update($wpdb->postmeta, array('meta_value' => T('SEO title', 'SEO-Titel')), array('meta_id' => $ids['seo']));
$wpdb->query($wpdb->prepare("UPDATE {$wpdb->prefix}qtrad_originals SET original = %s, original_hash = %s WHERE object_type = 'postmeta' AND object_id = %d", T('SEO title', 'SEO-Titel'), hash('sha256', T('SEO title', 'SEO-Titel')), $ids['seo']));
$wpdb->update($wpdb->postmeta, array('meta_value' => 'SEO title 2'), array('meta_id' => $ids['seo']));
$undone = everything('qtrad_readable_values_undo');
wp_cache_flush();
check('Undo: every table as at the start, no copy left', array($start, 0, $total), array(dump(), (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}qtrad_originals"), array_sum(array_map(function($report) { return $report['written']; }, $undone))));

// R1 and R3: convert, restore without edits, convert again.
$run = function() { everything('qtrad_readable_values_save'); return everything('qtrad_readable_values_write'); };
$run();
check('R3: the same readable version the second time', $converted, array_merge(dump(), array($wpdb->postmeta => $converted[$wpdb->postmeta])));
$restored = everything('qtrad_readable_values_restore');
wp_cache_flush();
check('R1: restored without edits, every table is as at the start and no copy is left', array($start, 0, $total, 0), array(dump(), (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}qtrad_originals"), array_sum(array_map(function($report) { return $report['restored']; }, $restored)), array_sum(array_map(function($report) { return $report['review'] + count($report['skipped']); }, $restored))));
check('Restored: the caches show the languages', array(T('Option', 'Einstellung'), T('News', 'Nachrichten', 'Noticias')), array(qtrad_raw_option('audit_values_option'), $wpdb->get_var($wpdb->prepare("SELECT name FROM {$wpdb->terms} WHERE term_id = %d", $ids['term']))));

// R2 and R4: edits without qTrad, then back.
$run();
$set = function($kind, $id, $value) { global $wpdb; $def = qtrad_readable_value_kind($kind); $wpdb->update($def['table'], array($def['column'] => $value), array($def['id'] => $id)); };
$set('term', $ids['term'], 'Latest news');
$set('postmeta', $ids['postmeta'], 'Field, edited');
$now = unserialize(value('postmeta', $ids['array'])); $now['title'] = 'Hello there'; $now['added'] = 'x'; $set('postmeta', $ids['array'], serialize($now));
$set('postmeta', $ids['json'], json_encode(array(array('id' => 'b', 'text' => 'Two!'), array('id' => 'a', 'text' => 'One'))));
$widget = unserialize(value('option', $ids['option:widget_audit_values'])); $widget[2]['title'] = 'Box'; $widget[3] = array('title' => 'New widget', 'text' => ''); $set('option', $ids['option:widget_audit_values'], serialize($widget));
$set('option', $ids['option:blogname'], 'My site');
$set('posttitle', $ids['item'], 'Homepage');
$set('usermeta', $ids['usermeta'], T('Bio 2', 'Biografie 2'));
$set('termmeta', $ids['termmeta'], '');
wp_delete_post($ids['hidden'], true);
$set('switcher', $ids['switcher'], 'trash');
$restored = everything('qtrad_readable_values_restore');
wp_cache_flush();
$GLOBALS['qtrad_raw_options'] = true;
check('M4, M17, M18: each edit is in the language that was shown, the others as before', array(
    'term' => T('Latest news', 'Nachrichten', 'Noticias'), 'description' => T('About news', 'Über Nachrichten'), 'field' => T('Field, edited', 'Feld', 'Campo'),
    'array' => array('title' => T('Hello there', 'Hallo'), 'n' => 5, 'deep' => $array['deep'], 'list' => $array['list'], 'added' => 'x'),
    'json' => array(array('id' => 'b', 'text' => T('Two!', 'Zwei')), array('id' => 'a', 'text' => T('One', 'Eins'))),
    'widget' => array(2 => array('title' => T('Box', 'Kasten'), 'text' => T('Text', 'Text DE')), '_multiwidget' => 1, 3 => array('title' => 'New widget', 'text' => '')),
    'blogname' => T('My site', 'Seite', 'Sitio'), 'item' => array(T('Homepage', 'Start', 'Inicio'), T('Go home', 'Zur Startseite'), T('The front page', 'Die Startseite')),
), array(
    'term' => value('term', $ids['term']), 'description' => value('taxonomy', $ids['taxonomy']), 'field' => value('postmeta', $ids['postmeta']),
    'array' => unserialize(value('postmeta', $ids['array'])), 'json' => json_decode(value('postmeta', $ids['json']), true), 'widget' => unserialize(value('option', $ids['option:widget_audit_values'])),
    'blogname' => value('option', $ids['option:blogname']), 'item' => array(value('posttitle', $ids['item']), value('postexcerpt', $ids['item']), value('postcontent', $ids['item'])),
));
$GLOBALS['qtrad_raw_options'] = false;
check('An emptied value is empty in its language, and the other one is still there', array('', 'Begriffsfeld'), array(qtrad_readable_text(qtrad_language_blocks(value('termmeta', $ids['termmeta'])), 'en')['text'], qtrad_use_language(value('termmeta', $ids['termmeta']), 'de')));
check('M3: a value that got markers stays, with its original in the review list', array(T('Bio 2', 'Biografie 2'), 'review', array(array('marked', T('Bio 2', 'Biografie 2'), T('Bio', 'Biografie'), array('replace', 'discard'), ''))), array(value('usermeta', $ids['usermeta']), copyrow('usermeta', $ids['usermeta'])['state'], array_map(function($question) { return array($question['reason'], $question['old'], $question['new'], $question['answers'], $question['answer']); }, qtrad_readable_value_questions('usermeta', $ids['usermeta']))));
check('M19: the copies of a deleted post stay and are listed', array(array(array($ids['hidden'], '', 'deleted')), array(array($ids['hidden'], '', 'deleted')), 2), array($restored['posttitle']['skipped'], $restored['postcontent']['skipped'], (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}qtrad_originals WHERE object_id = %d AND object_type IN ('posttitle', 'postcontent')", $ids['hidden']))));
check('A switcher somebody moved to the trash stays there, and its copy is gone', array('trash', null), array(value('switcher', $ids['switcher']), copyrow('switcher', $ids['switcher'])));
check('The count before deleting the originals: one question, two copies nobody needs (R7)', array('waiting' => 0, 'questions' => 1, 'damaged' => 0, 'other' => 2), qtrad_readable_values_count());
check('Answer: an unknown one is refused', 'invalid', qtrad_readable_value_answer('usermeta', $ids['usermeta'], 'nothing', 'replace'));
$key = qtrad_readable_value_questions('usermeta', $ids['usermeta'])[0]['key'];
check('Answer "discard": what is there stays, and the copy is gone', array('done', T('Bio 2', 'Biografie 2'), null), array(qtrad_readable_value_answer('usermeta', $ids['usermeta'], $key, 'discard'), value('usermeta', $ids['usermeta']), copyrow('usermeta', $ids['usermeta'])));
qtrad_readable_values_count(true);
check('Removing the copies nobody needs', 0, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}qtrad_originals"));

// Questions: a list edited without keys, both answers, and an edit while the question is open.
$GLOBALS['qtrad_raw_options'] = true;
update_option('audit_values_list', array('items' => array(T('One', 'Eins'), T('Two', 'Zwei'))));
$GLOBALS['qtrad_raw_options'] = false;
$list = (int) $wpdb->get_var("SELECT option_id FROM {$wpdb->options} WHERE option_name = 'audit_values_list'");
$original = value('option', $list);
$ask = function() use ($run, $set, $list) { $run(); $set('option', $list, serialize(array('items' => array('One', 'Zwo')))); return all('qtrad_readable_values_restore', 'option'); };
$report = $ask();
$question = qtrad_readable_value_questions('option', $list)[0];
check('R9: nothing is assigned before the answer, the original is back and the edit is in the review list', array(1, $original, 'value', $original, serialize(array('items' => array('One', 'Zwo')))), array($report['review'], value('option', $list), $question['reason'], $question['old'], $question['new']));
check('R9: a later run leaves the question alone', array(0, 'review'), array(all('qtrad_readable_values_restore', 'option')['review'] + all('qtrad_readable_values_restore', 'option')['restored'], copyrow('option', $list)['state']));
check('R9: "discard" keeps the original', array('done', $original, null), array(qtrad_readable_value_answer('option', $list, $question['key'], 'discard'), value('option', $list), copyrow('option', $list)));
$ask();
$question = qtrad_readable_value_questions('option', $list)[0];
check('R9: "replace" puts the edited value there', array('done', serialize(array('items' => array('One', 'Zwo'))), null), array(qtrad_readable_value_answer('option', $list, $question['key'], 'replace'), value('option', $list), copyrow('option', $list)));
$set('option', $list, $original);
$ask();
$question = qtrad_readable_value_questions('option', $list)[0];
$set('option', $list, serialize(array('items' => array(T('Uno', 'Eins'), T('Two', 'Zwei')))));
check('R9: an answer for a value edited since is refused, the edit and the question stay', array('edited', serialize(array('items' => array(T('Uno', 'Eins'), T('Two', 'Zwei')))), 'review', 'done'), array(qtrad_readable_value_answer('option', $list, $question['key'], 'replace'), value('option', $list), copyrow('option', $list)['state'], qtrad_readable_value_answer('option', $list, $question['key'], 'discard')));
$set('option', $list, $original);

// The runs of the Tools page and of WP-CLI take the single values after the posts.
$kinds = qtrad_readable_object_kinds();
check('The kinds of a run: posts first, then every kind of single value', array('post', array_keys(qtrad_readable_value_kinds())), array($kinds[0], array_slice($kinds, 1)));
$through = function($action) { $cursor = null; $changed = 0; $seen = array(); do { $step = qtrad_readable_step($action, $cursor); if (!$step) return false; $changed += $step['report']['changed']; $seen[$cursor ? $cursor['kind'] : 'post'] = true; $cursor = $step['cursor']; } while ($cursor); return array($changed, count($seen)); };
// The questions above converted everything and brought only the options back.
everything('qtrad_readable_values_restore');
$stepped = array($through('save'), $through('write'));
check('A run in steps saves and writes the single values', array(true, true, count($kinds), 'Option', 'Latest news'), array($stepped[0][0] >= 17, $stepped[0][0] === $stepped[1][0], $stepped[0][1], value('option', $ids['option:audit_values_option']), value('term', $ids['term'])));
$set('option', $list, serialize(array('items' => array('One', 'Zwo'))));
$through('restore');
$open = qtrad_readable_values_review();
check('A run in steps restores them, and the open question is listed with its kind and name', array(T('Option', 'Einstellung'), true, array(array('option', $list, 'audit_values_list', 'value'))), array(value('option', $ids['option:audit_values_option']), qtrad_readable_values_any(array('review')), array_map(function($one) { return array($one['kind'], $one['id'], $one['name'], $one['question']['reason']); }, $open)));
check('The count for the page has the question', 1, qtrad_originals_count()['questions']);
qtrad_readable_value_answer('option', $list, $open[0]['question']['key'], 'discard');
check('After the answer nothing is left', array(false, 0), array(qtrad_readable_values_any(false), (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}qtrad_originals")));

// R6: damaged copies.
$run();
$damage = array(
    'one byte' => array($ids['postmeta'], "original = CONCAT('X', SUBSTRING(original, 2))"),
    'cut off' => array($ids['seo'], 'original = LEFT(original, 5)'),
    'no checksum' => array($ids['array'], "original_hash = ''"),
    'another readable version' => array($ids['json'], "written = 'x'"),
    'another map' => array($ids['own'] ? $ids['termmeta'] : 0, "map = '{}'"),
);
foreach ($damage as $what) { $wpdb->query("UPDATE {$wpdb->prefix}qtrad_originals SET {$what[1]} WHERE object_id = " . (int) $what[0] . " AND object_type IN ('postmeta', 'termmeta')"); }
$kept = array(value('postmeta', $ids['postmeta']), value('postmeta', $ids['seo']), value('postmeta', $ids['array']), value('postmeta', $ids['json']), value('termmeta', $ids['termmeta']));
$restored = everything('qtrad_readable_values_restore');
check('R6: damaged copies are not written back and not deleted, each is listed', array(array(array($ids['termmeta'], '', 'damaged')), 4, $kept, 5), array($restored['termmeta']['skipped'], count(array_filter($restored['postmeta']['skipped'], function($skip) { return 'damaged' === $skip[2]; })), array(value('postmeta', $ids['postmeta']), value('postmeta', $ids['seo']), value('postmeta', $ids['array']), value('postmeta', $ids['json']), value('termmeta', $ids['termmeta'])), (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}qtrad_originals")));
check('R6: everything else is restored', array(T('Latest news', 'Nachrichten', 'Noticias'), T('Homepage', 'Start', 'Inicio')), array(value('term', $ids['term']), value('posttitle', $ids['item'])));
check('R6 and R7: the count names them', 5, qtrad_readable_values_count()['damaged']);
check('Undo and writing refuse a damaged copy', array('damaged', 'damaged'), array(qtrad_readable_value_undo('postmeta', $ids['postmeta']), qtrad_readable_value_write('postmeta', $ids['postmeta'])));
$wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals");
$set('postmeta', $ids['postmeta'], T('Field', 'Feld', 'Campo')); $set('postmeta', $ids['seo'], T('SEO title', 'SEO-Titel')); $set('postmeta', $ids['array'], serialize($array)); $set('postmeta', $ids['json'], json_encode($named)); $set('termmeta', $ids['termmeta'], T('Term field', 'Begriffsfeld'));

// I1: stop after every statement that changes something, then go on.
$steps = function($function, $then) use ($wpdb, $ids, $set) {
    $bad = array();
    for ($stop = 1; $stop < 12; $stop++) {
        $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals");
        $set('postmeta', $ids['postmeta'], T('Field', 'Feld', 'Campo'));
        $count = 0; $done = true;
        $fail = function($query) use (&$count, $stop, &$done) { if (preg_match('/^\s*(?:INSERT|UPDATE|DELETE)/i', $query) && ++$count === $stop) { $done = false; return 'SELECT nothing FROM nowhere_at_all'; } return $query; };
        $prepare = $function['before'];
        $prepare();
        add_filter('query', $fail); $wpdb->suppress_errors(true);
        try { call_user_func($function['run']); } catch (Qtrad_Readable_Stop $stopped) { $done = false; }
        remove_filter('query', $fail); $wpdb->suppress_errors(false);
        $finish = $function['after'];
        $finish();
        $result = $then();
        if (true !== $result) { $bad[] = array($stop, $result); }
        if ($done) { break; }
    }
    return array($bad, $stop > 1);
};
$one = function($kind, $id) { $row = qtrad_readable_value_stored(qtrad_readable_value_kind($kind), $id); return qtrad_readable_value_save($kind, $row); };
$field = $ids['postmeta'];
check('I1: converting stopped at every step and continued gives the readable value and a written copy', array(array(), true), $steps(array('before' => function() {}, 'run' => function() use ($one, $field) { $one('postmeta', $field); qtrad_readable_value_write('postmeta', $field); }, 'after' => function() use ($one, $field) { try { $one('postmeta', $field); } catch (Qtrad_Readable_Stop $stop) {} qtrad_readable_value_write('postmeta', $field); }), function() use ($field) { $row = copyrow('postmeta', $field); return array('Field', 'written') === array(value('postmeta', $field), $row ? $row['state'] : null) ? true : array(value('postmeta', $field), $row ? $row['state'] : null); }));
check('I1: converting stopped at every step and undone gives the original and no copy', array(array(), true), $steps(array('before' => function() {}, 'run' => function() use ($one, $field) { $one('postmeta', $field); qtrad_readable_value_write('postmeta', $field); }, 'after' => function() use ($field) { if (copyrow('postmeta', $field)) qtrad_readable_value_undo('postmeta', $field); }), function() use ($field) { return array(T('Field', 'Feld', 'Campo'), null) === array(value('postmeta', $field), copyrow('postmeta', $field)) ? true : array(value('postmeta', $field), copyrow('postmeta', $field)); }));
check('I1 and I4: restoring an edited value stopped at every step and continued gives the merged value and no copy', array(array(), true), $steps(array('before' => function() use ($one, $field, $set) { $one('postmeta', $field); qtrad_readable_value_write('postmeta', $field); $set('postmeta', $field, 'Edited'); }, 'run' => function() use ($field) { qtrad_readable_value_try_restore('postmeta', $field); }, 'after' => function() use ($field) { qtrad_readable_value_restore('postmeta', $field); }), function() use ($field) { return array(T('Edited', 'Feld', 'Campo'), null) === array(value('postmeta', $field), copyrow('postmeta', $field)) ? true : array(value('postmeta', $field), copyrow('postmeta', $field)); }));
$wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals");
$set('postmeta', $field, T('Field', 'Feld', 'Campo'));

// A value saved by somebody at the moment it is written: the save wins.
$one('postmeta', $field);
$race = function($query) use ($wpdb, $field, &$race) { if (0 === strpos($query, "UPDATE {$wpdb->postmeta} SET meta_value")) { remove_filter('query', $race); $wpdb->query($wpdb->prepare("UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_id = %d", T('Raced', 'Gerannt'), $field)); } return $query; };
add_filter('query', $race);
$state = qtrad_readable_value_write('postmeta', $field);
check('A value saved at the moment it is written: the save wins and is converted with its own original', array('', 'Raced', T('Raced', 'Gerannt')), array($state, value('postmeta', $field), copyrow('postmeta', $field)['original']));
$race = function($query) use ($wpdb, $field, &$race) { if (0 === strpos($query, "UPDATE {$wpdb->postmeta} SET meta_value")) { remove_filter('query', $race); $wpdb->query($wpdb->prepare("UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_id = %d", 'Raced again', $field)); } return $query; };
add_filter('query', $race);
$state = qtrad_readable_value_restore('postmeta', $field);
check('A value saved at the moment it is restored: the save is merged, not overwritten', array(array('state' => 'done'), T('Raced again', 'Gerannt')), array($state, value('postmeta', $field)));

// Two runs at the same value: the one that was overtaken changes nothing.
$set('postmeta', $field, T('Field', 'Feld', 'Campo'));
$one('postmeta', $field);
$mine = qtrad_readable_value_claim('postmeta', $field);
qtrad_readable_value_claim('postmeta', $field);
$changed = qtrad_readable_value_replace('postmeta', qtrad_readable_value_kind('postmeta'), $field, $mine['original'], $mine['written'], $mine['token']);
check('A run that was overtaken cannot write', array(0, T('Field', 'Feld', 'Campo')), array($changed, value('postmeta', $field)));
$wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals");

// A saved copy of a value that lost its languages before it was written (an import, a sync): the copy is the only place that has them.
$one('postmeta', $field);
$set('postmeta', $field, 'Synced');
check('Review 34: a saved copy stays when the value has lost its languages, undo refuses, and the way back merges', array('edited', 0, array('state' => 'done'), T('Synced', 'Feld', 'Campo')), array(qtrad_readable_value_undo('postmeta', $field), qtrad_readable_values_count()['other'], qtrad_readable_value_restore('postmeta', $field), value('postmeta', $field)));
$set('postmeta', $field, T('Field', 'Feld', 'Campo'));

// M20 and M23.
$run();
add_post_meta($post, 'audit_new', 'Written without qTrad');
update_option('qtranslate_enabled_languages', array('en', 'de')); qtrad_reset_config();
$restored = everything('qtrad_readable_values_restore');
check('M20 and M23: a new value is not touched, and a language disabled since is restored and stays stored', array('Written without qTrad', T('Field', 'Feld', 'Campo'), 0), array(get_post_meta($post, 'audit_new', true), value('postmeta', $field), (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}qtrad_originals")));
update_option('qtranslate_enabled_languages', array('en', 'de', 'es')); qtrad_reset_config();

// After review 35 of the single values.
check('What only looks like markers stays: an address, code, a pattern in data', array(array('languages'), array('languages'), array('languages')), array($plain('/user/{:id}/edit'), $plain('items[:to]; rest = items[:in] + 1'), $plain(serialize(array('pattern' => '/shop/{:id}/{:tab}')))));
$r35_rows = array(array('name' => T('Size', 'Größe'), 'value' => T('Big', 'Groß'), 'age' => 3), array('name' => T('Color', 'Farbe'), 'value' => T('Red', 'Rot'), 'age' => 4));
$r35_want = $r35_rows; $r35_want[1]['value'] = T('Crimson', 'Rot');
check('M18: rows told apart by a name with languages, a value of one edited', array('value' => serialize($r35_want), 'asked' => false), $merge(serialize($r35_rows), serialize(array(array('name' => 'Size', 'value' => 'Big', 'age' => 3), array('name' => 'Color', 'value' => 'Crimson', 'age' => 4)))));
$r35_want = $r35_rows; $r35_want[1]['age'] = 5;
check('M18: the same, a number of one row edited', array('value' => serialize($r35_want), 'asked' => false), $merge(serialize($r35_rows), serialize(array(array('name' => 'Size', 'value' => 'Big', 'age' => 3), array('name' => 'Color', 'value' => 'Red', 'age' => 5)))));
check('M18: the same as JSON', array('value' => json_encode($r35_want), 'asked' => false), $merge(json_encode($r35_rows), json_encode(array(array('name' => 'Size', 'value' => 'Big', 'age' => 3), array('name' => 'Color', 'value' => 'Red', 'age' => 5)))));
check('M18: a row under another name while one with languages is gone is asked about', array('value' => serialize($r35_rows), 'asked' => true), $merge(serialize($r35_rows), serialize(array(array('name' => 'Size', 'value' => 'Big', 'age' => 3), array('name' => 'Colour', 'value' => 'Red', 'age' => 4)))));
$r35_keys = array(1 => T('First', 'Erstes'), 2 => T('Second', 'Zweites'), 3 => T('Third', 'Drittes'));
check('M18: numbered from one, the first removed and the rest counted again: each keeps its own languages', array('value' => serialize(array(1 => T('Second', 'Zweites'), 2 => T('Third', 'Drittes'))), 'asked' => false), $merge(serialize($r35_keys), serialize(array(1 => 'Second', 2 => 'Third'))));
check('M18: a list with a gap saved without it', array('value' => serialize(array(T('First', 'Erstes'), T('Second', 'Zweites'), T('Third', 'Drittes'))), 'asked' => false), $merge(serialize(array(0 => T('First', 'Erstes'), 2 => T('Second', 'Zweites'), 3 => T('Third', 'Drittes'))), serialize(array('First', 'Second', 'Third'))));
check('M18: numbered items, one edited and counted again, is asked about', array('value' => serialize($r35_keys), 'asked' => true), $merge(serialize($r35_keys), serialize(array(1 => 'Second one', 2 => 'Third'))));
check('M17: data where a text was is asked about', array(array('value' => T('Hello', 'Hallo'), 'asked' => true), array('value' => T('Hello', 'Hallo'), 'asked' => true)), array($merge(T('Hello', 'Hallo'), serialize(array('a' => 1))), $merge(T('Hello', 'Hallo'), '{"a":1}')));
$r35_one = function($kind, $id, $steps) { $def = qtrad_readable_value_kind($kind); $out = array(); foreach ($steps as $step) { try { $out[] = 'save' === $step ? qtrad_readable_value_save($kind, qtrad_readable_value_stored($def, $id)) : ('write' === $step ? qtrad_readable_value_write($kind, $id) : ('undo' === $step ? qtrad_readable_value_undo($kind, $id) : qtrad_readable_value_restore($kind, $id)['state'])); } catch (Qtrad_Readable_Stop $stop) { $out[] = 'stop ' . $stop->getMessage(); } } return $out; };
// A name that gets too long for its column.
$r35_long = '[:en]' . str_repeat('a', 60) . '[:de]' . str_repeat('b', 60) . '[:es]' . str_repeat('c', 60) . '[:]';
$r35_term = wp_insert_term('audit values long', 'post_tag', array('slug' => 'audit-values-long'));
$r35_term = (int) $r35_term['term_id'];
$wpdb->update($wpdb->terms, array('name' => $r35_long), array('term_id' => $r35_term));
$r35_steps = $r35_one('term', $r35_term, array('save', 'write'));
$wpdb->update($wpdb->terms, array('name' => str_repeat('a', 60) . ' and ten more'), array('term_id' => $r35_term));
$r35_steps = array_merge($r35_steps, $r35_one('term', $r35_term, array('restore', 'restore')));
$r35_count = qtrad_readable_values_count(true);
check('A name that would not fit into its column with its languages: the edited name stays, nothing is cut, the copy stays', array(array('', '', 'large', 'large'), str_repeat('a', 60) . ' and ten more', $r35_long, 0), array($r35_steps, value('term', $r35_term), copyrow('term', $r35_term)['original'] ?? null, $r35_count['other']));
$wpdb->update($wpdb->terms, array('name' => str_repeat('a', 60)), array('term_id' => $r35_term));
check('  and with the name as it was made readable it comes back', array(array('done'), $r35_long, null), array($r35_one('term', $r35_term, array('restore')), value('term', $r35_term), copyrow('term', $r35_term)));
wp_delete_term($r35_term, 'post_tag');
// Deleted and added again with the same text: another row.
$r35_post = (int) wp_insert_post(array('post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Audit values'));
add_option('audit_values_again', T('Again', 'Nochmal', 'Otra vez'));
add_post_meta($r35_post, 'audit_again', wp_slash(T('Field again', 'Feld nochmal')));
add_post_meta($r35_post, 'audit_undo', wp_slash(T('Undo again', 'Zurück nochmal')));
$r35_ids = array('option' => (int) $wpdb->get_var("SELECT option_id FROM {$wpdb->options} WHERE option_name = 'audit_values_again'"), 'postmeta' => meta_id('postmeta', 'post_id', $r35_post, 'audit_again'), 'undo' => meta_id('postmeta', 'post_id', $r35_post, 'audit_undo'));
$r35_steps = array($r35_one('option', $r35_ids['option'], array('save', 'write')), $r35_one('postmeta', $r35_ids['postmeta'], array('save', 'write')), $r35_one('postmeta', $r35_ids['undo'], array('save', 'write')));
delete_option('audit_values_again'); add_option('audit_values_again', 'Again');
delete_post_meta($r35_post, 'audit_again'); add_post_meta($r35_post, 'audit_again', 'Field again');
delete_post_meta($r35_post, 'audit_undo'); add_post_meta($r35_post, 'audit_undo', 'Undo again');
$r35_count = qtrad_readable_values_count(true);
check('A value deleted and added again with the same text: "Delete originals" leaves its copy', array(0, 3), array($r35_count['other'], (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}qtrad_originals WHERE object_type IN ('option', 'postmeta')")));
$r35_steps[] = $r35_one('option', $r35_ids['option'], array('restore')); $r35_steps[] = $r35_one('postmeta', $r35_ids['postmeta'], array('restore')); $r35_steps[] = $r35_one('postmeta', $r35_ids['undo'], array('undo'));
wp_cache_flush();
check('  and its languages come back in the new row, by restoring and by undoing', array(array(array('', ''), array('', ''), array('', ''), array('done'), array('done'), array('')), T('Again', 'Nochmal', 'Otra vez'), T('Field again', 'Feld nochmal'), T('Undo again', 'Zurück nochmal'), 0), array($r35_steps, get_option('audit_values_again'), get_post_meta($r35_post, 'audit_again', true), get_post_meta($r35_post, 'audit_undo', true), (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}qtrad_originals WHERE object_type IN ('option', 'postmeta')")));
$wpdb->update($wpdb->options, array('option_value' => T('Again', 'Nochmal', 'Otra vez')), array('option_name' => 'audit_values_again')); wp_cache_flush();
$r35_ids['option'] = (int) $wpdb->get_var("SELECT option_id FROM {$wpdb->options} WHERE option_name = 'audit_values_again'");
$r35_one('option', $r35_ids['option'], array('save', 'write'));
delete_option('audit_values_again'); add_option('audit_values_again', 'Again, edited');
check('A value deleted and added again with another text: listed as deleted, the copy is kept until somebody deletes the originals', array(array('deleted'), 1), array($r35_one('option', $r35_ids['option'], array('restore')), (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}qtrad_originals WHERE object_type = 'option' AND object_id = {$r35_ids['option']}")));
$wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals WHERE object_type = 'option' AND object_id = {$r35_ids['option']}"); delete_option('audit_values_again');
// The attributes a product starts with are matched against those of its variations.
add_post_meta($r35_post, '_default_attributes', wp_slash(array('x' => T('Small', 'Klein'))));
check('The default attributes of a product stay as they are', 'raw', qtrad_readable_value('postmeta', qtrad_readable_value_stored(qtrad_readable_value_kind('postmeta'), meta_id('postmeta', 'post_id', $r35_post, '_default_attributes'))));
wp_delete_post($r35_post, true);
// The option with the hierarchy of a taxonomy keeps its row.
$r35_cat = wp_insert_term('audit values cat', 'category', array('slug' => 'audit-values-cat', 'description' => 'x'));
$wpdb->update($wpdb->terms, array('name' => T('Cat', 'Katze')), array('term_id' => $r35_cat['term_id'])); $wpdb->update($wpdb->term_taxonomy, array('description' => T('About', 'Über')), array('term_taxonomy_id' => $r35_cat['term_taxonomy_id'])); clean_term_cache($r35_cat['term_id'], 'category'); _get_term_hierarchy('category');
$r35_option = $wpdb->get_row("SELECT option_id, option_value FROM {$wpdb->options} WHERE option_name = 'category_children'", ARRAY_A);
$r35_steps = array($r35_one('term', (int) $r35_cat['term_id'], array('save', 'write')), $r35_one('taxonomy', (int) $r35_cat['term_taxonomy_id'], array('save', 'write')));
$r35_name = array(get_term((int) $r35_cat['term_id'], 'category')->name, get_term((int) $r35_cat['term_id'], 'category', OBJECT, 'raw')->description);
$r35_steps[] = $r35_one('term', (int) $r35_cat['term_id'], array('restore')); $r35_steps[] = $r35_one('taxonomy', (int) $r35_cat['term_taxonomy_id'], array('restore'));
check('A category made readable and restored: the caches follow, and the option with the hierarchy keeps its row', array(array(array('', ''), array('', ''), array('done'), array('done')), array('Cat', 'About'), true, T('Cat', 'Katze')), array($r35_steps, $r35_name, null !== $r35_option && $r35_option === $wpdb->get_row("SELECT option_id, option_value FROM {$wpdb->options} WHERE option_name = 'category_children'", ARRAY_A), value('term', (int) $r35_cat['term_id'])));
wp_delete_term((int) $r35_cat['term_id'], 'category');

// After review 37: what counts as a value the database has cut.
$r37_name = array('table' => $wpdb->terms, 'column' => 'name'); $r37_option = array('table' => $wpdb->options, 'column' => 'option_value');
check('Review 37: an emptied value and the beginning of a text are somebody\'s edits, a text that fills its column is cut', array(false, false, false, true, true, true, false), array(
    qtrad_readable_value_is_cut('', '[:de]Slogan[:]', $r37_option), qtrad_readable_value_is_cut('Tag', 'Tagline', $r37_option), qtrad_readable_value_is_cut('Tag', 'Tagline', $r37_name),
    qtrad_readable_value_is_cut(str_repeat('a', 200), str_repeat('a', 230), $r37_name), qtrad_readable_value_is_cut(str_repeat('a', 199) . '?', str_repeat('a', 199) . 'é' . str_repeat('b', 30), $r37_name),
    qtrad_readable_value_is_cut('Caf?', 'Café', $r37_name), qtrad_readable_value_is_cut('Tagline', 'Tagline', $r37_name)));
// After review 36 of the single values.
$r36_json = '{"sku":"007","zip":"01234","limit":null,"show":"1","title":"[:en]Hello[:de]Hallo[:]"}';
check('JSON: "007" made 7, null made 0 and "1" made true are edits', array('value' => '{"sku":"7","zip":"1234","limit":0,"show":true,"title":"[:en]Hello[:de]Hallo[:]"}', 'asked' => false), $merge($r36_json, '{"sku":"7","zip":"1234","limit":0,"show":true,"title":"Hello"}'));
check('JSON: the same content with its names in another order is no edit', array('value' => $r36_json, 'asked' => false), $merge($r36_json, '{"title":"Hello","sku":"007","zip":"01234","limit":null,"show":"1"}'));
check('JSON: a row of a list with "10" made "010"', array('value' => '[{"name":"a","qty":"010","text":"[:en]Hello[:de]Hallo[:]"}]', 'asked' => false), $merge('[{"name":"a","qty":"10","text":"[:en]Hello[:de]Hallo[:]"}]', '[{"name":"a","qty":"010","text":"Hello"}]'));
$r36_ids = array(12 => T('Sale', 'Angebot'), 15 => T('New', 'Neu'));
check('M18: numbers with gaps are IDs: one text edited and one item added', array('value' => serialize(array(12 => T('Sale now', 'Angebot'), 15 => T('New', 'Neu'), 20 => 'Extra')), 'asked' => false), $merge(serialize($r36_ids), serialize(array(12 => 'Sale now', 15 => 'New', 20 => 'Extra'))));
check('M18: IDs with the texts exchanged, or one under a new ID: each text keeps its own languages', array(array('value' => serialize(array(15 => T('Sale', 'Angebot'), 12 => T('New', 'Neu'))), 'asked' => false), array('value' => serialize(array(12 => T('New', 'Neu'), 20 => T('Sale', 'Angebot'))), 'asked' => false)), array($merge(serialize($r36_ids), serialize(array(15 => 'Sale', 12 => 'New'))), $merge(serialize($r36_ids), serialize(array(12 => 'New', 20 => 'Sale')))));
// Decided 2027-01-02: texts that changed places under the same keys. Nobody can tell an exchange from two renamings, so the original stays and somebody is asked.
$r38_one = array(1 => T('Sale', 'Angebot'), 2 => T('New', 'Neu'));
check('Review 38: the texts of two numbered items exchanged under the same numbers: asked, nothing merged', array('asked' => true), array_intersect_key($merge(serialize($r38_one), serialize(array(1 => 'New', 2 => 'Sale'))), array('asked' => true)));
check('  the same with IDs that have a gap, and with names as keys: asked', array(true, true), array($merge(serialize($r36_ids), serialize(array(12 => 'New', 15 => 'Sale')))['asked'], $merge(serialize(array('first' => T('Sale', 'Angebot'), 'second' => T('New', 'Neu'))), serialize(array('first' => 'New', 'second' => 'Sale')))['asked']));
check('  one text copied over another one under the same numbers: asked', true, $merge(serialize($r38_one), serialize(array(1 => 'New', 2 => 'New')))['asked']);
check('  a text edited where it stands under the same numbers: merged as before', array('value' => serialize(array(1 => T('Sale now', 'Angebot'), 2 => T('New', 'Neu'))), 'asked' => false), $merge(serialize($r38_one), serialize(array(1 => 'Sale now', 2 => 'New'))));
check('  in JSON too: asked', true, $merge(wp_json_encode(array('a' => T('Sale', 'Angebot'), 'b' => T('New', 'Neu'))), wp_json_encode(array('a' => 'New', 'b' => 'Sale')))['asked']);
// After review 39: texts exchanged between items, not only whole items; and what is no exchange is not asked about.
$r39_rows = array(12 => array('title' => T('Sale', 'Angebot'), 'price' => 5), 15 => array('title' => T('New', 'Neu'), 'price' => 7));
check('Review 39: the titles of two rows exchanged, the rows staying under their IDs: asked', true, $merge(serialize($r39_rows), serialize(array(12 => array('title' => 'New', 'price' => 5), 15 => array('title' => 'Sale', 'price' => 7))))['asked']);
check('  the same in a list of rows with an id, in widgets, and between a level and its child: asked', array(true, true, true), array(
    $merge(wp_json_encode(array(array('id' => 1, 'title' => T('Sale', 'Angebot')), array('id' => 2, 'title' => T('New', 'Neu')))), wp_json_encode(array(array('id' => 1, 'title' => 'New'), array('id' => 2, 'title' => 'Sale'))))['asked'],
    $merge(serialize(array(2 => array('title' => T('Sale', 'Angebot'), 'text' => 'a'), 3 => array('title' => T('New', 'Neu'), 'text' => 'b'), '_multiwidget' => 1)), serialize(array(2 => array('title' => 'New', 'text' => 'a'), 3 => array('title' => 'Sale', 'text' => 'b'), '_multiwidget' => 1)))['asked'],
    $merge(serialize(array('title' => T('Sale', 'Angebot'), 'child' => array('title' => T('New', 'Neu')))), serialize(array('title' => 'New', 'child' => array('title' => 'Sale'))))['asked']));
check('  a text with languages cleared beside an empty one, and a plain setting given the words of a text with languages: merged, nothing asked', array(array('value' => serialize(array('title' => '[:de]Angebot[:]', 'sub' => '')), 'asked' => false), array('value' => serialize(array('label' => T('Yes', 'Ja'), 'enabled' => 'Yes')), 'asked' => false)), array($merge(serialize(array('title' => T('Sale', 'Angebot'), 'sub' => '')), serialize(array('title' => '', 'sub' => ''))), $merge(serialize(array('label' => T('Yes', 'Ja'), 'enabled' => 'No')), serialize(array('label' => 'Yes', 'enabled' => 'Yes')))));
check('  a text with languages and a plain one exchanged, and a text whose key was removed typed under a new key: asked', array(true, true), array($merge(serialize(array(12 => T('Sale', 'Angebot'), 15 => 'Plain')), serialize(array(12 => 'Plain', 15 => 'Sale')))['asked'], $merge(serialize(array('a' => T('Sale', 'Angebot'), 'k' => 1)), serialize(array('b' => 'Sale', 'k' => 1)))['asked']));
check('  a widget copied under a new number, and a key with languages removed for good: merged, nothing asked', array(false, array('value' => serialize(array('k' => 1)), 'asked' => false)), array($merge(serialize(array(2 => array('title' => T('Sale', 'Angebot')), '_multiwidget' => 1)), serialize(array(2 => array('title' => 'Sale'), 3 => array('title' => 'Sale'), '_multiwidget' => 1)))['asked'], $merge(serialize(array('a' => T('Sale', 'Angebot'), 'k' => 1)), serialize(array('k' => 1)))));
// After review 40: data that stands in the value as text (JSON or serialized rows), and rows added to a large array.
$r40_rows = array(12 => wp_json_encode(array('title' => T('Sale', 'Angebot'), 'price' => 5)), 15 => wp_json_encode(array('title' => T('New', 'Neu'), 'price' => 7)));
check('Review 40: the titles exchanged between two rows that are JSON texts inside the value, and between serialized rows: asked', array(true, true), array(
    $merge(serialize($r40_rows), serialize(array(12 => wp_json_encode(array('title' => 'New', 'price' => 5)), 15 => wp_json_encode(array('title' => 'Sale', 'price' => 7)))))['asked'],
    $merge(serialize(array(12 => serialize(array('title' => T('Sale', 'Angebot'), 'price' => 5)), 15 => serialize(array('title' => T('New', 'Neu'), 'price' => 7)))), serialize(array(12 => serialize(array('title' => 'New', 'price' => 5)), 15 => serialize(array('title' => 'Sale', 'price' => 7)))))['asked']));
check('  a text outside exchanged with one inside a JSON text: asked; one title edited inside its JSON row: merged', array(true, array('value' => serialize(array(12 => wp_json_encode(array('title' => T('Sale now', 'Angebot'), 'price' => 5)), 15 => $r40_rows[15])), 'asked' => false)), array(
    $merge(serialize(array('title' => T('Sale', 'Angebot'), 'data' => wp_json_encode(array('heading' => T('New', 'Neu'))))), serialize(array('title' => 'New', 'data' => wp_json_encode(array('heading' => 'Sale')))))['asked'],
    $merge(serialize($r40_rows), serialize(array(12 => wp_json_encode(array('title' => 'Sale now', 'price' => 5)), 15 => wp_json_encode(array('title' => 'New', 'price' => 7)))))));
// After review 41: a text that went to another key while an encoded text with the same word was removed or edited.
check('Review 41: a title renamed to another key while a JSON text with the same word goes or changes: asked', array(true, true), array(
    $merge(wp_json_encode(array('a' => wp_json_encode(array(T('Hello', 'Hallo'))), 'b' => T('Hello', 'Hallo'))), wp_json_encode(array('c' => 'Hello')))['asked'],
    $merge(serialize(array('cache' => wp_json_encode(array('title' => 'Hello')), 'b' => T('Hello', 'Hallo'))), serialize(array('cache' => wp_json_encode(array('title' => 'Hi')), 'c' => 'Hello')))['asked']));
// After review 42: the text stands at a place where it did not stand before. That is what counts, not how often it is there.
$r42_in = wp_json_encode(array('r' => wp_json_encode(array('t' => T('Hello', 'Hallo'))), 'n' => 'Hello'));
check('Review 42: a title renamed inside a JSON text while the same word outside goes, or is edited: asked', array(true, true), array(
    $merge($r42_in, wp_json_encode(array('r' => wp_json_encode(array('h' => 'Hello')))))['asked'],
    $merge($r42_in, wp_json_encode(array('r' => wp_json_encode(array('h' => 'Hello')), 'n' => 'Hi')))['asked']));
check('  a text moved to another key while a plain copy of its word goes or is edited: asked', array(true, true), array(
    $merge(wp_json_encode(array('a' => 'Hello', 'b' => T('Hello', 'Hallo'))), wp_json_encode(array('c' => 'Hello')))['asked'],
    $merge(wp_json_encode(array('a' => 'Hello', 'b' => T('Hello', 'Hallo'))), wp_json_encode(array('a' => 'Hi', 'c' => 'Hello')))['asked']));
check('  a row with languages taken out of a list, its text now a field of another row: asked', true, $merge(serialize(array(array('id' => 1, 't' => 'House'), array('id' => 2, 't' => T('Hello', 'Hallo')))), serialize(array(array('id' => 1, 't' => 'House', 'title' => 'Hello'))))['asked']);
check('  a text edited or deleted inside a JSON text while the same word stays where it was outside: merged', array(false, false, true), array(
    $merge($r42_in, wp_json_encode(array('r' => wp_json_encode(array('t' => 'Hi')), 'n' => 'Hello')))['asked'],
    $merge($r42_in, wp_json_encode(array('r' => wp_json_encode(array('t' => '')), 'n' => 'Hello')))['asked'],
    false !== strpos($merge($r42_in, wp_json_encode(array('r' => wp_json_encode(array('t' => 'Hi')), 'n' => 'Hello')))['value'], 'Hallo')));
check('  a row with languages removed from a list for good, and a text edited beside a plain copy of its word: merged', array(false, false), array(
    $merge(serialize(array(array('id' => 1, 't' => 'House'), array('id' => 2, 't' => T('Hello', 'Hallo')))), serialize(array(array('id' => 1, 't' => 'House'))))['asked'],
    $merge(serialize(array('a' => 'Sale', 'b' => T('Sale', 'Angebot'))), serialize(array('a' => 'Sale', 'b' => 'Offer')))['asked']));
// After review 43: rows of a list are found by what they call themselves, so the place in the list is not enough.
check('Review 43: the ids of two rows exchanged where they stand, and a row renamed while a new row takes its name: asked', array(true, true), array(
    $merge(wp_json_encode(array(array('id' => 1, 'role' => T('Chef', 'Koch')), array('id' => 2))), wp_json_encode(array(array('id' => 2, 'role' => 'Chef'), array('id' => 1))))['asked'],
    $merge(serialize(array(array('slug' => 'anna', 'role' => T('Chef', 'Koch')))), serialize(array(array('slug' => 'bernd', 'role' => 'Chef'), array('slug' => 'anna', 'role' => 'Waitress'))))['asked']));
$r43_deep = T('Deep', 'Tief'); $r43_now = 'Deeper'; for ($i = 0; $i < 3000; $i++) { $r43_deep = array('k' => $r43_deep); $r43_now = array('k' => $r43_now); }
$r43_before = memory_get_peak_usage(); $r43_m = $merge(serialize($r43_deep), serialize($r43_now));
check('  a value three thousand levels deep with its text edited: merged, with less than 64 MB more memory', array(false, true), array($r43_m['asked'], memory_get_peak_usage() - $r43_before < 64 * 1048576));
$r41_flags = array(1 => T('New', 'Neu')); for ($i = 1; $i <= 20000; $i++) $r41_flags[$i * 3] = 1; $r41_now = array(1 => 'New') + $r41_flags; $r41_now[70000] = 1;
$r41_start = microtime(true); $r41_m = $merge(serialize($r41_flags), serialize($r41_now));
check('  twenty thousand equal items under IDs and one more added: merged, in less than five seconds', array(false, true, true), array($r41_m['asked'], false !== strpos($r41_m['value'], '[:en]New[:de]Neu[:]'), microtime(true) - $r41_start < 5));
$r39_big = array(); $r39_now = array(); for ($i = 1; $i <= 12000; $i++) { $r39_big[$i * 3] = array('title' => T("Row $i", "Zeile $i"), 'n' => $i); $r39_now[$i * 3] = array('title' => "Row $i", 'n' => $i); } $r39_now[300]['title'] = 'Row one hundred';
$r39_start = microtime(true); $r39_m = $merge(serialize($r39_big), serialize($r39_now));
check('  twelve thousand rows keyed by IDs with one text edited: merged, in less than five seconds', array(false, true, true), array($r39_m['asked'], false !== strpos($r39_m['value'], '[:en]Row one hundred[:de]Zeile 100[:]'), microtime(true) - $r39_start < 5));
$r40_more = $r39_now; $r40_more[90000] = array('title' => 'One more', 'n' => 0); $r40_less = $r39_now; unset($r40_less[600]);
$r39_start = microtime(true); $r40_a = $merge(serialize($r39_big), serialize($r40_more)); $r40_b = $merge(serialize($r39_big), serialize($r40_less));
check('  the same with a row added, and with a row removed: merged, each in less than five seconds', array(false, false, true, true, false, true), array($r40_a['asked'], $r40_b['asked'], false !== strpos($r40_a['value'], 'One more'), false !== strpos($r40_a['value'], '[:en]Row one hundred[:de]Zeile 100[:]'), false !== strpos($r40_b['value'], 'Zeile 200[:]'), microtime(true) - $r39_start < 10));
$r40_list = array_values($r39_big); $r40_now = array_values($r39_now); $r40_now[5]['n'] = 'six';
$r39_start = microtime(true); $r40_c = $merge(serialize($r40_list), serialize($r40_now));
check('  a list of twelve thousand rows with one field edited: an answer in less than five seconds', true, microtime(true) - $r39_start < 5);
// A large value whose merge once ended the request is not merged again: the original stays, and somebody is asked.
$r40_o = serialize($r39_big); $r40_e = serialize($r39_now); update_option('qtrad_readable_slow', array('v' . md5($r40_o . "\0" . $r40_e) => time()), false);
check('  a large value noted by a request that died in it: asked without another try, and the note is gone', array(array('value' => $r40_o, 'asked' => true), false), array($merge($r40_o, $r40_e), get_option('qtrad_readable_slow')));
// A save between the write and the look at what was written.
$r36_race = function($to) use ($wpdb, $field, &$r36_filter) { $seen = false; $r36_filter = function($query) use ($wpdb, $field, $to, &$seen, &$r36_filter) { if (0 === strpos($query, "UPDATE {$wpdb->postmeta} SET meta_value")) { $seen = true; } elseif ($seen && 0 === strpos($query, 'SELECT')) { remove_filter('query', $r36_filter); $wpdb->query($wpdb->prepare("UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_id = %d", $to, $field)); } return $query; }; add_filter('query', $r36_filter); };
$wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals");
$set('postmeta', $field, T('Field', 'Feld', 'Campo'));
$one('postmeta', $field);
$r36_race(T('Field 2', 'Feld 2'));
$state = qtrad_readable_value_write('postmeta', $field);
remove_filter('query', $r36_filter);
check('A value saved right after it was written: the save stays and is converted with its own original', array('', 'Field 2', T('Field 2', 'Feld 2')), array($state, value('postmeta', $field), copyrow('postmeta', $field)['original'] ?? null));
$set('postmeta', $field, 'Field 2 edited');
$r36_race('Saved by an editor at this moment');
$state = qtrad_readable_value_restore('postmeta', $field);
remove_filter('query', $r36_filter);
check('A value saved right after it was restored: the save stays and is merged', array(array('state' => 'done'), T('Saved by an editor at this moment', 'Feld 2'), null), array($state, value('postmeta', $field), copyrow('postmeta', $field)));
$set('postmeta', $field, T('Field', 'Feld', 'Campo'));
check('What the server makes of a text it cannot hold: its beginning, or question marks; anything else is an edit', array(true, true, false, false), array(qtrad_readable_value_is_cut('abc', 'abcdef'), qtrad_readable_value_is_cut('a?c', 'aäc'), qtrad_readable_value_is_cut('abd', 'abcdef'), qtrad_readable_value_is_cut('Saved', 'Short')));
// A name too long for its column, and the run stopped before it could look.
$r36_long = '[:en]' . str_repeat('a', 60) . '[:de]' . str_repeat('b', 60) . '[:es]' . str_repeat('c', 60) . '[:]';
$r36_term = wp_insert_term('audit values long two', 'post_tag', array('slug' => 'audit-values-long-two'));
$r36_term = (int) $r36_term['term_id'];
$wpdb->update($wpdb->terms, array('name' => $r36_long), array('term_id' => $r36_term));
$r35_one('term', $r36_term, array('save', 'write'));
$wpdb->update($wpdb->terms, array('name' => str_repeat('a', 60) . ' and ten more'), array('term_id' => $r36_term));
$r36_stop = function($query) use (&$r36_stop, &$r36_seen, $wpdb) { if (0 === strpos($query, "UPDATE {$wpdb->terms} SET name")) { $r36_seen = true; } elseif (!empty($r36_seen) && 0 === strpos($query, 'SELECT')) { remove_filter('query', $r36_stop); throw new Exception('stopped'); } return $query; };
add_filter('query', $r36_stop);
try { qtrad_readable_value_try_restore('term', $r36_term); $r36_state = 'not stopped'; } catch (Exception $stopped) { $r36_state = $stopped->getMessage(); }
remove_filter('query', $r36_stop);
$r36_cut = strlen((string) value('term', $r36_term));
check('A name too long, the run stopped before it could look: the next run puts the edited name back and keeps the copy', array('stopped', 200, array('large'), str_repeat('a', 60) . ' and ten more', $r36_long), array($r36_state, $r36_cut, $r35_one('term', $r36_term, array('restore')), value('term', $r36_term), copyrow('term', $r36_term)['original'] ?? null));
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}qtrad_originals WHERE object_type = 'term' AND object_id = %d", $r36_term));
wp_delete_term($r36_term, 'post_tag');
// The same key twice on one post.
$r36_post = (int) wp_insert_post(array('post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Audit values two'));
$r36_add = function($key, $value) use ($wpdb, $r36_post) { add_post_meta($r36_post, $key, wp_slash($value)); return (int) $wpdb->insert_id; };
$r36_a = $r36_add('audit_two', T('Fast', 'Schnell')); $r36_b = $r36_add('audit_two', T('Fast', 'Flink'));
$r35_one('postmeta', $r36_a, array('save', 'write')); $r35_one('postmeta', $r36_b, array('save', 'write'));
delete_post_meta($r36_post, 'audit_two'); add_post_meta($r36_post, 'audit_two', 'Fast'); add_post_meta($r36_post, 'audit_two', 'Fast');
$r36_count = qtrad_readable_values_count(true);
check('Two values with one name and one readable text, both deleted and added again: nobody can say which is which, and "Delete originals" leaves both copies', array(0, 2, array('deleted'), 2), array($r36_count['other'], $r36_count['waiting'], $r35_one('postmeta', $r36_a, array('restore')), (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}qtrad_originals WHERE object_type = 'postmeta' AND object_id IN (%d, %d)", $r36_a, $r36_b))));
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}qtrad_originals WHERE object_type = 'postmeta' AND object_id IN (%d, %d)", $r36_a, $r36_b));
$r36_a = $r36_add('audit_sibling', T('Quick', 'Rasch')); $r36_b = $r36_add('audit_sibling', 'Quick');
$r35_one('postmeta', $r36_a, array('save', 'write'));
$wpdb->delete($wpdb->postmeta, array('meta_id' => $r36_a));
check('A value deleted on purpose beside one with the same text that never had languages: that one stays as it is', array(array('deleted'), 'Quick'), array($r35_one('postmeta', $r36_a, array('restore')), value('postmeta', $r36_b)));
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}qtrad_originals WHERE object_type = 'postmeta' AND object_id = %d", $r36_a));
wp_delete_post($r36_post, true);

// What is not made readable is named.
$wpdb->query("CREATE TABLE {$wpdb->prefix}audit_other (id int NOT NULL AUTO_INCREMENT, title varchar(100) NOT NULL, body longtext NOT NULL, n int NOT NULL, PRIMARY KEY (id))");
$wpdb->query("INSERT INTO {$wpdb->prefix}audit_other (title, body, n) VALUES ('plain', 'plain', 1), ('" . T('Quiz', 'Test') . "', 'x', 2), ('y', '<!--:en-->a<!--:--><!--:de-->b<!--:-->', 3)");
$unchanged = array_column(qtrad_readable_unchanged(), 1, 0);
check('The report names the revisions and the tables of other plugins that keep their markers', array(true, 2, false), array(isset($unchanged['revisions']) && $unchanged['revisions'] >= 1, $unchanged[$wpdb->prefix . 'audit_other'] ?? null, isset($unchanged[$wpdb->posts]) || isset($unchanged[$wpdb->prefix . 'qtrad_originals'])));
$variation = (int) wp_insert_post(array('post_type' => 'product_variation', 'post_status' => 'publish', 'post_title' => 'Audit variation', 'post_parent' => $post));
add_post_meta($variation, 'attribute_x', wp_slash(T('Small', 'Klein')));
add_post_meta($post, 'attribute_audit_plain', wp_slash(T('Not of a variation', 'Nicht von einer Variante')));
$with = array_column(qtrad_readable_unchanged(), 1, 0);
check('The report counts the attributes of products that keep their markers: the product\'s own list and those of its variations', array(1, true), array(($with['product_attributes'] ?? 0) - ($unchanged['product_attributes'] ?? 0), ($unchanged['product_attributes'] ?? 0) >= 1 && false !== strpos(qtrad_readable_unchanged_words(array('product_attributes', 2)), '2 fields')));
wp_delete_post($variation, true); delete_post_meta($post, 'attribute_audit_plain');
$wpdb->query("DROP TABLE {$wpdb->prefix}audit_other");

/* Clean up. */
$wpdb->query("DROP TABLE {$wpdb->prefix}qtrad_originals");
clean_up();
$GLOBALS['qtrad_raw_options'] = true;
update_option('blogname', $oldname);
$GLOBALS['qtrad_raw_options'] = false;
foreach ($before as $name => $value) false === $value ? delete_option($name) : update_option($name, $value);

$failed = array_filter($results, function($r) { return !$r['pass']; });
echo json_encode(array('environment' => array('wordpress' => get_bloginfo('version'), 'php' => PHP_VERSION), 'passed' => count($results) - count($failed), 'total' => count($results), 'cases' => $results), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
exit($failed ? 1 : 0);
