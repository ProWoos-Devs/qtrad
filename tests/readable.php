<?php
/**
 * Readable content without qTrad: conversion, originals, interruptions, undo.
 * Run only against a disposable WordPress installation:
 * php tests/readable.php /path/to/disposable/wordpress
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
register_post_type('product', array('public' => true, 'supports' => array('title', 'editor', 'excerpt')));
add_shortcode('audit_form', function() { return '<form>form</form>'; });
add_filter('qtrad_readable_once_shortcodes', function($names) { return array_merge($names, array('audit_form')); });
add_shortcode('audit_year', function() { return '2026'; });

function row($content, $title = 'T', $excerpt = '', $type = 'post') {
    return array('post_type' => $type, 'post_title' => $title, 'post_content' => $content, 'post_excerpt' => $excerpt);
}
function convert(...$args) {
    $result = qtrad_readable_post(row(...$args));
    return array_map(function($field) { return $field['value']; }, $result['fields']) + array('skipped' => $result['skipped'], 'accordions' => $result['accordions'], 'disabled' => $result['disabled']);
}
function p($text) { return "<!-- wp:paragraph -->\n<p>$text</p>\n<!-- /wp:paragraph -->"; }
/** The text of one accordion. */
function accordion($content, $lang) {
    return preg_match('~<details class="[^"]*qtrad-lang-' . $lang . '(?: qtrad-short-\d+-\d+)?"[^>]*>(.*?)</details>~s', $content, $match) ? $match[1] : null;
}

// C1: marker formats, classic and block content.
$classic = "Hello\n\n<div class=\"qtrad-translations qtrad-main-en\">\n<h2>Other languages</h2>\n<details class=\"qtrad-translation qtrad-lang-de\" lang=\"de\" dir=\"ltr\"><summary>Deutsch</summary>\n\n<h3 class=\"qtrad-title\">Titel</h3>\n\nHallo\n\n</details>\n</div>";
$lock = '<!-- wp:html {"lock":{"move":true,"remove":true}} -->';
$blocks = p('Hello') . "\n\n<!-- wp:group {\"className\":\"qtrad-translations qtrad-main-en\"} -->\n<div class=\"wp-block-group qtrad-translations qtrad-main-en\"><!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Other languages</h2>\n<!-- /wp:heading -->\n\n"
    . "<!-- wp:details {\"className\":\"qtrad-translation qtrad-lang-de\"} -->\n<details class=\"wp-block-details qtrad-translation qtrad-lang-de\"><summary><bdo lang=\"de\" dir=\"ltr\">Deutsch</bdo></summary>$lock\n<div lang=\"de\" dir=\"ltr\">\n<!-- /wp:html -->\n\n"
    . "<!-- wp:heading {\"level\":3,\"className\":\"qtrad-title\"} -->\n<h3 class=\"wp-block-heading qtrad-title\">Titel</h3>\n<!-- /wp:heading -->\n\n" . p('Hallo') . "\n\n$lock\n</div>\n<!-- /wp:html --></details>\n<!-- /wp:details --></div>\n<!-- /wp:group -->";
foreach (array('bracket', 'comment', 'swirly') as $format) {
    $title = qtrad_join(array('en' => 'Title', 'de' => 'Titel'), $format);
    $excerpt = qtrad_join(array('en' => 'Short', 'de' => 'Kurz'), $format);
    $done = convert(qtrad_join(array('en' => 'Hello', 'de' => 'Hallo'), $format), $title, $excerpt);
    check("Classic text, $format markers", array('post_title' => 'Title', 'post_excerpt' => 'Short', 'post_content' => $classic, 'skipped' => array(), 'accordions' => array('de'), 'disabled' => array()), $done);
    $done = convert(qtrad_join(array('en' => p('Hello'), 'de' => p('Hallo')), $format), $title);
    check("Blocks, $format markers", $blocks, $done['post_content']);
}
$count = 0;
$walk = function($list) use (&$walk, &$count) { foreach ($list as $block) { if ($block['blockName']) $count++; $walk($block['innerBlocks']); } };
$walk(parse_blocks($blocks));
check('The accordion is read as nested blocks', array(8, 2), array($count, count(array_filter(parse_blocks($blocks), function($block) { return (bool) $block['blockName']; }))));
check('Text without markers stays', array('skipped' => array(), 'accordions' => array(), 'disabled' => array()), convert('Hello', 'Title'));

// C2: languages.
$done = convert('[:de]Hallo[:es]Hola[:]', '[:en]Title[:es]Título[:]');
check('Without the default language the first one with text is on top', array(true, null, true, 'Title'), array(strpos($done['post_content'], 'Hallo') === 0, accordion($done['post_content'], 'de'), strpos((string) accordion($done['post_content'], 'es'), 'Hola') !== false, $done['post_title']));
check('The language on top is recorded', array('en', 'de'), array_values(array_map(function($field) { return $field['language']; }, qtrad_readable_post(row('[:de]Hallo[:es]Hola[:]', '[:en]Title[:es]Título[:]'))['fields'])));
check('A translated title alone gets no accordion', array('post_title' => 'Title', 'skipped' => array(), 'accordions' => array(), 'disabled' => array()), convert('Hello', '[:en]Title[:de]Titel[:]'));
$done = convert('[:en]Hello[:de]Hallo[:fr]Bonjour[:]', '[:en]Title[:fr]Titre[:]');
check('A language that is not enabled is counted, not shown', array(array('fr'), array('de'), false), array($done['disabled'], $done['accordions'], strpos($done['post_content'], 'Bonjour')));
check('Languages without text leave none', array('', array()), array(convert('[:en][:de] [:]')['post_content'], convert('[:en][:de] [:]')['accordions']));
check('Other types keep the main language only', array('Hello', array()), array(convert('[:en]Hello[:de]Hallo[:]', 'T', '', 'wp_block')['post_content'], convert('[:en]Hello[:de]Hallo[:]', 'T', '', 'attachment')['accordions']));

// C3: shared parts.
$image = "<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"/a.jpg\" alt=\"\"/></figure>\n<!-- /wp:image -->";
$done = convert('[:en]' . p('Hello') . '[:de]' . p('Hallo') . "[:]\n\n$image\n\n[:en]" . p('Bye') . '[:de]' . p('Ade') . '[:]')['post_content'];
check('A shared image block appears once', array(1, true, true), array(substr_count($done, '/a.jpg'), strpos($done, '/a.jpg') < strpos($done, 'Bye'), strpos(accordion($done, 'de'), 'Hallo') < strpos(accordion($done, 'de'), 'Ade')));
$done = convert("[:en]Hello[:de]Hallo[:]\n\n<img src=\"/a.jpg\" alt=\"\">\n\n[:en]Bye[:de]Ade[:]")['post_content'];
check('So does one in classic text', array(1, 0), array(substr_count($done, '/a.jpg'), strpos($done, "Hello\n\n<img")));
check('A sentence around a translated word is complete in each language', array('Costs ten EUR.', 'Costs zehn EUR.'), (function($done) { return array(strtok($done, "\n"), trim(substr(accordion($done, 'de'), strpos(accordion($done, 'de'), '</summary>') + 10))); })(convert('Costs [:en]ten[:de]zehn[:] EUR.')['post_content']));
$done = convert("<!-- wp:paragraph -->\n<p>[:en]Hello[:de]Hallo[:]</p>\n<!-- /wp:paragraph -->")['post_content'];
check('Markers inside a block give a whole block', array(0, true), array(strpos($done, p('Hello')), strpos(accordion($done, 'de'), p('Hallo')) !== false));
$done = convert('<a href="[:en]/en/[:de]/de/[:]">Link</a>')['post_content'];
check('Markers inside an attribute give a whole element', array(0, true), array(strpos($done, '<a href="/en/">Link</a>'), strpos(accordion($done, 'de'), '<a href="/de/">Link</a>') !== false));

// C4: what runs code is there once.
$form = "<!-- wp:shortcode -->\n[audit_form id=\"1\"]\n<!-- /wp:shortcode -->";
$done = convert('[:en]' . p('Hello') . "\n\n$form" . '[:de]' . p('Hallo') . "\n\n$form" . '[:es]' . p('Hola') . "\n\n$form" . '[:]')['post_content'];
check('The same shortcode block in three languages is there once', 1, substr_count($done, '[audit_form'));
$done = convert("[:en]Hello\n\n[audit_form id=\"1\"]\n\nBye[:de]Hallo\n[audit_form id=\"1\"]\nAde[:]")['post_content'];
check('So is one on a line of its own in classic text', array(1, true), array(substr_count($done, '[audit_form'), strpos(accordion($done, 'de'), "Hallo\nAde") !== false));
$done = convert('[:en]In [audit_year] we[:de]Im Jahr [audit_year] wir[:]')['post_content'];
check('A shortcode inside a sentence stays', 2, substr_count($done, '[audit_year]'));
$group = function($text) use ($form) { return "<!-- wp:group -->\n<div class=\"wp-block-group\">" . p($text) . "\n\n$form\n\n<!-- wp:latest-posts /--></div>\n<!-- /wp:group -->"; };
$done = convert('[:en]' . $group('Hello') . '[:de]' . $group('Hallo') . '[:]')['post_content'];
check('Nor does one inside another block repeat', array(1, 1, true), array(substr_count($done, '[audit_form'), substr_count($done, 'wp:latest-posts'), strpos(accordion($done, 'de'), "<div class=\"wp-block-group\">" . p('Hallo') . '</div>') !== false));
// Only known elements are left out: what is the same in two languages is text like any other.
$same = function($text, $en = 'Hello', $de = 'Hallo') { $done = convert('[:en]' . p($en) . "\n\n$text" . '[:de]' . p($de) . "\n\n$text" . '[:]')['post_content']; return array(substr_count($done, $text), strpos((string) accordion($done, 'de'), $text) !== false); };
$heading = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">FAQ</h2>\n<!-- /wp:heading -->";
$code = "<!-- wp:code -->\n<pre class=\"wp-block-code\"><code>npm  install\n\n\tqtrad</code></pre>\n<!-- /wp:code -->";
foreach (array('heading' => $heading, 'code sample' => $code, 'paragraph' => p('ProWoos'), 'image' => $image, 'unknown block' => '<!-- wp:audit/unknown {"id":5} /-->', 'unknown shortcode' => "<!-- wp:shortcode -->\n[audit_year]\n<!-- /wp:shortcode -->", 'synced pattern' => '<!-- wp:block {"ref":5} /-->') as $label => $text) {
    check("The same $label is in both languages", array(2, true), $same($text));
}
$gallery = "<!-- wp:gallery {\"linkTo\":\"none\"} -->\n<figure class=\"wp-block-gallery\">$image</figure>\n<!-- /wp:gallery -->";
$search = '<!-- wp:search {"label":"Search"} /-->';
foreach (array('gallery' => $gallery, 'search form' => $search, 'contact form' => '<!-- wp:contact-form-7/contact-form-selector {"id":3} --><div>[contact-form-7 id="3"]</div><!-- /wp:contact-form-7/contact-form-selector -->', 'gallery shortcode' => "<!-- wp:shortcode -->\n[gallery ids=\"1,2\"]\n<!-- /wp:shortcode -->") as $label => $text) {
    check("The same $label is there once", array(1, false), $same($text));
}
check('A form that differs is in both languages', 2, substr_count(convert('[:en]' . p('a') . str_replace('Search', 'Find', $search) . '[:de]' . p('b') . $search . '[:]')['post_content'], 'wp:search'));
$nest = function($text) use ($heading, $code, $gallery, $search) { return "<!-- wp:columns -->\n<div class=\"wp-block-columns\"><!-- wp:column -->\n<div class=\"wp-block-column\">$heading\n\n" . p($text) . "\n\n$code\n\n<!-- wp:audit/unknown /-->\n\n$gallery\n\n$search</div>\n<!-- /wp:column --></div>\n<!-- /wp:columns -->"; };
$inside = accordion(convert('[:en]' . $nest('Hello') . '[:de]' . $nest('Hallo') . '[:]')['post_content'], 'de');
check('Nested: text and unknown blocks stay, known elements go', array(true, true, true, true, false, false), array_map(function($text) use ($inside) { return strpos($inside, $text) !== false; }, array($heading, $code, p('Hallo'), 'wp:audit/unknown', 'wp:gallery', 'wp:search')));
$done = convert('[:en]' . $nest('Same') . '[:de]' . $nest('Same') . '[:]');
check('A nested block that is the same as a whole is shown too', array(array('de'), true), array($done['accordions'], strpos(accordion($done['post_content'], 'de'), p('Same')) !== false));
$done = convert('[:en]' . "$heading\n\n" . p('ProWoos') . '[:de]' . "$heading\n\n" . p('ProWoos') . '[:]');
check('A translation that is the same throughout is shown', array(array('de'), 2, 2), array($done['accordions'], substr_count($done['post_content'], 'FAQ'), substr_count($done['post_content'], 'ProWoos')));
check('So is one in classic text', array(array('de'), 2), (function($done) { return array($done['accordions'], substr_count($done['post_content'], '<pre>npm  install</pre>')); })(convert("[:en]<h2>FAQ</h2>\n<pre>npm  install</pre>[:de]<h2>FAQ</h2>\n<pre>npm  install</pre>[:]")));
$only = "<!-- wp:group -->\n<div class=\"wp-block-group\">$search</div>\n<!-- /wp:group -->";
check('A translation that is only the same form has no accordion', array(), convert('[:en]' . p('Hello') . $only . '[:de]' . $only . '[:]')['accordions']);
check('A shortcode in a title does not run', true, strpos(convert('[:en]a[:de]b[:]', '[:en]T[:de]Neu [audit_form][:]')['post_content'], 'Neu [[audit_form]]') !== false);
check('And prints as written', true, strpos(apply_filters('the_content', convert('[:en]a[:de]b[:]', '[:en]T[:de]Neu [audit_form][:]')['post_content']), 'Neu [audit_form]</h3>') !== false);
check('Titles become valid headings', true, strpos(convert('[:en]a[:de]b[:]', '[:en]T[:de]A & B < C <em>D[:]')['post_content'], '>A &amp; B &lt; C <em>D</em></h3>') !== false);

// C5: breaks.
$more = "<!-- wp:more -->\n<!--more-->\n<!-- /wp:more -->"; $page = "<!-- wp:nextpage -->\n<!--nextpage-->\n<!-- /wp:nextpage -->";
$done = convert('[:en]' . p('A') . "\n\n$more\n\n" . p('B') . '[:de]' . p('X') . "\n\n$more\n\n" . p('Y') . "\n\n$page\n\n" . p('Z') . '[:]')['post_content'];
check('No break in an accordion of blocks', array(1, 0, true), array(substr_count($done, '<!--more-->'), substr_count($done, 'nextpage'), strpos($done, '<!--more-->') < strpos($done, 'qtrad-translations')));
$done = convert("[:en]A[:de]X[:]<!--more-->[:en]B[:de]Y<!--nextpage-->Z<!--more Weiter-->[:]")['post_content'];
check('Nor in classic text', array(1, 0, 0), array(substr_count($done, '<!--more-->'), substr_count($done, 'nextpage'), substr_count($done, 'Weiter')));

// C6: classic text and blocks together.
$done = convert("[:en]One\n\nTwo[:de]" . p('Hallo') . '[:]')['post_content'];
check('Classic text above block accordions keeps its paragraphs', 0, strpos($done, "<p>One</p>\n<p>Two</p>\n\n<!-- wp:group"));
$done = convert('[:en]' . p('Hello') . "[:de]Eins\n\nZwei[:]")['post_content'];
check('Classic text in a block accordion is a Custom HTML block', true, strpos($done, "<!-- wp:html -->\n<p>Eins</p>\n<p>Zwei</p>\n<!-- /wp:html -->") !== false);

// C7: what cannot be done safely stays.
$skipped = function($content, $title = 'T') { $done = convert($content, $title); return array($done['skipped'], isset($done['post_content']) ? $done['post_content'] : null, $done['accordions']); };
foreach (array('element not closed' => '[:en]Hello[:de]<div>Hallo[:]', 'element closed twice' => '[:en]Hello[:de]Hallo</div>[:]', 'main text not closed' => '[:en]<table><tr><td>Hello[:de]Hallo[:]', 'block not closed' => '[:en]' . p('Hello') . '[:de]<!-- wp:group --><div>Hallo</div>[:]', 'comment not closed' => '[:en]Hello[:de]Hallo <!-- x[:]') as $label => $content) {
    check("Unchanged: $label", array(array('post_content' => 'markup'), null, array()), $skipped($content));
}
check('Unchanged: data', array(array('post_content' => 'structured'), null, array()), $skipped('{"a":"[:en]Hello[:de]Hallo[:]"}'));
check('Unchanged: serialized data', array(array('post_content' => 'structured'), null, array()), $skipped(serialize(array('[:en]Hello[:de]Hallo[:]'))));
check('Unchanged: not UTF-8', array(array('post_title' => 'encoding'), null, array()), $skipped('Hello', "[:en]Caf\xe9[:de]Kaffee[:]"));
check('Unchanged: a new marker would appear', array(array('post_content' => 'markers'), null, array()), $skipped('[:[:en]en]x[:de]de]y[:]'));
$script = '<script>if (a < b && c > d) { x("</div>"); }</script>';
check('Script code does not count as elements', array(array(), array('de')), (function($done) { return array($done['skipped'], $done['accordions']); })(convert("[:en]Hello[:de]Hallo $script" . '[:]')));
check('Open paragraphs and list items are fine', array('de'), convert('[:en]<p>Hello[:de]<p>Hallo<ul><li>a<li>b</ul>[:]')['accordions']);

// Products.
$done = convert('[:en]Long[:de]Lang[:]', 'T', '[:en]Short[:de]Kurz[:]', 'product');
check('Short description of a product in its accordion', array('Short', true), array($done['post_excerpt'], preg_match('/Kurz\s+Lang/', accordion($done['post_content'], 'de')) === 1));
$done = convert('Long', 'T', '[:en]Short[:de]Kurz[:]', 'product');
$other = convert('[:de]Lang[:es]Largo[:]', '[:en]Title[:de]Titel[:]', '[:en]Short[:de]Kurz[:]', 'product');
check('Each text can have another language on top', array(true, true), array(strpos($other['post_content'], '"qtrad-translations qtrad-main-de qtrad-title-en qtrad-excerpt-en"') !== false, strpos($other['post_content'], 'qtrad-lang-de qtrad-short-1-1"') !== false));
check('Also when the description itself is not translated', array(0, array('de')), array(strpos($done['post_content'], "Long\n\n<div"), $done['accordions']));

// How WordPress prints it.
$html = apply_filters('the_content', $classic);
check('Classic accordion on the page', array(1, 1, 1, false), array(substr_count($html, '<details'), substr_count($html, '<p>Hallo</p>'), substr_count($html, '<p>Hello</p>'), strpos($html, '<p></p>')));
$html = apply_filters('the_content', $blocks);
check('Block accordion on the page', array(1, 1, false), array(preg_match('~<details[^>]*>\s*<summary><bdo lang="de" dir="ltr">Deutsch</bdo></summary>\s*<div lang="de" dir="ltr">.*Hallo.*</div>\s*</details>~s', $html), substr_count($html, 'Hallo'), strpos($html, 'wp:')));

// Chunks joined are the text again.
$samples = array($classic, $blocks, "a\r\n\r\nb\n[audit_form]\nc <hr/> d<div>x\n\ny</div>\n\n\n", '<!-- wp:a {"x":"}"} /-->text<!-- wp:b/c --><p>q</p><!-- /wp:b/c -->', '');
check('Cutting a text loses nothing', $samples, array_map(function($text) { return implode('', array_column(qtrad_readable_chunks($text), 'text')); }, $samples));

// The map: every copied part is the same bytes in both places.
$maps = array();
foreach (array('Costs [:en]ten[:de]zehn <!--more-->mehr[:] EUR.', '[:en]' . $nest('Hello') . "[:de]  \n" . $nest('Hallo') . "\n\n" . p('Ende') . '[:]', "[:en]Hello\n\n[gallery]\n\nBye[:de]\nHallo\n\n[gallery]\n\nAde  [:]", '[:en]' . p('a') . "[:de]Eins\n\nZwei" . p('b') . 'Drei[:]') as $text) {
    $fields = array('post_title' => qtrad_readable_field('[:en]a[:de]b[:]'), 'post_excerpt' => qtrad_readable_field('[:en]Short[:de]Kurz[:]'), 'post_content' => qtrad_readable_field($text));
    $done = qtrad_readable_content($fields, true, '');
    $de = $fields['post_content']['texts']['de']['text'];
    $bad = 0; $copied = '';
    foreach ($done['map']['sections']['de']['parts'] as $part) {
        $value = substr($done['value'], $part[0], $part[1] - $part[0]);
        $bad += $part[4] ? (int) ($value !== substr($de, $part[2], $part[3] - $part[2])) : (int) (strpos($value, '<!-- wp:html -->') !== 0);
    }
    $intro = $done['map']['sections']['de']['intro'];
    $maps[] = array($bad, strpos(substr($done['value'], $intro[0], $intro[1] - $intro[0]), 'Kurz') !== false, count($done['map']['sections']['de']['left']));
}
check('The map leads from each part to its original', array(array(0, true, 1), array(0, true, 2), array(0, true, 1), array(0, true, 0)), $maps);

// The store. Only the fixtures of this suite may have markers.
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}qtrad_originals");
check('The table is created', array(true, true), array(qtrad_originals_create_table(), qtrad_originals_create_table()));
check('And stays when the plugin is deleted', false, strpos(preg_replace('~/\*.*?\*/~s', '', file_get_contents(QTRAD_DIR . 'uninstall.php')), 'originals'));
$first = (int) $wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->posts}");
$fixtures = array(
    row('[:en]Hello 😀 \\ \' " % %s[:de]Hallo ÄÖÜß[:]', '[:en]One[:de]Eins[:]', '[:en]S[:de]K[:]'),
    row('[:en]' . p('Hello') . '[:de]' . p('Hallo') . "[:]  \n", 'Plain'),
    row('[:en]Hello[:de]<div>open[:]', '[:en]Broken[:de]Kaputt[:]'),
    row('Nothing', 'to do'),
    row('<!--:en-->Book<!--:--><!--:de-->Buch<!--:-->', '', '', 'page'),
);
$ids = array();
foreach ($fixtures as $fixture) {
    $wpdb->insert($wpdb->posts, $fixture + array('post_status' => 'publish', 'post_author' => 1, 'post_date' => '2020-01-01 00:00:00', 'post_date_gmt' => '2020-01-01 00:00:00', 'post_modified' => '2020-01-02 00:00:00', 'post_modified_gmt' => '2020-01-02 00:00:00', 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => ''));
    $ids[] = (int) $wpdb->insert_id;
}
function dump() { global $wpdb, $ids; return $wpdb->get_results("SELECT * FROM {$wpdb->posts} WHERE ID IN (" . implode(',', $ids) . ') ORDER BY ID', ARRAY_A); }
function originals() { global $wpdb; return $wpdb->get_results("SELECT object_id, field, language, original, written, state FROM {$wpdb->prefix}qtrad_originals ORDER BY object_id, field", ARRAY_A); }
function reset_posts() { global $wpdb, $original; $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); foreach ($original as $post) $wpdb->replace($wpdb->posts, $post); }
$original = dump();
$hooks = array();
foreach (array('save_post', 'pre_post_update', 'post_updated', 'transition_post_status', 'wp_insert_post') as $hook) add_action($hook, function() use (&$hooks, $hook) { $hooks[] = $hook; });

$report = qtrad_readable_preview($first, 50);
check('Preview', array('next' => 0, 'posts' => 4, 'fields' => 6, 'accordions' => array('de' => 3), 'disabled' => array(), 'skipped' => array(array($ids[2], 'post_content', 'markup'))), $report);
$pages = 0; $sum = 0; $next = $first;
do { $part = qtrad_readable_preview($next, 1); $next = $part['next']; $sum += $part['posts']; } while ($next && ++$pages < 20);
check('Preview in batches of one', 4, $sum);
check('The preview changes nothing', array($original, array()), array(dump(), originals()));

$saved = qtrad_readable_save($first, 50);
check('Saving the originals changes no post', array(4, $original, 6), array($saved['saved'], dump(), count(originals())));
$written = qtrad_readable_write(0, 50);
$converted = dump();
$kept = originals();
check('Every post is written', array(array('next' => 0, 'written' => 4, 'skipped' => array()), array('written')), array($written, array_values(array_unique(array_column($kept, 'state')))));
check('Only the three texts change, not the modified date', array(), array_values(array_unique(array_merge(...array_map(function($old, $new) { return array_diff(array_keys(array_diff_assoc($new, $old)), array('post_title', 'post_content', 'post_excerpt')); }, $original, $converted)))));
check('No save hooks, no mail', array(array(), 0), array($hooks, $GLOBALS['mails'] ?? 0));
check('Markers are left only in the field that was skipped', array($ids[2]), array_map('intval', array_column(array_filter($converted, function($post) { return qtrad_has_lang_tags($post['post_title'] . $post['post_content'] . $post['post_excerpt']); }), 'ID')));
qtrad_readable_save($first, 50); qtrad_readable_write(0, 50);
check('A second run changes nothing', array($converted, $kept), array(dump(), originals()));
$undone = qtrad_readable_undo(0, 50);
check('Undo restores every byte and removes the copies', array(4, $original, array()), array($undone['written'], dump(), originals()));

// An older original is never replaced.
qtrad_readable_save($first, 50); qtrad_readable_write(0, 50);
$wpdb->update($wpdb->posts, array('post_title' => '[:en]Old revision[:de]Alt[:]'), array('ID' => $ids[0]));
$again = qtrad_readable_save($first, 50);
check('Markers that came back do not replace the original', array(true, $kept), array(in_array(array($ids[0], '', 'pending'), $again['skipped'], true), originals()));
$undone = qtrad_readable_undo(0, 50);
check('Undo leaves an edited post and its original alone', array(array(array($ids[0], '', 'edited')), '[:en]Old revision[:de]Alt[:]', 3), array($undone['skipped'], dump()[0]['post_title'], count(originals())));
reset_posts();

// Damaged copies.
foreach (array('one byte changed' => "original = CONCAT('x', SUBSTRING(original, 2))", 'cut off' => 'original = LEFT(original, 5)', 'readable version changed' => "written = CONCAT(written, ' ')", 'checksum missing' => "original_hash = ''", 'language changed' => "language = 'de'", 'state changed' => "state = IF(state = 'saved', 'writing', 'saved')") as $label => $damage) {
    qtrad_readable_save($first, 50);
    $wpdb->query("UPDATE {$wpdb->prefix}qtrad_originals SET $damage WHERE object_id = {$ids[0]} AND field = 'post_content'");
    $report = qtrad_readable_write(0, 50);
    check("Damaged before writing, $label: the post stays", array(array(array($ids[0], '', 'damaged')), $original[0]), array($report['skipped'], dump()[0]));
    reset_posts(); qtrad_readable_save($first, 50); qtrad_readable_write(0, 50);
    $wpdb->query("UPDATE {$wpdb->prefix}qtrad_originals SET $damage WHERE object_id = {$ids[0]} AND field = 'post_content'");
    $report = qtrad_readable_undo(0, 50);
    check("Damaged before undo, $label: not written back, not deleted, the rest is", array(array(array($ids[0], '', 'damaged')), $converted[0], array_slice($original, 1), 3), array($report['skipped'], dump()[0], array_slice(dump(), 1), count(originals())));
    reset_posts();
}

// Edited between the two passes, and at the very moment of writing.
qtrad_readable_save($first, 50);
$wpdb->update($wpdb->posts, array('post_title' => '[:en]Newer[:de]Neuer[:]'), array('ID' => $ids[0]));
qtrad_readable_write(0, 50);
check('An edit between saving and writing is kept', array('Newer', '[:en]Newer[:de]Neuer[:]', true), array(dump()[0]['post_title'], array_column(array_filter(originals(), function($row) use ($ids) { return (int) $row['object_id'] === $ids[0] && $row['field'] === 'post_title'; }), 'original')[0], strpos(dump()[0]['post_content'], 'Neuer</h3>') !== false));
reset_posts(); qtrad_readable_save($first, 50);
$race = function($query) use (&$race, $wpdb, $ids) {
    if (strpos($query, "UPDATE {$wpdb->posts} SET") === 0 && strpos($query, "ID = {$ids[0]} ") !== false) {
        remove_filter('query', $race);
        $wpdb->query("UPDATE {$wpdb->posts} SET post_content = '[:en]Faster[:de]Schneller[:]' WHERE ID = {$ids[0]}");
    }
    return $query;
};
add_filter('query', $race);
$report = qtrad_readable_write(0, 50);
check('An edit at the moment of writing wins', array(4, true, '[:en]Faster[:de]Schneller[:]'), array($report['written'], strpos(dump()[0]['post_content'], 'Faster') === 0, array_column(array_filter(originals(), function($row) use ($ids) { return (int) $row['object_id'] === $ids[0] && $row['field'] === 'post_content'; }), 'original')[0]));
reset_posts();

// Interrupted before and after every single write.
class Interrupted extends Exception {}
function interrupt($at, $after, $run) {
    global $wpdb;
    $count = 0; $stop = false;
    $filter = function($query) use (&$count, &$stop, $at, $after) {
        if ($stop) throw new Interrupted();
        if (preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)/i', $query) && strpos($query, 'options') === false && ++$count === $at) {
            if (!$after) throw new Interrupted();
            $stop = true;
        }
        return $query;
    };
    add_filter('query', $filter);
    try { $run(); $finished = true; } catch (Interrupted $e) { $finished = false; }
    remove_filter('query', $filter);
    return $finished && !$stop;
}
$run = function() use ($first) { qtrad_readable_save($first, 50); qtrad_readable_write(0, 50); };
foreach (array('before' => false, 'after' => true) as $label => $after) {
    $resumed = $undone = $lost = array();
    for ($at = 1; $at < 200; $at++) {
        reset_posts();
        if (interrupt($at, $after, $run)) break;
        foreach (dump() as $i => $post) if ($post !== $original[$i] && $post !== $converted[$i]) $lost[] = $at;
        $run();
        if (dump() !== $converted || originals() !== $kept) $resumed[] = $at;
        reset_posts(); interrupt($at, $after, $run);
        qtrad_readable_undo(0, 50);
        if (dump() !== $original || originals()) $undone[] = $at;
    }
    check("Stopped $label each write: no post is half converted, going on and undo both work", array(true, array(), array(), array()), array($at > 15 && $at < 200, $lost, $resumed, $undone));
}
reset_posts(); qtrad_readable_save($first, 50); qtrad_readable_write(0, 50);
$undo = function() { qtrad_readable_undo(0, 50); };
$bad = array();
for ($at = 1; $at < 100; $at++) {
    foreach (array(false, true) as $after) {
        reset_posts(); $run();
        $done = interrupt($at, $after, $undo);
        qtrad_readable_undo(0, 50);
        if (dump() !== $original || originals()) $bad[] = $at;
    }
    if ($done) break;
}
check('An interrupted undo can be repeated', array(true, array()), array($at > 5 && $at < 100, $bad));

// Edited after an interruption: whether it had been written is not known.
reset_posts(); qtrad_readable_save($first, 50);
qtrad_originals_set_state(qtrad_originals_claim('post', $ids[0]), 'writing');
$wpdb->update($wpdb->posts, array('post_title' => 'Edited'), array('ID' => $ids[0]));
$report = qtrad_readable_write(0, 50);
check('Edited after an interruption: listed, original kept', array(array(array($ids[0], '', 'edited')), 'Edited', $original[0]['post_title']), array($report['skipped'], dump()[0]['post_title'], array_column(originals(), 'original', 'field') ? $wpdb->get_var("SELECT original FROM {$wpdb->prefix}qtrad_originals WHERE object_id = {$ids[0]} AND field = 'post_title'") : null));

// A database error stops the run and says so.
reset_posts(); qtrad_readable_save($first, 50);
$fail = function($query) use ($wpdb) { return strpos($query, "UPDATE {$wpdb->posts} SET") === 0 ? 'UPDATE no_such_table SET a = 1' : $query; };
add_filter('query', $fail); $wpdb->suppress_errors(true);
$report = qtrad_readable_write(0, 50);
remove_filter('query', $fail); $wpdb->suppress_errors(false);
$stopped = dump();
$run();
check('A database error: every post is listed and stays, a later run goes on', array(array('database'), $original, $converted), array(array_values(array_unique(array_column($report['skipped'], 2))), $stopped, dump()));

$wpdb->query("DROP TABLE {$wpdb->prefix}qtrad_originals");
$wpdb->query("DELETE FROM {$wpdb->posts} WHERE ID IN (" . implode(',', $ids) . ')');
foreach ($before as $name => $value) false === $value ? delete_option($name) : update_option($name, $value);

$failed = array_filter($results, function($r) { return !$r['pass']; });
echo json_encode(array('environment' => array('wordpress' => get_bloginfo('version'), 'php' => PHP_VERSION), 'passed' => count($results) - count($failed), 'total' => count($results), 'cases' => $results), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n";
exit($failed ? 1 : 0);
