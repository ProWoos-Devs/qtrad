<?php
/**
 * Readable content without qTrad: the way back, with edits made in between.
 * Run only against a disposable WordPress installation:
 * php tests/readable-restore.php /path/to/disposable/wordpress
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
add_filter('pre_wp_mail', '__return_true');
global $wpdb;
$results = array();
function check($name, $expected, $actual) {
    // The order of the languages does not matter.
    $sort = function($value) use (&$sort) { if (is_array($value)) { $value = array_map($sort, $value); if (is_string(key($value))) ksort($value); } return $value; };
    $expected = $sort($expected); $actual = $sort($actual);
    $GLOBALS['results'][] = array('case' => $name, 'pass' => $expected === $actual, 'expected' => $expected, 'actual' => $actual);
}
$options = array('qtrad_settings' => array('write_format' => 'bracket'), 'qtranslate_enabled_languages' => array('en', 'de', 'es'), 'qtranslate_default_language' => 'en', 'qtranslate_language_names' => array(), 'qtranslate_locales' => array(), 'qtranslate_term_name' => array());
$before = array();
foreach ($options as $name => $value) { $before[$name] = get_option($name); update_option($name, $value); }
qtrad_reset_config();
register_post_type('product', array('public' => true, 'supports' => array('title', 'editor', 'excerpt')));

function p($text) { return "<!-- wp:paragraph -->\n<p>$text</p>\n<!-- /wp:paragraph -->"; }
function h($text) { return "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">$text</h2>\n<!-- /wp:heading -->"; }
function row($content, $title = 'T', $excerpt = '', $type = 'post') {
    return array('post_type' => $type, 'post_title' => $title, 'post_content' => $content, 'post_excerpt' => $excerpt);
}
/** The copies of a post as the table holds them. */
function copies($post) {
    $GLOBALS['t_post'] = $post;
    $result = qtrad_readable_post($post);
    $rows = array();
    foreach ($result['fields'] as $field => $new) {
        $rows[$field] = array('original' => $post[$field], 'written' => $new['value'], 'language' => $new['language'], 'map' => ('post_content' === $field ? $result['map'] + (isset($result['fields']['post_excerpt']) ? array() : array('plain_short' => md5($post['post_excerpt']))) : array()) + array('home' => get_option('home'), 'siteurl' => get_option('siteurl')));
    }
    return $rows;
}
/** Convert, edit, merge. $edit gets the readable texts by reference. $choose answers questions: reason => answer. */
function trip($post, $edit, $choose = array()) {
    $rows = copies($post);
    $now = array_map(function($row) { return $row['written']; }, $rows);
    if (is_array($edit)) { foreach ($edit as $from => $to) { $count = 0; $now['post_content'] = str_replace($from, $to, $now['post_content'], $count); if (!$count) throw new Exception("Not in the text: $from\n" . $now['post_content']); } }
    else $edit($now);
    $merged = qtrad_readable_merge($rows, $now);
    if ($choose) {
        $answers = array();
        foreach ($merged['questions'] as $question) if (isset($choose[$question['reason']])) $answers[$question['key']] = $choose[$question['reason']];
        $merged = qtrad_readable_merge($rows, $now, $answers);
    }
    return $merged;
}
/** Each language's text of a field, and the open questions. */
function texts($merged, $field = 'post_content') {
    $texts = array_map(function($text) { return preg_replace('/\n{3,}/', "\n\n", $text); }, array_intersect_key(qtrad_split($merged['fields'][$field], array('en', 'de', 'es')), array_filter(qtrad_readable_languages($merged['fields'][$field]))));
    ksort($texts);
    foreach ($merged['questions'] as $question) if ('' === $question['answer']) $texts['?'][] = trim($question['reason'] . ' ' . $question['language']);
    return $texts;
}
/**
 * The rule of 1.15.0 for text that seems to have gone from one language to another, or between text and short
 * description: these texts stay as they were, one entry shows both versions, its only answer closes it, and there
 * is no other question about them. True, or what is wrong.
 */
function policy($merged) {
    $post = $GLOBALS['t_post'];
    $drag = array_values(array_filter($merged['questions'], function($q) { return 'dragged' === $q['reason']; }));
    if (1 !== count($drag)) return 'entries: ' . count($drag) . ', asked: ' . implode(' ', array_column($merged['questions'], 'reason'));
    if (array('discard') !== $drag[0]['answers']) return 'answers: ' . implode(' ', $drag[0]['answers']);
    if (empty($drag[0]['lines'])) return 'no lines named';
    foreach ($drag[0]['fields'] as $field) if ($merged['fields'][$field] !== $post[$field]) return "$field is not as it was";
    foreach ($merged['questions'] as $q) if ('dragged' !== $q['reason'] && in_array($q['field'], $drag[0]['fields'], true)) return 'also asked: ' . $q['reason'];
    return true;
}
function whole($en, $de, $es) { return "[:en]{$en}[:de]{$de}[:es]{$es}[:]"; }
$three = row(whole(p('One') . "\n\n" . p('Two'), p('Eins') . "\n\n" . p('Zwei'), p('Uno') . "\n\n" . p('Dos')), '[:en]Title[:de]Titel[:es]Título[:]', '[:en]Short[:de]Kurz[:es]Corto[:]');
$plain = row(whole("One\n\nTwo", "Eins\n\nZwei", "Uno\n\nDos"), $three['post_title'], $three['post_excerpt']);
$image = "<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"/a.jpg\" alt=\"\"/></figure>\n<!-- /wp:image -->";
$shared = row('[:en]' . p('One') . '[:de]' . p('Eins') . '[:es]' . p('Uno') . "[:]\n\n$image\n\n[:en]" . p('Two') . '[:de]' . p('Zwei') . '[:es]' . p('Dos') . '[:]');
$form = "<!-- wp:shortcode -->\n[contact-form-7 id=\"1\"]\n<!-- /wp:shortcode -->";
$twin = row(whole(p('One') . "\n\n$form", p('Eins') . "\n\n$form\n\n" . p('Zwei'), p('Uno')));
$en = p('One') . "\n\n" . p('Two'); $de = p('Eins') . "\n\n" . p('Zwei'); $es = p('Uno') . "\n\n" . p('Dos');
$same = array('de' => $de, 'en' => $en, 'es' => $es);

// M1: nothing edited, every byte is back.
$samples = array($three, $plain, $shared, $twin, row("<!--:en-->One<!--:--><!--:de-->Eins<!--:-->"), row('{:en}One{:de}Eins{:}'), row('[:EN]One[:de]Eins'), row('[:en]A[:fr]B[:de] [:es]C[:][:]  '), row('Costs [:en]ten[:de]zehn[:] EUR.', "x [:en]y[:de]z[:]"), row('Long', 'T', '[:en]Short[:de]Kurz[:]', 'product'));
check('M1 nothing edited', $samples, array_map(function($post) { $merged = trip($post, function() {}); return $merged['questions'] || array_merge($post, $merged['fields']) !== $post ? $merged : $post; }, $samples));

// M2: the same blocks written differently.
$styled = row(whole("<!-- wp:paragraph {\"align\":\"center\",\"dropCap\":true} -->\n<p>One</p>\n<!-- /wp:paragraph -->\n\n" . p('Two'), $de, $es));
$merged = trip($styled, array('{"align":"center","dropCap":true}' => '{"dropCap":true,"align":"center"}', "-->\n\n<!-- wp:paragraph -->\n<p>Zwei" => "-->\n\n\n<!-- wp:paragraph -->\n<p>Zwei"));
check('M2 attribute order and blank lines between blocks', array($styled['post_content'], array()), array($merged['fields']['post_content'], $merged['questions']));

// M3: markers came back.
$merged = trip($three, function(&$now) { $now['post_title'] = '[:en]Old[:de]Alt[:]'; });
check('M3 markers in the title: kept, original asked about', array('[:en]Old[:de]Alt[:]', $three['post_content'], array('markers')), array($merged['fields']['post_title'], $merged['fields']['post_content'], array_column($merged['questions'], 'reason')));
check('M3 answered', array($three['post_title'], '[:en]Old[:de]Alt[:]'), array(trip($three, function(&$now) { $now['post_title'] = '[:en]Old[:de]Alt[:]'; }, array('markers' => 'original'))['fields']['post_title'], trip($three, function(&$now) { $now['post_title'] = '[:en]Old[:de]Alt[:]'; }, array('markers' => 'current'))['fields']['post_title']));

// M4 to M6: one language each.
foreach (array('blocks' => $three, 'classic text' => $plain) as $label => $post) {
    $wrap = 'blocks' === $label ? 'p' : 'strval';
    $list = function($a, $b) use ($wrap) { return $wrap($a) . "\n\n" . $wrap($b); };
    $base = array('de' => $list('Eins', 'Zwei'), 'en' => $list('One', 'Two'), 'es' => $list('Uno', 'Dos'));
    check("M4 main text, $label", array('en' => $list('One', 'Two more')) + $base, texts(trip($post, array('Two' => 'Two more'))) + $base);
    check("M4 leaves the other bytes, $label", str_replace('Two', 'Two more', $post['post_content']), trip($post, array('Two' => 'Two more'))['fields']['post_content']);
    check("M5 one accordion, $label", str_replace('Zwei', 'Zwei mehr', $post['post_content']), trip($post, array('Zwei' => 'Zwei mehr'))['fields']['post_content']);
    check("M6 both, $label", str_replace(array('One', 'Uno', 'Zwei'), array('First', 'Primero', 'Zweitens'), $post['post_content']), trip($post, array('One' => 'First', 'Uno' => 'Primero', 'Zwei' => 'Zweitens'))['fields']['post_content']);
    // M9.
    check("M9 added in an accordion, $label", array('de' => $wrap('Eins') . "\n\n" . $wrap('Neu') . "\n\n" . $wrap('Zwei')) + $base, texts(trip($post, array($wrap('Eins') => $list('Eins', 'Neu')))));
    check("M9 added at the end of one, $label", array('de' => $list('Eins', 'Zwei') . "\n\n" . $wrap('Neu')) + $base, texts(trip($post, array($wrap('Zwei') => $list('Zwei', 'Neu')))));
    check("M9 added at the start of one, $label", array('de' => $wrap('Neu') . "\n\n" . $list('Eins', 'Zwei')) + $base, texts(trip($post, array($wrap('Eins') => $list('Neu', 'Eins')))));
    check("M9 removed, $label", array('de' => $wrap('Zwei')) + $base, texts(trip($post, array($wrap('Eins') . "\n\n" => ''))));
    check("M9 moved, $label", array('es' => $list('Dos', 'Uno')) + $base, texts(trip($post, array($list('Uno', 'Dos') => $list('Dos', 'Uno')))));
    check("M4 added in the main text, $label", array('en' => $wrap('One') . "\n\n" . $wrap('New') . "\n\n" . $wrap('Two')) + $base, texts(trip($post, array($wrap('One') => $list('One', 'New')))));
    check("M4 added at the end of it, $label", array('en' => $list('One', 'Two') . "\n\n" . $wrap('New')) + $base, texts(trip($post, array($wrap('Two') => $list('Two', 'New')))));
    check("M4 main text emptied, $label", array_diff_key($base, array('en' => 1)), texts(trip($post, array($list('One', 'Two') => ''))));
}
$merged = trip($three, array('Two' => 'Eins'));
check('M4 the same words as another language', array('en' => p('One') . "\n\n" . p('Eins')) + $same, texts($merged) + $same);

// M7: shared parts.
$swap = array('/a.jpg' => '/b.jpg');
check('M7 a shared part changed', strtr($shared['post_content'], $swap), trip($shared, $swap)['fields']['post_content']);
check('M7 a shared part removed', array(array('de' => p('Eins') . "\n\n" . p('Zwei'), 'en' => p('One') . "\n\n" . p('Two'), 'es' => p('Uno') . "\n\n" . p('Dos'))), array(texts(trip($shared, array("$image\n\n" => '')))));
check('M7 with the text next to it', array('de' => p('Eins') . "\n\n" . strtr($image, $swap) . "\n\n" . p('Zwei'), 'en' => p('First') . "\n\n" . strtr($image, $swap) . "\n\n" . p('Two'), 'es' => p('Uno') . "\n\n" . strtr($image, $swap) . "\n\n" . p('Dos')), texts(trip($shared, $swap + array('One' => 'First'))));
$costs = row('Costs [:en]ten[:de]zehn[:es]diez[:] EUR.');
check('M7 in a sentence', array('de' => 'Price zehn EUR.', 'en' => 'Price ten EUR.', 'es' => 'Price diez EUR.'), texts(trip($costs, function(&$now) { $now['post_content'] = preg_replace('/^Costs/', 'Price', $now['post_content']); })));
$both = function($main, $lang, $from, $to) use ($costs) { return texts(trip($costs, function(&$now) use ($main, $lang, $from, $to) { $now['post_content'] = str_replace($from, $to, preg_replace('/^Costs ten EUR/', $main, $now['post_content'])); })); };
check('M7 a shared word replaced, and one put in front of it in an accordion', array('de' => 'Costs zehn USD.', 'en' => 'Costs ten USD.', 'es' => 'Costs diez y USD.'), $both('Costs ten USD', 'es', 'diez EUR', 'diez y EUR'));
check('M7 the same word changed in an accordion: that language keeps its own', array('de' => 'Costs zehn Franken.', 'en' => 'Costs ten USD.', 'es' => 'Costs diez USD.'), $both('Costs ten USD', 'de', 'zehn EUR', 'zehn Franken'));
check('M7 the word next to it changed in an accordion: that language keeps its own', array('de' => 'Costs zehn Euro.', 'en' => 'Costs ten GBP.', 'es' => 'Costs diez GBP.'), $both('Costs ten GBP', 'de', 'zehn EUR', 'zehn Euro'));
$two = row(whole('First words here', 'Erste Worte hier', 'Primeras palabras') . "\n\nCosts [:en]ten[:de]zehn[:es]diez[:] EUR in total.");
$merged = trip($two, array("First words here\n\nCosts ten EUR in total." => "Costs ten EUR in total today.\n\nFirst new words here"));
check('M7 paragraphs swapped and edited: asked, not mixed', array('de' => "Erste Worte hier\n\nCosts zehn EUR in total.", 'en' => "First words here\n\nCosts ten EUR in total.", 'es' => "Primeras palabras\n\nCosts diez EUR in total.", '?' => array('shared en')), texts($merged));
check('M7 part of what the main text replaced is changed in an accordion', array('de' => "Erste Worte hier\n\nCosts zehn Franken in total.", 'en' => "First words here\n\nCosts ten USD total.", 'es' => "Primeras palabras\n\nCosts diez USD total."), texts(trip($two, function(&$now) { $now['post_content'] = str_replace(array('ten EUR in total', 'zehn EUR'), array('ten USD total', 'zehn Franken'), $now['post_content']); })));
check('M4 next to a shared word', array('de' => 'Costs zehn EUR.', 'en' => 'Costs ten million EUR.', 'es' => 'Costs diez EUR.'), texts(trip($costs, array('ten EUR' => 'ten million EUR'))));
check('M5 a shared word in one accordion', array('de' => 'Kostet zehn EUR.', 'en' => 'Costs ten EUR.', 'es' => 'Costs diez EUR.'), texts(trip($costs, array('Costs zehn' => 'Kostet zehn'))));
check('M6 a shared word in both', array('de' => 'Kostet zehn EUR.', 'en' => 'Price ten EUR.', 'es' => 'Price diez EUR.'), texts(trip($costs, function(&$now) { $now['post_content'] = str_replace('Costs zehn', 'Kostet zehn', preg_replace('/^Costs/', 'Price', $now['post_content'])); })));
$mixed = array('de' => 'Costs zehn EUR.', 'en' => 'Costs ten EUR.', 'es' => 'Costs diez EUR.');
$both = array('Costs ten EUR.' => 'It is free!');
check('Shared and own words replaced together: asked', $mixed + array('?' => array('shared en')), texts(trip($costs, $both)));
check('  answered with the language', array('en' => 'It is free!') + $mixed, texts(trip($costs, $both, array('shared' => 'en'))) + $mixed);
check('  answered with all', 'It is free!', trip($costs, $both, array('shared' => 'all'))['fields']['post_content']);
check('  discarded', $costs['post_content'], trip($costs, $both, array('shared' => 'discard'))['fields']['post_content']);
$bold = row('It costs [:en]ten[:de]zehn[:] EUR.');
$half = trip($bold, array('It costs ten' => 'It <b>costs ten</b>'));
check('No element is left open in another language: asked', array('de' => 'It costs zehn EUR.', 'en' => 'It costs ten EUR.', '?' => array('shared en')), texts($half));
check('Something else instead of a shared part: asked', array(array('shared en'), $shared['post_content']), (function($merged) { return array(texts($merged)['?'], $merged['fields']['post_content']); })(trip($shared, array($image => p('An English text')))));
$added = trip($shared, array("$image" => "$image\n\n" . p('New')));
check('A new block between shared parts belongs to the main language', array(false, true, false, array()), array(strpos(texts($added)['de'], 'New'), strpos(texts($added)['en'], 'New') !== false, strpos(texts($added)['es'], 'New'), $added['questions']));
$long = row(str_replace(p('Two'), p('Two') . "\n\n" . p('Three'), $shared['post_content']));
$move = array("$image\n\n" => '', p('Three') => p('Three') . "\n\n$image");
check('A shared part moved: asked', array('?' => array('moved en')) + texts(trip($long, function() {})), texts(trip($long, $move)));
check('  answered with all', array(false, true), array(strpos(strstr(texts(trip($long, $move, array('moved' => 'all')))['de'], p('Zwei'), true), $image), substr(texts(trip($long, $move, array('moved' => 'all')))['de'], -strlen($image)) === $image));
check('  answered with the language', array('de' => p('Eins') . "\n\n$image\n\n" . p('Zwei'), 'en' => p('One') . "\n\n" . p('Two') . "\n\n" . p('Three') . "\n\n$image", 'es' => p('Uno') . "\n\n$image\n\n" . p('Dos')), texts(trip($long, $move, array('moved' => 'en'))));
check('Text without markers above accordions', array('Longer', '[:en]Short[:de]Kurz[:]'), array_values(array_reverse(trip(row('Long', 'T', '[:en]Short[:de]Kurz[:]', 'product'), array('Long' => 'Longer'))['fields'])) === array('Longer', '[:en]Short[:de]Kurz[:]') ? array('Longer', '[:en]Short[:de]Kurz[:]') : trip(row('Long', 'T', '[:en]Short[:de]Kurz[:]', 'product'), array('Long' => 'Longer')));

// M8: a form that the accordions left out.
$edit = array('id="1"' => 'id="2"');
check('M8 asked', array($twin['post_content'], array('repeated')), array(trip($twin, $edit)['fields']['post_content'], array_column(trip($twin, $edit)['questions'], 'reason')));
check('M8 one language', preg_replace('/id="1"/', 'id="2"', $twin['post_content'], 1), trip($twin, $edit, array('repeated' => 'en'))['fields']['post_content']);
check('M8 all languages', strtr($twin['post_content'], $edit), trip($twin, $edit, array('repeated' => 'all'))['fields']['post_content']);
check('M8 a certain edit in the same text is merged', str_replace('One', 'First', $twin['post_content']), trip($twin, $edit + array('One' => 'First'))['fields']['post_content']);
check('M8 form removed: asked', array('repeated'), array_column(trip($twin, array("\n\n$form" => ''))['questions'], 'reason'));
check('M8 form removed for all', array('de' => p('Eins') . "\n\n" . p('Zwei'), 'en' => p('One'), 'es' => p('Uno')), texts(trip($twin, array("\n\n$form" => ''), array('repeated' => 'all'))));

// M9: what was left out of an accordion stays in its place.
$broken = row(whole(p('One') . "\n\n$form", p('Eins') . "\n\n$form\n\n" . p('Zwei') . "\n\n<!-- wp:nextpage -->\n<!--nextpage-->\n<!-- /wp:nextpage -->\n\n" . p('Drei'), p('Uno')));
check('M9 form and page break stay', str_replace(array('Eins', 'Drei'), array('Erstens', 'Drittens'), $broken['post_content']), trip($broken, array('Eins' => 'Erstens', 'Drei' => 'Drittens'))['fields']['post_content']);
$merged = trip($broken, array(p('Eins') . "\n\n" => ''));
check('M9 the block before is gone: listed', array(array('left de'), "$form\n\n" . p('Zwei')), array(texts($merged)['?'], substr(texts($merged)['de'], 0, strlen("$form\n\n" . p('Zwei')))));
$inner = function($text) use ($form) { return "<!-- wp:group -->\n<div class=\"wp-block-group\">" . p($text) . "\n\n$form\n\n" . p("$text 2") . "</div>\n<!-- /wp:group -->"; };
$nested = row('[:en]' . $inner('One') . '[:de]' . $inner('Eins') . '[:]');
check('M9 inside another block', str_replace('Eins 2', 'Zwei', $nested['post_content']), trip($nested, array('Eins 2' => 'Zwei'))['fields']['post_content']);
$classic = row("[:en]One\n\n[gallery]\n\nTwo[:de]Eins\n\n[gallery]\n\nZwei<!--more-->Drei[:]");
check('M9 in classic text', str_replace(array('Eins', 'Drei'), array('Erstens', 'Drittens'), $classic['post_content']), trip($classic, array('Eins' => 'Erstens', 'Drei' => 'Drittens'))['fields']['post_content']);

// M10: text nobody can place.
$below = function(&$now) { $now['post_content'] .= "\n\n" . p('Wohin'); };
check('M10 below the accordions: asked', $same + array('?' => array('loose')), texts(trip($three, $below)));
check('M10 answered', array(array('de' => "$de\n\n" . p('Wohin')) + $same, array('de' => "$de\n\n" . p('Wohin'), 'en' => "$en\n\n" . p('Wohin'), 'es' => "$es\n\n" . p('Wohin')), $same), array_map(function($answer) use ($three, $below) { return texts(trip($three, $below, array('loose' => $answer))); }, array('de', 'all', 'discard')));
$between = function(&$now) { $now['post_content'] = str_replace("<!-- /wp:details -->\n\n<!-- wp:details", "<!-- /wp:details -->\n\n" . p('Wohin') . "\n\n<!-- wp:details", $now['post_content']); };
check('M10 between two', $same + array('?' => array('loose')), texts(trip($three, $between)));
$moved = function(&$now) { $at = strpos($now['post_content'], '<!-- wp:group'); $now['post_content'] = substr($now['post_content'], $at) . "\n\n" . trim(substr($now['post_content'], 0, $at)); };
check('Accordions moved to the top: nothing is taken for deleted, and nothing is asked', $same, texts(trip($three, $moved)));

// M11 and M12: accordions deleted.
$drop = function($lang) { return function(&$now) use ($lang) { $now['post_content'] = preg_replace('~\s*<!-- wp:details \{"className":"qtrad-translation qtrad-lang-' . $lang . '"\} -->.*?<!-- /wp:details -->~s', '', $now['post_content'], -1, $count); if (!$count) throw new Exception('No accordion'); }; };
$merged = trip($three, $drop('de'));
check('M11 one deleted: asked', array($same + array('?' => array('removed de')), $three['post_title']), array(texts($merged), $merged['fields']['post_title']));
$merged = trip($three, $drop('de'), array('removed' => 'remove'));
check('M11 removed', array(array('en' => $en, 'es' => $es), '[:en]Title[:es]Título[:]', $three['post_excerpt']), array(texts($merged), $merged['fields']['post_title'], '[:en]Short[:de]Kurz[:es]Corto[:]'));
check('M11 kept', $three['post_content'], trip($three, $drop('de'), array('removed' => 'keep'))['fields']['post_content']);
$all = function(&$now) { $now['post_content'] = str_replace('Two', 'Second', substr($now['post_content'], 0, strpos($now['post_content'], '<!-- wp:group'))); };
check('M12 all deleted: one question, the main text is merged', array('en' => str_replace('Two', 'Second', $en)) + $same + array('?' => array('removed de es')), texts(trip($three, $all)) + array());
check('M12 removed', '[:en]' . str_replace('Two', 'Second', $en) . '[:]', trip($three, $all, array('removed' => 'remove'))['fields']['post_content']);
$loose = function(&$now) { $now['post_content'] = preg_replace('~<!-- /?wp:(?:group|details).*?-->|</?(?:div|details|summary|bdo)[^>]*>|<!-- wp:html \{.*?<!-- /wp:html -->~s', '', $now['post_content']); };
$merged = trip($three, $loose);
check('Accordions dissolved into the main text: the post stays as it was, one entry', array($same, true), array(array_diff_key(texts($merged), array('?' => 1)), policy($merged)));

// M13: one language twice.
$double = function($change) { return function(&$now) use ($change) { $now['post_content'] = preg_replace_callback('~<!-- wp:details \{"className":"qtrad-translation qtrad-lang-de"\} -->.*?<!-- /wp:details -->~s', function($match) use ($change) { return ($change > 1 ? str_replace('Eins', 'Erstens', $match[0]) : $match[0]) . "\n\n" . str_replace('Zwei', 'Zweitens', $match[0]); }, $now['post_content']); }; };
check('M13 one copy edited: that one is asked about', $same + array('?' => array('twice de')), texts(trip($three, $double(1))));
check('M13 both edited: both are', $same + array('?' => array('twice de', 'twice de')), texts(trip($three, $double(2))));
$merged = trip($three, $double(2)); $keys = array_column($merged['questions'], 'key');
$rows = copies($three); $now = array_map(function($row) { return $row['written']; }, $rows); $edit = $double(2); $edit($now);
check('M13 one chosen', array('de' => str_replace('Zwei', 'Zweitens', $de)) + $same, texts(qtrad_readable_merge($rows, $now, array($keys[0] => 'discard', $keys[1] => 'de'))) + $same);

// M14, M15: accordions without a class.
$foreign = "<!-- wp:details -->\n<details class=\"wp-block-details\"><summary>Mehr</summary>" . p('Neu') . "</details>\n<!-- /wp:details -->";
check('M14 a new accordion in the main text', array('en' => p('One') . "\n\n$foreign\n\n" . p('Two')) + $same, texts(trip($three, array(p('One') => p('One') . "\n\n$foreign"))) + $same);
check('M14 among the others: asked', $same + array('?' => array('unknown')), texts(trip($three, function(&$now) use ($foreign) { $now['post_content'] = str_replace("</div>\n<!-- /wp:group -->", "\n\n$foreign</div>\n<!-- /wp:group -->", $now['post_content']); })));
$bare = array(' qtrad-translation qtrad-lang-de' => '', '{"className":"qtrad-translation qtrad-lang-de"} ' => '');
check('M15 class gone, lang still there', str_replace('Zwei', 'Zweitens', $three['post_content']), trip($three, $bare + array('Zwei' => 'Zweitens'))['fields']['post_content']);
$nolang = $bare + array('<bdo lang="de" dir="ltr">Deutsch</bdo>' => 'Deutsch', '<div lang="de" dir="ltr">' => '<div>');
$merged = trip($three, $nolang + array('Zwei' => 'Zweitens'));
check('M15 class and lang gone, text changed: asked', array($three['post_content'], true), array($merged['fields']['post_content'], in_array('unknown', array_column($merged['questions'], 'reason'), true)));
$other = array('qtrad-lang-de"><summary><bdo lang="de"' => 'qtrad-lang-de"><summary><bdo lang="es"');
check('Class and lang disagree: asked', array($three['post_content'], true), (function($merged) { return array($merged['fields']['post_content'], in_array('unknown', array_column($merged['questions'], 'reason'), true)); })(trip($three, $other)));

// M16, M17: titles and excerpts.
$merged = trip($three, function(&$now) { $now['post_title'] = 'New title'; $now['post_excerpt'] = 'Shorter'; $now['post_content'] = str_replace('>Titel<', '>Neuer &amp; Titel<', $now['post_content']); });
check('M16 title above and in an accordion, M17 excerpt', array('[:en]New title[:de]Neuer &amp; Titel[:es]Título[:]', '[:en]Shorter[:de]Kurz[:es]Corto[:]', $three['post_content'], array()), array($merged['fields']['post_title'], $merged['fields']['post_excerpt'], $merged['fields']['post_content'], $merged['questions']));
check('A heading taken out of an accordion: asked', array($three['post_title'], array('title')), (function($merged) { return array($merged['fields']['post_title'], array_column($merged['questions'], 'reason')); })(trip($three, function(&$now) { $now['post_content'] = preg_replace('~<!-- wp:heading \{"level":3,"className":"qtrad-title"\} -->\s*<h3[^>]*>Titel</h3>\s*<!-- /wp:heading -->\s*~', '', $now['post_content']); })));
$code = row($plain['post_content'], '[:en]T[:de]Neu [gallery][:]');
check('A shortcode in a title comes back as it was', '[:en]T[:de]Ganz neu [gallery][:]', trip($code, array('Neu [[gallery]]' => 'Ganz neu [[gallery]]'))['fields']['post_title']);
check('Names of the accordions changed: listed', array('label de', 'label'), texts(trip($three, array('>Deutsch<' => '>German version<', 'Other languages' => 'More')))['?']);

// Products: the short description stands in front of the text.
$product = row(whole('Long', 'Lang', 'Largo'), 'T', '[:en]Short[:de]Kurz[:es]Corto[:]', 'product');
$merged = trip($product, array('Kurz' => 'Kürzer', 'Largo' => 'Más largo'));
check('A short description changed in its accordion', array('[:en]Short[:de]Kürzer[:es]Corto[:]', whole('Long', 'Lang', 'Más largo'), array()), array($merged['fields']['post_excerpt'], $merged['fields']['post_content'], $merged['questions']));
$merged = trip($product, array("Kurz\n\nLang" => 'Etwas anderes'));
check('Both replaced by one text: asked', array(array('part de'), $product['post_excerpt'], $product['post_content']), array(texts($merged)['?'], $merged['fields']['post_excerpt'], $merged['fields']['post_content']));
$blocks = row(whole(p('Long'), p('Lang'), p('Largo')), 'T', '[:en]Short[:de]Kurz[:es]Corto[:]', 'product');
check('In blocks', '[:en]Short[:de]<p>Kürzer</p>[:es]Corto[:]', trip($blocks, array('Kurz' => 'Kürzer'))['fields']['post_excerpt']);

// Classic text and blocks in one post.
$both = row("[:en]One\n\nTwo[:de]" . p('Eins') . "[:es]Uno\n\nDos[:]");
check('Nothing edited', $both['post_content'], trip($both, function() {})['fields']['post_content']);
check('Main text changed that had got its paragraphs', array('de' => p('Eins'), 'en' => "<p>One</p>\n<p>Two more</p>", 'es' => "Uno\n\nDos"), texts(trip($both, array('Two' => 'Two more'))));
check('Classic text in a Custom HTML block changed', array('de' => p('Eins'), 'en' => "One\n\nTwo", 'es' => "<p>Uno</p>\n<p>Tres</p>"), texts(trip($both, array('Dos' => 'Tres'))));
$merged = trip($both, array("<!-- wp:html -->\n<p>Uno</p>\n<p>Dos</p>\n<!-- /wp:html -->" => "<!-- wp:html -->\n<p>Uno</p>\n<p>Dos</p>\n<!-- /wp:html -->\n\n" . p('Tres')));
check('A block added to it', "<!-- wp:html -->\n<p>Uno</p>\n<p>Dos</p>\n<!-- /wp:html -->\n\n" . p('Tres'), texts($merged)['es']);
$converted = function(&$now) { $now['post_content'] = str_replace(array("One\n\nTwo", "Eins\n\nZwei", "Uno\n\nDos"), array(p('One') . "\n\n" . p('Two!'), p('Eins') . "\n\n" . p('Zwei'), "Uno\n\nDos"), $now['post_content']); };
check('Classic text turned into blocks', array('de' => $de, 'en' => p('One') . "\n\n" . p('Two!'), 'es' => "Uno\n\nDos"), texts(trip($plain, $converted)));

// M22, M23: settings changed in between.
$rows = copies($three); $now = array_map(function($row) { return $row['written']; }, $rows);
$now['post_content'] = str_replace(array('Two', 'Zwei'), array('Second', 'Zweitens'), $now['post_content']);
update_option('qtranslate_default_language', 'de'); qtrad_reset_config();
check('M22 another default language', str_replace(array('Two', 'Zwei'), array('Second', 'Zweitens'), $three['post_content']), qtrad_readable_merge($rows, $now)['fields']['post_content']);
update_option('qtranslate_default_language', 'en'); update_option('qtranslate_enabled_languages', array('en', 'es')); qtrad_reset_config();
check('M23 a language disabled', str_replace(array('Two', 'Zwei'), array('Second', 'Zweitens'), $three['post_content']), qtrad_readable_merge($rows, $now)['fields']['post_content']);
update_option('qtranslate_enabled_languages', array('en', 'de', 'es')); qtrad_reset_config();

// R8: white space is an edit.
$samples = array('paragraph' => array(p('a b'), 'p'), 'preformatted' => array("<!-- wp:preformatted -->\n<pre class=\"wp-block-preformatted\">a b</pre>\n<!-- /wp:preformatted -->"), 'code' => array("<!-- wp:code -->\n<pre class=\"wp-block-code\"><code>a b</code></pre>\n<!-- /wp:code -->"), 'verse' => array("<!-- wp:verse -->\n<pre class=\"wp-block-verse\">a b</pre>\n<!-- /wp:verse -->"), 'Custom HTML' => array("<!-- wp:html -->\n<b>a b</b>\n<!-- /wp:html -->"), 'shortcode' => array("<!-- wp:shortcode -->\n[audit x=\"a b\"]\n<!-- /wp:shortcode -->"), 'classic pre' => array('<pre>a b</pre>'), 'classic text' => array("x a b y"));
$wrong = array();
foreach ($samples as $label => $sample) {
    $post = row(whole($sample[0], str_replace('a b', 'ä b', $sample[0]), 'x'));
    foreach (array('a  b', "a\tb", "a\u{a0}b", "a\nb", 'a b ', "a\n\nb") as $space) {
        if (trip($post, function(&$now) use ($space) { $now['post_content'] = preg_replace('/a b/', $space, $now['post_content'], 1); })['fields']['post_content'] !== preg_replace('/a b/', $space, $post['post_content'], 1)) $wrong[] = "$label, main text, " . json_encode($space);
        $other = str_replace('a', 'ä', $space);
        if (trip($post, array('ä b' => $other))['fields']['post_content'] !== str_replace('ä b', $other, $post['post_content'])) $wrong[] = "$label, accordion, " . json_encode($space);
    }
}
check('R8 white space changed anywhere stays changed, in its language only', array(), $wrong);

// A move to another address: copies are not reached by a search and replace.
$home = get_option('home');
$linked = row(whole(p("One <a href=\"$home/a\">a</a>"), p("Eins <a href=\"$home/a\">a</a>") . "\n\n<!-- wp:nextpage -->\n<!--nextpage-->\n<!-- /wp:nextpage -->\n\n" . p("Zwei $home/b"), p('Uno')) . "[:fr]Un $home/c[:]");
$rows = copies($linked); $now = array_map(function($row) { return $row['written']; }, $rows);
$to = 'https://elsewhere.example/shop'; $moved = function($text) use ($home, $to) { return str_replace($home, $to, $text); };
$change = function($value) use ($to) { return $to; }; add_filter('pre_option_home', $change); add_filter('pre_option_siteurl', $change);
check('Moved, not edited', $moved($linked['post_content']), qtrad_readable_merge($rows, array_map($moved, $now))['fields']['post_content']);
check('Moved and edited', $moved(str_replace('Zwei', 'Zweitens', $linked['post_content'])), qtrad_readable_merge($rows, array_map(function($text) use ($moved) { return str_replace('Zwei', 'Zweitens', $moved($text)); }, $now))['fields']['post_content']);
check('Address changed, texts not', $linked['post_content'], qtrad_readable_merge($rows, $now)['fields']['post_content']);
remove_filter('pre_option_home', $change); remove_filter('pre_option_siteurl', $change);

// Not readable at all.
$merged = trip($three, function(&$now) { $now['post_content'] = str_replace('</details>', '', $now['post_content']); });
check('Accordions not closed: nothing merged, all kept', array($three['post_content'], array('markup')), array($merged['fields']['post_content'], array_column($merged['questions'], 'reason')));
$merged = trip($three, function(&$now) { $now['post_title'] = "Caf\xe9"; });
check('Not UTF-8: listed', array($three['post_title'], array('encoding')), array($merged['fields']['post_title'], array_column($merged['questions'], 'reason')));
$merged = trip($plain, array("One\n\nTwo" => "One <div>\n\nTwo"));
check('An open element in the main text alone does no harm', str_replace("One\n\nTwo", "One <div>\n\nTwo", $plain['post_content']), $merged['fields']['post_content']);

// Every form sends "\r\n" for all line ends, and older posts have them.
foreach (array('\\n' => $plain, '\\r\\n' => array_map(function($text) { return str_replace("\n", "\r\n", $text); }, $plain)) as $label => $post) {
    foreach (array('\\r\\n' => "\r\n", '\\n' => "\n") as $sent => $end) {
        $form = function($text) use ($end) { return preg_replace('/\r?\n/', $end, $text); };
        check("$label sent as $sent: not an edit", array($post, array()), array(trip($post, function(&$now) use ($form) { $now = array_map($form, $now); })['fields'] + $post, trip($post, function(&$now) use ($form) { $now = array_map($form, $now); })['questions']));
        check("$label sent as $sent with edits", str_replace(array('Two', 'Eins'), array('Second', 'Erstens'), $post['post_content']), trip($post, function(&$now) use ($form) { $now['post_content'] = $form(str_replace(array('Two', 'Eins'), array('Second', 'Erstens'), $now['post_content'])); })['fields']['post_content']);
    }
}

// Found by the review of 25 December 2026. $top edits only the text above the accordions, $in only one accordion.
$top = function($pairs, $more = array()) { return function(&$now) use ($pairs, $more) { $at = strpos($now['post_content'], '<div class="qtrad-translations'); $at = false === $at ? strpos($now['post_content'], '<!-- wp:group {"className":"qtrad-translations') : $at; $now['post_content'] = strtr(strtr(substr($now['post_content'], 0, $at), $pairs) . "\0" . substr($now['post_content'], $at), $more + array("\0" => '')); }; };
$in = function($lang, $pairs, $first = null) { return function(&$now) use ($lang, $pairs, $first) { if ($first) $first($now); $at = strpos($now['post_content'], "qtrad-lang-$lang\""); $end = strpos($now['post_content'], '</details>', $at); $now['post_content'] = substr($now['post_content'], 0, $at) . strtr(substr($now['post_content'], $at, $end - $at), $pairs) . substr($now['post_content'], $end); }; };
$asks = function($reason, $merged, $post) { return array($post['post_content'], true) === array($merged['fields']['post_content'], in_array($reason, array_column($merged['questions'], 'reason'), true)); };
foreach (array('blocks' => 'p', 'classic text' => 'strval') as $label => $wrap) {
    $room = row($wrap('[:en]Room[:de]Zimmer[:es]Cuarto[:] 10 EUR, code A1'));
    foreach (array(array('10', '100'), array('A1', 'A12'), array('EUR', 'EUR net'), array('EUR', 'USD'), array('10 EUR', '10'), array('10', '1')) as $pair)
        check("The same edit in every copy, $label: {$pair[0]} to {$pair[1]}", str_replace($pair[0], $pair[1], $room['post_content']), trip($room, array($pair[0] => $pair[1]))['fields']['post_content']);
    check("Different in one accordion, $label: it keeps its own", array('en' => $wrap('Room 100 EUR, code A1'), 'de' => $wrap('Zimmer 120 EUR, code A1'), 'es' => $wrap('Cuarto 100 EUR, code A1')), texts(trip($room, $in('de', array('10 EUR' => '120 EUR'), $top(array('10 EUR' => '100 EUR'))))));
    $costs = row($wrap('Costs [:en]ten[:de]zehn[:es]diez[:] EUR in total.'));
    foreach (array('Costs ten or eleven USD in total.', 'Only about ten EUR in total.') as $text)
        check("New words next to a translated one, $label: $text", true, $asks('shared', trip($costs, $top(array('Costs ten EUR in total.' => $text))), $costs));
    check("  right behind it they are its own, $label", array('de' => $wrap('Costs zehn EUR in total.'), 'en' => $wrap('Costs ten, or eleven, EUR in total.'), 'es' => $wrap('Costs diez EUR in total.')), texts(trip($costs, $top(array('Costs ten EUR' => 'Costs ten, or eleven, EUR')))));
    $hotline = $wrap('Hotline 555 1234, Mo-Fr 9-17');
    $moves = row("$hotline\n\n" . whole($wrap('Our rooms') . "\n\n" . $wrap('Our garden'), $wrap('Unsere Zimmer') . "\n\n" . $wrap('Unser Garten'), $wrap('Los cuartos')));
    $two = $wrap('Our rooms') . "\n\n" . $wrap('Our garden');
    check("A shared paragraph moved and edited, $label", true, $asks('moved', trip($moves, $top(array("$hotline\n\n$two" => "$two\n\n" . str_replace('1234', '9999', $hotline)))), $moves));
    check("  put into another one, $label", true, $asks('moved', trip($moves, $top(array("$hotline\n\n$two" => $wrap('Our rooms') . "\n\n" . $wrap('Our garden. Hotline 555 1234, Mo-Fr 9-17')))), $moves));
    $address = row($wrap('Hotel Sol, Calle Mar 5') . "\n\n" . whole($wrap('Bye'), $wrap('Tschau'), $wrap('Adiós')));
    $merged = trip($address, $top(array($wrap('Hotel Sol, Calle Mar 5') => $wrap('Hotel Sol, Calle Mar 7') . "\n\n" . $wrap('Our bar is open now.'))));
    check("A new paragraph below an edited shared one is not for all, $label", array(false, false), array(strpos(texts($merged)['de'], 'Our bar'), strpos(texts($merged)['es'], 'Our bar')));
    $closed = row($wrap('Closed on Monday') . "\n\n" . whole($wrap('Bye'), $wrap('Tschau'), $wrap('Adiós')));
    check("Another text instead of a shared one, $label", true, $asks('shared', trip($closed, $top(array('Closed on Monday' => 'Welcome to our summer sale'))), $closed));
    $city = row($wrap('City [:en]room[:de]Zimmer[:es]cuarto[:] room 5'));
    $merged = texts(trip($city, $top(array($wrap('City room room 5') => $wrap('City  room 5') . "\n\n" . $wrap('New')))));
    check("A word taken out next to the same shared one, $label", array($wrap('City Zimmer room 5'), $wrap('City cuarto room 5')), array_map('trim', array($merged['de'], $merged['es'])));
    $today = row($wrap('Hotline 555 1234 [:en]today[:de]heute[:es]hoy[:]') . "\n\n" . whole($wrap('Our rooms'), $wrap('Unsere Zimmer'), $wrap('Los cuartos')));
    check("A number changed on top, a paragraph taken out below, $label", $wrap('Hotline 555 9999 heute'), trim(texts(trip($today, $in('de', array("\n\n" . $wrap('Unsere Zimmer') => ''), $top(array('1234' => '9999')))))['de']));
    check("  or only moved, $label", $wrap('Unsere Zimmer') . "\n\n" . $wrap('Hotline 555 9999 heute'), trim(texts(trip($today, $in('de', array($wrap('Hotline 555 1234 heute') . "\n\n" . $wrap('Unsere Zimmer') => $wrap('Unsere Zimmer') . "\n\n" . $wrap('Hotline 555 1234 heute')), $top(array('1234' => '9999')))))['de']));
    $three_parts = row(str_replace(array($wrap('Our rooms'), $wrap('Unsere Zimmer'), $wrap('Los cuartos')), array($wrap('Our rooms') . "\n\n" . $wrap('Garden'), $wrap('Unsere Zimmer') . "\n\n" . $wrap('Garten'), $wrap('Los cuartos') . "\n\n" . $wrap('Jardín')), $today['post_content']));
    $rest = $wrap('Unsere Zimmer') . "\n\n" . $wrap('Garten');
    foreach (array('heute' => 'heute', '<b>heute</b>' => 'heute and written anew') as $word => $how)
        check("  moved behind two others, $label, $how", "$rest\n\n" . $wrap("Hotline 555 9999 $word"), trim(texts(trip($three_parts, $in('de', array($wrap('Hotline 555 1234 heute') . "\n\n$rest" => "$rest\n\n" . $wrap("Hotline 555 1234 $word")), $top(array('1234' => '9999')))))['de']));
    check("Another short text instead of a shared one, $label", true, $asks('shared', trip($closed, $top(array('Closed on Monday' => 'Summer sale'))), $closed));
    $far = row($wrap('Hotel Sol, Calle Mar 5') . "\n\n" . $wrap('Hotline 555') . "\n\n" . whole($wrap('Bye'), $wrap('Tschau'), $wrap('Adiós')));
    check("A new paragraph between two shared ones, $label", false, strpos(texts(trip($far, $top(array($wrap('Hotel Sol, Calle Mar 5') => $wrap('Hotel Sol, Calle Mar 7') . "\n\n" . $wrap('Our bar')))))['de'], 'Our bar'));
    $five = row($wrap('5 [:en]5[:de]fünf[:es]cinco[:] 5'));
    check("One of three taken out, which one is not certain, $label", true, $asks('shared', trip($five, $top(array('5 5 5' => '5 5'))), $five));
    $total = row($wrap('Costs [:en]ten[:de]zehn[:es]diez[:] EUR'));
    check("A word behind a shared text in a line with translated words, $label: asked", true, $asks('shared', trip($total, $top(array('ten EUR' => 'ten EUR net'))), $total));
}
$merged = trip($shared, $top(array(p('One') . "\n\n$image\n\n" . p('Two') => p('One') . "\n\n" . p('Two') . "\n\n" . str_replace('alt=""', 'alt="A room"', $image))));
check('A shared picture moved and edited', true, $asks('moved', $merged, $shared));
$line = "<!-- wp:separator -->\n<hr class=\"wp-block-separator\"/>\n<!-- /wp:separator -->";
$ruled = row("$line\n\n" . whole(p('One') . "\n\n" . p('Two'), $de, $es));
check('A shared line without words moved', true, $asks('moved', trip($ruled, $top(array("$line\n\n" . p('One') . "\n\n" . p('Two') => p('One') . "\n\n" . p('Two') . "\n\n$line"))), $ruled));
$styled = row(p('Hotel Sol') . "\n\n" . whole(p('One'), p('Eins'), p('Uno')));
check('A shared paragraph changed to a heading', true, $asks('shared', trip($styled, $top(array(p('Hotel Sol') => h('Hotel Sol')))), $styled));
$german = row(whole(p('One'), p('Eins'), p('Uno')), '[:de]Titel[:es]Título[:]');
foreach (array('the same' => array('Neu', 'Neu', array('de' => 'Neu', 'es' => 'Título')), 'different' => array('Oben', 'Unten', array('de' => 'Oben', 'es' => 'Título', '?' => array('both de')))) as $label => $new)
    check("A title edited on top and in its accordion, $label", $new[2], texts(trip($german, function(&$now) use ($new) { $now['post_title'] = $new[0]; $now['post_content'] = str_replace('>Titel<', ">{$new[1]}<", $now['post_content']); }), 'post_title'));
check('  the other one chosen', array('de' => 'Unten', 'es' => 'Título'), texts(trip($german, function(&$now) { $now['post_title'] = 'Oben'; $now['post_content'] = str_replace('>Titel<', '>Unten<', $now['post_content']); }, array('both' => 'de')), 'post_title'));
$section = function($text, $lang) { preg_match("~<!-- wp:details [^>]*qtrad-lang-$lang.*?<!-- /wp:details -->~s", $text, $match); return $match[0]; };
check('One accordion dragged into another one', $three['post_content'], trip($three, function(&$now) use ($section) { $one = $section($now['post_content'], 'de'); $now['post_content'] = str_replace($one, '', $now['post_content']); $now['post_content'] = str_replace(p('Dos'), p('Dos') . "\n\n$one", $now['post_content']); })['fields']['post_content']);
$mixed = row("[:en]Hi\n\n[contact-form-7 id=\"1\"][:de]Eins\n\n[contact-form-7 id=\"1\"]\n\nZwei\n\n<!--nextpage-->\n\nDrei[:es]" . p('Uno') . '[:]');
$merged = texts(trip($mixed, array('Drei' => 'Vier')));
check('A form and a page break in a classic text next to blocks stay', array(true, true, true, array('left de')), array(strpos($merged['de'], 'Vier') !== false, strpos($merged['de'], '[contact-form-7 id="1"]') !== false, strpos($merged['de'], '<!--nextpage-->') !== false, $merged['?']));
$contact = "<!-- wp:shortcode -->\n[contact-form-7 id=\"1\"]\n<!-- /wp:shortcode -->";
$picture = row(whole(p('A') . "\n\n$contact\n\n" . p('B') . "\n\n$image", p('Eins') . "\n\n$contact", p('Uno')));
foreach (array('', 'discard') as $answer) check("A picture and a form moved, answer '$answer'", $picture['post_content'], trip($picture, $top(array(p('A') . "\n\n$contact\n\n" . p('B') . "\n\n$image" => "$image\n\n$contact\n\n" . p('A') . "\n\n" . p('B'))), $answer ? array('moved' => $answer) : array())['fields']['post_content']);
$heading = "<!-- wp:heading {\"level\":3,\"className\":\"qtrad-title\"} -->\n<h3 class=\"wp-block-heading qtrad-title\">Titel</h3>\n<!-- /wp:heading -->";
check('The heading of an accordion moved', $three['post_content'], trip($three, array("$heading\n\n" => '', p('Zwei') => p('Zwei') . "\n\n$heading"))['fields']['post_content']);
check('  text above it', array('de' => p('Null') . "\n\n$de") + $same, texts(trip($three, array($heading => p('Null') . "\n\n$heading"))));
$merged = texts(trip($three, array("<div lang=\"de\" dir=\"ltr\">\n" => "<div lang=\"de\" dir=\"ltr\"><p>Hinweis</p>\n")));
check('Text typed into the locked block', array(true, false, true), array(strpos($merged['de'], '<p>Hinweis</p>') !== false, strpos($merged['de'], '<div'), strpos($merged['de'], $de) !== false));
$lost = "<!-- wp:html {\"lock\":{\"move\":true,\"remove\":true}} -->\n<div lang=\"de\" dir=\"ltr\">\n<!-- /wp:html -->";
check('A locked block deleted: the rest is merged', array('en' => p('First') . "\n\n" . p('Two')) + $same, texts(trip($three, array($lost => '', 'One' => 'First'))));
$number = '<!-- wp:acme/map {"id":12345678901234567891} /-->';
check('A large number in a block', array('en' => str_replace('7891', '7892', $number), 'de' => p('Eins'), 'es' => p('Uno')), texts(trip(row(whole($number, p('Eins'), p('Uno'))), array('7891' => '7892'))));
check('A blank line behind a line with a gallery', true, strpos(copies(row(whole('Hi', "Hallo\n\n[gallery ids=\"1\"]\n\nBis bald.", 'Hola')))['post_content']['written'], "[gallery ids=\"1\"]\n\nBis bald.") !== false);
$rows = array(); for ($i = 0; $i < 300; $i++) $rows[] = p("Row $i [:en]one two[:de]eins zwei[:es]uno dos[:] end");
$long = row(implode("\n\n", $rows)); $start = microtime(true);
check('300 shared words changed, in a short time', array(str_replace('Row', 'Line', $long['post_content']), true), array(trip($long, $top(array('Row' => 'Line')))['fields']['post_content'], microtime(true) - $start < 15));

// Found by the second review of 25 December 2026.
foreach (array('classic' => function($text) { return $text; }, 'blocks' => 'p') as $label => $wrap) {
    $everywhere = function($pairs, $more = array()) { return function(&$now) use ($pairs, $more) { $now['post_content'] = strtr($now['post_content'], $pairs); foreach ((array) $more as $edit) $edit($now); }; };
    $rate = row($wrap('10 EUR / 20 EUR ' . whole('per night', 'pro Nacht', 'por noche')));
    check("Added in all copies, $label", array('de' => $wrap('10 EUR inkl. MwSt. / 20 EUR inkl. MwSt. pro Nacht'), 'en' => $wrap('10 EUR inkl. MwSt. / 20 EUR inkl. MwSt. per night'), 'es' => $wrap('10 EUR inkl. MwSt. / 20 EUR inkl. MwSt. por noche')), texts(trip($rate, $everywhere(array('EUR' => 'EUR inkl. MwSt.')))));
    $house = row($wrap(whole('Our house', 'Unser Haus', 'Casa') . ' Bar, Sauna, Pool'));
    check("The same word added at two places, $label", array('de' => $wrap('Unser Haus Bar (kostenlos), Sauna (kostenlos), Pool'), 'en' => $wrap('Our house Bar (kostenlos), Sauna, Pool'), 'es' => $wrap('Casa Bar (kostenlos), Sauna, Pool')), texts(trip($house, $in('de', array('Sauna' => 'Sauna (kostenlos)'), $top(array('Bar' => 'Bar (kostenlos)'))))));
    $double = row($wrap(whole('Double room for two', 'Zimmer für 2', 'Cuarto para 2') . ' 2 EUR'));
    check("  and next to an own word, $label", $wrap('Zimmer für 2 (max) 2 (max) EUR'), texts(trip($double, $in('de', array('für 2 2 EUR' => 'für 2 (max) 2 (max) EUR'), $top(array('2 EUR' => '2 (max) EUR')))))['de']);
    $costs = row($wrap('Costs ' . whole('ten', 'zehn', 'diez') . ' EUR in total.'));
    foreach (array('Costs zwölf EUR in total.' => array('zehn' => 'zwölf'), 'Costs zehn Euro in total.' => array('EUR' => 'Euro'), 'Kostet zehn Euro.' => array('Costs zehn EUR in total.' => 'Kostet zehn Euro.')) as $kept => $pairs)
        check("Another text for all, but not over the own edit, $label, $kept", array('de' => $wrap($kept), 'en' => $wrap('It is free!'), 'es' => $wrap('It is free!')), texts(trip($costs, $in('de', $pairs, $top(array('Costs ten EUR in total.' => 'It is free!'))), array('shared' => 'all'))));
    foreach (array('5 EUR' => 'Our bar', 'Phone 555 1234' => 'Call us today', 'Closed on Monday' => 'Live music on Friday') as $from => $to) { $post = row($wrap($from) . "\n\n" . $wrap(whole('Bye', 'Tschau', 'Adiós'))); check("$from becomes $to, $label", true, $asks('shared', trip($post, $top(array($from => $to))), $post)); }
    $room = row($wrap(whole('Room', 'Zimmer', 'Cuarto') . ' 10 EUR'));
    check("Another currency everywhere and another price on top, $label", array('de' => $wrap('Zimmer 12 CHF'), 'en' => $wrap('Room 12 CHF'), 'es' => $wrap('Cuarto 12 CHF')), texts(trip($room, $everywhere(array('EUR' => 'CHF'), $top(array('10' => '12'))))));
    $phone = row($wrap('Tel 20 ' . whole('rooms', 'Zimmer', 'cuartos')));
    check("Added everywhere, and the word beside it changed on top, $label", array('de' => $wrap('ca. 20 Zimmer'), 'en' => $wrap('ca. 20 rooms'), 'es' => $wrap('ca. 20 cuartos')), texts(trip($phone, $everywhere(array('20' => 'ca. 20'), $top(array('Tel ca.' => 'ca.'))))));
    check("  or changed in one accordion, $label", $wrap('Fon ca. 20 Zimmer'), texts(trip($phone, $everywhere(array('20' => 'ca. 20'), $in('de', array('Tel' => 'Fon')))))['de']);
    $net = row($wrap('Netto Hotel 555, Calle Mar 7, Marbella, Costa Sol ' . whole('rooms', 'Zimmer', 'cuartos')));
    check("Changed everywhere, and the word beside it on top, $label", array('de' => $wrap('Brutto Pension 555, Calle Mar 7, Marbella, Costa Sol Zimmer'), 'en' => $wrap('Brutto Pension 555, Calle Mar 7, Marbella, Costa Sol rooms'), 'es' => $wrap('Brutto Pension 555, Calle Mar 7, Marbella, Costa Sol cuartos')), texts(trip($net, $everywhere(array('Hotel' => 'Pension'), $top(array('Netto' => 'Brutto'))))));
    $end = row($wrap(whole('Our hotel', 'Unser Hotel', 'Casa') . ' 20 EUR ' . whole('net', 'netto', 'neto')));
    foreach (texts(trip($end, $top(array('20 EUR net' => '20 EUR')), array('shared' => 'all'))) as $lang => $text) check("The last words taken out for all, $label, $lang", 0, preg_match('~EUR\S*net|EUR n~', $text));
    $image = row($wrap(whole('One', 'Eins', 'Uno')) . "\n\n" . $wrap('Hotline 555') . "\n\n" . $wrap(whole('Two', 'Zwei', 'Dos')));
    $rows = array('post_content' => array('original' => '', 'written' => '', 'language' => 'en', 'map' => array('rebuild' => true))); $merged = qtrad_readable_merge($rows, array('post_content' => copies($image)['post_content']['written'], 'post_title' => 'T'));
    check("Made from accordions with less than the main text: said so, $label", array('less', 'less'), array_column($merged['questions'], 'reason'));
}
$post = row(whole(p('One') . "\n\n" . p('Two'), $de, $es));
$drag = function(&$now) { preg_match('~<!-- wp:details [^>]*lang-es"[^>]*-->.*?<!-- /wp:details -->~s', $now['post_content'], $match); $now['post_content'] = str_replace(array($match[0], p('Two')), array('', p('Two changed')), $now['post_content']); $now['post_content'] = str_replace(p('One'), p('One') . "\n\n" . $match[0], $now['post_content']); };
check('An accordion in the middle of the text, and the text below it changed: the main text is still one', array(array(), p('One') . "\n\n" . p('Two changed'), $de), array(trip($post, $drag)['questions'], texts(trip($post, $drag))['en'], texts(trip($post, $drag))['de']));
$lines = row('<p>' . whole('One', 'Eins', 'Uno') . "</p>\n<p>Hotline 555</p>\n<p>" . whole('Two', 'Zwei', 'Dos') . '</p>');
check('Written anew on both sides of a shared paragraph', true, $asks('order', trip($lines, function(&$now) { $now['post_content'] = preg_replace('~<p>Eins</p>\s*<p>Zwei</p>~', "Eins\n\nZwei", $now['post_content']); }), $lines));
$moved = array('original' => whole('http://old.test/a', 'http://old.test/b', 'c'), 'written' => 'http://old.test/a http://old.test/b', 'map' => array('home' => 'http://old.test', 'siteurl' => 'http://old.test')); $home = untrailingslashit(get_option('home'));
check('One old address typed after a move', array(true, false), array(strpos(qtrad_readable_moved_site($moved, "$home/a http://old.test/x")['original'], "$home/b") !== false, strpos(qtrad_readable_moved_site($moved, 'http://old.test/a http://old.test/x')['original'], "$home/b")));

// The third review of 25 December 2026.
$all = array('moved' => 'all', 'shared' => 'all', 'repeated' => 'all');
$own3 = whole(p('One') . "\n\n" . p('Two'), p('Eins') . "\n\n" . p('Zwei'), p('Uno') . "\n\n" . p('Dos'));
$form5 = '[contact-form-7 id="5"]'; $short = "<!-- wp:shortcode -->\n$form5\n<!-- /wp:shortcode -->";
$ask = row(whole(p('Welcome') . "\n\n" . p('Write') . "\n\n" . $short, p('Willkommen') . "\n\n" . p('Schreiben') . "\n\n" . $short, p('Bienvenidos') . "\n\n" . p('Escriba') . "\n\n" . $short));
$texts = texts(trip($ask, $top(array(p('Welcome') . "\n\n" . p('Write') . "\n\n" . $short => $short . "\n\n" . p('Welcome') . "\n\n" . p('Write'))), $all));
check('A form moved for all languages: their texts stay, and their form moves too', array(array(0, 1, true, true), array(0, 1, true, true)), array_map(function($l, $a, $b) use ($texts, $form5) { return array(strpos($texts[$l], '<!-- wp:shortcode'), substr_count($texts[$l], $form5), strpos($texts[$l], $a) !== false, strpos($texts[$l], $b) !== false); }, array('de', 'es'), array('Willkommen', 'Bienvenidos'), array('Schreiben', 'Escriba')));
$ask = row(whole("Welcome\n\nWrite\n\n$form5", "Willkommen\n\nSchreiben\n\n$form5", "Bienvenidos\n\nEscriba\n\n$form5"));
check('  in a classic post', array('de' => "$form5\n\nWillkommen\n\nSchreiben", 'en' => "$form5\n\nWelcome\n\nWrite", 'es' => "$form5\n\nBienvenidos\n\nEscriba"), array_map('rtrim', texts(trip($ask, $top(array("Welcome\n\nWrite\n\n$form5" => "$form5\n\nWelcome\n\nWrite")), $all))));
$joined = row($own3 . "\n\n" . p('Phone 555 1234')); $texts = texts(trip($joined, $top(array(p('Two') . "\n\n" . p('Phone 555 1234') => p('Two, phone 555 1234'))), $all));
check('A translated and a shared paragraph joined for all: no other translation goes', array(true, true, true, true), array(strpos($texts['de'], 'Eins') !== false, strpos($texts['de'], 'Zwei') !== false, strpos($texts['es'], 'Uno') !== false, strpos($texts['es'], 'Dos') !== false));
$texts = texts(trip(row(whole("One\n\nTwo", "Eins\n\nZwei", "Uno\n\nDos") . ' - Phone 555 1234'), $top(array('Two - Phone 555 1234' => 'Call us today')), $all));
check('  and no two words are joined', array('en' => "One\n\nCall us today", 'de' => "Eins\n\nZwei\n\nCall us today", 'es' => "Uno\n\nDos\n\nCall us today"), $texts);
$night = row($own3 . "\n\n" . p('10 EUR ' . whole('per night', 'pro Nacht', 'por noche')));
check('A mixed paragraph moved for all: each language keeps its words', array('de' => p('10 EUR pro Nacht') . "\n\n" . p('Eins') . "\n\n" . p('Zwei'), 'en' => p('10 EUR per night') . "\n\n" . p('One') . "\n\n" . p('Two'), 'es' => p('10 EUR por noche') . "\n\n" . p('Uno') . "\n\n" . p('Dos')), array_map('rtrim', texts(trip($night, $top(array(p('One') . "\n\n" . p('Two') . "\n\n" . p('10 EUR per night') => p('10 EUR per night') . "\n\n" . p('One') . "\n\n" . p('Two'))), $all))));
$merged = trip($ask, $top(array("Write\n\n$form5" => "$form5\n\nWrite"))); check('Another order inside the text of one language: "all" is no answer', array(array('en', 'discard')), array_column($merged['questions'], 'answers'));
$cross = row(p('Alfa ' . whole('one two', 'eins zwei', 'uno dos')) . "\n\n" . whole(p('Intro text here') . "\n\n" . p('Second part here') . "\n\n" . p('Third'), p('Einleitung') . "\n\n" . p('Teil'), p('Entrada') . "\n\n" . p('Parte')) . "\n\n" . whole(p('Final words now'), p('Schluss'), p('Final')));
$merged = trip($cross, $top(array(p('Alfa one two') . "\n\n" . p('Intro text here') . "\n\n" . p('Second part here') . "\n\n" . p('Third') . "\n\n" . p('Final words now') => p('Final words now') . "\n\n" . p('Intro text here') . "\n\n" . p('Second part here') . "\n\n" . p('Alfa one two') . "\n\n" . p('Third'))));
check('Two moves over each other are one question', array('moved'), array_column($merged['questions'], 'reason'));
$listing = function($x) { return "<!-- wp:list -->\n<ul><li>WLAN</li><li>Sauna</li><li>$x</li></ul>\n<!-- /wp:list -->"; };
$prices = function($x) { return "<!-- wp:table -->\n<figure class=\"wp-block-table\"><table><tbody><tr><td>Single</td><td>$x</td></tr><tr><td>Double</td><td>80</td></tr></tbody></table></figure>\n<!-- /wp:table -->"; };
$photo = function($x, $alt = '') { return "<!-- wp:image {\"id\":" . strlen($x) . "} -->\n<figure class=\"wp-block-image\"><img src=\"/$x.jpg\" alt=\"$alt\"/></figure>\n<!-- /wp:image -->"; };
foreach (array('list' => array($listing('Bar'), $listing('Pool')), 'table' => array($prices('50'), $prices('60')), 'price' => array(p('10 EUR'), p('12 EUR')), 'heading' => array(h('Hotel Sol'), h('Hotel Luna')), 'link' => array(p('<a href="/book">Booking</a>'), p('<a href="/booking">Booking</a>')), 'image' => array($photo('a'), $photo('bb')), 'one word' => array(h('Sol'), h('Luna'))) as $what => $pair) {
    $post = row($own3 . "\n\n" . $pair[0]); $o = p('One') . "\n\n" . p('Two');
    check("Moved and slightly changed: asked, $what", true, $asks('moved', trip($post, $top(array("$o\n\n{$pair[0]}" => "{$pair[1]}\n\n$o"))), $post));
}
$rooms = row(whole("<h2>Rooms</h2>\n\nTen rooms", "<h2>Zimmer</h2>\n\nZehn Zimmer", "<h2>Cuartos</h2>\n\nDiez cuartos"));
$merged = trip($rooms, function(&$now) use ($top) { $f = $top(array('Ten' => 'Twelve')); $f($now); $now['post_content'] .= "\n\nNew text"; });
check('A paragraph below the accordions of a classic post: the edit on top is merged', array(array('loose'), str_replace('Ten', 'Twelve', $rooms['post_content'])), array(array_column($merged['questions'], 'reason'), $merged['fields']['post_content']));
$bar = row(whole('<ul><li>Beer</li><li>Wine</li></ul>', '<ul><li>Bier</li><li>Wein</li></ul>', '<ul><li>Cerveza</li><li>Vino</li></ul>') . "\n\n" . whole('<h2>Bar</h2>', '<h2>Theke</h2>', '<h2>Barra</h2>'));
check('Moved for all, and edited in one accordion: that language stays as it is', array('de' => "<ul><li>Bier</li><li>Wein</li></ul>\n\n<h2>Tresen</h2>", 'en' => "<h2>Bar</h2>\n\n<ul><li>Beer</li><li>Wine</li></ul>", 'es' => "<h2>Barra</h2>\n\n<ul><li>Cerveza</li><li>Vino</li></ul>"), array_map('trim', texts(trip($bar, $in('de', array('Theke' => 'Tresen'), $top(array("<ul><li>Beer</li><li>Wine</li></ul>\n\n<h2>Bar</h2>" => "<h2>Bar</h2>\n\n<ul><li>Beer</li><li>Wine</li></ul>"))), $all))));
$order = row(whole("<p>A one</p><p>B two</p><p>C three</p>", "<p>A eins</p><p>B zwei</p><p>C drei</p>", "<p>A uno</p><p>B dos</p><p>C tres</p>") . "\n\nPhone 555\n\n" . whole('<p>End good</p>', '<p>Ende gut</p>', '<p>Fin bien</p>'));
$merged = trip($order, $in('de', array('<p>A eins</p><p>B zwei</p><p>C drei</p>' => '<p>C drei</p><p>A eins</p><p>B zwei</p>', '<p>Ende gut</p>' => '<p>Ende</p>')));
check('Half of a move does not go in while the other half is asked', array(array('order'), $order['post_content']), array(array_column($merged['questions'], 'reason'), $merged['fields']['post_content']));
$both = function(&$now) use ($top, $in, $own3) { $f = $top(array(p('One') . "\n\n" . p('Two') . "\n\n" . p('10 EUR per night') => p('10 EUR per night') . "\n\n" . p('One') . "\n\n" . p('Two'))); $f($now); $f = $in('de', array(p('Eins') . "\n\n" . p('Zwei') . "\n\n" . p('10 EUR pro Nacht') => p('10 EUR pro Nacht') . "\n\n" . p('Eins') . "\n\n" . p('Zwei'))); $f($now); };
$texts = texts(trip($night, $both, $all)); check('Moved on top for all, and in one accordion too: there once', array(1, 1, 1), array(substr_count($texts['de'], 'pro Nacht'), substr_count($texts['es'], 'por noche'), substr_count($texts['en'], 'per night')));
$house = row(str_replace('ALT', whole('House', 'Haus', 'Casa'), $photo('a', 'ALT'))); $texts = texts(trip($house, $in('de', array('alt="Haus"' => 'alt="Unser Haus"'), $top(array('/a.jpg' => '/bb.jpg', '"id":1' => '"id":2')))));
check('Another picture on top, another description in the accordion', array('de' => $photo('bb', 'Unser Haus'), 'en' => $photo('bb', 'House'), 'es' => $photo('bb', 'Casa')), $texts);
$swap = row(str_replace(array('Single', 'Double'), array(whole('Single', 'Einzel', 'Individual'), whole('Double', 'Doppel', 'Doble')), $prices('50')));
check('Rows in another order in one accordion, another price on top', true, strpos(texts(trip($swap, $in('de', array('<tr><td>Einzel</td><td>50</td></tr><tr><td>Doppel</td><td>80</td></tr>' => '<tr><td>Doppel</td><td>80</td></tr><tr><td>Einzel</td><td>50</td></tr>'), $top(array('50' => '60')))))['de'], '<tr><td>Doppel</td><td>80</td></tr><tr><td>Einzel</td><td>60</td></tr>') !== false);
$address = get_option('siteurl'); update_option('siteurl', "$home/wp"); check('WordPress in a folder of its own after a move: links go to the site', "$home/a $home/b", qtrad_readable_moved_site($moved, "$home/a")['written']); update_option('siteurl', $address);
// Random posts, random edits: no word is lost, none ends up in another language.
function fuzz($seed) {
    mt_srand($seed);
    $n = 0; $langs = array('en', 'de', 'es', 'fr');
    $word = function($lang) use (&$n) { return $lang . (++$n) . 'w'; };
    $blocks = mt_rand(0, 2) > 0; $para = $blocks ? 'p' : 'strval';
    $marks = array(array('[:%s]', '', '[:]'), array('<!--:%s-->', '<!--:-->', ''), array('{:%s}', '', '{:}'))[mt_rand(0, 2)];
    $join = function($texts) use ($marks) { $out = ''; foreach ($texts as $lang => $text) $out .= sprintf($marks[0], $lang) . $text . $marks[1]; return $out . $marks[2]; };
    $form = $blocks ? "<!-- wp:shortcode -->\n[gallery ids=\"1\"]\n<!-- /wp:shortcode -->" : '[gallery ids="1"]';
    $parts = array();
    for ($i = mt_rand(1, 4); $i > 0; $i--) {
        $kind = mt_rand(0, 9);
        if ($kind < 6) {
            $texts = array();
            foreach ($langs as $lang) {
                if ($lang !== 'en' && !mt_rand(0, 4)) continue;
                $list = array();
                for ($k = mt_rand(1, 3); $k > 0; $k--) $list[] = $para($word($lang) . ' ' . $word($lang) . (mt_rand(0, 3) ? '' : ' same'));
                if (!mt_rand(0, 3)) array_splice($list, mt_rand(0, count($list)), 0, array($form));
                if (!mt_rand(0, 5)) array_splice($list, mt_rand(1, count($list)), 0, array($blocks ? "<!-- wp:more -->\n<!--more-->\n<!-- /wp:more -->" : '<!--more-->'));
                $texts[$lang] = implode("\n\n", $list);
            }
            $parts[] = $join($texts);
        } elseif ($kind < 8) $parts[] = $para($word('s') . ' ' . $word('s'));
        else { $texts = array(); foreach ($langs as $lang) $texts[$lang] = $word($lang); $parts[] = $para($word('s') . ' ' . $join($texts) . ' ' . $word('s')); }
    }
    $title = array(); foreach ($langs as $lang) $title[$lang] = $word($lang);
    $post = row(implode("\n\n", $parts), $join($title));
    $rows = copies($post);
    if (!isset($rows['post_content']['map']['sections'])) return array();
    $written = $rows['post_content']['written'];
    $parsed = qtrad_readable_parse($written);
    $place = array(); $sections = array('en' => rtrim($parsed['main']));
    foreach ($parsed['sections'] as $section) $sections[key($section['class'])] = $section['body'];
    $shown = $sections; $now = $written; $shared = array();
    for ($e = mt_rand(1, 4); $e > 0; $e--) {
        $lang = array_keys($sections)[mt_rand(0, count($sections) - 1)];
        if ($sections[$lang] === '' || !preg_match_all('/\w+\d+w/', $sections[$lang], $words)) continue;
        $target = $words[0][mt_rand(0, count($words[0]) - 1)];
        $new = $word('n'); $place[$new] = $lang;
        switch (mt_rand(0, 6)) {
            case 0: $to = str_replace($target, $new, $sections[$lang]); if ($target[0] === 's' || isset($shared[$target])) $shared[$new] = true; break;
            case 1: $to = str_replace($target, "$target $new", $sections[$lang]); if ($target[0] === 's' || isset($shared[$target])) $shared[$new] = true; break;
            case 2: $to = str_replace($target, "$new $target", $sections[$lang]); if ($target[0] === 's' || isset($shared[$target])) $shared[$new] = true; break;
            case 3: $list = explode("\n\n", $sections[$lang]); array_splice($list, mt_rand(0, count($list)), 0, array($para($new))); $to = implode("\n\n", $list); break;
            case 4: $list = explode("\n\n", $sections[$lang]); array_splice($list, mt_rand(0, count($list) - 1), 1); $to = implode("\n\n", $list); break;
            case 5: $list = explode("\n\n", $sections[$lang]); shuffle($list); $to = implode("\n\n", $list); break;
            default: $to = str_replace($target, "<b>$target</b> $new", $sections[$lang]); if ($target[0] === 's' || isset($shared[$target])) $shared[$new] = true;
        }
        if ($to === '') continue;
        $at = strpos($now, $sections[$lang]);
        $now = substr($now, 0, $at) . $to . substr($now, $at + strlen($sections[$lang]));
        $sections[$lang] = $to;
    }
    $merged = qtrad_readable_merge($rows, array('post_content' => $now, 'post_title' => $rows['post_title']['written']));
    // Edits made where the text stands. One that looks like moved text all the same keeps the post as it was, with one entry.
    if (in_array('dragged', array_column($merged['questions'], 'reason'), true)) return true === policy($merged) ? array('held') : array('seed' => $seed, 'bad' => array(policy($merged)), 'now' => $now);
    $result = $merged['fields']['post_content'];
    $asked = implode(' ', array_column($merged['questions'], 'new'));
    $bad = array();
    $list = function($text) { preg_match_all('/\b[a-z]+\d+w\b/', $text, $m); return $m[0]; };
    $texts = array(); foreach ($langs as $lang) $texts[$lang] = qtrad_readable_text(qtrad_language_blocks($result), $lang)['text'];
    $texts0 = array(); foreach ($langs as $lang) $texts0[$lang] = qtrad_readable_text(qtrad_language_blocks($post['post_content']), $lang)['text'];
    foreach ($list($now) as $w) if (($w[0] !== 's' || in_array($w, $list($sections['en']), true)) && strpos(implode(' ', $texts) . $asked . $post['post_title'], $w) === false) $bad[] = "lost $w";
    foreach ($place as $w => $lang) foreach ($langs as $other) if ($other !== $lang && preg_match("/\\b$w\\b/", $texts[$other]) && !($lang === 'en' && (isset($shared[$w]) || preg_grep('/^s/', array_diff($list($texts0['en']), $list($sections['en'])))))) $bad[] = "$w of $lang is in $other";
    foreach ($langs as $lang) foreach ($list($texts0[$lang]) as $w) if ($w[0] !== 's' && !in_array($w, $list($texts[$lang]), true) && ($lang === 'fr' || !isset($sections[$lang]) || in_array($w, $list($sections[$lang]), true))) $bad[] = "$w is gone from $lang";
    if (!$merged['questions']) {
        if ($list($texts['en']) !== $list($sections['en'])) $bad[] = 'main text differs';
        foreach (array('de', 'es') as $lang) {
            $own = function($text) use ($list, $lang, $place) { return array_values(array_filter($list($text), function($w) use ($lang, $place) { return strpos($w, $lang) === 0 || (isset($place[$w]) && $place[$w] === $lang); })); };
            if (isset($sections[$lang]) && $own($texts[$lang]) !== $own($sections[$lang])) $bad[] = "$lang differs";
        }
        if ($sections === $shown && $result !== $post['post_content']) $bad[] = 'changed without an edit';
    }
    $markers = function($text) { return substr_count(strtolower($text), 'gallery ids'); };
    foreach (array('de', 'es') as $lang) if (!$merged['questions'] && isset($sections[$lang]) && $markers($texts0[$lang]) - $markers($texts[$lang]) > max(0, $markers($shown[$lang]) - $markers($sections[$lang]))) $bad[] = "$lang has lost a gallery";
    if ($merged['questions']) {
        // Answered: the language the text is in, or all of them. Then nothing may be open or missing.
        $answers = array();
        foreach ($merged['questions'] as $q) {
            $keep = array_values(array_diff($q['answers'], array('discard')));
            $answers[$q['key']] = $keep ? ($q['language'] && in_array($q['language'], $keep, true) ? $q['language'] : $keep[mt_rand(0, count($keep) - 1)]) : 'discard';
        }
        $end = qtrad_readable_merge($rows, array('post_content' => $now, 'post_title' => $rows['post_title']['written']), $answers);
        if (in_array('', array_column($end['questions'], 'answer'), true)) $bad[] = 'open after the answers';
        $answered = array(); foreach ($langs as $lang) $answered[$lang] = qtrad_readable_text(qtrad_language_blocks($end['fields']['post_content']), $lang)['text'];
        $left = implode(' ', array_map(function($q) { return 'discard' === $q['answer'] ? $q['new'] : ''; }, $end['questions']));
        foreach ($list($now) as $w) if ($w[0] !== 's' && strpos(implode(' ', $answered) . $left . $post['post_title'], $w) === false) $bad[] = "answered, lost $w";
        if (!array_diff($answers, array('en', 'all')) && $list($answered['en']) !== $list($sections['en'])) $bad[] = 'answered, main text differs: ' . implode(' ', $list($answered['en']));
        foreach ($list($texts0['fr']) as $w) if ($w[0] !== 's' && !in_array($w, $list($answered['fr']), true) && !in_array('all', $answers, true)) $bad[] = "answered, $w is gone from fr";
        $result .= "\n-- answered : " . json_encode($answers) . $end['fields']['post_content'];
    }
    return $bad ? array('seed' => $seed, 'bad' => $bad, 'original' => $post['post_content'], 'now' => $now, 'result' => $result, 'questions' => $merged['questions']) : array($merged['questions'] ? 'asked' : 'merged');
}
$wrong = array(); $kinds = array('merged' => 0, 'asked' => 0, 'held' => 0);
$from = (int) (getenv('QTRAD_FUZZ_FROM') ?: 1); $many = (int) (getenv('QTRAD_FUZZ') ?: 600);
// The numbers at the end once went wrong.
foreach (array_merge(range($from, $from + $many - 1), array(1018, 12741, 1611, 1958, 2681, 3030, 3111, 3216, 3308, 5387, 5478, 8034, 22637, 37257, 53336, 138188, 237632, 302087, 326495)) as $seed) { $one = fuzz($seed); if (isset($one['bad'])) $wrong[] = $one; elseif ($one) $kinds[$one[0]]++; }
check("$many random posts with random edits made where the text stands: merged or asked as before, and at most one in a hundred held back as moved text", array(0, array(), true, true), array(count($wrong), array_slice($wrong, 0, 3), $kinds['merged'] > $many / 4, $kinds['held'] <= $many / 100));
if (getenv('QTRAD_FUZZ')) {
    // More of them, by hand and side by side: no database.
    echo json_encode(array('kinds' => $kinds, 'wrong' => count($wrong), 'failed' => array_column(array_filter($results, function($r) { return !$r['pass']; }), 'case'), 'cases' => array_slice($wrong, 0, 2)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    exit($wrong ? 1 : 0);
}
mt_srand();

// The database.
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}qtrad_originals");
qtrad_originals_create_table();
$first = (int) $wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->posts}");
$fixtures = array($three, $plain, $twin, $product, row('<!--:en-->Book 😀 \\ \' " %s<!--:--><!--:de-->Buch ÄÖÜß<!--:-->', '', '', 'page'), row("[:en]One[:de]<div>open[:]", '[:en]Broken[:de]Kaputt[:]'));
$ids = array();
foreach ($fixtures as $fixture) {
    $wpdb->insert($wpdb->posts, $fixture + array('post_status' => 'publish', 'post_author' => 1, 'post_date' => '2020-01-01 00:00:00', 'post_date_gmt' => '2020-01-01 00:00:00', 'post_modified' => '2020-01-02 00:00:00', 'post_modified_gmt' => '2020-01-02 00:00:00', 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => ''));
    $ids[] = (int) $wpdb->insert_id;
}
// Review 34: a line taken out of its accordion and changed on the way, joined to one line, or typed into another paragraph.
$r34_j = function(...$parts) { return implode("\n\n", $parts); };
$r34_german = function($merged, $field = 'post_content') { return qtrad_use_language($merged['fields'][$field], 'de'); };
$r34_held = function($merged, $post, $fields = array('post_content')) { $same = true; foreach ($fields as $field) $same = $same && $merged['fields'][$field] === $post[$field]; return array($same, policy($merged)); };
$r34_cut = function($text, $piece) { $at = strpos($text, $piece); if (false === $at) throw new Exception("Not in the text: $piece\n$text"); return substr_replace($text, '', $at, strlen($piece)); };
foreach (array('classic' => function($t) { return $t; }, 'block' => 'p') as $r34_mode => $r34_P) {
    $r34_lamp = row(whole($r34_j($r34_P('The lamp is made of brass.'), $r34_P('It weighs two kilos.')), $r34_j($r34_P('Die Lampe ist aus Messing.'), $r34_P('Der Schirm besteht aus handgewebtem Leinen'), $r34_P('Sie wiegt zwei Kilo.')), $r34_j($r34_P('La lámpara es de latón.'), $r34_P('Pesa dos kilos.'))), whole('Lamp', 'Lampe', 'Lámpara'), whole('Handmade brass lamp', 'Handgefertigte Messinglampe', 'Lámpara de latón hecha a mano'), 'product');
    check("Review 34, $r34_mode: a paragraph moved into the short description and changed there stays in its language, one entry", array(true, true), $r34_held(trip($r34_lamp, function(&$now) use ($r34_P, $r34_cut) { $now['post_content'] = $r34_cut($now['post_content'], $r34_P('Der Schirm besteht aus handgewebtem Leinen') . "\n\n"); $now['post_excerpt'] .= "\n\nDer Schirm besteht aus handgewebtem Stoff"; }), $r34_lamp, array('post_content', 'post_excerpt')));
    $r34_price = row(whole($r34_j($r34_P('The lamp is made of brass.'), $r34_P('Price 25 €'), $r34_P('It weighs two kilos.')), $r34_j($r34_P('Die Lampe ist aus Messing.'), $r34_P('Preis 25 €'), $r34_P('Sie wiegt zwei Kilo.')), $r34_j($r34_P('La lámpara es de latón.'), $r34_P('Precio 25 €'), $r34_P('Pesa dos kilos.'))), whole('Lamp', 'Lampe', 'Lámpara'));
    check("Review 34, $r34_mode: a word and a number dragged on top with another number", array(true, true), $r34_held(trip($r34_price, function(&$now) use ($r34_P, $r34_cut) { $now['post_content'] = $r34_P('Preis 30 €') . "\n\n" . $r34_cut($now['post_content'], $r34_P('Preis 25 €') . "\n\n"); }), $r34_price));
    $r34_twice = row(whole($r34_j($r34_P('Book now'), $r34_P('The lamp is made of brass.'), $r34_P('Book now')), $r34_j($r34_P('Jetzt buchen'), $r34_P('Die Lampe ist aus Messing.'), $r34_P('Jetzt buchen')), $r34_j($r34_P('Reserva ahora'), $r34_P('La lámpara es de latón.'), $r34_P('Reserva ahora'))), whole('Lamp', 'Lampe', 'Lámpara'));
    check("Review 34, $r34_mode: one of two equal lines dragged on top and changed", array(true, true), $r34_held(trip($r34_twice, function(&$now) use ($r34_P, $r34_cut) { $now['post_content'] = $r34_P('Jetzt reservieren') . "\n\n" . $r34_cut($now['post_content'], $r34_P('Jetzt buchen') . "\n\n"); }), $r34_twice));
    $r34_week = row(whole($r34_j($r34_P('The lamp is made of brass.'), $r34_P('This week only')), $r34_j($r34_P('Die Lampe ist aus Messing.'), $r34_P('Nur diese Woche')), $r34_j($r34_P('La lámpara es de latón.'), $r34_P('Solo esta semana'))), whole('Lamp', 'Lampe', 'Lámpara'));
    check("Review 34, $r34_mode: a short line typed into a paragraph that is changed in the same save", array(true, true), $r34_held(trip($r34_week, function(&$now) use ($r34_P, $r34_cut) { $now['post_content'] = str_replace($r34_P('The lamp is made of brass.'), $r34_P('The lamp is made of copper. Nur diese Woche'), $r34_cut($now['post_content'], "\n\n" . $r34_P('Nur diese Woche'))); }), $r34_week));
    $r34_gone = trip($r34_week, function(&$now) use ($r34_P, $r34_cut) { $now['post_content'] = $r34_cut($now['post_content'], "\n\n" . $r34_P('Nur diese Woche')); });
    check("Review 34, $r34_mode: a line that is only deleted goes without a question", array(false, array()), array(false !== strpos($r34_german($r34_gone), 'Nur diese Woche'), $r34_gone['questions']));
    $r34_plain = trip($r34_week, function(&$now) use ($r34_P, $r34_cut) { $now['post_content'] = str_replace($r34_P('The lamp is made of brass.'), $r34_P('The lamp is made of copper.'), $r34_cut($now['post_content'], "\n\n" . $r34_P('Nur diese Woche'))); });
    check("Review 34, $r34_mode: a line deleted while another language is edited with other words goes without a question", array(false, array()), array(false !== strpos($r34_german($r34_plain), 'Nur diese Woche'), $r34_plain['questions']));
}
$r34_items = array('Vierzig Zentimeter hoch', 'Zwei Kilo schwer', 'Drei Jahre Garantie');
$r34_ul = function(...$r34_items) { return "<!-- wp:list -->\n<ul class=\"wp-block-list\">" . implode('', array_map(function($item) { return "<!-- wp:list-item -->\n<li>$item</li>\n<!-- /wp:list-item -->"; }, $r34_items)) . "</ul>\n<!-- /wp:list -->"; };
$r34_listed = row(whole($r34_j(p('The lamp is made of brass.'), $r34_ul('Height', 'Weight')), $r34_j(p('Die Lampe ist aus Messing.'), $r34_ul(...$r34_items)), $r34_j(p('La lámpara es de latón.'), $r34_ul('Altura', 'Peso'))), whole('Lamp', 'Lampe', 'Lámpara'), whole('Handmade brass lamp', 'Handgefertigte Messinglampe', 'Lámpara de latón hecha a mano'), 'product');
check('Review 34: a list cut out of its accordion and typed into the short description as one line', array(true, true), $r34_held(trip($r34_listed, function(&$now) use ($r34_ul, $r34_items, $r34_cut) { $now['post_content'] = $r34_cut($now['post_content'], "\n\n" . $r34_ul(...$r34_items)); $now['post_excerpt'] .= "\n" . implode(' ', $r34_items); }), $r34_listed, array('post_content', 'post_excerpt')));
$r34_answered = trip($r34_week, function(&$now) use ($r34_cut) { $now['post_content'] = str_replace('The lamp is made of brass.', 'The lamp is made of copper. Nur diese Woche', $r34_cut($now['post_content'], "\n\n" . p('Nur diese Woche'))); }, array('dragged' => 'discard'));
check('Review 34: the entry is closed by its answer, and the language still has its line', array(true, array()), array(false !== strpos($r34_german($r34_answered), 'Nur diese Woche'), array_values(array_filter($r34_answered['questions'], function($q) { return '' === $q['answer']; }))));

// After review 34, decided 2027-01-02: an answer never empties a short description and never leaves an element without its end.
$r35_open = function($merged) { return array_values(array_map(function($q) { return trim($q['reason'] . ' ' . $q['language']); }, array_filter($merged['questions'], function($q) { return '' === $q['answer']; }))); };
$r35_trip = function($post, $edit, $first, $then) { $rows = copies($post); $now = array_map(function($row) { return $row['written']; }, $rows); $edit($now); $answers = array(); foreach (array($first, $then) as $choose) { $merged = qtrad_readable_merge($rows, $now, $answers); foreach ($merged['questions'] as $question) if ('' === $question['answer'] && isset($choose[$question['reason']])) $answers[$question['key']] = $choose[$question['reason']]; } return qtrad_readable_merge($rows, $now, $answers); };
$r35_lamp = row(whole("The lamp is made of brass.\n\nIt weighs two kilos.", "Die Lampe ist aus Messing.\n\nSie wiegt zwei Kilo.", "La lámpara es de latón.\n\nPesa dos kilos."), whole('Lamp', 'Lampe', 'Lámpara'), whole('Handmade brass lamp', 'Handgefertigte Messinglampe', 'Lámpara de latón hecha a mano'), 'product');
$r35_drag = function(&$now) use ($r34_cut) { $now['post_content'] = "Handgefertigte Messinglampe\n\n" . $r34_cut($now['post_content'], "Handgefertigte Messinglampe\n\n"); };
$r35_all = trip($r35_lamp, $r35_drag);
check('Review 35: the short description dragged out of its accordion to the top: text and short description stay as they were, one entry, no answer for all languages', array($r35_lamp['post_excerpt'], $r35_lamp['post_content'], true), array($r35_all['fields']['post_excerpt'], $r35_all['fields']['post_content'], policy($r35_all)));
$r35_both = trip($r35_lamp, $r35_drag, array('dragged' => 'discard'));
check('Review 35: the same, and the entry closed: nothing open, both texts as they were', array($r35_lamp['post_excerpt'], $r35_lamp['post_content'], array()), array($r35_both['fields']['post_excerpt'], $r35_both['fields']['post_content'], $r35_open($r35_both)));
$r35_one = trip($r35_lamp, $r35_drag, array('dragged' => 'all'));
check('Review 35: the same, an answer for all languages is not taken: the entry stays open and nothing changes', array($r35_lamp['post_excerpt'], $r35_lamp['post_content'], array('dragged')), array($r35_one['fields']['post_excerpt'], $r35_one['fields']['post_content'], $r35_open($r35_one)));
$r35_tel = row('[:en]' . p('The lamp is made of brass.') . '[:de]' . p('Die Lampe ist aus Messing.') . "[:]\n\n" . p('Call 555 0199 for a quote'), whole('Lamp', 'Lampe', 'Lámpara'), whole('Handmade brass lamp', 'Handgefertigte Messinglampe', 'Lámpara de latón hecha a mano'), 'product');
$r35_swap = function(&$now) use ($r34_cut) { $now['post_excerpt'] = "Call 555 0199 for a quote\n\n" . $now['post_excerpt']; $now['post_content'] = str_replace(p('Call 555 0199 for a quote'), p('Die Lampe ist aus Messing.'), $now['post_content']); $at = strrpos($now['post_content'], "\n\n" . p('Die Lampe ist aus Messing.')); $now['post_content'] = substr_replace($now['post_content'], '', $at, strlen("\n\n" . p('Die Lampe ist aus Messing.'))); };
$r35_sound = function($merged) { $sound = true; foreach (array('en', 'de', 'es') as $lang) foreach (array('post_content', 'post_excerpt') as $field) $sound = $sound && qtrad_readable_is_sound(qtrad_readable_text(qtrad_language_blocks($merged['fields'][$field]), $lang)['text']); return $sound; };
$r35_p = trip($r35_tel, $r35_swap);
check('Review 35: a common paragraph moved into the short description and a paragraph dragged to its place: no language gets an element without its end, both texts stay, one entry', array(true, $r35_tel['post_content'], $r35_tel['post_excerpt'], true), array($r35_sound($r35_p), $r35_p['fields']['post_content'], $r35_p['fields']['post_excerpt'], policy($r35_p)));
$r35_p2 = trip($r35_tel, $r35_swap, array('dragged' => 'discard'));
check('Review 35: the same, and the entry closed: nothing open, both texts as they were', array($r35_tel['post_content'], $r35_tel['post_excerpt'], array()), array($r35_p2['fields']['post_content'], $r35_p2['fields']['post_excerpt'], $r35_open($r35_p2)));
check('Review 35: the closed entry stays in the list, so that the next run does not open it again', array('discard'), array_values(array_column(array_filter($r35_p2['questions'], function($q) { return 'dragged' === $q['reason']; }), 'answer')));
// The short description and the first paragraph both dragged to the top, answered for all, then the border between the two answered.
foreach (array('post_excerpt', 'post_content') as $r35_part) {
    $r35_two = $r35_trip($r35_lamp, function(&$now) use ($r34_cut) { $now['post_content'] = "Handgefertigte Messinglampe\n\nDie Lampe ist aus Messing.\n\n" . $r34_cut($r34_cut($now['post_content'], "Handgefertigte Messinglampe\n\n"), "Die Lampe ist aus Messing.\n\n"); }, array('dragged' => 'discard'), array('part' => $r35_part));
    check("Review 35: short description and first paragraph dragged to the top, closed ($r35_part): both texts as they were, nothing open", array($r35_lamp['post_excerpt'], $r35_lamp['post_content'], array()), array($r35_two['fields']['post_excerpt'], $r35_two['fields']['post_content'], $r35_open($r35_two)));
}
// The text of a language deleted in its accordion and its short description edited: what is left is asked about, and
// the answer "text" would leave the language without a short description.
$r40_edit = function(&$now) { $now['post_content'] = str_replace("Handgefertigte Messinglampe\n\nDie Lampe ist aus Messing.\n\nSie wiegt zwei Kilo.", 'Handgefertigte Kupferlampe', $now['post_content'], $count); if (!$count) throw new Exception('Not in the text'); };
$r40_asked = trip($r35_lamp, $r40_edit);
check('Review 36: the German text deleted and its short description edited: asked where the rest belongs', array('part de'), $r35_open($r40_asked));
$r40_text = trip($r35_lamp, $r40_edit, array('part' => 'post_content'));
check('  answer "text": German keeps the short description it had, and one entry says so', array('Handgefertigte Messinglampe', array('missed de')), array(qtrad_use_language($r40_text['fields']['post_excerpt'], 'de'), $r35_open($r40_text)));
$r40_short = trip($r35_lamp, $r40_edit, array('part' => 'post_excerpt'));
check('  answer "short description": German has the edited one, nothing open', array('Handgefertigte Kupferlampe', array()), array(qtrad_use_language($r40_short['fields']['post_excerpt'], 'de'), $r35_open($r40_short)));
// After review 37 of the rule for moved text.
$r40_trip = function($post, $edit, $beside = null) { $rows = copies($post); $now = array_map(function($row) { return $row['written']; }, $rows); $edit($now); return qtrad_readable_merge($rows, $now, array(), array(), null === $beside ? array() : array('post_excerpt' => $beside)); };
$r40_why = function($merged) { return array_values(array_map(function($q) { return $q['reason']; }, $merged['questions'])); };
$r40_sw = function($from, $to) { return function(&$now) use ($from, $to) { foreach ((array) $from as $i => $one) { $count = 0; $now['post_content'] = str_replace($one, ((array) $to)[$i], $now['post_content'], $count); if (!$count) throw new Exception("Not in the text: $one"); } }; };
// Edits made where the text stands, which looked like moved text.
$r40_m = $r40_trip($r35_lamp, function(&$now) { $now['post_excerpt'] = 'Brass lamp, made by hand.'; $now['post_content'] = str_replace('It weighs two kilos.', "It weighs two kilos.\n\nIt comes with a handmade shade.", $now['post_content']); });
check('Review 37: the English short description and the English text both reworded in one save: merged, nothing asked', array(array(), 'Brass lamp, made by hand.', true), array($r40_why($r40_m), qtrad_use_language($r40_m['fields']['post_excerpt'], 'en'), false !== strpos(qtrad_use_language($r40_m['fields']['post_content'], 'en'), 'handmade shade')));
$r40_name = row(whole("The Aurora lamp is made of brass.\n\nIt weighs two kilos.", "Die Lampe ist aus Messing.\n\nSie wiegt zwei Kilo.", "La lámpara es de latón.\n\nPesa dos kilos."));
$r40_m = $r40_trip($r40_name, $r40_sw(array('The Aurora lamp is made', 'Sie wiegt zwei Kilo.'), array('The lamp is made', "Sie wiegt zwei Kilo.\n\nAurora heißt die ganze Serie.")));
check('  a name taken out of an English sentence and used in a new German one: merged, nothing asked', array(array(), true, true), array($r40_why($r40_m), false !== strpos(qtrad_use_language($r40_m['fields']['post_content'], 'de'), 'Aurora heißt'), false === strpos(qtrad_use_language($r40_m['fields']['post_content'], 'en'), 'Aurora')));
$r40_long = function($lang, $n) { $list = array(); for ($i = 0; $i < $n; $i++) { $words = array(); for ($k = 0; $k < 14; $k++) $words[] = $lang . chr(97 + ($i * 7 + $k * 3) % 26) . chr(97 + ($i + $k * 5) % 26) . chr(97 + ($i * 3 + $k) % 26) . 'o'; $list[] = implode(' ', $words) . '.'; } return $list; };
$r40_page = array('en' => $r40_long('en', 80), 'de' => $r40_long('de', 80), 'es' => $r40_long('es', 80));
$r40_start = microtime(true);
$r40_m = $r40_trip(row(whole(implode("\n\n", $r40_page['en']), implode("\n\n", $r40_page['de']), implode("\n\n", $r40_page['es']))), function(&$now) use ($r40_page) { foreach (array('en', 'de') as $lang) foreach ($r40_page[$lang] as $i => $line) $now['post_content'] = str_replace($line, strrev(substr($line, 0, -1)) . '.', $now['post_content']); });
check('  eighty paragraphs rewritten where they stand in two languages: not taken for moved text, and in less than ten seconds', array(false, true), array(in_array('dragged', $r40_why($r40_m), true), microtime(true) - $r40_start < 10));
// Moved text the check did not see.
$r40_m = $r40_trip($r35_lamp, $r40_sw(array("Sie wiegt zwei Kilo.\n\n", '<h3 class="qtrad-title">Lámpara</h3>'), array('', '<h3 class="qtrad-title">Lámpara Sie wiegt zwei Kilo.</h3>')));
check('Review 37: a German line typed into the heading with the Spanish title: the post stays as it was, one entry', true, policy($r40_m));
$r40_m = $r40_trip($r35_lamp, $r40_sw(array("Sie wiegt zwei Kilo.\n\n", '<h3 class="qtrad-title">Lampe</h3>'), array('', '<h3 class="qtrad-title">Lampe Sie wiegt zwei Kilo.</h3>')));
check('  into the heading with its own title: the post stays as it was, one entry', true, policy($r40_m));
$r40_nr = row(whole("The lamp is made of brass.\n\nIt weighs two kilos.", "Die Lampe ist aus Messing.\n\nNr. 7 ab 9 €\n\nSie wiegt zwei Kilo.", "La lámpara es de latón.\n\nPesa dos kilos."));
$r40_m = $r40_trip($r40_nr, $r40_sw(array("Nr. 7 ab 9 €\n\n", 'It weighs two kilos.'), array('', 'It weighs two kilos. Nr. 7 ab 9 €')));
check('  a German line without a word of three letters typed at the end of an English paragraph: the post stays as it was, one entry', true, policy($r40_m));
foreach (array('a synced pattern' => '<!-- wp:block {"ref":112} /-->', 'a separator' => "<!-- wp:separator -->\n<hr class=\"wp-block-separator has-alpha-channel-opacity\"/>\n<!-- /wp:separator -->", 'a picture with its address in single quotes' => "<!-- wp:html -->\n<img src='/lamp.jpg' alt=''>\n<!-- /wp:html -->") as $r40_n => $r40_block) {
    $r40_post = row(whole(p('The lamp is made of brass.'), p('Die Lampe ist aus Messing.') . "\n\n" . $r40_block . "\n\n" . p('Sie wiegt zwei Kilo.'), p('La lámpara es de latón.')));
    $r40_m = $r40_trip($r40_post, function(&$now) use ($r40_block) { $at = strpos($now['post_content'], $r40_block); if (false === $at) throw new Exception('Not in the text'); $now['post_content'] = $r40_block . "\n\n" . substr_replace($now['post_content'], '', $at, strlen($r40_block . "\n\n")); });
    check("  $r40_n dragged out of the German accordion to the top: the post stays as it was, one entry", true, policy($r40_m));
}
$r40_m = $r40_trip($r35_lamp, $r40_sw("Handgefertigte Messinglampe\n\nDie Lampe ist aus Messing.", "die Lampe ist aus Messing.\n\nHandgefertigte Messinglampe"));
check('  a line moved above the short description in its accordion, with a small letter now: the post stays as it was, one entry', true, policy($r40_m));
// Cross-check of the failures reported before the rule, 2027-01-02: those that had no test of their own under it.
$x_block = row(whole(p('The lamp is made of brass.') . "\n\n" . p('It weighs two kilos.'), p('Die Lampe ist aus Messing.') . "\n\n" . p('Sie wiegt zwei Kilo.'), p('La lámpara es de latón.') . "\n\n" . p('Pesa dos kilos.')), whole('Lamp', 'Lampe', 'Lámpara'), whole('Handmade brass lamp', 'Handgefertigte Messinglampe', 'Lámpara de latón hecha a mano'), 'product');
$x_m = $r40_trip($x_block, function(&$now) { $at = strpos($now['post_content'], 'Handgefertigte Messinglampe'); if (false === $at) throw new Exception('Not in the text'); $from = strrpos(substr($now['post_content'], 0, $at), '<!-- wp:'); $to = strpos($now['post_content'], '-->', strpos($now['post_content'], '<!-- /wp:', $at)) + 3; $block = substr($now['post_content'], $from, $to - $from); $now['post_content'] = $block . "\n\n" . substr($now['post_content'], 0, $from) . ltrim(substr($now['post_content'], $to)); });
check('Review 34 (b): the German short description of a product in blocks dragged to the top: both stay as they were, one entry', true, policy($x_m));
$x_words = row(whole("The lamp is made of brass.\n\nIt weighs two kilos.", "Die Lampe ist aus Messing und kommt mit drei Jahren Garantie zu Ihnen.\n\nSie wiegt zwei Kilo.", "La lámpara es de latón.\n\nPesa dos kilos."));
$x_m = $r40_trip($x_words, $r40_sw(array(' und kommt mit drei Jahren Garantie zu Ihnen', 'The lamp is made of brass.'), array('', "drei Jahren Garantie\n\nThe lamp is made of brass.")));
check('Review 34 (e): three words cut out of a longer German paragraph and pasted on top: the post stays as it was, one entry', true, policy($x_m));
$x_m = $r40_trip($x_words, $r40_sw(array('Messing und', 'The lamp is made of brass.'), array('und', 'The lamp is made of brass. Messing')));
check('  one word cut out of a sentence and typed into another one is an edit in both, as decided: merged, nothing asked', array(array(), false, true), array($r40_why($x_m), false !== strpos(qtrad_use_language($x_m['fields']['post_content'], 'de'), 'Messing'), false !== strpos(qtrad_use_language($x_m['fields']['post_content'], 'en'), 'brass. Messing')));
$x_common = row(whole('The lamp is made of brass.', "Die Lampe ist aus Messing.\n\nSie wiegt zwei Kilo.", 'La lámpara es de latón.') . "\n\nCall 555 0199 for a quote", whole('Lamp', 'Lampe', 'Lámpara'), whole('Handmade brass lamp', 'Handgefertigte Messinglampe', 'Lámpara de latón hecha a mano'), 'product');
$x_m = $r40_trip($x_common, function(&$now) use ($r34_cut) { $now['post_content'] = str_replace('Die Lampe ist aus Messing.', "Die Lampe ist aus Messing.\n\nNeu bei uns im Laden.", $r34_cut($r34_cut($now['post_content'], "\n\nSie wiegt zwei Kilo."), "\n\nCall 555 0199 for a quote")); $now['post_excerpt'] .= "\n\nSie wiegt drei Kilo.\n\nCall 555 0199 for a quote"; });
check('Review 35 (2): a German paragraph moved into the short description and changed, a new German paragraph typed, and the common paragraph moved there too: both stay as they were, one entry', true, policy($x_m));
// A short description without languages, which qTrad never wrote.
$r40_plain = row(whole("Handmade brass lamp with a linen shade\n\nIt weighs two kilos.", "Die Lampe ist aus Messing.\n\nSie wiegt zwei Kilo.", "La lámpara es de latón.\n\nPesa dos kilos."), whole('Lamp', 'Lampe', 'Lámpara'), 'Handmade brass lamp with a linen shade', 'product');
$r40_m = $r40_trip($r40_plain, $r40_sw('Handmade brass lamp with a linen shade', 'A lamp for your desk'), $r40_plain['post_excerpt']);
check('Review 37: a line like the short description without languages reworded, the short description not touched: merged, nothing asked', array(array(), true), array($r40_why($r40_m), false !== strpos(qtrad_use_language($r40_m['fields']['post_content'], 'en'), 'A lamp for your desk')));
$r40_m = $r40_trip($r40_plain, $r40_sw("\n\nSie wiegt zwei Kilo.", ''), "Handmade brass lamp with a linen shade\n\nsie wiegt zwei Kilo.");
check('  a German line moved into that short description, with a small letter now: the text stays as it was, one entry', true, policy($r40_m));
$r40_m = $r40_trip($r35_lamp, function(&$now) use ($r34_cut) { $now['post_content'] = $r34_cut($now['post_content'], "\n\nSie wiegt zwei Kilo."); $now['post_excerpt'] .= "\n\nSie wiegt zwei Kilo. \xff"; });
check('  a German line moved into a short description that cannot be read as text now: the text stays as it was', array($r35_lamp['post_content'], true), array($r40_m['fields']['post_content'], in_array('dragged', $r40_why($r40_m), true)));
// A line dragged on top and changed so that no word of three letters stays.
foreach (array('25 €' => '30 €', 'Ab 9 €' => 'Ab 10 €', 'Ausverkauft' => 'Fast ausverkauft', 'Öl' => 'Öle', 'Handgemacht in Berlin' => 'Hand gemacht in Hamburg') as $r35_from => $r35_to) {
    $r35_line = row(whole("The lamp is made of brass.\n\nLine\n\nIt weighs two kilos.", "Die Lampe ist aus Messing.\n\n$r35_from\n\nSie wiegt zwei Kilo.", "La lámpara es de latón.\n\nLínea\n\nPesa dos kilos."), whole('Lamp', 'Lampe', 'Lámpara'));
    check("Review 35: \"$r35_from\" dragged on top as \"$r35_to\": the text stays as it was, one entry", array(true, true), $r34_held(trip($r35_line, function(&$now) use ($r34_cut, $r35_from, $r35_to) { $now['post_content'] = "$r35_to\n\n" . $r34_cut($now['post_content'], "$r35_from\n\n"); }), $r35_line));
}
foreach (array('discard') as $r35_answer) {
    $r35_other = trip($r35_tel, $r35_swap, array('dragged' => $r35_answer));
    check("Review 35: the same, answer \"$r35_answer\": sound in every language, nothing open", array(true, array()), array($r35_sound($r35_other), $r35_open($r35_other)));
}

function dump() { global $wpdb, $first; return $wpdb->get_results("SELECT * FROM {$wpdb->posts} WHERE ID > $first ORDER BY ID", ARRAY_A); }
function originals() { global $wpdb; return $wpdb->get_results("SELECT object_id, field, language, original, written, state FROM {$wpdb->prefix}qtrad_originals ORDER BY object_id, field", ARRAY_A); }
function set($id, $texts) { global $wpdb; $wpdb->update($wpdb->posts, $texts, array('ID' => $id)); }
function get($id, $field = 'post_content') { return qtrad_readable_stored_post($id)[$field]; }
function edit($id, $from, $to, $field = 'post_content') { $text = get($id, $field); if (strpos($text, $from) === false) throw new Exception("Not in post $id: $from"); set($id, array($field => str_replace($from, $to, $text))); }
$original = dump();
$forward = function() use ($first) { qtrad_readable_save($first, 50); qtrad_readable_write(0, 50); };
$back = function() { return qtrad_readable_restore(0, 50); };
$reset = function() use ($original, $first, $forward) { global $wpdb; $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); $wpdb->query("DELETE FROM {$wpdb->posts} WHERE ID > $first"); foreach ($original as $post) $wpdb->insert($wpdb->posts, $post); $forward(); };
$hooks = array();
foreach (array('save_post', 'pre_post_update', 'post_updated', 'transition_post_status', 'wp_insert_post') as $hook) add_action($hook, function() use (&$hooks, $hook) { $hooks[] = $hook; });

$forward(); $converted = dump(); $kept = originals();
check('R1 converted', array(true, 6), array($converted !== $original, count(array_unique(array_column($kept, 'object_id')))));
$report = $back();
check('R1 restored: every column is what it was, no copies left, no save hooks', array(array('next' => 0, 'written' => 6, 'review' => array(), 'skipped' => array()), $original, array(), array()), array($report, dump(), originals(), $hooks));
$forward();
check('R3 converted again: the same', array($converted, $kept), array(dump(), originals()));
edit($ids[0], 'Two', 'Second'); edit($ids[1], 'Zwei', 'Zweitens'); set($ids[4], array('post_content' => str_replace('Book', 'Books', get($ids[4]))));
$back();
$round = array(str_replace('Two', 'Second', $three['post_content']), str_replace('Zwei', 'Zweitens', $plain['post_content']));
check('R4 first round', array($round, true), array(array(get($ids[0]), get($ids[1])), strpos(get($ids[4]), 'Books 😀 \\ \' " %s<!--:--><!--:de-->Buch ÄÖÜß') !== false));
$forward(); edit($ids[0], 'Zwei', 'Zweitens'); edit($ids[1], 'Two', 'Second'); $back();
check('R4 second round', array(str_replace('Zwei', 'Zweitens', $round[0]), str_replace('Two', 'Second', $round[1]), array()), array(get($ids[0]), get($ids[1]), originals()));
$pages = 0; $reset(); $next = 0;
do { $part = qtrad_readable_restore($next, 1); $next = $part['next']; } while ($next && ++$pages < 20);
check('One post at a time', $original, dump());
$index = get_post_meta($ids[0], '_qtrad_available_languages', true);
check('The languages of the post are known again', '|en|de|es|', $index);

// M19 to M21, R5.
$reset(); $wpdb->delete($wpdb->posts, array('ID' => $ids[0])); $report = $back(); $was = originals(); $count = qtrad_originals_count(); qtrad_originals_delete();
check('M19 deleted post: listed, its copies go with "Delete originals"', array(array(array($ids[0], '', 'deleted')), 3, 3, array(), array_slice($original, 1)), array($report['skipped'], count($was), $count['other'], originals(), dump()));
$reset(); $new = $original[3]; unset($new['ID']); $new['post_content'] = 'Written without qTrad'; $new['post_title'] = 'New'; $wpdb->insert($wpdb->posts, $new); $new['ID'] = (string) $wpdb->insert_id;
$back(); qtrad_readable_rebuild_posts($first);
check('M20 a new post is not touched', array('Written without qTrad', 'New'), array(get($new['ID']), get($new['ID'], 'post_title')));
$reset(); $copy = $converted[0]; unset($copy['ID']); $copy['post_content'] = str_replace('Zwei', 'Zweitens', $copy['post_content']); $wpdb->insert($wpdb->posts, $copy); $copy = (int) $wpdb->insert_id;
$back(); $report = qtrad_readable_rebuild_posts($first);
check('M21 a duplicate is made from its accordions', array(1, str_replace('Zwei', 'Zweitens', $three['post_content']), $three['post_title'], array()), array($report['written'], get($copy), get($copy, 'post_title'), originals()));
$reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals");
$report = qtrad_readable_rebuild_posts($first);
check('R5 the table is lost: posts come from their accordions', array($three['post_content'], $three['post_title'], 'Short', $plain['post_content'], $plain['post_title']), array(get($ids[0]), get($ids[0], 'post_title'), get($ids[0], 'post_excerpt'), get($ids[1]), get($ids[1], 'post_title')));
check('  all of them, and none twice', array(5, 0, false), array($report['written'], qtrad_readable_rebuild_posts($first)['written'], strpos(implode(array_column(array_slice(dump(), 0, 5), 'post_content')), 'qtrad-')));
$reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); update_option('qtranslate_default_language', 'de'); qtrad_reset_config();
check('Another default language since: the copy knows which language is on top', array('done', $three['post_content']), array(qtrad_readable_rebuild_post($ids[0]), get($ids[0])));
update_option('qtranslate_default_language', 'en'); qtrad_reset_config();
$reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_content' => str_replace(' qtrad-main-en', '', get($ids[0])))); $nameless = get($ids[0]); update_option('qtranslate_default_language', 'de'); qtrad_reset_config();
$state = qtrad_readable_rebuild_post($ids[0]); $question = qtrad_readable_questions($ids[0]);
check('R5 with another default language: which language is on top is asked', array('review', array('main'), array('en', 'discard'), $nameless), array($state, array_column($question, 'reason'), $question[0]['answers'], get($ids[0])));
check('  answered', array('done', $three['post_content'], array()), array(qtrad_readable_answer($ids[0], $question[0]['key'], 'en'), get($ids[0]), originals()));
update_option('qtranslate_default_language', 'en'); qtrad_reset_config();

// R6: damaged copies.
foreach (array('one byte changed' => "original = CONCAT('x', SUBSTRING(original, 2))", 'cut off' => 'original = LEFT(original, 5)', 'another character set' => "original = CONVERT(CONVERT(original USING latin1) USING utf8mb4)", 'readable version changed' => "written = CONCAT(written, ' ')", 'places changed' => "map = '{}'", 'checksum missing' => "original_hash = ''", 'language changed' => "language = 'de'", 'state cut off' => "state = 'writte'") as $label => $damage) {
    $reset(); $wpdb->query("UPDATE {$wpdb->prefix}qtrad_originals SET $damage WHERE object_id = {$ids[4]} AND field = 'post_content'"); $wpdb->query("UPDATE {$wpdb->prefix}qtrad_originals SET $damage WHERE object_id = {$ids[0]} AND field = 'post_content'");
    if ('another character set' === $label) $wpdb->query("UPDATE {$wpdb->prefix}qtrad_originals SET original_hash = 'x' WHERE object_id = {$ids[0]} AND field = 'post_content'"); // Nothing but ASCII in it.
    $was = originals(); $report = $back(); $stored = dump();
    check("R6 $label: not written back, not deleted, all other fields are restored", array(array(array($ids[0], 'post_content', 'damaged'), array($ids[4], 'post_content', 'damaged')), array_values(array_filter($was, function($row) use ($ids) { return in_array((int) $row['object_id'], array($ids[0], $ids[4]), true) && $row['field'] === 'post_content'; })), $converted[0]['post_content'], $three['post_title'], $converted[4]['post_content'], array_slice($original, 1, 3)), array($report['skipped'], originals(), $stored[0]['post_content'], $stored[0]['post_title'], $stored[4]['post_content'], array_slice($stored, 1, 3)));
}
check('  only then can the post be made from its accordions instead', array('pending', 'done', $three['post_content'], $three['post_title']), (function() use ($ids) { return array(qtrad_readable_rebuild_post($ids[0]), qtrad_readable_rebuild_post($ids[0], true), get($ids[0]), get($ids[0], 'post_title')); })());

// R7: deleting the copies.
$reset();
set($ids[0], array('post_content' => get($ids[0]) . "\n\n" . p('Wohin'))); qtrad_readable_restore_post($ids[0]);
$wpdb->query("UPDATE {$wpdb->prefix}qtrad_originals SET original = 'x', state = 'saved' WHERE object_id = {$ids[2]}");
qtrad_originals_set_state(qtrad_originals_claim('post', $ids[3]), 'saved'); // Readable all the same: needed.
qtrad_originals_set_state(qtrad_originals_claim('post', $ids[4]), 'saved'); set($ids[4], array('post_content' => $original[4]['post_content']));
$count = qtrad_originals_count(); $was = originals();
check('R7 counted', array(1, 1, 1), array($count['questions'], $count['damaged'], $count['other']));
qtrad_originals_delete();
check('R7 the first confirmation leaves them', array_values(array_filter($was, function($row) use ($ids) { return (int) $row['object_id'] !== $ids[4]; })), originals());
qtrad_originals_delete(true);
check('R7 the second does not', array(), originals());

// R9: questions in the database.
$reset(); set($ids[0], array('post_content' => str_replace('Two', 'Second', get($ids[0])) . "\n\n" . p('Wohin'))); $report = $back();
$merged_text = str_replace('Two', 'Second', $three['post_content']);
$question = qtrad_readable_questions($ids[0]);
check('R9 what is certain is merged, the rest waits with its text', array(array($ids[0]), $merged_text, array(array('loose', p('Wohin')))), array($report['review'], get($ids[0]), array_map(function($q) { return array($q['reason'], $q['new']); }, $question)));
check('R9 it waits through another run', array($merged_text, $question, array('next' => 0, 'written' => 0, 'review' => array($ids[0]), 'skipped' => array())), (function() use ($back, $ids) { $report = $back(); return array(get($ids[0]), qtrad_readable_questions($ids[0]), $report); })());
check('R9 and a conversion leaves the post alone', array(array(array($ids[0], '', 'pending')), $merged_text), (function() use ($first, $ids) { $report = qtrad_readable_save($first, 1); return array($report['skipped'], get($ids[0])); })());
check('R9 only its answers count', array('invalid', 'invalid'), array(qtrad_readable_answer($ids[0], $question[0]['key'], 'fr'), qtrad_readable_answer($ids[0], 'x', 'de')));
check('R9 answered', array('done', str_replace(p('Zwei'), p('Zwei') . "\n\n" . p('Wohin'), $merged_text), 0), array(qtrad_readable_answer($ids[0], $question[0]['key'], 'de'), get($ids[0]), count(array_filter(originals(), function($row) use ($ids) { return (int) $row['object_id'] === $ids[0]; }))));
$ask = function() use ($reset, $ids, $back) { $reset(); set($ids[0], array('post_content' => get($ids[0]) . "\n\n" . p('Wohin'))); $back(); return qtrad_readable_questions($ids[0])[0]['key']; };
$key = $ask(); set($ids[0], array('post_content' => str_replace('One', 'Later', get($ids[0]))));
check('R9 another language edited since: both are there', array('done', array('de' => "$de\n\n" . p('Wohin'), 'en' => str_replace('One', 'Later', $en), 'es' => $es)), array(qtrad_readable_answer($ids[0], $key, 'de'), texts(array('fields' => array('post_content' => get($ids[0])), 'questions' => array()))));
$key = $ask(); set($ids[0], array('post_content' => str_replace('Eins', 'Später', get($ids[0])))); $edited_de = str_replace('Eins', 'Später', $de);
check('R9 the same language edited since at another place: both are there', array('done', array('de' => "$edited_de\n\n" . p('Wohin'), 'en' => $en, 'es' => $es)), array(qtrad_readable_answer($ids[0], $key, 'de'), texts(array('fields' => array('post_content' => get($ids[0])), 'questions' => array()))));
$key = $ask(); set($ids[0], array('post_content' => str_replace(p('Zwei'), p('Zwei') . "\n\n" . p('Danach'), get($ids[0])))); $was = get($ids[0]);
check('R9 a paragraph written at the end of the same language since: the answer goes below it', array('done', "$de\n\n" . p('Danach') . "\n\n" . p('Wohin')), array(qtrad_readable_answer($ids[0], $key, 'de'), qtrad_readable_text(qtrad_language_blocks(get($ids[0])), 'de')['text']));
$reset(); set($ids[0], array('post_content' => preg_replace('~\s*<!-- wp:details \{"className":"qtrad-translation qtrad-lang-es"\} -->.*?<!-- /wp:details -->~s', '', get($ids[0])))); $back(); $key = array_column(qtrad_readable_questions($ids[0]), 'key', 'reason')['removed']; set($ids[0], array('post_content' => str_replace('Uno', 'Uno solo', get($ids[0])))); $was = get($ids[0]);
check('R9 a language to be removed has been edited since: refused, still open', array('edited', $was, array('')), array(qtrad_readable_answer($ids[0], $key, 'remove'), get($ids[0]), array_column(qtrad_readable_questions($ids[0]), 'answer')));
$reset(); set($ids[2], array('post_content' => str_replace('id="1"', 'id="2"', get($ids[2])) . "\n\n" . p('Wohin'))); $back(); $question = array_column(qtrad_readable_questions($ids[2]), null, 'reason');
$one = qtrad_readable_answer($ids[2], $question['repeated']['key'], 'all'); $between = array(get($ids[2]), array_column(array_filter(qtrad_readable_questions($ids[2]), function($q) { return '' === $q['answer']; }), 'reason')); $two = qtrad_readable_answer($ids[2], $question['loose']['key'], 'discard');
check('R9 two questions, one after the other', array('review', array(str_replace('id="1"', 'id="2"', $twin['post_content']), array('loose')), 'done', str_replace('id="1"', 'id="2"', $twin['post_content'])), array($one, $between, $two, get($ids[2])));

// Interruptions: before and after every single write.
class Interrupted extends Exception {}
function interrupt($at, $after, $run) {
    global $wpdb;
    $count = 0; $stop = false;
    $filter = function($query) use (&$count, &$stop, $at, $after, $wpdb) {
        if ($stop) throw new Interrupted();
        if (preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)/i', $query) && (strpos($query, 'qtrad_originals') || strpos($query, "UPDATE {$wpdb->posts} SET") === 0) && ++$count === $at) {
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
$edits = function() use ($ids) { edit($ids[0], 'Two', 'Second'); edit($ids[0], 'Titel', 'Neuer Titel'); set($ids[1], array('post_content' => str_replace('Zwei', 'Zweitens', get($ids[1])) . "\n\nWohin")); };
$reviews = function() use ($ids) { return array_map(function($id) { return array_map(function($q) { return array($q['reason'], $q['new'], $q['answer']); }, qtrad_readable_questions($id)); }, $ids); };
$reset(); $edits(); $back(); $wanted = dump(); $open = $reviews(); $copies = originals();
check('Restored with edits', array($original[2], true, 1), array($wanted[2], strpos($wanted[0]['post_title'], 'Neuer Titel') !== false, count($open[1])));
foreach (array('before' => false, 'after' => true) as $label => $after) {
    $bad = $lost = $again = array();
    for ($at = 1; $at < 200; $at++) {
        $reset(); $edits(); $edited = dump();
        $done = interrupt($at, $after, $back);
        foreach (dump() as $i => $post) if ($post !== $edited[$i] && $post !== $wanted[$i]) $lost[] = $at;
        $back();
        if (dump() !== $wanted || $reviews() !== $open || originals() !== $copies) $bad[] = $at;
        if ($done) break;
        // Made readable once more before it was finished.
        $reset(); $edits(); interrupt($at, $after, $back);
        $forward(); $back();
        if (dump() !== $wanted || $reviews() !== $open) $again[] = $at;
    }
    check("I4 restore stopped $label each write: no post is half restored, going on gives the same", array(true, array(), array()), array($at > 10 && $at < 200, $lost, $bad));
    check("I4 stopped $label each write, converted again, restored", array(), $again);
}
// Answers.
$ready = function() use ($reset, $edits, $back, $ids) { $reset(); $edits(); $back(); return qtrad_readable_questions($ids[1])[0]['key']; };
$key = $ready(); qtrad_readable_answer($ids[1], $key, 'de'); $wanted = dump(); $bad = array();
for ($at = 1; $at < 50; $at++) {
    $done = false;
    foreach (array(false, true) as $after) {
        $ready(); $done = interrupt($at, $after, function() use ($ids, $key) { qtrad_readable_answer($ids[1], $key, 'de'); });
        $back(); if (qtrad_readable_questions($ids[1])) qtrad_readable_answer($ids[1], $key, 'de');
        if (dump() !== $wanted || originals()) $bad[] = $at;
    }
    if ($done) break;
}
check('An interrupted answer is finished by the next run', array(true, array()), array($at > 2 && $at < 50, $bad));
$bad = array();
for ($at = 1; $at < 50; $at++) {
    $done = false;
    foreach (array(false, true) as $after) {
        $reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals");
        $done = interrupt($at, $after, function() use ($ids) { qtrad_readable_rebuild_post($ids[0]); });
        $back(); qtrad_readable_rebuild_posts($ids[0] - 1);
        if (get($ids[0]) !== $three['post_content'] || get($ids[0], 'post_title') !== $three['post_title'] || in_array($ids[0], array_map('intval', array_column(originals(), 'object_id')), true)) $bad[] = $at;
    }
    if ($done) break;
}
check('So is a post made from its accordions', array(true, array()), array($at > 3 && $at < 50, $bad));

// Edited while it runs.
$race = function($text, $times = 1) use ($wpdb, $ids) {
    $filter = function($query) use (&$filter, &$times, $wpdb, $ids, $text) {
        static $busy = false;
        if (!$busy && $times > 0 && strpos($query, "UPDATE {$wpdb->posts} SET") === 0 && strpos($query, "ID = {$ids[0]} ") !== false) {
            $times--; $busy = true; edit($ids[0], $text[0], $text[1] . ($times ? $text[0] : '')); $busy = false;
        }
        return $query;
    };
    add_filter('query', $filter);
    return $filter;
};
$reset(); $filter = $race(array('Two', 'Second')); $back(); remove_filter('query', $filter);
check('Saved at the moment of writing: that text is merged', array(str_replace('Two', 'Second', $three['post_content']), 0), array(get($ids[0]), count(originals())));
$reset(); $filter = $race(array('Two', 'x'), 9); $report = $back(); remove_filter('query', $filter);
check('Saved again and again: listed, nothing lost', array(array(array($ids[0], '', 'edited')), 3, true), array($report['skipped'], count(originals()), strpos(get($ids[0]), 'qtrad-lang-de') !== false));
$back();
check('  and restored by the next run', array(str_replace('Two', 'xxxTwo', $three['post_content']), array()), array(get($ids[0]), originals()));

// Stopped after writing, then edited with qTrad on.
$reset(); $filter = function($query) use ($wpdb) { if (strpos($query, "DELETE FROM {$wpdb->prefix}qtrad_originals") === 0) throw new Interrupted(); return $query; };
add_filter('query', $filter); try { qtrad_readable_restore_post($ids[0]); } catch (Interrupted $e) {} remove_filter('query', $filter);
set($ids[0], array('post_content' => str_replace('One', 'Later', $three['post_content']))); $back();
check('Edited after an interrupted restore: kept, original kept until looked at', array(str_replace('One', 'Later', $three['post_content']), array('changed'), 3), array(get($ids[0]), array_column(qtrad_readable_questions($ids[0]), 'reason'), count(originals())));
check('  closed', array('done', str_replace('One', 'Later', $three['post_content']), array()), array(qtrad_readable_answer($ids[0], qtrad_readable_questions($ids[0])[0]['key'], 'discard'), get($ids[0]), originals()));

$reset(); try { add_filter('query', $filter); qtrad_readable_restore_post($ids[0]); } catch (Interrupted $e) {} remove_filter('query', $filter);
$forward();
check('Converted again after an interrupted restore: the post is not left out', $converted[0], dump()[0]);
$reset(); $alter = function($query) use ($wpdb) { return strpos($query, "UPDATE {$wpdb->posts} SET") === 0 ? str_replace('[:de]', '[:de] ', $query) : $query; };
add_filter('query', $alter); $state = qtrad_readable_restore_post($ids[0]); remove_filter('query', $alter);
check('Not stored as sent: the original stays, somebody has to look', array('review', array('changed', 'changed', 'changed'), 3), array($state['state'], array_column(qtrad_readable_questions($ids[0]), 'reason'), count(array_filter(originals(), function($row) use ($ids) { return (int) $row['object_id'] === $ids[0]; }))));

// The post is written, but the answer of the database gets lost: wpdb sends the statement again, which finds nothing to change.
$reset(); edit($ids[0], 'Two', 'Second'); set($ids[0], array('post_content' => get($ids[0]) . "\n\n" . p('Wohin')));
$twice = function($query) use (&$twice, $wpdb) { if (strpos($query, "UPDATE {$wpdb->posts} SET") === 0) { remove_filter('query', $twice); $wpdb->query($query); } return $query; };
add_filter('query', $twice); $state = qtrad_readable_restore_post($ids[0]);
check('Written without an answer: the question stays', array('review', array(p('Wohin')), str_replace('Two', 'Second', $three['post_content'])), array($state['state'], array_column(qtrad_readable_questions($ids[0]), 'new'), get($ids[0])));
// Stopped before the cache was cleared.
foreach (array('qtrad_readable_restore_post' => $three['post_content'], 'qtrad_readable_write_post' => $converted[0]['post_content']) as $run => $text) {
    $reset(); if ('qtrad_readable_write_post' === $run) { qtrad_readable_undo_post($ids[0]); qtrad_readable_save($ids[0] - 1, 1); }
    get_post($ids[0]); $stale = wp_cache_get($ids[0], 'posts');
    $stop = function($query) use ($wpdb) { static $on = false; if ($on) { throw new Interrupted(); } $on = strpos($query, "UPDATE {$wpdb->posts} SET") === 0; return $query; };
    add_filter('query', $stop); try { $run($ids[0]); } catch (Interrupted $e) {} remove_filter('query', $stop);
    wp_cache_set($ids[0], $stale, 'posts'); $run($ids[0]);
    check("$run stopped before the cache was cleared: no old text afterwards", array($text, $text), array(get($ids[0]), get_post($ids[0])->post_content));
}
// Title and excerpt are intact, the original of the content is not.
$french = '[:en]Title[:de]Titel[:fr]Titre[:]'; $reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_title' => $french) + array_intersect_key($original[0], array('post_content' => 1, 'post_excerpt' => 1))); $forward();
$wpdb->query("UPDATE {$wpdb->prefix}qtrad_originals SET original = 'x' WHERE object_id = {$ids[0]} AND field = 'post_content'");
check('Made from its accordions, title and excerpt from their originals', array('done', $french, $three['post_excerpt'], $three['post_content'], array()), (function() use ($ids) { return array(qtrad_readable_rebuild_post($ids[0], true), get($ids[0], 'post_title'), get($ids[0], 'post_excerpt'), get($ids[0]), array_values(array_filter(originals(), function($row) use ($ids) { return (int) $row['object_id'] === $ids[0]; }))); })());
// A damaged title does not stand in the way of the content, and can be given up.
$reset(); set($ids[0], array('post_content' => get($ids[0]) . "\n\n" . p('Wohin'))); $wpdb->query("UPDATE {$wpdb->prefix}qtrad_originals SET original = 'x' WHERE object_id = {$ids[0]} AND field = 'post_title'"); $back();
$list = array(); foreach (qtrad_readable_questions($ids[0]) as $question) $list[] = array($question['reason'], $question['old'], qtrad_readable_answer($ids[0], $question['key'], $question['reason'] === 'loose' ? 'de' : 'discard')); usort($list, function($one, $two) { return strcmp($one[0] . $one[1], $two[0] . $two[1]); });
check('An answer next to a damaged copy: its translations are shown before they go', array(array(array('loose', ''), array('title', 'Titel'), array('title', 'Título')), 'done', 1, array('post_title'), 'done', array()), array(array_map(function($one) { return array_slice($one, 0, 2); }, $list), array_slice(array_column($list, 2), -1)[0] === 'invalid' ? 'invalid' : 'done', substr_count(get($ids[0]), 'Wohin'), array_column(originals(), 'field'), qtrad_readable_rebuild_post($ids[0], true), originals()));
$reset(); $wpdb->query("UPDATE {$wpdb->prefix}qtrad_originals SET original = 'x' WHERE object_id = {$ids[0]} AND field = 'post_title'"); $back();
check('A damaged title and nothing edited: its translations are shown too', array('Titel', 'Título'), array_column(qtrad_readable_questions($ids[0]), 'old')); foreach (qtrad_readable_questions($ids[0]) as $question) qtrad_readable_answer($ids[0], $question['key'], 'discard'); qtrad_readable_rebuild_post($ids[0], true);
// The site has moved since the question was opened.
$link = home_url('/x'); $reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_content' => str_replace(array('Eins', 'One'), array("<a href=\"$link\">Eins</a>", "<a href=\"$link\">One</a>"), $three['post_content'])) + array_intersect_key($original[0], array('post_title' => 1, 'post_excerpt' => 1))); $forward();
set($ids[0], array('post_content' => get($ids[0]) . "\n\n" . p('Wohin'))); $back(); $key = qtrad_readable_questions($ids[0])[0]['key'];
$move = function() { return 'https://new.example'; }; add_filter('pre_option_home', $move); add_filter('pre_option_siteurl', $move); set($ids[0], array('post_content' => str_replace(untrailingslashit($link === '' ? '' : substr($link, 0, -2)), 'https://new.example', get($ids[0]))));
check('Answered after the site has moved', array('done', 2, true), array(qtrad_readable_answer($ids[0], $key, 'de'), substr_count(get($ids[0]), 'https://new.example/x'), strpos(get($ids[0]), 'Wohin') !== false));
remove_filter('pre_option_home', $move); remove_filter('pre_option_siteurl', $move);
// Too large for the server, on the way there and on the way back.
$reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); $long = str_repeat('Wort ', 680000); set($ids[0], array('post_content' => "[:en]One[:de]{$long}[:]")); set($ids[1], array('post_content' => $plain['post_content'], 'post_title' => $plain['post_title'], 'post_excerpt' => $plain['post_excerpt']));
$report = qtrad_readable_save($ids[0] - 1, 2);
check('Too large: not converted, the next one is', array(array(array($ids[0], '', 'large')), 1), array($report['skipped'], $report['saved']));
$reset(); set($ids[0], array('post_content' => str_replace('Two', str_repeat('Two ', 3000000), get($ids[0])))); $report = $back();
check('Grown too large since: listed, the others are restored', array(array(array($ids[0], '', 'large')), array_slice($original, 1), 3), array($report['skipped'], array_slice(dump(), 1), count(originals())));

// The states say that nothing was written, but it was.
$reset(); edit($ids[0], 'Two', 'Second'); qtrad_originals_set_state(qtrad_originals_claim('post', $ids[0]), 'saved');
check('Written, but recorded as saved: not replaced, and restored', array(array(array($ids[0], '', 'unmarked')), 'done', str_replace('Two', 'Second', $three['post_content'])), array(array(array($ids[0], '', qtrad_originals_save('post', $ids[0], qtrad_readable_stored_post($ids[0]), array('post_content' => array('value' => 'x', 'language' => 'en'))) === 'pending' ? 'unmarked' : 'replaced')), qtrad_readable_restore_post($ids[0])['state'], get($ids[0])));
// Undone by another run just before this one writes.
$reset(); qtrad_readable_undo_post($ids[0]); qtrad_readable_save($ids[0] - 1, 1);
$other = function($query) use (&$other, $wpdb, $ids) { if (strpos($query, "UPDATE {$wpdb->posts} SET") === 0) { remove_filter('query', $other); qtrad_readable_undo_post($ids[0]); } return $query; };
add_filter('query', $other); qtrad_readable_write($ids[0] - 1, 1);
check('Undone by another run just before writing: not written without its original', array($three['post_content'], 0), array(get($ids[0]), count(qtrad_originals_rows('post', $ids[0]))));
$reset(); qtrad_readable_undo_post($ids[0]); qtrad_readable_save($ids[0] - 1, 1);
$other = function($query) use (&$other, $wpdb, $ids) { if (strpos($query, "UPDATE {$wpdb->posts} SET") === 0) { remove_filter('query', $other); qtrad_readable_undo_post($ids[0]); qtrad_readable_save($ids[0] - 1, 1); } return $query; };
add_filter('query', $other); $report = qtrad_readable_write($ids[0] - 1, 1);
check('  and saved again by it: the overtaken run writes nothing', array($three['post_content'], array('saved')), array(get($ids[0]), array_values(array_unique(array_column(qtrad_originals_rows('post', $ids[0]), 'state')))));
// The second review of 25 December 2026.
$states = function($id) { return array_values(array_unique(array_column(qtrad_originals_rows('post', $id), 'state'))); };
$whole = function($id) use ($three) { return array(get($id, 'post_title'), get($id, 'post_excerpt'), get($id)) === array($three['post_title'], $three['post_excerpt'], $three['post_content']); };
// The post is read from a server that is behind, or in an older transaction.
$reset(); $qtrad_old = "{$wpdb->prefix}qtrad_behind"; $wpdb->query("DROP TABLE IF EXISTS $qtrad_old"); $wpdb->query("CREATE TABLE $qtrad_old LIKE {$wpdb->posts}"); $wpdb->insert($qtrad_old, $original[0]);
$behind = function($query) use ($wpdb, $qtrad_old) { return strpos($query, 'SELECT ID, post_type') === 0 ? str_replace("FROM {$wpdb->posts} ", "FROM $qtrad_old ", $query) : $query; };
add_filter('query', $behind); $report = array(qtrad_readable_undo($ids[0] - 1, 1)['skipped']); qtrad_originals_delete(); remove_filter('query', $behind); $wpdb->query("DROP TABLE $qtrad_old");
check('Undone after an outdated read: the originals stay', array(array(array(array($ids[0], '', 'edited'))), array('written')), array($report, $states($ids[0])));
$back(); check('  and come back', true, $whole($ids[0]));
$reset(); $gone = $wpdb->get_row("SELECT * FROM {$wpdb->posts} WHERE ID = {$ids[0]}", ARRAY_A); $wpdb->delete($wpdb->posts, array('ID' => $ids[0]));
$other = function($query) use (&$other, $wpdb, $gone) { if (strpos($query, "DELETE FROM {$wpdb->prefix}qtrad_originals") === 0) { remove_filter('query', $other); $wpdb->insert($wpdb->posts, $gone); } return $query; };
add_filter('query', $other); qtrad_originals_delete(); $back(); check('Imported again while its originals are being deleted: they stay', true, $whole($ids[0]));
// All fields or none.
$reset(); qtrad_readable_undo_post($ids[0]); $inserts = 0; $count = function($query) use (&$inserts) { $inserts += strpos($query, 'INSERT IGNORE') === 0 ? 1 : 0; return $query; };
add_filter('query', $count); qtrad_readable_save($ids[0] - 1, 1); remove_filter('query', $count);
check('All originals of a post are saved in one statement', array(1, 3), array($inserts, count(qtrad_originals_rows('post', $ids[0]))));
qtrad_originals_query("DELETE FROM {$wpdb->prefix}qtrad_originals WHERE field = 'post_excerpt' AND object_id = {$ids[0]}"); qtrad_readable_write($ids[0] - 1, 1);
check('A field without its original: saved again, not written by halves', array(3, false, array('written')), array(count(qtrad_originals_rows('post', $ids[0])), qtrad_has_lang_tags(get($ids[0], 'post_excerpt')), $states($ids[0])));
// The readable version comes back while a question is open.
$open = function($bare) use ($reset, $ids, $back) { $reset(); $read = array(); foreach (array('post_title', 'post_excerpt', 'post_content') as $f) $read[$f] = get($ids[0], $f); $read['post_content'] .= "\n\n" . p('Wohin'); set($ids[0], $read); $back(); set($ids[0], $bare + $read); };
$reasons = function() use ($ids) { return array_column(array_filter(qtrad_readable_questions($ids[0]), function($q) { return '' === $q['answer']; }), 'reason'); };
$key = function($reason) use ($ids) { return array_column(qtrad_readable_questions($ids[0]), 'key', 'reason')[$reason]; };
$open(array()); $report = $back(); check('Saved again by an old editor: the languages come back, the question stays', array(true, array('loose'), array($ids[0])), array($whole($ids[0]), $reasons(), $report['review']));
$open(array()); $answer = qtrad_readable_answer($ids[0], $key('loose'), 'discard'); check('  discarded at once: the languages are there', array('done', true), array($answer, $whole($ids[0])));
$open(array('post_title' => 'Another title')); $answer = qtrad_readable_answer($ids[0], $key('loose'), 'discard');
check('Another text without languages: discarding a paragraph does not give the originals up', array('review', array('changed'), 'Another title', 3), array($answer, $reasons(), get($ids[0], 'post_title'), count(qtrad_originals_rows('post', $ids[0]))));
check('  the languages can be brought back', array('done', true), array(qtrad_readable_answer($ids[0], $key('changed'), 'restored'), $whole($ids[0])));
$open(array('post_title' => 'Another title')); qtrad_readable_answer($ids[0], $key('loose'), 'discard'); $answer = qtrad_readable_answer($ids[0], $key('changed'), 'discard');
check('  or given up by choice', array('done', 'Another title', $three['post_content']), array($answer, get($ids[0], 'post_title'), get($ids[0])));
$reset(); $read = array('post_title' => get($ids[0], 'post_title'), 'post_content' => get($ids[0]), 'post_excerpt' => get($ids[0], 'post_excerpt')); $did = false;
$other = function($query) use (&$other, &$did, $ids, $read, $wpdb) { if ($did && strpos($query, 'SELECT ID, post_type') === 0) { remove_filter('query', $other); set($ids[0], $read); } $did = $did || strpos($query, "UPDATE {$wpdb->posts} SET") === 0; return $query; };
add_filter('query', $other); $report = $back(); remove_filter('query', $other); check('Saved by an old editor right after it was restored', array(true, array()), array($whole($ids[0]), qtrad_originals_rows('post', $ids[0])));
// Another post with the ID of a deleted one.
$reset(); $wpdb->delete($wpdb->posts, array('ID' => $ids[0])); $wpdb->insert($wpdb->posts, array('ID' => $ids[0], 'post_type' => 'page', 'post_date' => '2026-12-01 10:00:00', 'post_title' => 'Impressum', 'post_content' => p('Versand'), 'post_excerpt' => '') + $original[0]);
$report = $back(); check('Another post with the same ID: listed and left alone', array(array(array($ids[0], '', 'other')), 'Impressum', p('Versand'), 3), array($report['skipped'], get($ids[0], 'post_title'), get($ids[0]), count(qtrad_originals_rows('post', $ids[0]))));
$reset(); set($ids[0], array('post_date' => '2026-12-01 10:00:00', 'post_type' => 'page')); $back(); check('The same post with another date and type is restored', true, $whole($ids[0]));
$reset(); set($ids[0], array('post_date' => '2026-12-01 10:00:00', 'post_title' => 'New', 'post_excerpt' => 'New', 'post_content' => str_replace('Two', 'Second', get($ids[0])))); $report = $back();
check('  also when every text was edited', array(array(), whole('New', 'Titel', 'Título')), array($report['skipped'], get($ids[0], 'post_title')));
// A damaged copy with a question.
$reset(); set($ids[0], array('post_content' => get($ids[0]) . "\n\n" . p('Wohin'))); $back(); $wpdb->query("UPDATE {$wpdb->prefix}qtrad_originals SET questions = LEFT(questions, 20) WHERE object_id = {$ids[0]} AND field = 'post_content'"); $report = $back();
check('Damaged while its question is open: listed, and can be given up', array(array(array($ids[0], 'post_content', 'damaged')), 'done', true, array()), array($report['skipped'], qtrad_readable_rebuild_post($ids[0], true), $whole($ids[0]), qtrad_originals_rows('post', $ids[0])));
// The third review of 25 December 2026.
$new_texts = array('post_title' => 'New', 'post_excerpt' => 'New', 'post_content' => p('New'));
$titles = array('post_title' => $three['post_title'], 'post_excerpt' => $three['post_excerpt'], 'post_content' => p('Same'));
$again = function($fields) use ($reset, $ids) { $reset(); qtrad_readable_undo_post($ids[0]); set($ids[0], $fields); qtrad_readable_save($ids[0] - 1, 1); qtrad_readable_write($ids[0] - 1, 1); };
$again($titles + array('post_date_gmt' => '0000-00-00 00:00:00', 'post_status' => 'draft')); set($ids[0], array('post_date' => '2026-12-01 10:00:00', 'post_title' => 'New', 'post_excerpt' => 'New')); $report = $back();
check('A draft gets a new date with every save: restored', array(array(), whole('New', 'Titel', 'Título')), array($report['skipped'], get($ids[0], 'post_title')));
$again($titles + array('post_date_gmt' => '0000-00-00 00:00:00', 'post_status' => 'draft')); set($ids[0], array('post_date' => '2026-12-01 10:00:00', 'post_date_gmt' => '2026-12-01 10:00:00', 'post_status' => 'publish', 'post_title' => 'New', 'post_excerpt' => 'New')); $report = $back();
check('  published in between with nothing in common: listed until somebody says it is the same', array(array(array($ids[0], '', 'other')), 'New', true, array(), whole('New', 'Titel', 'Título')), array($report['skipped'], get($ids[0], 'post_title'), qtrad_readable_same_post($ids[0]), $back()['skipped'], get($ids[0], 'post_title')));
$again($titles); set($ids[0], array('post_date' => '2026-12-01 10:00:00', 'post_title' => 'New', 'post_excerpt' => 'New')); $report = array($back()['skipped'], qtrad_readable_same_post($ids[0]), $back()['skipped']);
check('Taken for another post, and somebody says that it is the same', array(array(array(array($ids[0], '', 'other')), true, array()), whole('New', 'Titel', 'Título')), array($report, get($ids[0], 'post_title')));
$open(array()); $back(); $loose = $key('loose'); set($ids[0], array('post_date' => '2026-12-01 10:00:00') + $new_texts); $answer = qtrad_readable_answer($ids[0], $loose, 'de');
check('An answer does not go into another post', array('other', 'New', p('New')), array($answer, get($ids[0], 'post_title'), get($ids[0])));
set($ids[0], $new_texts); check('Indeed another post: its copies go, the post stays, it can be converted', array(true, array(), 'New', false), array(qtrad_readable_not_same_post($ids[0]), qtrad_originals_rows('post', $ids[0]), get($ids[0], 'post_title'), qtrad_readable_not_same_post($ids[0])));
$open(array()); $back(); check('  not for the post the copies are from', array(false, 3), array(qtrad_readable_not_same_post($ids[0]), count(qtrad_originals_rows('post', $ids[0]))));
// The fourth review. The languages of the site change between a question and its answer.
$site = function($languages, $main) { update_option('qtranslate_enabled_languages', $languages); update_option('qtranslate_default_language', $main); qtrad_reset_config(); };
$french = function($text) { return strpos(qtrad_readable_text(qtrad_language_blocks($text), 'fr')['text'], 'Wohin') !== false; };
$site(array('en', 'de', 'es', 'fr'), 'en'); $open(array()); $back(); $loose = $key('loose'); $site(array('en', 'de', 'es'), 'en'); $answer = qtrad_readable_answer($ids[0], $loose, 'fr');
check('Answered with a language that has been disabled since: it is in the post', array('done', true), array($answer, $french(get($ids[0]))));
$site(array('en', 'de', 'es', 'fr'), 'en'); $reset(); $kept = get($ids[0]); $det = strpos($kept, '<!-- wp:details {"className":"qtrad-translation qtrad-lang-es"'); set($ids[0], array('post_content' => substr($kept, 0, $det) . substr($kept, strpos($kept, '<!-- /wp:details -->', $det) + 20) . "\n\n" . p('Wohin'))); $back();
$answer = array(qtrad_readable_answer($ids[0], $key('loose'), 'fr')); $site(array('en', 'de', 'es'), 'en'); $answer[] = qtrad_readable_answer($ids[0], $key('removed'), 'keep');
check('  disabled before the next answer: it stays there', array(array('review', 'done'), true), array($answer, $french(get($ids[0]))));
$site(array('en', 'de', 'es', 'fr'), 'en'); $open(array()); $back(); add_filter('query', $stop = function($query) use ($wpdb) { if (strpos($query, "UPDATE {$wpdb->posts} SET") === 0) throw new Interrupted(); return $query; });
try { qtrad_readable_answer($ids[0], $key('loose'), 'fr'); } catch (Interrupted $e) {} remove_filter('query', $stop); $site(array('en', 'de', 'es'), 'en'); $back();
check('  disabled after an answer that was interrupted', array(true, array()), array($french(get($ids[0])), qtrad_originals_rows('post', $ids[0])));
// Made from the accordions, the language on top is asked, and the post is edited before the answer.
$copy = function() use ($reset, $ids, $wpdb) { $reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_content' => str_replace(' qtrad-main-en', '', get($ids[0])))); update_option('qtranslate_default_language', 'de'); qtrad_reset_config(); return qtrad_readable_rebuild_post($ids[0]); };
$german = function() { update_option('qtranslate_default_language', 'en'); update_option('qtranslate_enabled_languages', array('en', 'de', 'es')); qtrad_reset_config(); };
$copy(); set($ids[0], array('post_title' => 'Newer', 'post_content' => str_replace('Two', 'Second', get($ids[0])))); $state = array(qtrad_readable_answer($ids[0], $key('main'), 'en'), $reasons(), qtrad_readable_answer($ids[0], $key('main'), 'en'));
check('Edited before the question about the language on top is answered: asked again', array(array('edited', array('main'), 'done'), 'Newer', 'Titel', true, true), array($state, texts(array('fields' => array('post_content' => get($ids[0], 'post_title')), 'questions' => array()))['en'], texts(array('fields' => array('post_content' => get($ids[0], 'post_title')), 'questions' => array()))['de'], strpos(get($ids[0]), 'Second') !== false, strpos(get($ids[0]), 'qtrad-lang-') === false)); $german();
$copy(); $kept = get($ids[0]); $det = strpos($kept, '<!-- wp:details {"className":"qtrad-translation qtrad-lang-es"'); set($ids[0], array('post_content' => substr($kept, 0, $det) . substr($kept, strpos($kept, '<!-- /wp:details -->', $det) + 20))); $back();
check('An accordion removed before the answer: the copy stays', array(true, array('main')), array(strpos(qtrad_originals_rows('post', $ids[0])['post_content']['original'], 'Uno') !== false, $reasons())); $german();
foreach (array(array('en', 'discard'), array('es', 'en')) as $one) { $copy(); $kept = get($ids[0]); $site(array('en', 'de', 'es'), $one[0]); $answer = qtrad_readable_answer($ids[0], $key('main'), $one[1]);
check("The default language is changed to {$one[0]} before the answer {$one[1]}", array('done', 'discard' === $one[1], 'discard' === $one[1] ? '' : 'Title'), array($answer, get($ids[0]) === $kept, trim(qtrad_readable_text(qtrad_language_blocks(get($ids[0], 'post_title')), 'en')['text']) === 'Title' && 'en' === $one[1] ? 'Title' : '')); $german(); }
$spanish = function($text, $new = '') { $det = strpos($text, '<!-- wp:details {"className":"qtrad-translation qtrad-lang-es"'); return substr($text, 0, $det) . $new . substr($text, strpos($text, '<!-- /wp:details -->', $det) + 20); };
$cut = function($text) { $det = strpos($text, '<!-- wp:details {"className":"qtrad-translation qtrad-lang-de"'); return substr($text, $det, strpos($text, '<!-- /wp:details -->', $det) + 20 - $det); };
$copy(); $kept = get($ids[0]); set($ids[0], array('post_content' => $spanish($kept, $cut($kept)))); $back(); qtrad_readable_answer($ids[0], $key('main'), 'en');
check('One accordion removed and another one twice before the answer: the removed one is asked about', array(true, true), array(in_array('removed', $reasons(), true), strpos(qtrad_originals_rows('post', $ids[0])['post_content']['original'], 'Uno') !== false)); $german();
$reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); $kept = get($ids[0]); $post = qtrad_readable_stored_post($ids[0]);
qtrad_originals_insert('post', $ids[0], $post, array('post_title' => array('value' => $post['post_title'], 'language' => ''), 'post_content' => array('value' => $kept, 'language' => '')), array('post_title' => array('rebuild' => true), 'post_content' => array('rebuild' => true)), 'written', str_repeat('a', 32));
set($ids[0], array('post_content' => $spanish($kept))); $back(); $state = $reasons(); $answer = qtrad_readable_answer($ids[0], $key('removed'), 'keep');
check('Stopped after the copies were made, then an accordion is removed: asked, and it can come back', array(array('removed'), 'done', true), array($state, $answer, strpos(get($ids[0]), 'Uno') !== false));
$reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); $kept = get($ids[0]); set($ids[0], array('post_content' => str_replace($cut($kept), $cut($kept) . "\n\n" . $cut($kept), $kept))); qtrad_readable_rebuild_post($ids[0]);
foreach (array('es', 'discard') as $one) { $open_ones = array_filter(qtrad_readable_questions($ids[0]), function($q) { return '' === $q['answer']; }); qtrad_readable_answer($ids[0], reset($open_ones)['key'], $one); }
check('An accordion given to a language that has its own title', 'Título', trim(qtrad_readable_text(qtrad_language_blocks(get($ids[0], 'post_title')), 'es')['text']));
// Stopped before the post was written, and an old revision with its languages comes back.
$reset(); set($ids[0], array('post_title' => 'Newer')); add_filter('query', $stop); try { $back(); } catch (Interrupted $e) {} remove_filter('query', $stop); set($ids[0], array('post_title' => whole('Old', 'Alt', 'Viejo'))); $back();
$question = array_values(array_filter(qtrad_readable_questions($ids[0]), function($q) { return 'changed' === $q['reason'] && 'post_title' === $q['field']; })); $answer = $question ? qtrad_readable_answer($ids[0], $question[0]['key'], 'restored') : 'none';
check('Stopped before writing, then an old revision: both can be chosen', array(array('restored', 'discard'), whole('Newer', 'Titel', 'Título')), array($question ? $question[0]['answers'] : array(), get($ids[0], 'post_title')));
$copy(); $kept = get($ids[0]); check('  or left as it is', array('done', $kept, array()), array(qtrad_readable_answer($ids[0], $key('main'), 'discard'), get($ids[0]), qtrad_originals_rows('post', $ids[0]))); $german();
$reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_content' => str_replace(' qtrad-main-en', '', get($ids[0])))); update_option('qtranslate_enabled_languages', array('de', 'es')); update_option('qtranslate_default_language', 'de'); qtrad_reset_config(); qtrad_readable_rebuild_post($ids[0]); $state = qtrad_readable_answer($ids[0], $key('main'), 'en');
check('The language on top is not enabled here', array('done', true, true), array($state, strpos(get($ids[0]), 'Two') !== false, qtrad_has_lang_tags(get($ids[0])))); $german();
// An answer that is not in the post yet is something to lose.
$open(array()); $back(); add_filter('query', $stop = function($query) use ($wpdb) { if (strpos($query, "UPDATE {$wpdb->posts} SET") === 0) throw new Interrupted(); return $query; });
try { qtrad_readable_answer($ids[0], $key('loose'), 'de'); } catch (Interrupted $e) {} remove_filter('query', $stop); $count = qtrad_originals_count(); check('An unfinished answer is counted', array(1, 0), array($count['waiting'], $count['questions']));
set($ids[0], array('post_title' => 'Another title')); $back(); check('  and written when the title has lost its languages: that is asked, the originals stay', array(array('changed'), 1, 3), array($reasons(), substr_count(get($ids[0]), 'Wohin'), count(qtrad_originals_rows('post', $ids[0]))));
// A written answer stays written while another field has lost its languages.
$open(array()); $back(); set($ids[0], array('post_title' => 'Another title')); $report = array(qtrad_readable_answer($ids[0], $key('loose'), 'de'), $reasons()); set($ids[0], array('post_content' => str_replace('Eins', 'Erstens', get($ids[0])))); $report[] = qtrad_readable_answer($ids[0], $key('changed'), 'restored');
check('A written answer is not opened again', array(array('review', array('changed'), 'done'), 1, $three['post_title']), array($report, substr_count(get($ids[0]), 'Wohin'), get($ids[0], 'post_title')));
// The same text without languages twice, and a decision that stays.
$open(array('post_title' => 'Another title')); $back(); qtrad_readable_answer($ids[0], $key('changed'), 'restored'); set($ids[0], array('post_title' => 'Another title')); $report = $back();
check('Loses its languages again to the same text: they come back again', array(array('loose'), $three['post_title']), array($reasons(), get($ids[0], 'post_title')));
$open(array('post_title' => 'Another title')); $back(); qtrad_readable_answer($ids[0], $key('changed'), 'discard'); $report = array();
foreach (array('Third title', 'Title') as $text) { set($ids[0], array('post_title' => $text)); $back(); $report[] = array($reasons(), get($ids[0], 'post_title')); }
check('Kept without languages: not asked again, and they do not come back', array(array(array('loose'), 'Third title'), array(array('loose'), 'Title')), $report); $report = qtrad_readable_answer($ids[0], $key('loose'), 'de'); check('  and the other question can be answered', array('done', 1), array($report, substr_count(get($ids[0]), 'Wohin')));
$open(array()); $back(); set($ids[0], array('post_content' => p('Lost'))); $report = array(qtrad_readable_answer($ids[0], $key('loose'), 'de'), $reasons());
check('An older question of a field that has lost its languages: that is asked too', array('edited', array('loose', 'changed')), $report);
// The fifth review: an answer is in the post, or it is not accepted.
$copy(); set($ids[0], array('post_content' => $spanish(get($ids[0])))); $back(); $report = array(qtrad_readable_answer($ids[0], $key('main'), 'discard')); $question = array_values(array_filter(qtrad_readable_questions($ids[0]), function($q) { return $q['reason'] === 'removed'; }))[0];
check('Left as it is without one accordion: its text is shown before the copy goes', array('review', array('remove'), true, 'done', 0), array($report[0], $question['answers'], strpos($question['old'], 'Uno') !== false, qtrad_readable_answer($ids[0], $question['key'], 'remove'), count(qtrad_originals_rows('post', $ids[0])))); $german();
$gone = function() use ($reset, $ids, $spanish, $back) { $reset(); set($ids[0], array('post_content' => $spanish(get($ids[0])))); $back(); };
$gone(); set($ids[0], array('post_content' => p('Plain'))); $back(); qtrad_readable_answer($ids[0], $key('changed'), 'discard');
check('Kept without languages, then one of them is wanted back: not possible, and not "done"', array('edited', p('Plain'), 3, 'done'), array(qtrad_readable_answer($ids[0], $key('removed'), 'keep'), get($ids[0]), count(qtrad_originals_rows('post', $ids[0])), qtrad_readable_answer($ids[0], $key('removed'), 'remove')));
$gone(); set($ids[0], array('post_content' => '[:en]' . p('Old') . '[:de]' . p('Alt') . '[:]' )); $answer = qtrad_readable_answer($ids[0], $key('removed'), 'keep'); $new = array(); foreach (array('en', 'de', 'es') as $code) $new[] = trim(strip_tags(qtrad_readable_text(qtrad_language_blocks(get($ids[0])), $code)['text']));
check('An old revision without this language, and it is wanted back', array('done', 'Old', 'Alt', true), array($answer, $new[0], $new[1], strpos($new[2], 'Uno') === 0));
$reset(); set($ids[0], array('post_content' => $spanish(get($ids[0])) . "\n\n" . p('Wohin'))); $back(); qtrad_readable_answer($ids[0], $key('loose'), 'es'); set($ids[0], array('post_content' => p('Plain'))); $back(); qtrad_readable_answer($ids[0], $key('changed'), 'discard');
check('The same with an answer that gave this language more text: it ends', array('edited', 'done', p('Plain')), array(qtrad_readable_answer($ids[0], $key('removed'), 'keep'), qtrad_readable_answer($ids[0], $key('removed'), 'remove'), get($ids[0])));
// The sixth review: answers after a later edit, and more than one new paragraph at the end.
$flat = function($id) { $texts = array(); foreach (array('en', 'de', 'es') as $code) $texts[$code] = trim(preg_replace('~\s+~', ' ', strip_tags(qtrad_readable_text(qtrad_language_blocks(get($id)), $code)['text']))); return $texts; };
$group = whole(p('One'), p('Eins'), p('Uno')) . "\n\n" . p('Shared') . "\n\n" . whole(p('Three'), p('Drei'), p('Tres'));
$start = function($edit) use ($ids, $wpdb, $group, $original, $forward, $back) { $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_content' => $group) + array_intersect_key($original[0], array('post_title' => 1, 'post_excerpt' => 1))); $forward(); set($ids[0], array('post_content' => $edit(get($ids[0])))); $back(); };
$start(function($text) { return str_replace("Tres</p>\n<!-- /wp:paragraph -->", "Tres</p>\n<!-- /wp:paragraph -->\n\n" . p('Nuevo'), $text) . "\n\n" . p('Below'); });
check('A paragraph for all languages below, and one at the end of the last accordion: both', array('done', array('en' => 'One Shared Three Below', 'de' => 'Eins Shared Drei Below', 'es' => 'Uno Shared Tres Nuevo Below')), array(qtrad_readable_answer($ids[0], $key('loose'), 'all'), $flat($ids[0])));
foreach (array('all', 'de') as $one) { $start(function($text) { return $text . "\n\n" . p('Below'); }); set($ids[0], array('post_content' => str_replace(array('One', 'Uno'), array('One more', 'Uno más'), get($ids[0]))));
    check("Edited in two languages before the answer $one: all of it, and shared text stays shared", array('done', array('en' => 'One more Shared Three' . ($one === 'all' ? ' Below' : ''), 'de' => 'Eins Shared Drei Below', 'es' => 'Uno más Shared Tres' . ($one === 'all' ? ' Below' : '')), 1), array(qtrad_readable_answer($ids[0], $key('loose'), $one), $flat($ids[0]), substr_count(get($ids[0]), 'Shared'))); }
$start($spanish); set($ids[0], array('post_content' => str_replace(array('One', 'Eins'), array('One more', 'Eins mehr'), get($ids[0])))); $answer = qtrad_readable_answer($ids[0], $key('removed'), 'remove');
check('A language removed after an edit in another one: nothing of it stays', array('done', false, 1), array($answer, isset(array_filter(qtrad_readable_languages(get($ids[0])))['es']), substr_count(get($ids[0]), 'Shared')));
$start($spanish); set($ids[0], array('post_content' => get($ids[0]) . "\n\n[:es]" . p('Más abajo') . '[:]')); $answer = qtrad_readable_answer($ids[0], $key('removed'), 'remove');
check('More text for the language that is to be removed: not half of it', 'edited', $answer);
$start($spanish); set($ids[0], array('post_title' => str_replace('Título', 'Título nuevo', get($ids[0], 'post_title')), 'post_content' => preg_replace('~\[:es\].*?(?=\[:\])~s', '', get($ids[0]))));
check('Its title edited and its text taken out by hand: "remove" ends it, the new title stays', array('done', 1, 0), array(qtrad_readable_answer($ids[0], $key('removed'), 'remove'), substr_count(get($ids[0], 'post_title'), 'Título nuevo'), substr_count(get($ids[0]), 'Uno')));
$start(function($text) { return $text . "\n\n" . p('A longer paragraph below'); }); $count = 0; $kill = function($query) use (&$count) { if (preg_match('~^(?:DELETE FROM|UPDATE) \S*qtrad_originals (?:WHERE id|SET edited)~', $query) && ++$count === 2) throw new Interrupted(); return $query; };
add_filter('query', $kill); try { qtrad_readable_answer($ids[0], $key('loose'), 'de'); } catch (Interrupted $e) {} remove_filter('query', $kill); $there = substr_count(get($ids[0]), 'A longer paragraph below'); set($ids[0], array('post_content' => str_replace(array('Eins', 'Drei'), array('Eins neu', 'Drei neu'), get($ids[0])))); $back();
check('Stopped after an answer was written, then edited: not asked again', array(1, 1, 0), array($there, substr_count(get($ids[0]), 'A longer paragraph below'), count(qtrad_readable_questions($ids[0]))));
foreach (array('de' => 'Neu 1', 'all' => 'Neu 2') as $one => $text) { $start(function($now) use ($text) { return $now . "\n\n" . p($text); }); set($ids[0], array('post_content' => str_replace('Eins', 'Eins mehr', get($ids[0]))));
    check("A short answer $one after an edit in the same language: written once and closed", array('done', 1, 1, 'invalid'), array(qtrad_readable_answer($ids[0], $key('loose'), $one), substr_count(get($ids[0]), $text), substr_count(get($ids[0]), 'Eins mehr'), qtrad_readable_answer($ids[0], 'post_content-loose', 'en')));
    $start(function($now) use ($text) { return $now . "\n\n" . p($text); }); $count = 0; add_filter('query', $kill); try { qtrad_readable_answer($ids[0], $key('loose'), $one); } catch (Interrupted $e) {} remove_filter('query', $kill); $there = substr_count(get($ids[0]), $text); set($ids[0], array('post_content' => str_replace('Eins', 'Eins neu', get($ids[0])))); $back();
    check("  stopped after it was written, then edited: not asked again", array(1, 1, 0), array($there, substr_count(get($ids[0]), $text), count(qtrad_readable_questions($ids[0])))); }
// Going back to a revision of the readable version, after everything was restored.
wp_set_current_user(0); $start(function($now) { return $now; }); $wpdb->query("DELETE FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_parent = " . $ids[0]); set($ids[0], array('post_excerpt' => whole('Short', 'Kurz', 'Corto'))); $forward(); clean_post_cache($ids[0]);
$readable = wp_insert_post(wp_slash(array('post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => $ids[0], 'post_name' => $ids[0] . '-autosave-v1', 'post_title' => get($ids[0], 'post_title'), 'post_content' => get($ids[0]), 'post_excerpt' => get($ids[0], 'post_excerpt')))); $back(); $full = array(get($ids[0]), get($ids[0], 'post_excerpt'));
$found = $wpdb->get_row("SELECT * FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_parent = {$ids[0]} AND ID <> $readable ORDER BY ID DESC LIMIT 1", ARRAY_A);
check('Restored while there is a revision of the readable version: the text with its languages is a revision too', $full, $found ? array($found['post_content'], $found['post_excerpt']) : null);
$wpdb->query("DELETE FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_parent = " . $ids[0]);
$still = function() use ($ids) { return array_column(array_filter(qtrad_readable_questions($ids[0]), function($q) { return '' === $q['answer']; }), 'reason'); };
// The eighth review: an answer whose words somebody has typed somewhere else since.
foreach (array('en' => 'en', 'de' => 'all') as $in_lang => $one) foreach (array('sold out', 'Currently out of stock') as $words) {
    $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_title' => 'T', 'post_excerpt' => '', 'post_content' => whole(p('Prices'), p('Preise'), p('Precios')) . "\n\n" . p('10 EUR') . "\n\n" . p('XL') . "\n\n" . p('12 EUR'))); $forward();
    set($ids[0], array('post_content' => preg_replace('~10 EUR~', $words, get($ids[0]), 1))); $back(); $list = whole(p('12 EUR'), p('12 EUR'), p('12 EUR')); $typed = whole('en' === $in_lang ? p($words) : p('12 EUR'), 'de' === $in_lang ? p($words) : p('12 EUR'), p('12 EUR'));
    set($ids[0], array('post_content' => str_replace(p('12 EUR'), $typed, get($ids[0])))); $standing = get($ids[0]); $state = qtrad_readable_answer($ids[0], $key('shared'), $one); $now = get($ids[0]); $left = strpos(qtrad_readable_text(qtrad_language_blocks($now), $in_lang)['text'], '10 EUR') !== false;
    check("The words of an answer typed elsewhere in $in_lang since, $words: written, or still open", true, 'done' === $state ? !$left : 'edited' === $state && $now === $standing && in_array('shared', $still(), true)); }
foreach (array(false, true) as $typed) foreach (array(false, true) as $after) {
    // Stopped before or after the answer was written.
    $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_content' => whole(p('Prices'), p('Preise'), p('Precios')) . "\n\n" . p('10 EUR') . "\n\n" . p('XL') . "\n\n" . p('12 EUR'))); $forward(); set($ids[0], array('post_content' => preg_replace('~10 EUR~', 'sold out', get($ids[0]), 1))); $back();
    $halt = function($query) use ($wpdb, $after, &$halt) { if (strpos($query, "UPDATE {$wpdb->posts} SET") === 0) { remove_filter('query', $halt); if ($after) $wpdb->query($query); throw new Interrupted(); } return $query; };
    add_filter('query', $halt); try { qtrad_readable_answer($ids[0], $key('shared'), 'all'); } catch (Interrupted $e) {} remove_filter('query', $halt);
    if ($typed) set($ids[0], array('post_content' => str_replace(p('12 EUR'), whole(p('sold out'), p('12 EUR'), p('12 EUR')), get($ids[0])))); $back(); $now = get($ids[0]); $gone = strpos($now, '10 EUR') === false; $unanswered = in_array('shared', $still(), true);
    check('An answer stopped ' . ($after ? 'after' : 'before') . ' it was written' . ($typed ? ', its words typed elsewhere since' : '') . ': written, or still open', array(true, $after || !$typed), array($gone !== $unanswered, $gone)); }
$wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_content' => whole(p('Prices'), p('Preise'), p('Precios')) . "\n\n" . p('10 EUR') . "\n\n" . p('XL') . "\n\n" . p('12 EUR'))); $forward(); set($ids[0], array('post_content' => preg_replace('~10 EUR~', 'sold out', get($ids[0]), 1))); $back();
$halt = function($query) use ($wpdb, &$halt) { if (strpos($query, "UPDATE {$wpdb->posts} SET") === 0) { remove_filter('query', $halt); throw new Interrupted(); } return $query; }; add_filter('query', $halt); try { qtrad_readable_answer($ids[0], $key('shared'), 'en'); } catch (Interrupted $e) {} remove_filter('query', $halt);
set($ids[0], array('post_content' => str_replace(p('12 EUR'), whole(p('sold out'), p('12 EUR'), p('12 EUR')), get($ids[0])))); $back(); $here = strpos(qtrad_readable_text(qtrad_language_blocks(get($ids[0])), 'en')['text'], '10 EUR') !== false;
check('An answer for one language stopped before it was written, its words typed elsewhere since: still open', array(true, true, 1), array($here, in_array('shared', $still(), true), substr_count(qtrad_readable_text(qtrad_language_blocks(get($ids[0])), 'en')['text'], 'sold out')));
$long = 'A long paragraph for one language'; $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_content' => whole(p('One'), p('Eins'), p('Uno')))); $forward(); set($ids[0], array('post_content' => get($ids[0]) . "\n\n" . p($long))); $back(); set($ids[0], array('post_content' => str_replace(p('Eins'), p("$long, but shorter"), get($ids[0])))); $standing = get($ids[0]); $state = qtrad_readable_answer($ids[0], $key('loose'), 'de');
check('An answer whose words stand in the text already, never written: not taken as written', true, 'edited' === $state ? get($ids[0]) === $standing && in_array('loose', $still(), true) : substr_count(get($ids[0]), $long) === 2);
// The ninth review.
$gone_de = function() use ($reset, $ids, $back) { $reset(); set($ids[0], array('post_content' => preg_replace('~\s*<!-- wp:details \{"className":"qtrad-translation qtrad-lang-de"\} -->.*?<!-- /wp:details -->~s', '', get($ids[0])))); $back(); };
foreach (array('the next run' => true, 'a save in the same moment' => false) as $name => $stopped) {
    $gone_de(); $typo = function() use ($ids) { set($ids[0], array('post_content' => str_replace('Zwei', 'Zweite', get($ids[0])))); };
    $halt = function($query) use ($wpdb, &$halt, $stopped, $typo) { if (strpos($query, "UPDATE {$wpdb->posts} SET") === 0) { remove_filter('query', $halt); if ($stopped) throw new Interrupted(); $typo(); } return $query; };
    add_filter('query', $halt); try { $state = qtrad_readable_answer($ids[0], array_column(qtrad_readable_questions($ids[0]), 'key', 'reason')['removed'], 'remove'); } catch (Interrupted $e) { $typo(); $state = $back()['skipped'][0][2]; } remove_filter('query', $halt);
    check("A language to be removed, edited before that was written, $name: refused, everything stays", array('edited', 1, true, array('removed')), array($state, substr_count(get($ids[0]), 'Zweite'), strpos(get($ids[0], 'post_title'), '[:de]') !== false, $still())); }
$reset(); set($ids[0], array('post_content' => get($ids[0]) . "\n\n" . p('Wohin'))); $back(); $window = get($ids[0]); $late = function($query) use (&$late, $wpdb, $ids, $window) { if (strpos($query, "DELETE FROM {$wpdb->prefix}qtrad_originals") === 0) { remove_filter('query', $late); set($ids[0], array('post_content' => $window)); } return $query; };
add_filter('query', $late); $state = qtrad_readable_answer($ids[0], $key('loose'), 'de'); remove_filter('query', $late);
check('An editor from before the answer saves in the last moment: asked, the copies stay', array('review', array('changed'), true), array($state, $still(), count(qtrad_originals_rows('post', $ids[0])) > 0)); $reset();
$ask(); $merging = null; $spy = function($query) use (&$merging, $wpdb) { if (null === $merging && strpos($query, "UPDATE {$wpdb->prefix}qtrad_originals SET edited") === 0) $merging = in_array('qtrad_readable_write_answers', array_column(debug_backtrace(), 'function'), true); return $query; };
add_filter('query', $spy); qtrad_readable_answer($ids[0], $key('loose'), 'de'); remove_filter('query', $spy); check('An answer is stored only after everything about it is worked out', true, $merging);
$reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); $kept_text = get($ids[0]); $halt = function($query) use ($wpdb, &$halt) { if (strpos($query, "UPDATE {$wpdb->prefix}qtrad_originals SET edited") === 0) { remove_filter('query', $halt); throw new Interrupted(); } return $query; };
add_filter('query', $halt); try { qtrad_readable_rebuild_post($ids[0]); } catch (Interrupted $e) {} remove_filter('query', $halt);
set($ids[0], array('post_content' => preg_replace('~</details>~', '', preg_replace('~\s*<!-- wp:details \{"className":"qtrad-translation qtrad-lang-de"\} -->.*?<!-- /wp:details -->~s', '', $kept_text), 1))); $back(); $question = qtrad_readable_questions($ids[0]);
check('A stopped rebuild, then a language removed and the markup broken: the question shows that language', array('markup', true), array($question ? $question[0]['reason'] : '', $question && strpos($question[0]['old'], 'Zwei') !== false)); $reset();
$reset(); set($ids[0], array('post_content' => get($ids[0]) . "\n\n" . p('Wohin'))); $back(); $late = function($query) use (&$late, $wpdb, $ids) { if (strpos($query, "DELETE FROM {$wpdb->prefix}qtrad_originals") === 0) { remove_filter('query', $late); set($ids[0], array('post_content' => str_replace('Eins', 'Erstens', get($ids[0])))); } return $query; };
add_filter('query', $late); $state = qtrad_readable_answer($ids[0], $key('loose'), 'de'); remove_filter('query', $late);
check('Saved by somebody between an answer and the end: done, both are there', array('done', 1, 1, 0), array($state, substr_count(get($ids[0]), 'Wohin'), substr_count(get($ids[0]), 'Erstens'), count(qtrad_originals_rows('post', $ids[0]))));
$wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_title' => whole('Old', 'Alt', 'Viejo'), 'post_excerpt' => '', 'post_content' => p('Same'))); $forward(); clean_post_cache($ids[0]);
$readable = wp_insert_post(wp_slash(array('post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => $ids[0], 'post_name' => $ids[0] . '-revision-v1', 'post_title' => get($ids[0], 'post_title'), 'post_content' => get($ids[0])))); $back();
check('Only the title translated: its languages are in a revision too', whole('Old', 'Alt', 'Viejo'), $wpdb->get_var("SELECT post_title FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_parent = {$ids[0]} AND ID <> $readable ORDER BY ID DESC LIMIT 1"));
$wpdb->query("DELETE FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_parent = " . $ids[0]);
check('A title or short description longer than the column: not converted', array(true, false), array(qtrad_readable_too_long(array('post_excerpt' => str_repeat('a', 65536))), qtrad_readable_too_long(array('post_excerpt' => str_repeat('a', 65535), 'post_content' => str_repeat('a', 70000)))));
// Longer than the column of an excerpt.
$start(function($now) { return $now; }); $long = str_repeat('Wort ', 5000); set($ids[0], array('post_excerpt' => whole("A $long", "B $long", 'C'))); $forward(); $same = get($ids[0], 'post_excerpt'); set($ids[0], array('post_excerpt' => $same . str_repeat('Neu ', 8000))); $report = $back(); $stays = qtrad_originals_rows('post', $ids[0]);
check('An excerpt that would be too long with its languages: nothing is cut', array('large', true), array($report['skipped'][0][2], isset($stays['post_excerpt'])));
// The site moves, also to an address that begins with the old one.
$address = get_option('home'); $moves = array(array('/blog'), array('/blog', '/blog/two'));
foreach ($moves as $steps) foreach (array('de', 'all', 'restored') as $one) {
    $at = $address; $home = function() use (&$at) { return $at; }; add_filter('pre_option_home', $home); add_filter('pre_option_siteurl', $home); $link = function($word) use ($address) { return p("$word <a href=\"$address/page\">x</a>"); };
    $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_content' => whole($link('One'), $link('Eins'), $link('Uno'))) + array_intersect_key($original[0], array('post_title' => 1, 'post_excerpt' => 1))); $forward();
    foreach ($steps as $i => $path) { $was = $at; $at = $address . $path; set($ids[0], array('post_content' => str_replace("$was/page", "$at/page", get($ids[0])) . ($i ? '' : "\n\n" . p('Below')))); if (!$i) $back(); }
    if ($one === 'restored') { set($ids[0], array('post_content' => p('Bare'))); $back(); }
    $answer = qtrad_readable_answer($ids[0], $key($one === 'restored' ? 'changed' : 'loose'), $one);
    check('Moved to ' . implode(' and ', $steps) . ", answer $one: the address of now", array($one === 'restored' ? 'review' : 'done', 3, 3), array($answer, substr_count(get($ids[0]), '/page"'), substr_count(get($ids[0]), "\"$at/page\"")));
    remove_filter('pre_option_home', $home); remove_filter('pre_option_siteurl', $home);
}
// The settings change while questions are open.
foreach (array('discard', 'de') as $one) {
    $open(array()); $back(); $custom = get_option('qtrad_settings'); update_option('qtrad_settings', array('write_format' => 'swirly') + (array) $custom); update_option('qtranslate_language_names', $names = get_option('qtranslate_language_names')); qtrad_reset_config();
    $answer = qtrad_readable_answer($ids[0], $key('loose'), $one); check("Another marker format before the answer $one", array('done', $one === 'de' ? 1 : 0, true), array($answer, substr_count(get($ids[0]), 'Wohin'), strpos(qtrad_readable_text(qtrad_language_blocks(get($ids[0])), 'es')['text'], 'Uno') !== false));
    if (false === $custom) delete_option('qtrad_settings'); else update_option('qtrad_settings', $custom); if (false === $names) delete_option('qtranslate_language_names'); qtrad_reset_config();
}
// The post is edited between the question "changed" and its answer.
$reset(); set($ids[0], array('post_content' => str_replace('Zwei', 'Zwei neu', get($ids[0])))); add_filter('query', $stop); try { $back(); } catch (Interrupted $e) {} remove_filter('query', $stop); set($ids[0], array('post_content' => '[:en]' . p('Old') . '[:de]' . p('Alt') . '[:]')); $back();
$was = $key('changed'); set($ids[0], array('post_content' => '[:en]' . p('Older') . '[:de]' . p('Alt') . '[:]')); $answer = array(qtrad_readable_answer($ids[0], $was, 'restored'), $key('changed') !== $was, qtrad_readable_answer($ids[0], $key('changed'), 'restored'));
check('Edited before "bring the languages back": asked about the new text, then they are back', array(array('edited', true, 'done'), str_replace('Zwei', 'Zwei neu', $three['post_content'])), array($answer, get($ids[0])));
// The fourth review, merge part: everyday edits.
foreach (array('blocks' => 'p', 'classic' => function($x) { return $x; }, 'paragraphs' => function($x) { return "<p>$x</p>"; }) as $kind => $wrap) {
    $hours = row(whole($wrap('Welcome'), $wrap('Willkommen'), $wrap('Bienvenidos')) . "\n\n" . $wrap('Open Monday to Friday') . "\n\n" . whole($wrap('Bye'), $wrap('Tschüss'), $wrap('Adiós')));
    $merged = trip($hours, $top(array($wrap('Open Monday to Friday') => $wrap('Open Monday to Saturday') . "\n\n" . $wrap('The bar is closed on Friday'))));
    check("A shared paragraph edited, its old word in a new one below, $kind", array(array('shared'), $hours['post_content']), array(array_column($merged['questions'], 'reason'), $merged['fields']['post_content']));
    $merged = trip($hours, $top(array($wrap('Open Monday to Friday') => $wrap('Open Monday to Friday') . "\n\n" . $wrap('The bar is closed on Friday')))); $new = texts($merged);
    check("  only the new paragraph, $kind", array(array(), true, false), array($merged['questions'], strpos($new['en'], 'The bar') !== false, strpos($new['de'], 'The bar')));
}
$inline = row('<img class="wp-image-7" src="/p7.jpg" alt="' . whole('Beach', 'Strand', 'Playa') . '" id="i7"/>' . "\n\n" . whole('Hi', 'Hallo', 'Hola'));
check('A picture replaced between translated descriptions', array(array(), str_replace(array('image-7', 'p7', 'i7'), array('image-8', 'p8', 'i8'), $inline['post_content'])), (function($m) { return array($m['questions'], $m['fields']['post_content']); })(trip($inline, $top(array('image-7' => 'image-8', 'p7' => 'p8', 'i7' => 'i8')))));
$merged = trip($inline, function(&$now) { $at = strpos($now['post_content'], '<div'); $now['post_content'] = str_replace(array('image-7', 'p7', 'i7'), array('image-8', 'new-8', 'i8'), substr($now['post_content'], 0, $at)) . str_replace('Strand', 'Unser Strand', substr($now['post_content'], $at)); });
check('  and one description changed in its accordion', array(array(), '<img class="wp-image-8" src="/new-8.jpg" alt="Unser Strand" id="i8"/>'), array($merged['questions'], trim(strtok(texts($merged)['de'], "\n"))));
$photo = row(str_replace('/p7.jpg', '/photo-1004.jpg', $inline['post_content'])); $merged = trip($photo, function(&$now) { $at = strpos($now['post_content'], '<div'); $now['post_content'] = str_replace('photo-1004', 'new-5006', substr($now['post_content'], 0, $at)) . str_replace('Strand', 'Unser Strand', substr($now['post_content'], $at)); });
check('  with an address changed at two places', array(true, true), array(strpos(texts($merged)['de'], '"/new-5006.jpg" alt="Unser Strand"') !== false, strpos(texts($merged)['es'], '"/new-5006.jpg" alt="Playa"') !== false));
$form = '[contact-form-7 id="5"]'; $write = row(whole("Write to us any time\n\n$form", "Schreiben Sie uns jederzeit\n\n$form", "Escríbanos\n\n$form"));
$new = texts(trip($write, $top(array("Write to us any time\n\n$form" => 'Write to us by email')), array('repeated' => 'all')));
check('A form taken out for all, the sentence above changed: the others keep theirs', array('en' => 'Write to us by email', 'de' => 'Schreiben Sie uns jederzeit', 'es' => 'Escríbanos'), array_map('trim', $new));
$table = row(whole(p('Oak'), p('Aus Eiche'), p('Roble')) . "\n\n" . whole(p('Warranty'), p('Zwei Jahre Garantie'), p('Garantía')), 'T', whole('A table', 'Ein stabiler Tisch', 'Una mesa'), 'product');
$merged = trip($table, function(&$now) { $now['post_content'] = str_replace(array('Ein stabiler', 'Aus Eiche', 'Zwei Jahre Garantie', "\1"), array('Ein sehr stabiler', "\1", 'Aus Eiche', 'Zwei Jahre Garantie'), $now['post_content']); });
check('Short description edited and the paragraphs behind it in another order', array(array(), whole('A table', '<p>Ein sehr stabiler Tisch</p>', 'Una mesa'), true), array($merged['questions'], str_replace("Ein sehr stabiler Tisch", '<p>Ein sehr stabiler Tisch</p>', strip_tags($merged['fields']['post_excerpt'])), preg_match('/Garantie.*Eiche/s', texts($merged)['de']) === 1));
$common = row("Made of oak\n\nHeavy", 'T', whole('A table', 'Ein Tisch', 'Una mesa'), 'product');
$merged = trip($common, function(&$now) { $now['post_content'] .= "\n\nLieferung"; }, array('loose' => 'de')); $new = array_map('trim', texts($merged));
check('Text for one language below a description that all share', array('en' => "Made of oak\n\nHeavy", 'de' => "Made of oak\n\nHeavy\n\nLieferung", 'es' => "Made of oak\n\nHeavy"), $new);
$merged = trip($common, $top(array("Made of oak\n\nHeavy" => "Heavy\n\nMade of oak"))); check('Paragraphs of a shared description in another order: for all, no question', array(array(), "Heavy\n\nMade of oak"), array($merged['questions'], $merged['fields']['post_content']));
$blocks = row(p('Made of oak') . "\n\n<!-- wp:shortcode -->\n$form\n<!-- /wp:shortcode -->\n\n" . p('Heavy'), 'T', whole('A table', 'Ein Tisch', 'Una mesa'), 'product'); $other = "<!-- wp:shortcode -->\n$form\n<!-- /wp:shortcode -->\n\n" . p('Made of oak') . "\n\n" . p('Heavy');
$merged = trip($blocks, $top(array($blocks['post_content'] => $other))); check('Blocks of a shared description in another order: as it is now, to the byte', array(array(), $other), array($merged['questions'], $merged['fields']['post_content']));
$merged = trip($write, $top(array("Write to us any time\n\n$form" => "Write to us any day [gallery ids=\"1,2\"]"))); check('A form replaced together with the last word above: not for all', array(array('repeated', array('en', 'discard'))), array_map(function($q) { return array($q['reason'], $q['answers']); }, $merged['questions']));
$steps = row(whole("Come in\n\n$form\n\nBye now\n\nThanks", "Komm herein\n\n$form\n\nBis bald\n\nDanke", "Entra\n\n$form\n\nAdiós\n\nGracias"));
$merged = trip($steps, function(&$now) { $now['post_content'] = preg_replace('~Komm herein(\s+)Bis bald(\s+)Danke~', 'Bis bald$1Danke$2Komm herein', $now['post_content'], -1, $GLOBALS['times']); });
check('A paragraph above a form only moved in an accordion: nothing to ask', array(1, array(), 1, 1), array($GLOBALS['times'], $merged['questions'], substr_count(texts($merged)['de'], 'Komm herein'), substr_count(texts($merged)['de'], $form)));
$merged = trip($steps, function(&$now) { $now['post_content'] = preg_replace('~Komm herein\s+~', '', $now['post_content']); }); check('  taken out: that is listed', array('left'), array_column($merged['questions'], 'reason'));
// The fifth review, merge part.
$again = function($post, $edit = null, $choose = array()) {
    $now = array('post_content' => copies($post)['post_content']['written'], 'post_title' => isset(copies($post)['post_title']) ? copies($post)['post_title']['written'] : $post['post_title'], 'post_excerpt' => isset(copies($post)['post_excerpt']) ? copies($post)['post_excerpt']['written'] : $post['post_excerpt']);
    if ($post['post_type'] !== 'product') unset($now['post_excerpt']);
    if ($edit) $now['post_content'] = $edit($now['post_content']);
    $rows = array('post_content' => array('original' => '', 'written' => '', 'language' => '', 'map' => array('rebuild' => true)));
    for ($i = 0, $answers = array(); $i < 3; $i++) { $merged = qtrad_readable_merge($rows, $now, $answers); foreach ($merged['questions'] as $q) if (isset($choose[$q['reason']])) $answers[$q['key']] = $choose[$q['reason']]; }
    return $merged;
};
$three_titles = whole('Table', 'Tisch', 'Mesa'); $shorts = whole('Solid oak', 'Massive Eiche', 'Roble macizo');
$merged = $again(row('[:de]Aus Eiche.[:es]De roble.[:]', $three_titles, $shorts, 'product'));
check('A copy whose texts have different languages on top', array(array(), '[:de]Aus Eiche.[:es]De roble.[:]', $three_titles, $shorts), array($merged['questions'], $merged['fields']['post_content'], $merged['fields']['post_title'], $merged['fields']['post_excerpt']));
$merged = $again(row(whole('Hello', 'Hallo', 'Hola'), '[:de]Tisch[:es]Mesa[:]', '[:de]Kurz[:es]Corto[:]', 'product'));
check('  title and short description without the default language', array(array(), '[:de]Tisch[:es]Mesa[:]', '[:de]Kurz[:es]Corto[:]'), array($merged['questions'], $merged['fields']['post_title'], $merged['fields']['post_excerpt']));
$below = function($text) { return $text . "\n\nOnly in Germany."; }; $shared = row('120 x 80 cm.', $three_titles, $shorts, 'product');
$merged = $again($shared, $below, array('loose' => 'de')); check('A copy with a shared description and text below for one language', array("120 x 80 cm.", "120 x 80 cm.\n\nOnly in Germany.", "120 x 80 cm."), array(texts($merged)['en'], texts($merged)['de'], texts($merged)['es']));
$merged = $again($shared, $below, array('loose' => 'all')); check('  and for all', "120 x 80 cm.\n\nOnly in Germany.", $merged['fields']['post_content']);
$double = function($text) { return preg_replace_callback('~<details class="qtrad-translation qtrad-lang-de.*?</details>~s', function($found) { return $found[0] . "\n\n" . str_replace(array('Tisch', 'Hallo'), array('Esstisch', 'Guten Tag'), $found[0]); }, $text); };
$merged = $again(row(whole('Hello', 'Hallo', 'Hola'), $three_titles), $double, array('twice' => 'de')); check('An accordion twice, both for its language: the second title is kept too', array("Hallo\n\nEsstisch\n\nGuten Tag", 'Tisch'), array(texts($merged)['de'], texts($merged, 'post_title')['de']));
$merged = trip(row(whole('Hello', 'Hallo', 'Hola'), $three_titles), function(&$now) { foreach (array('de', 'es') as $code) $now['post_content'] = preg_replace('~<details class="qtrad-translation qtrad-lang-' . $code . '.*?</details>~s', "$0\n\n$0", $now['post_content'], 1); }, array('twice' => 'es'));
check('Accordions twice in two languages, all for one: its own title stays', array('Mesa', true), array(texts($merged, 'post_title')['es'], strpos(texts($merged)['es'], 'Hola') === 0 && strpos(texts($merged)['es'], "Tisch\n\nHallo") !== false));
$sold = row(whole('Hello.', 'Hallo.', 'Hola.'), $three_titles, $shorts, 'product'); $cut_short = function($text) { return str_replace("Massive Eiche\n\n", '', $text); };
foreach (array('post_content' => array('Hallo.', 'Solid oak'), 'post_excerpt' => array('Hello.', 'Hallo.')) as $answer => $expected) { $merged = $again($sold, $cut_short, array('part' => $answer)); check("A copy without its short description in one language: asked, $answer", array(true, trim($expected[$answer === 'post_content' ? 0 : 1])), array(in_array('part', array_column($merged['questions'], 'reason'), true), trim(texts($merged, $answer)['de']))); }
$long = row('120 x 80 cm.', 'T', whole("Oak.\n\nBy hand.\n\nTwo years.", "Eiche.\n\nVon Hand.\n\nZwei Jahre.", "Roble.\n\nA mano.\n\nDos."), 'product');
$merged = trip($long, function(&$now) { $now['post_content'] = str_replace(array("Eiche.\n\n", 'Zwei'), array("Eiche.\n\nNeu.\n\n", 'Drei'), $now['post_content']); });
check('A short description with a new paragraph and a word changed below it', array(array(), "Eiche.\n\nNeu.\n\nVon Hand.\n\nDrei Jahre."), array($merged['questions'], texts($merged, 'post_excerpt')['de']));
$border = row(whole('<h2>Made of oak</h2>', '<h2>Aus Eiche gebaut</h2>', '<h2>De roble</h2>'), 'T', whole("One.\n\nTwo.", "Eins.\n\nZwei.", "Uno.\n\nDos."), 'product');
$merged = trip($border, function(&$now) { $now['post_content'] = str_replace(array("Eins.\n\nZwei.", '<h2>Aus Eiche gebaut</h2>'), array("Zwei.\n\nEins.", 'Ganz neu im Angebot.'), $now['post_content']); }, array('part' => 'discard'));
check('An exchange across the border given up: all of it', $border['post_excerpt'], $merged['fields']['post_excerpt']);
$sold = row(whole("Solid oak.\n\nOiled.", "Massive Eiche.\n\nGeölt.", "Roble.\n\nAceite."), 'T', whole("One a.\n\nTwo b.\n\nThree c.", "Eins a.\n\nZwei b.\n\nDrei c.", "Uno.\n\nDos.\n\nTres."), 'product');
$merged = trip($sold, function(&$now) { $now['post_content'] = str_replace(array('Eins a', 'Zwei b'), array('Eins neu', 'Zwei neu'), $now['post_content']); });
check('Two paragraphs of a short description edited: the blank lines stay', array(array(), "Eins neu.\n\nZwei neu.\n\nDrei c."), array($merged['questions'], texts($merged, 'post_excerpt')['de']));
$sold = row(whole('Solid oak, oiled.', 'Massive Eiche, geölt.', 'Roble macizo.'), 'T', whole("For life.\n\nMade in Spain.", "Fürs Leben.\n\nIn Spanien gefertigt.", "Para siempre.\n\nHecho en España."), 'product');
$merged = trip($sold, function(&$now) { $now['post_content'] = str_replace(array("\n\nIn Spanien gefertigt.", 'Massive Eiche, geölt.'), array('', "Massive Eiche, geölt.\n\nDrei Jahre Garantie."), $now['post_content']); });
check('Its last paragraph deleted and one added at the end of the text: each in its place', array(array(), 'Fürs Leben.', "Massive Eiche, geölt.\n\nDrei Jahre Garantie."), array($merged['questions'], trim(texts($merged, 'post_excerpt')['de']), texts($merged)['de']));
$sold['post_excerpt'] = whole('For life.', 'Ein Tisch fürs Leben.', 'Para siempre.'); $merged = trip($sold, function(&$now) { $now['post_content'] = str_replace('Ein Tisch fürs Leben.', "Neu!\n\nEin Tisch fürs lange Leben.", $now['post_content']); });
check('A paragraph above an edited short description: both are the short description', array("Neu!\n\nEin Tisch fürs lange Leben.", 'Massive Eiche, geölt.'), array(texts($merged, 'post_excerpt')['de'], texts($merged)['de']));
$sold['post_excerpt'] = whole('For life.', 'Ein Tisch fürs Leben.', 'Para siempre.'); $merged = trip($sold, function(&$now) { $now['post_content'] = str_replace("Ein Tisch fürs Leben.\n\nMassive Eiche, geölt.", "Massive Eiche, gut geölt.\n\nEin Tisch fürs lange Leben.", $now['post_content']); });
check('Short description and text exchanged and both edited: asked', array(array('part'), 'Ein Tisch fürs Leben.', 'Massive Eiche, geölt.'), array(array_column($merged['questions'], 'reason'), texts($merged, 'post_excerpt')['de'], texts($merged)['de']));
$sold = row(whole(p('Oak'), p('Eiche'), p('Roble')), 'T', whole(p('Short'), p('Kurz'), p('Corto')), 'product'); $merged = trip($sold, function(&$now) { $now['post_content'] = str_replace('Kurz', 'Sehr kurz', $now['post_content']); });
check('A short description with blocks stays one', p('Sehr kurz'), texts($merged, 'post_excerpt')['de']);
$beach = row("<!-- wp:image {\"id\":7} -->\n<figure class=\"wp-block-image\"><img src=\"/a.jpg\" alt=\"" . whole('Beach', 'Strand', 'Playa') . '" class="wp-image-7"/><figcaption>' . whole('Our beach', 'Unser Strand', 'Nuestra playa') . "</figcaption></figure>\n<!-- /wp:image -->\n\n" . whole(p('Hi'), p('Hallo'), p('Hola')));
$merged = trip($beach, function(&$now) { $at = strpos($now['post_content'], '<!-- wp:group'); $now['post_content'] = str_replace(array('"id":7', '/a.jpg', 'image-7'), array('"id":8', '/b.jpg', 'image-8'), substr($now['post_content'], 0, $at)) . str_replace(array('"Strand"', 'Unser Strand'), array('"Bucht"', 'Unsere Bucht'), substr($now['post_content'], $at)); });
check('Another picture on top, description and caption changed in an accordion', array(array(), true), array($merged['questions'], strpos(texts($merged)['de'], '{"id":8} -->' . "\n" . '<figure class="wp-block-image"><img src="/b.jpg" alt="Bucht" class="wp-image-8"/><figcaption>Unsere Bucht<') !== false));
$merged = trip($beach, function(&$now) { $at = strpos($now['post_content'], '<!-- wp:group'); $now['post_content'] = str_replace(array('"id":7', '/a.jpg', 'image-7'), array('"id":8', '/b.jpg', 'image-8'), substr($now['post_content'], 0, $at)) . str_replace(array('"Strand"', '<figcaption>Unser Strand</figcaption>'), array('""', ''), substr($now['post_content'], $at)); });
check('Another picture on top, description and caption taken out in an accordion', array(array(), true), array($merged['questions'], strpos(texts($merged)['de'], '<img src="/b.jpg" alt="" class="wp-image-8"/></figure>') !== false));
$two = row('<p><img src="/a.jpg" alt="' . whole('Beach', 'Strand', 'Playa') . '"/><img src="/b.jpg" alt="' . whole('Pool', 'Becken', 'Piscina') . '"/> ' . whole('Hi', 'Hallo', 'Hola') . '</p>'); $merged = trip($two, function(&$now) { $at = strpos($now['post_content'], '<div'); $now['post_content'] = str_replace('/a.jpg', '/c.jpg', substr($now['post_content'], 0, $at)) . str_replace(array('<img src="/a.jpg" alt="Strand"/>', 'Becken'), array('', 'Schwimmbad'), substr($now['post_content'], $at)); });
check('One of two pictures taken out, the other described anew: it stays that picture', array(array(), '<p><img src="/b.jpg" alt="Schwimmbad"/> Hallo</p>'), array($merged['questions'], texts($merged)['de']));
$offer = row('<a href="/book" title="' . whole('Book now', 'Jetzt buchen', 'Reservar') . '">' . whole('Our offers', 'Unsere Angebote', 'Ofertas') . "</a>\n\n" . whole('Bye', 'Ade', 'Adiós')); $merged = trip($offer, function(&$now) { $at = strpos($now['post_content'], '<div'); $now['post_content'] = str_replace('/book', '/rooms', substr($now['post_content'], 0, $at)) . str_replace(array('Jetzt', 'Unsere'), array('Hier', 'Alle'), substr($now['post_content'], $at)); });
check('Another address on top, title and text of the link changed in an accordion', array(array(), "<a href=\"/rooms\" title=\"Hier buchen\">Alle Angebote</a>\n\nAde"), array($merged['questions'], texts($merged)['de']));
// The seventh review: something else in the place of a shared part.
$cells = '<table><tbody><tr><td>' . whole('Room', 'Zimmer', 'Cuarto') . '</td><td>45.50 €</td></tr><tr><td>' . whole('Parking', 'Parkplatz', 'Aparcamiento') . '</td><td>10.00 €</td></tr></tbody></table>';
$places = array(
    array($cells, '10.00 €', 'sold out', array('shared')), array($cells, '10.00 €', '12.00 €', array()),
    array(whole('Breakfast', 'Frühstück', 'Desayuno') . ' 12.00 €', '12.00 €', 'free', array('shared')),
    array(whole('Call us', 'Rufen Sie an', 'Llámenos') . ' +34 952 11 22 33', '+34 952 11 22 33', 'anytime', array('shared')),
    array(whole('Breakfast', 'Frühstück', 'Desayuno') . ': Hotel Sol', 'Hotel Sol', 'downstairs', array('shared')),
    array(whole('Reception', 'Rezeption', 'Recepción') . ': 555 123 ' . whole('from Monday', 'ab Montag', 'desde el lunes'), '555 123', '555 123 / 555 124', array('shared')),
    array(whole('Open daily.', 'Täglich offen.', 'Abierto a diario.') . "\n\nHotel Sol, Calle Mayor 5, 29610 Ojén\n\n" . whole('Dogs are welcome.', 'Hunde willkommen.', 'Perros bienvenidos.') . "\n\nx", "Hotel Sol, Calle Mayor 5, 29610 Ojén\n\nDogs are welcome", "Closed for renovation this winter.\n\nDogs are <a href=\"/d\">welcome</a>", array('shared')),
    array(whole('We are open every day', 'Wir haben jeden Tag offen', 'Abrimos cada día') . "\n\nTel. 555 123\n\n" . whole('Dogs are welcome', 'Hunde willkommen', 'Perros bienvenidos'), "every day\n\nTel. 555 123", 'every day now', array('shared')),
);
foreach ($places as $i => $one) { $merged = trip(row($one[0]), function(&$now) use ($one) { $at = strpos($now['post_content'], '<div'); $now['post_content'] = str_replace($one[1], $one[2], substr($now['post_content'], 0, $at)) . substr($now['post_content'], $at); });
    check("Shared part $i: {$one[2]}", array($one[3], false), array(array_column($merged['questions'], 'reason'), $one[3] && $merged['fields']['post_content'] !== $one[0])); }
$sold = row(whole('We deliver.', 'Wir liefern.', 'Entregamos.'), 'T', whole('A table.', 'Ein stabiler Tisch aus Eiche.', 'Una mesa.'), 'product');
foreach (array('Ein <strong>stabiler</strong> Tisch aus Eiche.' => array(), "Ein stabiler Tisch.\n\nAus Eiche." => array(), "Etwas ganz Neues.\n\nUnd noch mehr davon." => array('part')) as $new => $reasons) {
    $new = $reasons || strpos($new, "\n") ? $new : "Neu im Sortiment.\n\n$new"; $merged = trip($sold, function(&$now) use ($new) { $now['post_content'] = str_replace('Ein stabiler Tisch aus Eiche.', $new, $now['post_content']); });
    check('Short description as two paragraphs: ' . strip_tags($new), array($reasons, $reasons ? 'Ein stabiler Tisch aus Eiche.' : $new, 'Wir liefern.'), array(array_column($merged['questions'], 'reason'), texts($merged, 'post_excerpt')['de'], texts($merged)['de'])); }
// The eighth review.
$images = function($ids) { return "<!-- wp:gallery -->\n<figure class=\"wp-block-gallery\">" . implode("\n\n", array_map(function($id) { return "<!-- wp:image {\"id\":$id} -->\n<figure class=\"wp-block-image\"><img src=\"/$id.jpg\" alt=\"\"/></figure>\n<!-- /wp:image -->"; }, $ids)) . "</figure>\n<!-- /wp:gallery -->"; };
$items = function($words) { return "<!-- wp:list -->\n<ul class=\"wp-block-list\">" . implode("\n\n", array_map(function($word) { return "<!-- wp:list-item -->\n<li>$word</li>\n<!-- /wp:list-item -->"; }, $words)) . "</ul>\n<!-- /wp:list -->"; };
$around = function($inner) { return row(whole(p('One'), p('Eins'), p('Uno')) . "\n\n$inner\n\n" . whole(p('Two'), p('Zwei'), p('Dos'))); };
foreach (array('A picture in a shared gallery' => array($images(array(1, 2)), $images(array(1, 2, 3))), 'A first picture in a shared gallery' => array($images(array(1, 2)), $images(array(3, 1, 2))), 'An item in a shared list' => array($items(array('WLAN', 'Sauna')), $items(array('WLAN', 'Sauna', 'Golf')))) as $name => $one)
    check("$name: for all languages", array(array(), $around($one[1])['post_content']), array_values(array_intersect_key($merged = trip($around($one[0]), $top(array($one[0] => $one[1]))), array('questions' => 1)) + array(1 => $merged['fields']['post_content'])));
$words = $items(array(whole('Pool', 'Becken', 'Piscina'), whole('Bar', 'Tresen', 'Barra'))); $merged = trip($around($words), $top(array($items(array('Pool', 'Bar')) => $items(array('Pool', 'Bar', 'Golf')))));
check('An item in a list translated item by item: asked', true, $asks('shared', $merged, $around($words)));
$button = row('<a href="/book">' . whole('Book now', 'Jetzt buchen', 'Reservar') . '</a>'); $merged = trip($button, $top(array('"/book"' => '"/booking" target="_blank"')));
check('Another address for a translated link: for all, the words stay', array(array(), str_replace('"/book"', '"/booking" target="_blank"', $button['post_content'])), array($merged['questions'], $merged['fields']['post_content']));
foreach (array(array('12', '12.50'), array('950', '1,050'), array('9', '9:30')) as $one) { $merged = trip(row(whole('Room', 'Zimmer', 'Cuarto') . " {$one[0]} EUR"), $top(array($one[0] => $one[1])));
    check("A number gets another part: {$one[1]}", array(array(), whole('Room', 'Zimmer', 'Cuarto') . " {$one[1]} EUR"), array($merged['questions'], $merged['fields']['post_content'])); }
$cell = row('<table><tbody><tr><td>' . whole('Room', 'Zimmer', 'Cuarto') . '</td><td>45 EUR</td><td>10%</td><td>3</td></tr></tbody></table>'); check('A number replaced by words with a number in them: asked', true, $asks('shared', trip($cell, $top(array('10%' => 'ask us 2 weeks before'))), $cell));
foreach (array('classic' => array($plain, 'Zwei'), 'blocks' => array($three, 'Zwei')) as $name => $one) {
    $strip = function(&$now) { $now['post_content'] = preg_replace(array('~(<[a-z][^<>]*?)\sclass="[^"]*"~', '~,?"className":"[^"]*"~'), array('$1', ''), $now['post_content']); };
    $merged = trip($one[0], function(&$now) use ($strip) { $now['post_content'] = str_replace('Zwei', 'Drei', $now['post_content']); $strip($now); });
    check("All class names gone, $name: the edit goes to its language", array(array(), true, false, false), array($merged['questions'], strpos(texts($merged)['de'], 'Drei') !== false, strpos(texts($merged)['en'], 'Drei'), strpos(texts($merged)['en'], '<details'))); }
$cover = function($more, $id, $text) { return "<!-- wp:cover {\"url\":\"/$id.jpg\",\"id\":$id$more} -->\n<div class=\"wp-block-cover\"><img src=\"/$id.jpg\"/><p>$text</p></div>\n<!-- /wp:cover -->"; };
$covers = row($cover('', 5, whole('Hi', 'Hallo', 'Hola'))); $merged = trip($covers, $in('de', array('"id":5}' => '"id":5,"minHeight":300}'), $top(array('5.jpg' => '9.jpg', '"id":5' => '"id":9'))));
check('A setting added in an accordion, another picture on top: both', array(array(), $cover(',"minHeight":300', 9, 'Hallo'), $cover('', 9, 'Hi')), array($merged['questions'], texts($merged)['de'], texts($merged)['en']));
$merged = trip($three, function(&$now) { $now['post_content'] = preg_replace('~<!-- wp:group \{"className":"qtrad-translations[^>]*-->\s*<div[^>]*>|</div>\s*<!-- /wp:group -->~', '', $now['post_content']); });
check('The accordions taken out of their group: their heading does not become text of a language', array(false, array()), array(strpos($merged['fields']['post_content'], 'Other languages'), $merged['questions']));
$own = row(whole('One', 'Eins', 'Uno') . "\n\nTel. 555 123\n\n" . whole('Two', 'Zwei', 'Dos')); $merged = trip($own, $top(array("\n\nTwo" => '')));
check('Classic: a paragraph of its own beside a shared one deleted, only on top', array(array(), 'Tel. 555 123', true, true), array($merged['questions'], trim(str_replace('One', '', texts($merged)['en'])), strpos(texts($merged)['de'], 'Zwei') !== false, strpos(texts($merged)['es'], 'Dos') !== false));
// The ninth review.
$boxed = array(
    'everything in a group' => array(function($text) { return "<!-- wp:group -->\n<div class=\"wp-block-group\">$text</div>\n<!-- /wp:group -->"; }, array('around')),
    'the accordions in a colored group' => array(function($text) { $at = strpos($text, '<!-- wp:group'); return substr($text, 0, $at) . "<!-- wp:group {\"backgroundColor\":\"grey\"} -->\n<div class=\"wp-block-group has-grey-background-color\">" . substr($text, $at) . "</div>\n<!-- /wp:group -->"; }, array()),
    'the accordions in a column beside the text' => array(function($text) { $at = strpos($text, '<!-- wp:group'); return "<!-- wp:columns -->\n<div class=\"wp-block-columns\"><!-- wp:column -->\n<div class=\"wp-block-column\">" . rtrim(substr($text, 0, $at)) . "</div>\n<!-- /wp:column -->\n\n<!-- wp:column -->\n<div class=\"wp-block-column\">" . substr($text, $at) . "</div>\n<!-- /wp:column --></div>\n<!-- /wp:columns -->"; }, array('around')),
    'the class of the group emptied' => array(function($text) { return preg_replace('~qtrad-translations[^"]*~', '', $text); }, array()),
);
foreach ($boxed as $name => $one) { $merged = trip($three, function(&$now) use ($one) { $now['post_content'] = $one[0](str_replace('Zwei', 'Drei', $now['post_content'])); });
    check("A box, $name: the texts stay whole", array(str_replace('Zwei', 'Drei', $three['post_content']), $one[1]), array($merged['fields']['post_content'], array_column($merged['questions'], 'reason'))); }
$headed = function($title) { return row(whole(h('House') . "\n\n" . p('One'), h('Haus') . "\n\n" . p('Eins'), h('Casa') . "\n\n" . p('Uno')), $title); }; $bare = function(&$now) { $now['post_content'] = preg_replace(array('~(<[a-z][^<>]*?)\sclass="[^"]*"~', '~,?"className":"[^"]*"~'), array('$1', ''), $now['post_content']); };
$merged = trip($headed('Same'), $bare); check('No class names, no translated title: the first heading stays in the text', array($headed('Same')['post_content'], array()), array(str_replace('<h2>', '<h2 class="wp-block-heading">', $merged['fields']['post_content']), $merged['questions']));
$merged = trip($headed(whole('T', 'Tit', 'Tito')), function(&$now) use ($bare) { $now['post_content'] = preg_replace('~<!-- wp:heading \{"level":3[^>]*-->\s*<h3[^>]*>Tit</h3>\s*<!-- /wp:heading -->\s*~', '', $now['post_content']); $bare($now); });
check('No class names, the title deleted: the first heading does not become the title', array(whole('T', 'Tit', 'Tito'), true, array('title')), array($merged['fields']['post_title'], strpos(texts($merged)['de'], 'Haus') !== false, array_column($merged['questions'], 'reason')));
$h3 = function($text) { return "<!-- wp:heading {\"level\":3} -->\n<h3>$text</h3>\n<!-- /wp:heading -->"; };
$third = function($title) use ($h3) { return row(whole($h3('House') . "\n\n" . p('One'), $h3('Haus') . "\n\n" . p('Eins'), $h3('Casa') . "\n\n" . p('Uno')), $title); };
$merged = trip($third('Same'), $bare); check('No class names, no translated title: a first h3 stays in the text', array(array(), true), array($merged['questions'], strpos(texts($merged)['de'], 'Haus') !== false));
$merged = trip($third(whole('T', 'Tit', 'Tito')), function(&$now) use ($bare) { $now['post_content'] = preg_replace('~<!-- wp:heading \{"level":3[^>]*-->\s*<h3[^>]*>Tit</h3>\s*<!-- /wp:heading -->\s*~', '', $now['post_content']); $bare($now); });
check('No class names, the title deleted: a first h3 does not become the title', array(whole('T', 'Tit', 'Tito'), true), array($merged['fields']['post_title'], strpos(texts($merged)['de'], 'Haus') !== false));
$merged = trip($third('Same'), function(&$now) use ($bare, $h3) { $now['post_content'] = str_replace($h3('Haus'), $h3('Neu') . "\n\n" . $h3('Haus'), str_replace(' class="wp-block-heading"', '', $now['post_content'])); $bare($now); });
check('No class names, no translated title: an h3 added at the beginning is text', array(true, array()), array(strpos(texts($merged)['de'], 'Neu') !== false, $merged['questions']));
$picture = function($caption) { return "<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"$caption.jpg\" alt=\"\"/><figcaption>$caption</figcaption></figure>\n<!-- /wp:image -->"; };
$shots = row("<!-- wp:gallery -->\n<figure class=\"wp-block-gallery\">" . str_replace('figcaption>A<', 'figcaption>' . whole('Sea', 'Meer', 'Mar') . '<', $picture('A')) . "\n\n" . str_replace('figcaption>B<', 'figcaption>' . whole('Hill', 'Berg', 'Monte') . '<', $picture('B')) . "</figure>\n<!-- /wp:gallery -->");
$merged = trip($shots, function(&$now) use ($picture) { $at = strpos($now['post_content'], '<!-- /wp:image -->') + 18; $now['post_content'] = substr_replace($now['post_content'], "\n\n" . $picture('Lake'), $at, 0); });
check('A picture with a caption in a gallery with translated captions: asked', true, count($merged['questions']) > 0 && strpos(json_encode($merged['questions']), 'Lake') !== false);
$group = function($inner, $more = '') { return "<!-- wp:group {\"backgroundColor\":\"pale\"} -->\n<div class=\"wp-block-group has-pale-background-color\">$inner$more</div>\n<!-- /wp:group -->"; };
$into = function(&$now, $end) { $at = strpos($now['post_content'], '<!-- wp:group {"className":"qtrad-'); $all = substr($now['post_content'], $at); $top = rtrim(substr($now['post_content'], 0, $at)); $now['post_content'] = substr($top, 0, -strlen($end)) . "\n\n" . rtrim($all) . $end; };
$mine = row(p(whole('Hello', 'Hallo', 'Hola')) . "\n\n" . $group(p(whole('Box', 'Kasten', 'Caja')))); $merged = trip($mine, function(&$now) use ($into) { $into($now, "</div>\n<!-- /wp:group -->"); });
check('The accordions moved into a box of the post: the box stays', array($mine['post_content'], array()), array($merged['fields']['post_content'], $merged['questions']));
$mine = row(p(whole('Hello', 'Hallo', 'Hola')) . "\n\n" . $group(p(whole('Box', 'Kasten', 'Caja')))); $merged = trip($mine, function(&$now) use ($into) { $into($now, "</div>\n<!-- /wp:group -->"); $now['post_content'] = str_replace('Box', 'Crate', $now['post_content']); });
check('The same with an edit in that box', array(str_replace('Box', 'Crate', $mine['post_content']), array()), array($merged['fields']['post_content'], $merged['questions']));
$mine = row("<div class=\"box\">\n<p>" . whole('Hello', 'Hallo', 'Hola') . "</p>\n</div>"); $merged = trip($mine, function(&$now) { $at = strpos($now['post_content'], '<div class="qtrad-'); $now['post_content'] = str_replace("</p>\n</div>\n\n", "</p>\n\n", substr($now['post_content'], 0, $at)) . rtrim(substr($now['post_content'], $at)) . "\n</div>"; });
check('The same in classic content', array($mine['post_content'], array()), array($merged['fields']['post_content'], $merged['questions']));
$merged = trip($three, function(&$now) { $at = strpos($now['post_content'], '<!-- wp:group {"className":"qtrad-'); $now['post_content'] = substr($now['post_content'], 0, $at) . "<!-- wp:details -->\n<details class=\"wp-block-details\"><summary>Languages</summary>" . rtrim(substr($now['post_content'], $at)) . "</details>\n<!-- /wp:details -->"; });
check('All accordions in one: nothing of it stays in the text', array($three['post_content'], array('around'), true), array($merged['fields']['post_content'], array_column($merged['questions'], 'reason'), strpos(json_encode($merged['questions']), 'Languages') !== false));
$image = function($alt, $caption) { return "<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"7.jpg\" alt=\"$alt\"/>$caption</figure>\n<!-- /wp:image -->"; };
$described = row($image(whole('View', 'Blick', 'Vista'), '')); check('A caption added to a picture with a translated description: asked', true, $asks('shared', trip($described, $top(array('"View"/>' => '"View"/><figcaption>The garden</figcaption>'))), $described));
$captioned = row($image('', '<figcaption>' . whole('View', 'Blick', 'Vista') . '</figcaption>')); check('A description added to a picture with a translated caption: asked', true, $asks('shared', trip($captioned, $top(array('alt=""' => 'alt="The garden"'))), $captioned));
$cells = row('<table><tbody><tr><td>' . whole('Room', 'Zimmer', 'Cuarto') . '</td><td>50 EUR</td><td></td></tr><tr><td>' . whole('House', 'Haus', 'Casa') . '</td><td>90 EUR</td><td></td></tr></tbody></table>'); check('Words in an empty cell of a table with translated words: asked', true, $asks('shared', trip($cells, $top(array('90 EUR</td><td>' => '90 EUR</td><td>with breakfast'))), $cells));
$huge = "<!-- wp:acme/box {\"x\":\"" . str_repeat('word ', 10000) . "\"} /-->"; $shots = row(p(whole('Hello', 'Hallo', 'Hola')) . "\n\n$huge\n\n<!-- wp:gallery -->\n<figure class=\"wp-block-gallery\">" . $image('', '') . "</figure>\n<!-- /wp:gallery -->");
$merged = trip($shots, $top(array("<!-- /wp:image --></figure>" => "<!-- /wp:image -->\n\n" . str_replace('7.jpg', '8.jpg', $image('', '')) . "</figure>"))); check('A picture for all languages after a block with very many settings', array(1, 1, 1), array_map(function($text) { return substr_count($text, '8.jpg'); }, array_values(texts($merged))));
// The eleventh review.
$box = function($settings) { return "<!-- wp:acme/box $settings /-->"; };
$plain = function($inner) { return "<!-- wp:group -->\n<div class=\"wp-block-group\">$inner</div>\n<!-- /wp:group -->"; }; $boxing = function(&$now) use ($plain) { $at = strpos($now['post_content'], '<!-- wp:group {"className":"qtrad-'); $now['post_content'] = substr($now['post_content'], 0, $at) . $plain(rtrim(substr($now['post_content'], $at))); };
foreach (array('last' => array(p(whole('Hello', 'Hallo', 'Hola')), $plain(p(whole('Box', 'Kasten', 'Caja')))), 'first' => array($plain(p(whole('Box', 'Kasten', 'Caja'))), p(whole('Hello', 'Hallo', 'Hola')))) as $name => $parts) { $mine = row(implode("\n\n", $parts)); $merged = trip($mine, $boxing);
    check("The accordions grouped in a post that has such a group, $name: no empty box stays", array($mine['post_content'], array()), array($merged['fields']['post_content'], $merged['questions'])); }
$mine = row(p(whole('Hello', 'Hallo', 'Hola')) . "\n\n" . $plain(p(whole('Box', 'Kasten', 'Caja')))); $merged = trip($mine, function(&$now) use ($into) { $into($now, "</div>\n<!-- /wp:group -->"); $now['post_content'] = preg_replace('~<!-- wp:group -->\n<div class="wp-block-group">~', "<!-- wp:group {\"className\":\"wide\"} -->\n<div class=\"wp-block-group wide\">", $now['post_content'], 1); });
check('The accordions moved into a group whose settings were changed: the group stays', array(array(), 1, 1), array($merged['questions'], substr_count($merged['fields']['post_content'], 'class="wp-block-group wide"'), substr_count($merged['fields']['post_content'], '<!-- /wp:group -->')));
$column = function($inner) { return "<!-- wp:column -->\n<div class=\"wp-block-column\">$inner</div>\n<!-- /wp:column -->"; }; $phone = p('Tel. 555 123'); $shared_columns = row(p(whole('Hello', 'Hallo', 'Hola')) . "\n\n<!-- wp:columns -->\n<div class=\"wp-block-columns\">" . $column(p(whole('Left', 'Links', 'Izquierda'))) . "\n\n" . $column($phone) . "</div>\n<!-- /wp:columns -->");
$merged = trip($shared_columns, $top(array($phone => "$phone\n\n" . p('Closed in May')))); check('A paragraph added in a column that all languages share: only in the language on top', array(array(0, 1, 0), array()), array(array_map(function($text) { return substr_count($text, 'Closed'); }, array_values(texts($merged))), $merged['questions']));
$contact = row(p(whole('Phone', 'Telefon', 'Teléfono') . ': 555 123')); $merged = trip($contact, $top(array('555 123' => '<a href="tel:555123">555 123</a>'))); check('A shared number beside a translated word made a link: for all, not asked', array(array(1, 1, 1), array()), array(array_map(function($text) { return substr_count($text, '<a href="tel:555123">555 123</a>'); }, array_values(texts($merged))), $merged['questions']));
check('Items swapped and one renamed: which price belongs to which, nobody can tell', null, qtrad_readable_merge_tags($box('{"l":[{"n":"Basis","p":"30"},{"n":"Profi","p":"30"}]}'), $box('{"l":[{"n":"Basis","p":"30"},{"n":"Profi","p":"55"}]}'), $box('{"l":[{"n":"Profi neu","p":"30"},{"n":"Basis","p":"30"}]}')));
// The twelfth review.
$count = function($merged, $find) { return array(array_map(function($text) use ($find) { return substr_count($text, $find); }, array_values(texts($merged))), $merged['questions']); };
$li = function($text) { return "<!-- wp:list-item -->\n<li>$text</li>\n<!-- /wp:list-item -->"; }; $ul = function(...$items) use ($li) { return "<!-- wp:list -->\n<ul class=\"wp-block-list\">" . implode("\n\n", array_map($li, $items)) . "</ul>\n<!-- /wp:list -->"; };
$shop = row(p(whole('Hello', 'Hallo', 'Hola')) . "\n\n" . $ul('Milk', 'Eggs') . "\n\n" . p(whole('Bye', 'Ade', 'Adiós')));
$merged = trip($shop, $top(array($ul('Milk', 'Eggs') => $ul('Milk', 'Eggs', 'Bread') . "\n\n" . h('How to order') . "\n\n" . $ul('By phone', 'By mail'))));
check('An item added to a shared list, and a section with a list below it: the item for all', array(array(1, 1, 1), array()), $count($merged, '<li>Bread</li>')); check('The section only on top', array(array(0, 1, 0), array()), $count($merged, '<li>By phone</li>')); check('And its heading', array(array(0, 1, 0), array()), $count($merged, 'How to order'));
$merged = trip($shop, $top(array($ul('Milk', 'Eggs') => $ul('Opening hours') . "\n\n" . $ul('Bread', 'Milk', 'Eggs')))); check('A new list above and an item first', array(array(array(1, 1, 1), array()), array(array(0, 1, 0), array())), array($count($merged, '<li>Bread</li>'), $count($merged, 'Opening hours')));
$merged = trip($shop, $top(array('<li>Eggs</li>' => '<li>Eggs' . $ul('Brown') . '</li>'))); check('A list in an item of a shared list: for all', array(array(1, 1, 1), array()), $count($merged, 'Brown'));
$merged = trip($shared_columns, $top(array($phone => "$phone\n\n" . '<!-- wp:acme/card {"title":"Opening hours in summer"} /-->'))); check('A block with its words in the settings, in a shared column: only on top', array(array(0, 1, 0), array()), $count($merged, 'Opening hours'));
$merged = trip($shared_columns, $top(array($phone => "$phone\n\n" . '<!-- wp:spacer {"height":"20px","className":"one two"} /-->'))); check('A block without words there: for all', array(array(1, 1, 1), array()), $count($merged, 'wp:spacer'));
$beds = array(array(whole('Bed', 'Bett', 'Cama'), 9), array(whole('Sofa', 'Couch', 'Sofá'), 9), array(whole('Lamp', 'Lampe', 'Luz'), 7));
$swapped = function($format, $glue, $from, $to, $new) use ($beds) {
    $rows = array(); $german = array(); $names = array('Bett', 'Couch', 'Lampe'); foreach ($beds as $i => $bed) { $rows[] = sprintf($format, $bed[0], $bed[1]); $german[] = sprintf($format, $names[$i], $bed[1]); }
    $merged = trip(row(whole(p('Hello'), p('Hallo'), p('Hola')) . "\n\n" . $from . implode($glue, $rows) . $to), function(&$now) use ($format, $glue, $german, $new) {
        $now['post_content'] = str_replace(array(sprintf($format, 'Sofa', 9), $german[0] . $glue . $german[1]), array(sprintf($format, 'Sofa', 10), $new[0] . $glue . $new[1]), $now['post_content']); });
    $text = texts($merged)['de']; return array(strpos($text, sprintf($format, 'Couch', 10)) !== false, strpos($text, $new[1]) !== false, $merged['questions']);
};
foreach (array('a table' => array('<tr><td>%s</td><td>%s EUR</td></tr>', '', "<!-- wp:table -->\n<figure class=\"wp-block-table\"><table><tbody>", "</tbody></table></figure>\n<!-- /wp:table -->"), 'a list' => array($li('%s, %s EUR'), "\n\n", "<!-- wp:list -->\n<ul class=\"wp-block-list\">", "</ul>\n<!-- /wp:list -->"), 'lines' => array('%s, %s EUR', '<br>', "<!-- wp:paragraph -->\n<p>", "</p>\n<!-- /wp:paragraph -->")) as $name => $one)
    foreach (array('' => 'Bett', ' and one renamed' => 'Bett neu') as $more => $label) check("Rows with equal prices in another order in one language$more, $name: the new price stays with its row", array(true, true, array()), $swapped($one[0], $one[1], $one[2], $one[3], array(sprintf($one[0], 'Couch', 9), sprintf($one[0], $label, 9))));
$merged = trip(row(whole(p('Hello'), p('Hallo'), p('Hola')) . "\n\n" . p($beds[0][0] . ', 9 EUR (A4)<br>' . $beds[1][0] . ', 9 EUR (A4)')), function(&$now) { $now['post_content'] = str_replace(array('Bed, 9', 'Bett, 9 EUR (A4)<br>Couch, 9 EUR (A4)'), array('Bed, 10', 'Couch, 9 EUR (A4)<br>Bett, 9 EUR (A4)'), $now['post_content']); });
check('Two lines that differ only in their names, swapped in one language: the new price stays with its line', array(true, array()), array(strpos(texts($merged)['de'], 'Couch, 9 EUR (A4)<br>Bett, 10 EUR (A4)') !== false, $merged['questions']));
$short = row(whole('Hello', 'Hallo', 'Hola') . "\n\n" . whole('Bed', 'Bett', 'Cama') . ": 20 EUR\n\n" . whole('Sofa', 'Couch', 'Sofá') . ': 27 EUR'); $merged = trip($short, function(&$now) { $now['post_content'] = str_replace(array('Bed: 20', "Bett: 20 EUR\n\nCouch: 27 EUR"), array('Bed: 30', "Couch: 27 EUR\n\nBett: 20 EUR"), $now['post_content']); });
check('Short paragraphs in another order: the price too', array(true, array()), array(strpos(texts($merged)['de'], "Couch: 27 EUR\n\nBett: 30 EUR") !== false, $merged['questions']));
$items = '{"items":[{"t":"%s","p":"9"},{"t":"%s","p":"9"},{"t":"%s","p":"9"}]}'; $mine = row(whole(p('Hello'), p('Hallo'), p('Hola')) . "\n\n" . $box(sprintf($items, $beds[0][0], $beds[1][0], $beds[2][0])));
$merged = trip($mine, function(&$now) { $now['post_content'] = str_replace(array('"Bed","p":"9"', '"Lampe"'), array('"Bed","p":"10"', '"Lampe neu"'), $now['post_content']); }); check('A price in a list of settings, and a title edited in one language: only the one item', array(true, array()), array(strpos(texts($merged)['de'], '[{"t":"Bett","p":"10"},{"t":"Couch","p":"9"},{"t":"Lampe neu","p":"9"}]') !== false, $merged['questions']));
$merged = trip($mine, function(&$now) { $now['post_content'] = str_replace(array('"Bed","p":"9"', '{"t":"Bett","p":"9"},{"t":"Couch","p":"9"}'), array('"Bed","p":"10"', '{"t":"Couch","p":"9"},{"t":"Bett neu","p":"9"}'), $now['post_content']); }); check('Items swapped and renamed at once: no price at the wrong item', false, strpos(texts($merged)['de'], '"Couch","p":"10"'));
$red = "<!-- wp:group {\"className\":\"red\"} -->\n<div class=\"wp-block-group red\">" . p(whole('Hello', 'Hallo', 'Hola')) . "\n\n" . p('Tel 555') . "</div>\n<!-- /wp:group -->"; $merged = trip(row($red), function(&$now) use ($into, $boxing) { $boxing($now); $at = strpos($now['post_content'], "</div>\n<!-- /wp:group -->"); $box = trim(substr($now['post_content'], $at + strlen("</div>\n<!-- /wp:group -->"))); $now['post_content'] = substr($now['post_content'], 0, $at) . "\n\n" . $box . "</div>\n<!-- /wp:group -->"; });
check('The accordions grouped and moved into a box of the post with a short text: the box stays', 1, substr_count($merged['fields']['post_content'], 'class="wp-block-group red"'));
// The thirteenth review: a value for all languages stays beside its name, or it is asked about.
$t13_group = function($inner) { return "<!-- wp:group -->\n<div class=\"wp-block-group\">$inner</div>\n<!-- /wp:group -->"; };
$t13_three = array('Calle Mayor 5, Madrid', 'Hotel Miramar', 'Tel 555 123 456'); $t13_top_text = whole(p('Hello'), p('Hallo'), p('Hola')) . "\n\n";
foreach (array('a group' => $t13_group(implode("\n\n", array_map('p', $t13_three))), 'a list' => $ul(...$t13_three), 'lines' => p(implode('<br>', $t13_three)), 'classic lines' => implode("<br>\n", $t13_three), 'a table' => "<!-- wp:table -->\n<figure class=\"wp-block-table\"><table><tbody><tr><td>" . implode('</td></tr><tr><td>', $t13_three) . "</td></tr></tbody></table></figure>\n<!-- /wp:table -->") as $name => $t13_body) {
    $t13_post = row(($name === 'classic lines' ? whole('Hello', 'Hallo', 'Hola') . "\n\n" : $t13_top_text) . $t13_body);
    check("One shared text replaced by another one beside others that stay, $name: asked", true, $asks('shared', trip($t13_post, $top(array('Hotel Miramar' => 'We are closed in August'))), $t13_post));
    check("A correction there, $name: for all", array(array(1, 1, 1), array()), $count(trip($t13_post, $top(array('Hotel Miramar' => 'Hotel Miramar Sol'))), 'Hotel Miramar Sol'));
}
$t13_drinks = row($t13_top_text . $ul('Beer 3 EUR', 'Wine 5 EUR', 'Coffee 2 EUR')); $merged = trip($t13_drinks, $top(array($ul('Beer 3 EUR', 'Wine 5 EUR', 'Coffee 2 EUR') => $ul('Beer 3 EUR', 'Wine 5 EUR') . "\n\n" . $ul('Fresh cake 4 EUR', 'Tea 1 EUR'))));
check('The last item deleted and a new list below: asked, not a changed item', true, $asks('shared', $merged, $t13_drinks));
$t13_a = whole('Adults', 'Erwachsene', 'Adultos'); $t13_c = whole('Children', 'Kinder', 'Niños'); $t13_g = whole('Groups', 'Gruppen', 'Grupos');
$t13_cell = function(...$rows) { return "<!-- wp:table -->\n<figure class=\"wp-block-table\"><table><tbody>" . implode('', $rows) . "</tbody></table></figure>\n<!-- /wp:table -->"; };
$t13_beside = function($merged, $right) { $text = preg_replace('~<!--.*?-->|\s+~s', '', texts($merged)['de']); $asked = array_column($merged['questions'], 'reason'); return array(strpos($text, preg_replace('~<!--.*?-->|\s+~s', '', $right)) !== false, $asked); };
foreach (array(
    'items in items' => array($ul($t13_a . $ul('9 EUR'), $t13_c . $ul('9 EUR')), $ul('Kinder' . $ul('9 EUR'), 'Erwachsene' . $ul('9 EUR'))),
    'items in items with a translated word' => array($ul($t13_a . $ul(whole('Bed', 'Bett', 'Cama') . ' 9 EUR'), $t13_c . $ul(whole('Bed', 'Bett', 'Cama') . ' 9 EUR')), $ul('Kinder' . $ul('Bett 9 EUR'), 'Erwachsene' . $ul('Bett 9 EUR'))),
    'names and values in lines' => array(p("$t13_a<br>9 EUR<br>$t13_c<br>9 EUR"), p('Kinder<br>9 EUR<br>Erwachsene<br>9 EUR')),
    'a definition list' => array("<!-- wp:html -->\n<dl><dt>$t13_a</dt><dd>9 EUR</dd><dt>$t13_c</dt><dd>9 EUR</dd></dl>\n<!-- /wp:html -->", '<dl><dt>Kinder</dt><dd>9 EUR</dd><dt>Erwachsene</dt><dd>9 EUR</dd></dl>'),
    'cells over two rows' => array($t13_cell("<tr><td rowspan=\"2\">$t13_a</td><td>1</td></tr><tr><td>9 EUR</td></tr>", "<tr><td rowspan=\"2\">$t13_c</td><td>1</td></tr><tr><td>9 EUR</td></tr>"), '<tr><td rowspan="2">Kinder</td><td>1</td></tr><tr><td>9 EUR</td></tr><tr><td rowspan="2">Erwachsene</td><td>1</td></tr><tr><td>9 EUR</td></tr>'),
    'the names above the columns' => array($t13_cell("<tr><td>$t13_a</td><td>$t13_c</td><td>$t13_g</td></tr>", '<tr><td>9 EUR</td><td>9 EUR</td><td>9 EUR</td></tr>'), '<tr><td>Kinder</td><td>Erwachsene</td><td>Gruppen</td></tr><tr><td>9 EUR</td><td>9 EUR</td><td>9 EUR</td></tr>'),
    'a list in a cell' => array($t13_cell("<tr><td>$t13_a</td><td><ul><li>9 EUR</li></ul></td></tr>", "<tr><td>$t13_c</td><td><ul><li>9 EUR</li></ul></td></tr>"), '<tr><td>Kinder</td><td><ul><li>9 EUR</li></ul></td></tr><tr><td>Erwachsene</td><td><ul><li>9 EUR</li></ul></td></tr>'),
) as $name => $one) {
    $merged = trip(row($t13_top_text . $one[0]), function(&$now) { $at = strpos($now['post_content'], 'Adults'); $at = strpos($now['post_content'], '9 EUR', $at); $now['post_content'] = str_replace(array('Erwachsene', 'Kinder', '~~'), array('~~', 'Erwachsene', 'Kinder'), substr_replace($now['post_content'], '10 EUR', $at, 5)); });
    check("Two names exchanged in one language and a price changed on top, $name: told", array(true, array('missed')), $t13_beside($merged, $one[1]));
    $merged = trip(row($t13_top_text . $one[0]), function(&$now) { $at = strpos($now['post_content'], '9 EUR'); $now['post_content'] = str_replace('Kinder', 'Kinder bis 12', substr_replace($now['post_content'], '10 EUR', $at, 5)); });
    check("One name with a word more and a price changed on top, $name: no question", array(array(1, 1, 1), array()), $count($merged, '10 EUR'));
}
foreach (array('a list' => array($ul("9 EUR $t13_a", "9 EUR $t13_c", "9 EUR $t13_g"), $li('9 EUR Erwachsene') . "\n\n", ''), 'lines' => array(p("9 EUR $t13_a<br>9 EUR $t13_c<br>9 EUR $t13_g"), '9 EUR Erwachsene<br>', '')) as $name => $one) {
    $merged = trip(row($t13_top_text . $one[0]), function(&$now) use ($one) { $at = strpos($now['post_content'], '9 EUR'); $now['post_content'] = str_replace($one[1], $one[2], substr_replace($now['post_content'], '10 EUR', $at, 5)); });
    check("The value first, and the first entry removed, $name: its price goes nowhere", array(0, array()), array(substr_count(texts($merged)['de'], '10 EUR'), array_column($merged['questions'], 'reason')));
}
foreach (array('9 EUR' => array('9 EUR Erwachsene 9 EUR Kinder 9 EUR', array('order')), '' => array('Kinder Erwachsene', array())) as $value => $wanted) {
    $value = $value === '' ? '' : p($value) . "\n\n"; $merged = trip(row($t13_top_text . $value . p($t13_a) . "\n\n" . $value . p($t13_c) . "\n\n" . $value), function(&$now) { $now['post_content'] = str_replace(array('Erwachsene', 'Kinder', '~~'), array('~~', 'Erwachsene', 'Kinder'), $now['post_content']); });
    check('Two paragraphs exchanged in an accordion, ' . ($value ? 'with a shared price below each: asked' : 'with nothing between them: done'), array('Hallo ' . $wanted[0], $wanted[1]), array(trim(preg_replace('~\s+~', ' ', strip_tags(texts($merged)['de']))), array_column($merged['questions'], 'reason')));
}
$t13_list = '<!-- wp:acme/box {"items":[{"t":"%s","p":"9"},{"t":"%s","p":"9"}]} /-->';
$merged = trip(row($t13_top_text . sprintf($t13_list, $t13_a, $t13_c)), function(&$now) { $now['post_content'] = str_replace(array('"Adults","p":"9"', '"Erwachsene","p":"9"}'), array('"Adults","p":"10"', '"Erwachsene","p":"9"},{"t":"Studenten","p":"9"}'), $now['post_content']); });
check('An item added in one language behind the one with a new price: no question', array(true, array()), array(strpos(texts($merged)['de'], '[{"t":"Erwachsene","p":"10"},{"t":"Studenten","p":"9"},{"t":"Kinder","p":"9"}]') !== false, $merged['questions']));
$t13_row = function($name) { return "<tr><td>$name</td><td>9 EUR</td></tr>"; };
$merged = trip(row($t13_top_text . $t13_cell($t13_row($t13_a), $t13_row($t13_c), $t13_row($t13_g))), function(&$now) use ($t13_row) { $now['post_content'] = str_replace(array('Children</td><td>9 EUR', $t13_row('Erwachsene') . $t13_row('Kinder')), array('Children</td><td>10 EUR', $t13_row('Erwachsene ab 18')), $now['post_content']); });
check('The row with the new price removed in one language, and the one before it renamed: not there without a question', array(0, array('beside')), array(substr_count(texts($merged)['de'], '10 EUR'), array_column($merged['questions'], 'reason')));
$t13_two = function($name, $value) { return "<tr><td rowspan=\"2\">$name</td><td>1</td></tr><tr><td>$value</td></tr>"; };
$merged = trip(row($t13_top_text . $t13_cell($t13_two($t13_g, 'old'), $t13_two($t13_a, 'new'), $t13_two($t13_c, 'new'))), function(&$now) { $at = strpos($now['post_content'], '<td>new</td>'); $now['post_content'] = str_replace(array('Erwachsene', 'Kinder', '~~'), array('~~', 'Erwachsene', 'Kinder'), substr_replace($now['post_content'], '<td>B5</td>', $at, 12)); });
check('Cells over two rows below a first row with another name: asked', array(false, array('missed')), array(strpos(texts($merged)['de'], 'B5') !== false, array_column($merged['questions'], 'reason')));
$t13_fields = '<!-- wp:acme/prices {"data":{"rows_0_t":"%s","rows_0_p":"9","rows_1_t":"%s","rows_1_p":"9","rows":2}} /-->';
$merged = trip(row($t13_top_text . sprintf($t13_fields, $t13_a, $t13_c)), function(&$now) { $now['post_content'] = str_replace(array('"Adults","rows_0_p":"9"', '"rows_0_t":"Erwachsene"', '"rows_1_t":"Kinder"'), array('"Adults","rows_0_p":"10"', '"rows_0_t":"Kinder"', '"rows_1_t":"Erwachsene"'), $now['post_content']); });
check('Numbered settings, and their names exchanged in one language: asked', array(false, array('missed')), array(strpos(texts($merged)['de'], '"10"') !== false, array_column($merged['questions'], 'reason')));
// The fourteenth review.
$merged = trip(row($t13_top_text . $ul("9 EUR $t13_a", "9 EUR $t13_c")), function(&$now) use ($li) { $at = strpos($now['post_content'], '9 EUR'); $now['post_content'] = str_replace($li('9 EUR Erwachsene'), $li('9 EUR Studenten') . "\n\n" . $li('9 EUR Erwachsene'), substr_replace($now['post_content'], '10 EUR', $at, 5)); });
check('The value first, and an item put in front in one language: asked', array(true, array('beside', 'missed')), array(strpos(texts($merged)['de'], '10 EUR') === false, array_column($merged['questions'], 'reason')));
$t14_room = function($number) { return whole("Room $number", "Zimmer $number", "Sala $number"); }; $t14_swap = function($from, $to, $one, $two) { return function(&$now) use ($from, $to, $one, $two) { $at = strpos($now['post_content'], $from); $now['post_content'] = substr_replace($now['post_content'], $to, $at, strlen($from)); $now['post_content'] = str_replace(array($one, $two, '~~'), array('~~', $one, $two), $now['post_content']); }; };
$t14_text = function($merged) { return array(trim(preg_replace('~\s+~', ' ', strip_tags(str_replace('<', ' <', texts($merged)['de'])))), array_column($merged['questions'], 'reason')); };
$merged = trip(row($t13_top_text . $ul($t14_room(1) . $ul('9 EUR'), $t14_room(2) . $ul('9 EUR'))), $t14_swap('9 EUR', '10 EUR', 'Zimmer 1', 'Zimmer 2')); check('Names that differ only in a number', array('Hallo Zimmer 2 9 EUR Zimmer 1 9 EUR', array('missed')), $t14_text($merged));
$merged = trip(row($t13_top_text . $ul($t14_room(1) . ': 9 EUR', $t14_room(2) . ': 9 EUR', $t14_room(3) . ': 9 EUR')), function(&$now) { $now['post_content'] = str_replace(array('Room 3: 9 EUR', 'Zimmer 1:'), array('Room 3: 11 EUR', 'Zimmer 1 mit Balkon:'), $now['post_content']); });
check('A numbered name with a word more: no question', array('Hallo Zimmer 1 mit Balkon: 9 EUR Zimmer 2: 9 EUR Zimmer 3: 11 EUR', array()), $t14_text($merged));
$t14_glass = whole('per glass', 'pro Glas', 'por vaso'); foreach (array('behind' => array('<tr><td>%s</td><td>9 EUR %s</td></tr>', 'Fanta 9 EUR pro Glas Cola 11 EUR pro Glas'), 'before' => array('<tr><td>9 EUR %2$s</td><td>%1$s</td></tr>', '9 EUR pro Glas Fanta 11 EUR pro Glas Cola')) as $name => $one) {
    $merged = trip(row($t13_top_text . $t13_cell(sprintf($one[0], 'Cola', $t14_glass), sprintf($one[0], 'Fanta', $t14_glass))), function(&$now) use ($one) { $at = strpos($now['post_content'], '9 EUR'); $cola = sprintf($one[0], 'Cola', 'pro Glas'); $fanta = sprintf($one[0], 'Fanta', 'pro Glas'); $now['post_content'] = str_replace($cola . $fanta, $fanta . $cola, substr_replace($now['post_content'], '11 EUR', $at, 5)); });
    check("Names that all languages share, the value $name them", array('Hallo ' . $one[1], array()), $t14_text($merged)); }
$merged = trip(row($t13_top_text . p("$t13_a 9 EUR, $t13_c 9 EUR")), $t14_swap('9 EUR', '10 EUR', 'Erwachsene', 'Kinder')); check('Two names in one sentence: asked', array('Hallo Kinder 9 EUR, Erwachsene 9 EUR', array('missed')), $t14_text($merged));
$merged = trip(row($t13_top_text . $t13_group(p($t13_a) . "\n\n" . p('9 EUR')) . "\n\n" . $t13_group(p($t13_c) . "\n\n" . p('5 EUR')) . "\n\n" . $t13_group(p($t13_g) . "\n\n" . p('9 EUR'))), $t14_swap('9 EUR', '11 EUR', 'Erwachsene', 'Gruppen')); check('The first and the last of three boxes exchanged', array('Hallo Gruppen 9 EUR Kinder 5 EUR Erwachsene 11 EUR', array()), $t14_text($merged));
$merged = trip(row($t13_top_text . $ul('9:00 - 17:00 ' . $t13_a, '9:00 - 17:00 ' . $t13_c)), function(&$now) use ($li) { $at = strpos($now['post_content'], '9:00 - 17:00'); $now['post_content'] = str_replace('Erwachsene', 'Studenten', substr_replace($now['post_content'], '10:00 - 18:00', $at, 12)); });
check('Two numbers of one row: the question shows the row once, and as it would be', array(array('9:00 - 17:00 Studenten', '10:00 - 18:00 Studenten')), array_map(function($one) { return array(trim(strip_tags($one['old'])), trim(strip_tags($one['new']))); }, $merged['questions']));
foreach (array('one edited' => array('Kinder bis 14 Jahre', 'Erwachsene ab 18 Jahren'), 'both edited' => array('Kinder bis 14 Jahre', 'Erwachsene ab 21 Jahren')) as $name => $one) {
    $merged = trip(row($t13_top_text . p(whole('Adults 18 and over', 'Erwachsene ab 18 Jahren', 'Adultos desde 18')) . "\n\n" . p('9 EUR') . "\n\n" . p(whole('Children up to 12', 'Kinder bis 12 Jahre', 'Niños hasta 12')) . "\n\n" . p('5 EUR')), function(&$now) use ($one) { $now['post_content'] = str_replace(p('Erwachsene ab 18 Jahren') . "\n\n" . p('Kinder bis 12 Jahre'), p($one[0]) . "\n\n" . p($one[1]), $now['post_content']); });
    check("Paragraphs exchanged over a shared price, $name: asked once", array('Hallo Erwachsene ab 18 Jahren 9 EUR Kinder bis 12 Jahre 5 EUR', array('order')), $t14_text($merged)); }
$merged = trip(row($t13_top_text . $t13_cell("<tr><td>$t13_a</td><td>$t13_c</td></tr>", '<tr><td>9 EUR</td><td>5 EUR</td></tr>')), function(&$now) { $at = strpos($now['post_content'], '9 EUR'); $now['post_content'] = str_replace('<tr><td>Erwachsene</td><td>Kinder</td></tr><tr><td>9 EUR</td><td>5 EUR</td></tr>', '<tr><td>Erwachsene</td><td>Senioren</td><td>Kinder</td></tr><tr><td>9 EUR</td><td>9 EUR</td><td>5 EUR</td></tr>', substr_replace($now['post_content'], '11 EUR', $at, 5)); });
check('A new column with the same price in one language', array('Hallo Erwachsene Senioren Kinder 9 EUR 9 EUR 5 EUR', array('beside', 'missed')), $t14_text($merged));
$t14_id = function($id) { return '<!-- wp:image {"id":' . $id . '} -->' . "\n<figure class=\"wp-block-image\"><img src=\"/$id.jpg\" alt=\"" . whole('House', 'Haus', 'Casa') . "\" class=\"wp-image-$id\"/></figure>\n<!-- /wp:image -->"; };
$merged = trip(row(p(whole('Hello there', 'Hallo zusammen', 'Hola a todos')) . "\n\n" . $t14_id(1039)), function(&$now) { $at = strpos($now['post_content'], '<details'); $now['post_content'] = str_replace('1039', '7182', substr($now['post_content'], 0, $at)) . str_replace(p('Hallo zusammen'), p('Hallo zusammen') . "\n\n" . p('Ein neuer Satz'), substr($now['post_content'], $at)); });
check('Another picture on top, and a paragraph before it in one language: the number everywhere', array(0, 3, array()), array(substr_count(texts($merged)['de'], '1039'), substr_count(texts($merged)['de'], '7182'), $merged['questions']));
$merged = trip(row($t13_top_text . $ul($t13_a . $ul('12 EUR'), $t13_c . $ul('9 EUR'))), function(&$now) use ($li) { $at = strpos($now['post_content'], '<details'); $now['post_content'] = str_replace('9 EUR', '19 EUR', substr($now['post_content'], 0, $at)) . preg_replace('~<li>Erwachsene~', '<li>Studenten: 9 EUR</li>' . "\n<!-- /wp:list-item -->\n\n<!-- wp:list-item -->\n" . '<li>Erwachsene', str_replace('9 EUR', '77 EUR', substr($now['post_content'], $at)), 1); });
check('The price of a row is another one in one language, and a new row has the old price: it stays', array(false, true, true), array(strpos(texts($merged)['de'], '19 EUR'), strpos(texts($merged)['de'], 'Studenten: 9 EUR') !== false, strpos(texts($merged)['de'], '77 EUR') !== false));
$t14_line = function($name, $price, $more = 'new') { return p("$name<br>$price EUR ($more)"); };
$merged = trip(row($t13_top_text . p("$t13_a<br>9 EUR (old)<br>$t13_c<br>9 EUR (new)<br>$t13_g<br>9 EUR (A4)")), function(&$now) { $at = strpos($now['post_content'], '<details'); $now['post_content'] = str_replace('9 EUR (new)', '19 EUR (new)', substr($now['post_content'], 0, $at)) . str_replace('Gruppen', 'Studenten<br>9 EUR (new)<br>Gruppen', substr($now['post_content'], $at)); });
check('A word that all languages share is no name beside those that are translated', array('Hallo Erwachsene 9 EUR (old) Kinder 19 EUR (new) Studenten 9 EUR (new) Gruppen 9 EUR (A4)', array()), $t14_text($merged));
$merged = trip(row($t13_top_text . $ul("$t13_a: 9 EUR", "$t13_c: 9 EUR", "$t13_g: 9 EUR")), function(&$now) use ($li) { $at = strpos($now['post_content'], '<details'); $now['post_content'] = str_replace('Groups: 9 EUR', 'Groups: 19 EUR', substr($now['post_content'], 0, $at)) . str_replace(array("\n\n" . $li('Gruppen: 9 EUR'), $li('Erwachsene: 9 EUR')), array('', $li('Erwachsene: 9 EUR') . "\n\n" . $li('Studenten: 9 EUR')), substr($now['post_content'], $at)); });
check('A row removed in one language and a new one at another place: not its price', false, strpos(texts($merged)['de'], '19 EUR'));
$merged = trip(row($t13_top_text . p("$t13_a: 7 EUR") . "\n\n" . p("$t13_c: 7 EUR")), function(&$now) { $at = strpos($now['post_content'], '<details'); $now['post_content'] = str_replace('Adults: 7 EUR', 'Adults: on request', substr($now['post_content'], 0, $at)) . str_replace('Erwachsene: 7', 'Erwachsene ab 18: 7', substr($now['post_content'], $at)); }, $all);
check('"All languages", and one that has another wording of the name: it keeps it, with the new text', array(true, array()), array(strpos(texts($merged)['de'], 'Erwachsene ab 18: on request') !== false, array_values(array_column(array_filter($merged['questions'], function($one) { return $one['answer'] === ''; }), 'reason'))));
$t14_both = function($top, $own) { return function(&$now) use ($top, $own) { $at = strpos($now['post_content'], '<details'); $now['post_content'] = $top(substr($now['post_content'], 0, $at)) . $own(substr($now['post_content'], $at)); }; };
$merged = trip(row($t13_top_text . $ul("$t13_a: 9 EUR", "$t13_c: 9 EUR")), $t14_both(function($text) { return str_replace('Adults: 9', 'Adults: 10', $text); }, function($text) use ($li) { return str_replace($li('Erwachsene: 9 EUR') . "\n\n" . $li('Kinder: 9 EUR'), $li('Kinder: 9 EUR') . "\n\n" . $li('Erwachsene: 9 EUR') . "\n\n" . $li('Kinder: 9 EUR') . "\n\n" . $li('Erwachsene: 9 EUR'), $text); }));
check('The name twice in one language: at that name, and once', array(1, 1), array(substr_count(texts($merged)['de'], '10 EUR'), substr_count(texts($merged)['de'], 'Erwachsene: 10 EUR')));
$merged = trip(row($t13_top_text . p("$t13_a<br>9 EUR (old)<br>$t13_c<br>9 EUR (new)<br>$t13_g<br>9 EUR (A4)")), $t14_both(function($text) { return str_replace(array('9 EUR (old)', '9 EUR (new)'), array('15 EUR (old)', '19 EUR (new)'), $text); }, function($text) { return str_replace(array('Erwachsene', 'Gruppen'), array('Neue<br>9 EUR (new)<br>Erwachsene', 'Studenten<br>9 EUR (new)<br>Gruppen'), $text); }));
check('Two new entries with the shared word in one language, two new prices on top', array('Hallo Neue 9 EUR (new) Erwachsene 15 EUR (old) Kinder 9 EUR (new) Studenten 9 EUR (new) Gruppen 9 EUR (A4)', array('beside')), $t14_text($merged));
$t14_img = function($n, $name) { return "<tr><td>9 EUR</td><td>" . ($n ? 'A4' : 'old') . "</td><td><img src=\"/$n.jpg\" alt=\"\"/> $name</td></tr>"; };
$merged = trip(row($t13_top_text . $t13_cell($t14_img(0, $t13_a), $t14_img(1, $t13_c))), $t14_both(function($text) { return str_replace('9 EUR</td><td>A4', '15 EUR</td><td>A4', $text); }, function($text) use ($t14_img) { return str_replace($t14_img(0, 'Erwachsene'), '', $text); }));
check('The value first, a shared word before the name, and the first row removed in one language', array('Hallo 9 EUR A4 Kinder', array('missed')), $t14_text($merged));
$merged = trip(row($t13_top_text . p(whole('Price room one', 'Preis Zimmer eins', 'Precio sala uno')) . "\n\n" . p('9 EUR') . "\n\n" . p(whole('Price room two', 'Preis Zimmer zwei', 'Precio sala dos')) . "\n\n" . p('5 EUR') . "\n\n" . p(whole('Price room three', 'Preis Zimmer drei', 'Precio sala tres'))), $in('de', array('Preis Zimmer eins' => 'Preis Zimmer Alpha', 'Preis Zimmer drei' => 'Preis Zimmer Gamma')));
check('Paragraphs that are much alike, two of them edited: they have not moved', array('Hallo Preis Zimmer Alpha 9 EUR Preis Zimmer zwei 5 EUR Preis Zimmer Gamma', array()), $t14_text($merged));
$merged = trip(row($t13_top_text . p('Erwachsene Kinder') . "\n\n" . $ul("$t13_a: 9 EUR", "$t13_c: 9 EUR")), $t14_both(function($text) { return preg_replace('~Adults: 9~', 'Adults: 10', $text); }, function($text) { return str_replace(array('Erwachsene:', 'Kinder:', '~~'), array('~~', 'Erwachsene:', 'Kinder:'), $text); }));
check('Names that also stand somewhere for all languages', array('Hallo Erwachsene Kinder Kinder: 9 EUR Erwachsene: 10 EUR', array()), $t14_text($merged));
$merged = trip(row($t13_top_text . p('Tel. 1') . "\n\n" . $ul('9:00 - 17:00 ' . $t13_a, '9:00 - 17:00 ' . $t13_c)), $t14_both(function($text) { $at = strpos($text, '9:00 - 17:00'); return str_replace('Tel. 1', 'Tel. 1234567', substr_replace($text, '10:00 - 18:00', $at, 12)); }, function($text) { return str_replace('Erwachsene', 'Studenten', $text); }));
check('Something before the row has changed too: the question shows the right part', array(array('9:00 - 17:00 Studenten', '10:00 - 18:00 Studenten')), array_map(function($one) { return array(trim(strip_tags($one['old'])), trim(strip_tags($one['new']))); }, $merged['questions']));
$merged = trip(row($t13_top_text . $ul("$t13_a: 12.00 EUR", "$t13_c: 12.00 EUR")), $t14_swap('12.00', '13.50', 'Erwachsene', 'Kinder'));
check('A price with two parts goes to its name as a whole', array('Hallo Kinder: 12.00 EUR Erwachsene: 13.50 EUR', array()), $t14_text($merged));
$merged = trip(row(p(whole('One', 'Eins', 'Uno')) . "\n\n" . p('Alpha bravo charlie') . "\n\n" . p(whole('Two', 'Zwei', 'Dos')) . "\n\n" . p('Mike november oscar')), $t14_both(function($text) { return str_replace('Mike november oscar', 'Something quite new', $text); }, function($text) { return str_replace(array(p('Eins'), p('Zwei')), '', $text); }), $all);
check('Shared words in a language that has no words of its own any more: no other name', array(true, array()), array(strpos(texts($merged)['de'], 'Something quite new') !== false, array_values(array_filter(array_column($merged['questions'], 'reason'), function($one) { return $one !== 'shared'; }))));
// The fifteenth review.
$t15 = function($post, $top, $de, $answers = array()) use ($t13_top_text, $t14_both, $t14_text) { return $t14_text(trip(row($t13_top_text . $post), $t14_both(function($text) use ($top) { return strtr($text, $top); }, function($text) use ($de) { return strtr($text, $de); }), $answers)); };
$t15_pay = $t13_cell("<tr><td>$t13_a</td><td>12 EUR</td></tr>", "<tr><td>$t13_c</td><td>7 EUR</td></tr>");
foreach (array(
    'its own price beside it' => array(array('Erwachsene</td><td>12' => 'Erwachsene ab 12</td><td>15'), 'Hallo Erwachsene ab 12 15 EUR Kinder 7 EUR', array()),
    'the price in words' => array(array('Erwachsene</td><td>12 EUR' => 'Erwachsene ab 12</td><td>auf Anfrage'), 'Hallo Erwachsene ab 12 auf Anfrage Kinder 7 EUR', array()),
    'the price as it was' => array(array('Erwachsene' => 'Erwachsene ab 12'), 'Hallo Erwachsene ab 12 14 EUR Kinder 7 EUR', array()),
    'the new price already there' => array(array('Erwachsene</td><td>12' => 'Erwachsene ab 12</td><td>14'), 'Hallo Erwachsene ab 12 14 EUR Kinder 7 EUR', array()),
) as $name => $one) { check("A language writes the old number itself, $name", array($one[1], $one[2]), $t15($t15_pay, array('12 EUR' => '14 EUR'), $one[0])); }
check('The old number in a name, and its own price in the same line: asked', array('Hallo Erwachsene ab 12 77 EUR', array('beside')), $t15(p("$t13_a 12 EUR"), array('12 EUR' => '14 EUR'), array('Erwachsene 12 EUR' => 'Erwachsene ab 12 77 EUR')));
$t15_course = p(whole('Our course', 'Unser Kurs', 'Nuestro curso')) . "\n\n" . p('%s') . "\n\n" . p(whole('Register now', 'Jetzt anmelden', 'Inscribirse'));
// A name changed on top that a language types into its own text in the same save looks like a word that was moved there: the post stays as it was.
foreach (array(array('12 EUR', '14 EUR', 'mit 12 Stunden'), array('9:00 - 18:00', '9:00 - 19:00', 'bis 18:00 Uhr'), array('555 100', '555 200', 'für 100 Personen'), array('Hotel Sol', 'Hotel Luna', 'im Sol')) as $one) {
    check("The old value in the words of a language, $one[2]", 'im Sol' === $one[2] ? array('Hallo Unser Kurs Hotel Sol Jetzt anmelden', array('dragged')) : array("Hallo Unser Kurs $one[2] $one[1] Jetzt anmelden", array()), $t15(sprintf($t15_course, $one[0]), array($one[0] => $one[1]), array('Unser Kurs' => "Unser Kurs $one[2]"))); }
foreach (array('a paragraph added above' => array('Unser Kurs</p>' => "Unser Kurs</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Mit Pause</p>"), 'the paragraph above rewritten' => array('Unser Kurs' => 'Ein ganz neuer Satz'), 'the paragraph below rewritten' => array('Jetzt anmelden' => 'Ein ganz neuer Satz')) as $name => $one) {
    $t15_got = $t15(sprintf($t15_course, '12 EUR'), array('12 EUR' => '14 EUR'), $one); check("An ordinary edit beside a value that stands once, $name: no question", array(true, array()), array(strpos($t15_got[0], '14 EUR') !== false && strpos($t15_got[0], '12 EUR') === false, $t15_got[1])); }
$t15_night = whole('per night', 'pro Nacht', 'por noche'); $t15_rooms = function($langs) use ($t13_a, $t13_c, $t13_g, $t15_night, $t13_cell) { return $t13_cell("<tr><td>$t13_a</td><td>$t15_night</td><td>80 EUR</td></tr>", "<tr><td>$t13_c</td><td>$t15_night</td><td>$langs EUR</td></tr>"); };
foreach (array('the same price' => '80', 'another price' => '70') as $name => $one) {
    check("A row removed in one language, the price of the other changed, $name before", array('Hallo Kinder pro Nacht 90 EUR', array()), $t15($t15_rooms($one), array("Children</td><td>per night</td><td>$one EUR" => 'Children</td><td>per night</td><td>90 EUR'), array('<tr><td>Erwachsene</td><td>pro Nacht</td><td>80 EUR</td></tr>' => ''))); }
check('Names that are alike, one row removed and the other with a word more', array('Hallo Zimmer mit Meerblick groß und hell 80 EUR', array()), $t15($t13_cell('<tr><td>' . whole('Room with sea view small', 'Zimmer mit Meerblick klein', 'Sala con vista chica') . '</td><td>80 EUR</td></tr>', '<tr><td>' . whole('Room with sea view big', 'Zimmer mit Meerblick groß', 'Sala con vista grande') . '</td><td>80 EUR</td></tr>'), array('small</td><td>80' => 'small</td><td>90'), array('<tr><td>Zimmer mit Meerblick klein</td><td>80 EUR</td></tr>' => '', 'groß' => 'groß und hell')));
check('Another row instead of one: asked', array('Hallo Studenten 12 EUR Kinder 7 EUR', array('beside')), $t15($t15_pay, array('12 EUR' => '14 EUR'), array('Erwachsene' => 'Studenten')));
$t15_hours = $t13_cell("<tr><td>$t13_a</td><td>9 EUR</td></tr>", "<tr><td>$t13_c</td><td>9 EUR</td></tr>", "<tr><td>$t13_g</td><td>9 EUR</td></tr>") . "\n\n" . p('Mo-Fr 8:00 - 17:00');
check('A language has removed all its own words: a change for all still comes there', array('Common words 14', array()), $t15(p(whole('One', 'Eins', 'Uno')) . "\n\n" . p('Common words 12') . "\n\n" . p(whole('End', 'Ende', 'Fin')), array('Common words 12' => 'Common words 14'), array('Hallo' => '', 'Eins' => '', 'Ende' => '')));
$t15_text = 'Eine ganz andere Beschreibung'; $t15_desc = whole('Ideal for families', 'Ideal für Familien', 'Ideal para familias');
check('One value in the row, its description written anew: no question', array("Hallo Erwachsene $t15_text 14 EUR A1 Kinder Für Gruppen 40 EUR B2", array()), $t15($t13_cell("<tr><td>$t13_a</td><td>$t15_desc</td><td>12 EUR</td><td>A1</td></tr>", "<tr><td>$t13_c</td><td>" . whole('For groups', 'Für Gruppen', 'Para grupos') . '</td><td>40 EUR</td><td>B2</td></tr>'), array('12 EUR' => '14 EUR'), array('Ideal für Familien' => $t15_text)));
check('The first line of a paragraph has the name, the second is written anew: no question', array("Hallo Erwachsene $t15_text 14 EUR Kinder Für Gruppen 40 EUR", array()), $t15(p("<strong>$t13_a</strong><br>$t15_desc<br>12 EUR") . "\n\n" . p("<strong>$t13_c</strong><br>" . whole('For groups', 'Für Gruppen', 'Para grupos') . '<br>40 EUR'), array('12 EUR' => '14 EUR'), array('Ideal für Familien' => $t15_text)));
$t15_book = function($name, $text, $price, $path) { return "<h3>$name</h3>\n$text\n\n<strong>$price EUR</strong> <a href=\"/shop/$path/\">" . whole('Book now', 'Jetzt buchen', 'Reservar') . '</a>'; };
$merged = trip(row(whole('<h2>Offers</h2>', '<h2>Angebote</h2>', '<h2>Ofertas</h2>') . "\n\n" . $t15_book($t13_c, whole('A quiet place.', 'Ein ruhiger Ort.', 'Un lugar tranquilo.'), 12, 'other') . "\n\n" . $t15_book($t13_a, whole('Book one day ahead.', 'Bitte vorher buchen.', 'Reserve antes.'), 25, 'old')), $t14_both(function($text) { return str_replace('/shop/old/', '/shop/new/', $text); }, function($text) { return str_replace(array('25 EUR', 'Erwachsene'), array('77 EUR', 'Erwachsene ab 25'), $text); }));
check('An address changed, and a language writes the old price in the name and a price of its own', array(true, true, array()), array(strpos(texts($merged)['de'], 'Erwachsene ab 25<') !== false, strpos(texts($merged)['de'], '<strong>77 EUR</strong> <a href="/shop/new/">') !== false, $merged['questions']));
check('A row renamed in one language and the one above removed, its price changed: told or asked', true, (bool) $t15($t13_cell("<tr><td>$t13_a</td><td>40 EUR</td></tr>", '<tr><td>' . whole('Transfer to the airport', 'Transfer zum Flughafen', 'Traslado al aeropuerto') . '</td><td>25 EUR</td></tr>', '<tr><td>' . whole('Way to the beach', 'Weg zum Strand', 'Camino al mar') . '</td><td>15 EUR</td></tr>'), array('25 EUR' => '28 EUR'), array('<tr><td>Erwachsene</td><td>40 EUR</td></tr>' => '', 'Transfer zum Flughafen' => 'Shuttle'))[1]);
check('A new name with a word of another row, and a price that stands once: no question', array('Hallo Erwachsene, 40 EUR Weg zum Hotel, 28 EUR Weg zum Strand, 15 EUR Boot zur Insel, 40 EUR Schluss', array()), $t15(p("$t13_a, 40 EUR<br>" . whole('Transfer to the airport', 'Transfer zum Flughafen', 'Traslado al aeropuerto') . ', 25 EUR<br>' . whole('Way to the beach', 'Weg zum Strand', 'Camino al mar') . ', 15 EUR<br>' . whole('Boat to the island', 'Boot zur Insel', 'Barco a la isla') . ', 40 EUR<br>' . whole('End', 'Schluss', 'Fin')), array('25 EUR' => '28 EUR'), array('Transfer zum Flughafen' => 'Weg zum Hotel')));
$t15_lines = row("$t13_a\n9 EUR\n$t13_c\n9 EUR\n\n" . whole('End', 'Ende', 'Fin')); $merged = trip($t15_lines, $t14_both(function($text) { return str_replace(array("Adults\n9 EUR", "Children\n9 EUR"), array("Adults\ngerade nicht lieferbar EUR", "Children\nnur auf Anfrage EUR"), $text); }, function($text) { return str_replace("Erwachsene\n9 EUR\n", '', $text); }), array('shared' => 'all'));
check('Several lines changed for all, and a language has only one of them: it gets that one', array(true, false), array(strpos(texts($merged)['de'], "Kinder\nnur auf Anfrage EUR") !== false, strpos(texts($merged)['de'], 'lieferbar')));
check('A question about one row does not keep the hours away', array('Hallo Gruppen 9 EUR Studenten 9 EUR Mo-Fr 8:00 - 18:00', array('beside', 'missed')), $t15($t15_hours, array('Adults</td><td>9' => 'Adults</td><td>22', 'Children</td><td>9' => 'Children</td><td>23', 'Groups</td><td>9' => 'Groups</td><td>26', '17:00' => '18:00'), array('<tr><td>Erwachsene</td><td>9 EUR</td></tr><tr><td>Kinder</td><td>9 EUR</td></tr><tr><td>Gruppen</td><td>9 EUR</td></tr>' => '<tr><td>Gruppen</td><td>9 EUR</td></tr><tr><td>Studenten</td><td>9 EUR</td></tr>')));
foreach (array(array('10%', '15%'), array('2026', '2027'), array('24.12.2026', '31.12.2026'), array('12.50 EUR', '13.50 EUR')) as $one) {
    foreach (array('the space in the language' => "[:en]Season [:de]Saison [:es]Temporada [:]$one[0]", 'the space shared' => "[:en]Season[:de]Saison[:es]Temporada[:] $one[0]", 'the number first' => "$one[0][:en] Season[:de] Saison[:es] Temporada[:]") as $name => $post) {
        check("A number for a number beside a translated word, $one[0], $name", array('Hallo ' . ($name === 'the number first' ? "$one[1] Saison" : "Saison $one[1]"), array()), $t15(p($post), array($one[0] => $one[1]), array())); } }
$merged = trip(row($t13_top_text . p($t13_a) . "\n\n" . p('9 EUR') . "\n\n" . p($t13_c) . "\n\n" . p('9 EUR') . "\n\n" . p($t13_g) . "\n\n" . p('9 EUR')), $t14_both(function($text) { $at = strrpos(substr($text, 0, strpos($text, 'Groups')), '9 EUR'); return substr_replace($text, '10 EUR', $at, 5); }, function($text) { return str_replace('Kinder', 'Studenten', $text); }));
check('A value in a line of its own: the question names the line above', array(array('Studenten 9 EUR', 'Studenten 10 EUR')), array_map(function($one) { $line = function($text) { return trim(preg_replace('~\s+~', ' ', strip_tags($text))); }; return array($line($one['old']), $line($one['new'])); }, $merged['questions']));
$t15_list = ''; for ($t15_i = 0; $t15_i < 300; $t15_i++) { $t15_list .= p(whole("House number $t15_i is nice", "Haus Nummer $t15_i ist schön", "La casa $t15_i es bonita")) . "\n\n" . p((100 + $t15_i) . ' EUR') . "\n\n"; }
$t15_at = microtime(true); $merged = trip(row($t13_top_text . $t15_list), $t14_both(function($text) { return str_replace(' EUR', ' USD', $text); }, function($text) { return str_replace('Haus Nummer 150 ist schön', 'Haus Nummer 150 ist sehr schön', $text); }));
check('300 names and values, all changed: no question, and in time', array(300, array(), true), array(substr_count(texts($merged)['de'], ' USD'), $merged['questions'], microtime(true) - $t15_at < 30));
$t15_list = ''; for ($t15_i = 0; $t15_i < 60; $t15_i++) { $t15_list .= p(whole("House number $t15_i is nice", "Haus Nummer $t15_i ist schön", "La casa $t15_i es bonita")) . "\n\n" . p((100 + $t15_i) . ' €') . "\n\n"; }
$merged = trip(row($t13_top_text . $t15_list), $t14_both(function($text) { return str_replace(' €', ' $', $text); }, function($text) { return str_replace(p('Haus Nummer 30 ist schön'), p('Haus Nummer 30 ist schön') . "\n\n" . p('Neu mit Sauna'), $text); }));
check('Another currency sign at every number, and a paragraph more in one language: no question', array(60, array()), array(substr_count(texts($merged)['de'], ' $'), $merged['questions']));
// The sixteenth review.
$t16_a = whole('Room', 'Zimmer', 'Sala'); $t16_b = whole('Suite', 'Suiten', 'Suites'); $t16_c = whole('Studio', 'Atelier', 'Estudio');
$t16_rows = array('table' => function($rows) use ($t13_cell) { return $t13_cell(...array_map(function($one) { return "<tr><td>$one[0]</td><td>$one[1]</td></tr>"; }, $rows)); }, 'paragraphs' => function($rows) { return implode("\n\n", array_map(function($one) { return p("$one[0]: $one[1]"); }, $rows)); }, 'lines' => function($rows) { return p(implode('<br>', array_map(function($one) { return "$one[0]: $one[1]"; }, $rows))); });
foreach ($t16_rows as $name => $rows) {
    $post = p(whole('Welcome.', 'Für Familien und Paare.', 'Hola.')) . "\n\n"; $en = function($prices) use ($rows) { return $rows(array_map(null, array('Room', 'Suite', 'Studio'), $prices)); }; $de = function($prices, $two = 'Suiten') use ($rows) { return $rows(array_map(null, array('Zimmer', $two, 'Atelier'), $prices)); }; $plain = function($text) { return trim(preg_replace('~\s+~', ' ', strip_tags(preg_replace(array('~<!--.*?-->~s', '~<~'), array('', ' <'), $text)))); };
    foreach (array(array('80 €', '80 €', '80 €'), array('10 €', '12 €', '15 €')) as $prices) foreach (array(array('90 €', '95 €', '99 €'), array('12 €', '15 €', '18 €')) as $new) {
        check("$name, $prices[1] to $new[1], a word of another paragraph added to a name", array('Hallo Für Familien und Paare. ' . $plain($de($new, 'Suiten Familien')), array()), $t15($post . $rows(array_map(null, array($t16_a, $t16_b, $t16_c), $prices)), array($en($prices) => $en($new)), array('Suiten' => 'Suiten Familien')));
        check("$name, $prices[1] to $new[1], only on top", array('Hallo Für Familien und Paare. ' . $plain($de($new)), array()), $t15($post . $rows(array_map(null, array($t16_a, $t16_b, $t16_c), $prices)), array($en($prices) => $en($new)), array())); }
    $t16_got = $t15($rows(array(array($t16_a, '70 €'), array($t16_b, '80 €'), array($t16_c, '90 €'))), array('80 €' => '95 €'), array($rows(array(array('Zimmer', '70 €'), array('Suiten', '80 €'), array('Atelier', '90 €'))) => $rows(array(array('Suiten', '80 € inkl. Frühstück'), array('Zimmer', '70 €'), array('Atelier', '90 €')))));
    check("$name, a row moved and words behind its price: the new price is there or told", true, strpos($t16_got[0], '95 €') !== false || $t16_got[1]);
}
foreach ($t16_rows as $name => $rows) foreach (array(array('95 €', '80 €'), array('80 €', '99 €'), array('95 €', '99 €')) as $new) {
    $t16_all = function($names, $prices) use ($rows) { return $rows(array_map(null, $names, $prices)); }; $t16_old = array('80 €', '80 €', '80 €');
    $t16_got = $t15(p(whole('The studio is new.', 'Hinten ist das Atelier.', 'Hola.')) . "\n\n" . $t16_all(array($t16_a, $t16_b, $t16_c), $t16_old), array($t16_all(array('Room', 'Suite', 'Studio'), $t16_old) => $t16_all(array('Room', 'Suite', 'Studio'), array('80 €', $new[0], $new[1]))), array($t16_all(array('Zimmer', 'Suiten', 'Atelier'), $t16_old) => $t16_all(array('Zimmer', 'Atelier', 'Suiten'), $t16_old)));
    check("$name, the same prices, $new[0] and $new[1], two rows exchanged, and one name stands in a sentence too", array('Hallo Hinten ist das Atelier. ' . trim(preg_replace('~\s+~', ' ', strip_tags(preg_replace(array('~<!--.*?-->~s', '~<~'), array('', ' <'), $t16_all(array('Zimmer', 'Atelier', 'Suiten'), array('80 €', $new[1], $new[0])))))), array()), $t16_got);
}
foreach (array('years' => array('2025/2026', '2026/2027'), 'times' => array('9 - 13, 15 - 19 h', '9 - 15, 16 - 19 h'), 'an e-mail address' => array('info@hotel.com', 'office@hotel.com'), 'another e-mail address' => array('info@hotel.com', 'contact@casa-mar.es')) as $name => $one) check("Beside translated words, $name: no question", array("Hallo Saison $one[1] täglich", array()), $t15(p(whole('Season ', 'Saison ', 'Temporada ') . $one[0] . whole(' daily', ' täglich', ' siempre')), array($one[0] => $one[1]), array()));
check('Two paragraphs with years: no question', array('Hallo Preise für 2027 Vorschau auf 2028', array()), $t15(p(whole('Prices for', 'Preise für', 'Precios para') . ' 2026') . "\n\n" . p(whole('Preview for', 'Vorschau auf', 'Avance de') . ' 2027'), array('for 2026' => 'for 2027', 'for 2027' => 'for 2028'), array()));
check('Names and values in paragraphs of their own, each value the next one: no question', array('Hallo Zimmer 12 € Suiten 15 €', array()), $t15(p($t16_a) . "\n\n" . p('10 €') . "\n\n" . p($t16_b) . "\n\n" . p('12 €'), array('10 €' => '12 €', '12 €' => '15 €'), array()));
check('Two rows exchanged on top are not new prices', false, $t15($t16_rows['paragraphs'](array(array($t16_a, '10 €'), array($t16_b, '12 €'))), array($t16_rows['paragraphs'](array(array('Room', '10 €'), array('Suite', '12 €'))) => $t16_rows['paragraphs'](array(array('Suite', '12 €'), array('Room', '10 €')))), array()) === array('Hallo Zimmer: 12 € Suiten: 10 €', array()));
$t16_four = array($t16_a, $t16_b, $t16_c, whole('Garden', 'Garten', 'Jardín')); $t16_par = function($order, $names) { $values = array('10', '12', '14', '13'); return implode("\n\n", array_map(function($i) use ($names, $values) { return p($names[$i]) . "\n\n" . p($values[$i]); }, $order)); };
$t16_got = $t15($t16_par(array(0, 1, 2, 3), $t16_four), array($t16_par(array(0, 1, 2, 3), array('Room', 'Suite', 'Studio', 'Garden')) => $t16_par(array(3, 1, 2, 0), array('Room', 'Suite', 'Studio', 'Garden'))), array());
check('Names and values in paragraphs of their own, two exchanged on top: not two new values', array('Hallo Zimmer 10 Suiten 12 Atelier 14 Garten 13', true), array($t16_got[0], count($t16_got[1]) > 0));
$t16_set = function($names, $prices) { return '<!-- wp:acme/prices {"items":[{"name":"' . $names[0] . '","price":"' . $prices[0] . '"},{"name":"' . $names[1] . '","price":"' . $prices[1] . '"}]} /-->'; };
$merged = trip(row($t13_top_text . $t16_set(array($t16_a, $t16_b), array('10 €', '12 €'))), $top(array($t16_set(array('Room', 'Suite'), array('10 €', '12 €')) => $t16_set(array('Room', 'Suite'), array('12 €', '15 €')))));
check('Prices in the settings of a block beside translated names: no question', array(true, array()), array(strpos(texts($merged)['de'], $t16_set(array('Zimmer', 'Suiten'), array('12 €', '15 €'))) !== false, $merged['questions']));
$t16_image = function($id, $file, $alt) { return "<img class=\"alignnone wp-image-$id\" src=\"https://x.test/uploads/$file-300x200.jpg\" alt=\"$alt\" width=\"300\" />"; };
$merged = trip(row(whole('Hello', 'Hallo', 'Hola') . "\n\n" . $t16_image(11, 'beach', whole('Beach', 'Strand', 'Playa')) . "\n\n" . whole('Bye', 'Ade', 'Adiós')), $top(array($t16_image(11, 'beach', 'Beach') => $t16_image(25, 'sunset-in-may', 'Beach'))));
check('Another picture on a line of its own, classic text: no question', array(true, array()), array(strpos(texts($merged)['de'], $t16_image(25, 'sunset-in-may', 'Strand')) !== false, $merged['questions']));
foreach (array('beach' => 'beach-2', 'sand' => 'beach sand') as $t16_from => $t16_to) { $t16_alt = $t16_from === 'sand' ? 'Sand' : whole('Beach', 'Strand', 'Playa'); $t16_en = $t16_from === 'sand' ? 'Sand' : 'Beach'; $merged = trip(row(whole('Hello', 'Hallo', 'Hola') . "\n\n" . $t16_image(11, $t16_from, $t16_alt) . "\n\n" . whole('Bye', 'Ade', 'Adiós')), $top(array($t16_image(11, $t16_from, $t16_en) => $t16_image(11, $t16_to, $t16_en))));
check("Something added to a file name, $t16_to: no question", array(true, array()), array(strpos(texts($merged)['de'], "uploads/$t16_to-300x200.jpg") !== false, $merged['questions'])); }
check('Words added to a description with a translated word: asked', array('shared'), array_column(trip(row(whole('Hello', 'Hallo', 'Hola') . "\n\n" . $t16_image(11, 'beach', whole('Sunny', 'Sonnige', 'Soleada') . ' Costa') . "\n\n" . whole('Bye', 'Ade', 'Adiós')), $top(array('Sunny Costa' => 'Sunny Costa Blanca')))['questions'], 'reason'));
check('Words added to a description that is the same in all languages: for all', array(true, array()), array(strpos(texts($merged = trip(row(whole('Hello', 'Hallo', 'Hola') . "\n\n" . $t16_image(11, 'beach', 'Costa') . "\n\n" . whole('Bye', 'Ade', 'Adiós')), $top(array('alt="Costa"' => 'alt="Costa del Sol"'))))['de'], 'alt="Costa del Sol"') !== false, $merged['questions']));
foreach (array('last paragraph' => array($t13_a . ': 9 €', '9 €', '9 € per person'), 'last row' => array($t13_cell("<tr><td>$t13_a</td><td>9 €</td><td>40 m²</td></tr>"), '9 €', '9 € per night'), 'before a value' => array('9 €' . whole(' a night', ' pro Nacht', ' por noche'), '9 €', 'Only 9 €')) as $name => $one) check("Words beside a value in a line with translated words, $name: asked", array('shared'), $t15(strpos($one[0], '<') === false ? p($one[0]) : $one[0], array($one[1] => $one[2]), array())[1]);
$rooms = row('<table><tbody><tr><td>' . whole('Single room', 'Einzelzimmer', 'Individual') . '</td><td>50 EUR</td></tr><tr><td>' . whole('Double room', 'Doppelzimmer', 'Doble') . '</td><td>80 EUR</td></tr></tbody></table>');
foreach (array('last' => '80 EUR</td></tr>', 'middle' => '50 EUR</td></tr>') as $name => $where) { $merged = trip($rooms, $top(array($where => "$where<tr><td>Family room</td><td>120 EUR</td></tr>"))); check("A row in a table with translated labels, $name: asked", true, $asks('shared', $merged, $rooms)); }
$lines = row(whole('Single room', 'Einzelzimmer', 'Individual') . ": 50 EUR\n" . whole('Double room', 'Doppelzimmer', 'Doble') . ": 80 EUR\n\nTel. 555 123"); check('A line below lines with translated labels: asked', true, $asks('shared', trip($lines, $top(array('80 EUR' => "80 EUR\nFamily room: 120 EUR"))), $lines));
foreach (array(
    'equal values in a list' => array('{"pad":["10","10","20","20"]}', '{"pad":["15","10","20","20"]}', '{"pad":["10","10","30","20"],"bg":"x"}', '{"pad":["15","10","30","20"],"bg":"x"}'),
    'equal values, nothing added' => array('{"pad":["10","10","20","20"],"id":1}', '{"pad":["15","10","20","20"],"id":1}', '{"pad":["10","10","30","20"],"id":1}', '{"pad":["15","10","30","20"],"id":1}'),
    'items in another order' => array('{"l":[{"a":1},{"a":2}]}', '{"l":[{"a":1,"o":true},{"a":2}]}', '{"l":[{"a":2},{"a":1}]}', '{"l":[{"a":2},{"a":1,"o":true}]}'),
    'a price changed and the items in another order' => array('{"l":[{"n":"Basic","p":30},{"n":"Plus","p":30},{"n":"Pro","p":30}]}', '{"l":[{"n":"Basic","p":30},{"n":"Plus","p":30},{"n":"Pro","p":55}]}', '{"l":[{"n":"Plus","p":30},{"n":"Pro","p":30},{"n":"Basic","p":30}]}', '{"l":[{"n":"Plus","p":30},{"n":"Pro","p":55},{"n":"Basic","p":30}]}'),
    'a color like a number' => array('{"id":5,"c":"#1e1e1e"}', '{"id":6,"c":"#1e1e1e"}', '{"id":5,"c":"#1e1e1e","align":"wide"}', '{"id":6,"c":"#1e1e1e","align":"wide"}'),
) as $name => $one) check("Settings of a block changed on both sides, $name", $box($one[3]), qtrad_readable_merge_tags($box($one[0]), $box($one[1]), $box($one[2])));
check('Which of two equal items it is, nobody can tell', null, qtrad_readable_merge_tags($box('{"l":["a","a","b"]}'), $box('{"l":["c","a","b"]}'), $box('{"l":["a","b"]}')));
$faq = "<!-- wp:details -->\n<details class=\"wp-block-details\"><summary>Question nine</summary>" . p('Answer nine') . "</details>\n<!-- /wp:details -->"; $merged = trip($three, function(&$now) use ($faq) { $now['post_content'] = str_replace('<!-- wp:details {"className":"qtrad-translation qtrad-lang-es', "$faq\n\n<!-- wp:details {\"className\":\"qtrad-translation qtrad-lang-es", $now['post_content']); }, array('unknown' => 'en'));
check('An accordion of somebody\'s own among the translations: with what one clicks on', true, strpos(texts($merged)['en'], $faq) !== false);
$list = row('<!-- wp:acme/faq {"items":[{"q":"' . whole('Price', 'Preis', 'Precio') . '","a":"45"},{"q":"' . whole('Open', 'Offen', 'Abierto') . '","a":"9:00"}],"phone":"555 123"} /-->' . "\n\n" . whole(p('Bye'), p('Ade'), p('Adiós')));
$merged = trip($list, function(&$now) { $at = strpos($now['post_content'], '<details'); $now['post_content'] = str_replace('555 123', '555 999', substr($now['post_content'], 0, $at)) . str_replace('"Offen"', '"Jetzt offen"', substr($now['post_content'], $at)); });
check('A list in the attributes of a block: the new number and the edited word', array(array(), true, true), array($merged['questions'], strpos(texts($merged)['de'], '555 999') !== false, strpos(texts($merged)['de'], '"Jetzt offen"') !== false));
$view = row(p(whole('Room', 'Zimmer', 'Cuarto') . ' ' . whole('with a view', 'mit Aussicht', 'con vistas')) . "\n\n" . p('Tel. 555 123')); $merged = trip($view, function(&$now) { $at = strpos($now['post_content'], '<div'); $now['post_content'] = str_replace(array('with a view', "\n\n" . p('Tel. 555 123')), array('with a good view', ''), substr($now['post_content'], 0, $at)) . str_replace(p('Zimmer mit Aussicht'), p('Zimmer mit Aussicht') . "\n\n" . p('Neu'), substr($now['post_content'], $at)); });
check('A shared paragraph deleted on top, one added there in an accordion: gone everywhere', array(array(), 0, 1), array($merged['questions'], substr_count($merged['fields']['post_content'], '555'), substr_count(texts($merged)['de'], 'Neu')));
$price = row(whole('Room', 'Zimmer', 'Cuarto') . " 12.00 EUR\n\n" . whole('Bye', 'Ade', 'Adiós')); $merged = trip($price, function(&$now) { $at = strpos($now['post_content'], '<div'); $now['post_content'] = str_replace('12.00', '13.00', substr($now['post_content'], 0, $at)) . preg_replace('~12\.00~', '12.50', substr($now['post_content'], $at), 1); });
check('Two prices instead of one: never a third', array('12.50', '13.00'), array(preg_match('~[\d.]+~', texts($merged)['de'], $found) ? $found[0] : '', preg_match('~[\d.]+~', texts($merged)['es'], $found) ? $found[0] : ''));
$mixed = row('[:en]' . p('Made of oak') . "[:de]Aus Eiche.\n\nSchwer.[:es]" . p('De roble') . '[:]', 'T', $shorts, 'product');
$merged = trip($mixed, function(&$now) { $now['post_content'] = preg_replace('~<!-- wp:html -->\s*<p>Massive Eiche</p>\s*<!-- /wp:html -->\s*(<!-- wp:html -->\s*<p>Aus Eiche.*?<!-- /wp:html -->)~s', "$1\n\n" . p('Neu'), $now['post_content'], 1, $GLOBALS['times']); });
check('Short description deleted and a block added to a text without blocks: no byte lost', array(1, true), array($GLOBALS['times'], strpos(texts($merged)['de'], '<p>Aus Eiche.') !== false && strpos(texts($merged)['de'], '-- wp') !== 0));
$photo = row('<img src="/photo.jpg" alt="' . whole('Beach', 'Strand', 'Playa') . '" width="300"/>' . "\n\n" . whole('Bye', 'Ade', 'Adiós'));
foreach (array(array('photo.jpg', 'photo-2.jpg', '/photo-2.jpg" alt="Unser Strand" width="300"/>'), array(' width="300"', '', '/photo.jpg" alt="Unser Strand"/>'), array('photo.jpg', '2024/photo.jpg', '/2024/photo.jpg" alt="Unser Strand" width="300"/>')) as $one) {
    $merged = trip($photo, function(&$now) use ($one) { $at = strpos($now['post_content'], '<div'); $now['post_content'] = str_replace($one[0], $one[1], substr($now['post_content'], 0, $at)) . str_replace('Strand', 'Unser Strand', substr($now['post_content'], $at)); });
    check("A picture changed on top ($one[1]) and its description in an accordion", array(array(), true), array($merged['questions'], strpos(texts($merged)['de'], $one[2]) !== false));
}
$hotel = row("<h3>Hotel Sol</h3>\n<p>Tel. 555 123</p>\n<p>Calle Mayor 5</p>\n" . whole('<p>Welcome</p>', '<p>Willkommen</p>', '<p>Bienvenidos</p>'));
$merged = trip($hotel, $top(array('<p>Tel. 555 123</p>' => "<p>Closed in May.</p>\n<p>Tel. 555 999</p>"))); check('A new paragraph above a shared one that was edited, without blank lines', array(1, 0, 1, 0, 1), array(substr_count(texts($merged)['en'], 'Closed'), substr_count(texts($merged)['de'], 'Closed'), substr_count(texts($merged)['de'], '999'), substr_count(texts($merged)['es'], 'Closed'), substr_count(texts($merged)['es'], '999')));
$merged = trip($hotel, $top(array('<p>Tel. 555 123</p>' => "<p>Tel. 555 123 mobile</p>\n<p>Closed in May.</p>"))); check('  below it, and a word more: asked', array(array('shared'), 0), array(array_column($merged['questions'], 'reason'), substr_count(texts($merged)['de'], 'Closed')));
// Copies of products: the short description goes back to its place.
foreach (array('own' => $table, 'shared' => $common) as $kind => $post) {
    $reset(); qtrad_readable_undo_post($ids[0]); set($ids[0], array('post_type' => 'product') + $post); qtrad_readable_save($ids[0] - 1, 1); qtrad_readable_write($ids[0] - 1, 1); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals");
    $state = qtrad_readable_rebuild_post($ids[0]); $langs = array(); foreach (array('en', 'de', 'es') as $code) $langs[] = trim(strip_tags(qtrad_readable_text(qtrad_language_blocks(get($ids[0], 'post_excerpt')), $code)['text']));
    check("A product without its copies, $kind text", array('done', array('A table', $kind === 'own' ? 'Ein stabiler Tisch' : 'Ein Tisch', 'Una mesa'), $kind === 'own' ? 'Aus Eiche Zwei Jahre Garantie' : 'Made of oak Heavy'), array($state, $langs, trim(preg_replace('/\s+/', ' ', strip_tags(qtrad_readable_text(qtrad_language_blocks(get($ids[0])), 'de')['text'])))));
}
$reset(); qtrad_readable_undo_post($ids[0]); set($ids[0], array('post_type' => 'post') + $three);
// A long run does not keep the posts in memory.
$reset(); $back(); check('Restored posts do not stay in memory', array(false, false), array(wp_cache_get($ids[0], 'posts'), wp_cache_get($ids[0], 'post_meta')));
// The second answer is stopped, and cannot be written any more.
$reset(); $det = strpos(get($ids[0]), '<!-- wp:details {"className":"qtrad-translation qtrad-lang-es"'); set($ids[0], array('post_content' => substr_replace(get($ids[0]), p('Erster') . "\n\n", $det, 0) . "\n\n" . p('Zweiter'))); $back();
$loose = array_column(qtrad_readable_questions($ids[0]), 'key', 'new'); $loose = array($loose[p('Erster')], $loose[p('Zweiter')]); $one = qtrad_readable_answer($ids[0], $loose[0], 'de');
$stop = function($query) use ($wpdb) { if (strpos($query, "UPDATE {$wpdb->posts} SET") === 0) throw new Interrupted(); return $query; };
add_filter('query', $stop); try { qtrad_readable_answer($ids[0], $loose[1], 'es'); } catch (Interrupted $e) {} remove_filter('query', $stop);
set($ids[0], array('post_content' => str_replace(p('Dos'), p('Dos') . "\n\n" . p('Luego'), get($ids[0])))); $report = $back();
check('The second answer cannot be written: the first one stays', array('review', array(array($ids[0], '', 'edited')), true, false, array(p('Erster') => 'de', p('Zweiter') => '')), array($one, $report['skipped'], strpos(get($ids[0]), 'Erster') !== false, strpos(get($ids[0]), 'Zweiter'), array_intersect_key(array_column(qtrad_readable_questions($ids[0]), 'answer', 'new'), array(p('Erster') => 1, p('Zweiter') => 1))));
// The connection has a smaller character set than the table.
$reset(); qtrad_readable_undo_post($ids[0]); set($ids[0], array('post_title' => '[:en]Title 😀[:de]Titel 😀[:]')); $charset = $wpdb->charset; $wpdb->set_charset($wpdb->dbh, 'utf8'); $wpdb->charset = 'utf8'; $report = qtrad_readable_save($ids[0] - 1, 1); $wpdb->charset = $charset; $wpdb->set_charset($wpdb->dbh, $charset);
check('Characters that do not get through the connection: not converted', array(array(array($ids[0], '', 'charset')), '[:en]Title 😀[:de]Titel 😀[:]'), array($report['skipped'], get($ids[0], 'post_title')));
// Percent signs count as one byte, a limit can be a text.
// Answers look at the size first too, also those of a stopped run.
$reset(); qtrad_readable_undo_post($ids[0]); set($ids[0], array('post_content' => str_replace('Zwei', str_repeat('<b>x</b>', 12000), $three['post_content']))); qtrad_readable_save($ids[0] - 1, 1); qtrad_readable_write($ids[0] - 1, 1); set($ids[0], array('post_content' => get($ids[0]) . "\n\n" . p('Wohin'))); $back();
$ask_key = qtrad_readable_questions($ids[0]); $ask_key = $ask_key ? $ask_key[0]['key'] : ''; $memory = ini_get('memory_limit'); $small = function() { return '1M'; }; $little = function($run) use ($small, $memory) { add_filter('admin_memory_limit', $small); ini_set('memory_limit', '256M'); $ballast = str_repeat('x', max(1, 232 * 1048576 - memory_get_usage(true))); $result = $run(); unset($ballast); remove_filter('admin_memory_limit', $small); ini_set('memory_limit', $memory); return $result; };
$answer = function() use ($ids, $ask_key) { return qtrad_readable_answer($ids[0], $ask_key, 'de'); }; $large = array($little($answer), array_column(qtrad_readable_questions($ids[0]), 'answer'));
$halt = function($query) use ($wpdb) { if (strpos($query, "UPDATE {$wpdb->posts} SET") === 0) throw new Interrupted(); return $query; }; add_filter('query', $halt); try { $answer(); } catch (Interrupted $e) {} remove_filter('query', $halt);
$large[] = $little($answer); $back(); check('Too large for an answer: said so, open or stopped, and written with more memory', array('large', array(''), 'large', array(), 1), array_merge($large, array(qtrad_readable_questions($ids[0]), substr_count(get($ids[0]), 'Wohin'))));
// The tenth review.
$reset(); set($ids[0], array('post_content' => get($ids[0]) . "\n\n" . p('Brandneu Wort hier'))); $back(); $sent = false; $halt = function($query) use ($wpdb, &$sent) { if ($sent) throw new Interrupted(); $sent = strpos($query, "UPDATE {$wpdb->posts} SET") === 0; return $query; };
add_filter('query', $halt); try { qtrad_readable_answer($ids[0], $key('loose'), 'de'); } catch (Interrupted $e) {} remove_filter('query', $halt); set($ids[0], array('post_content' => str_replace(array('Eins', 'Wort'), array('Eins neu', 'Wort jetzt'), get($ids[0])))); $back();
check('An answer written before an interruption, its words and others edited since: not written twice', array(1, true), array(substr_count(get($ids[0]), 'Brandneu'), count(qtrad_originals_rows('post', $ids[0])) > 0));
foreach (array('between two answers', 'before the first one is read back') as $n => $name) {
    $reset(); set($ids[0], array('post_content' => preg_replace('~\s*<!-- wp:details \{"className":"qtrad-translation qtrad-lang-es"\} -->.*?<!-- /wp:details -->~s', '', get($ids[0])) . "\n\n" . p('Wohin'))); $back(); $stale = get($ids[0]); $sent = false;
    $late = function($query) use (&$late, &$sent, $wpdb, $ids, $stale) { if ($sent && strpos($query, 'SELECT ID, post_type') === 0) { remove_filter('query', $late); set($ids[0], array('post_content' => $stale)); } $sent = $sent || strpos($query, "UPDATE {$wpdb->posts} SET") === 0; return $query; };
    if ($n) add_filter('query', $late); qtrad_readable_answer($ids[0], $key('loose'), 'de'); remove_filter('query', $late); if (!$n) set($ids[0], array('post_content' => $stale));
    $second = qtrad_readable_answer($ids[0], $key('removed'), 'keep'); $asked = $still(); $last = qtrad_readable_answer($ids[0], array_column(array_filter(qtrad_readable_questions($ids[0]), function($one) { return $one['answer'] === ''; }), 'key', 'reason')['changed'], 'restored');
    if ($last === 'edited') $last = qtrad_readable_answer($ids[0], array_column(array_filter(qtrad_readable_questions($ids[0]), function($one) { return $one['answer'] === ''; }), 'key', 'reason')['changed'], 'restored');
    check("The text from before an answer comes back, $name: asked, and the answer can be brought back", array('review', array('changed'), 'done', 1, true), array($second, $asked, $last, substr_count(get($ids[0]), 'Wohin'), strpos(get($ids[0]), 'Dos') !== false)); }
$reset(); set($ids[0], array('post_content' => preg_replace('~\s*<!-- wp:details \{"className":"qtrad-translation qtrad-lang-es"\} -->.*?<!-- /wp:details -->~s', '', get($ids[0])) . "\n\n" . p('Wohin'))); $back(); $stale = get($ids[0]); qtrad_readable_answer($ids[0], $key('loose'), 'de'); set($ids[0], array('post_content' => $stale)); $back(); qtrad_readable_answer($ids[0], $key('changed'), 'discard');
set($ids[0], array('post_content' => str_replace('One', 'First', get($ids[0])))); $back(); check('Decided to leave it as before the answer: not asked again after other edits', array(array('removed'), 0), array($still(), substr_count(get($ids[0]), 'Wohin')));
$reset(); $det = strpos(get($ids[0]), '<!-- wp:details {"className":"qtrad-translation qtrad-lang-es"'); set($ids[0], array('post_content' => substr_replace(get($ids[0]), p('Erster') . "\n\n", $det, 0) . "\n\n" . p('Zweiter'), 'post_title' => 'Other')); set($ids[0], array('post_content' => preg_replace('~\s*<!-- wp:details \{"className":"qtrad-translation qtrad-lang-es"\} -->.*?<!-- /wp:details -->~s', '', get($ids[0])))); $back(); $stale = get($ids[0]);
$loose = array(); foreach (qtrad_readable_questions($ids[0]) as $one) if ($one['reason'] !== 'removed' && $one['answer'] === '') $loose[] = $one; $states = array(); foreach (array_slice($loose, 0, 2) as $i => $one) $states[] = qtrad_readable_answer($ids[0], $one['key'], $i ? 'en' : 'de');
$german = qtrad_readable_text(qtrad_language_blocks($stale), 'de')['text']; set($ids[0], array('post_content' => str_replace(qtrad_readable_text(qtrad_language_blocks(get($ids[0])), 'de')['text'], $german, get($ids[0])))); $back();
check('The first of two answers is taken out again after the second: asked', array(array('review', 'review'), true), array($states, in_array('changed', $still(), true)));
$reset(); $det = strpos(get($ids[0]), '<!-- wp:details {"className":"qtrad-translation qtrad-lang-es"'); set($ids[0], array('post_content' => substr_replace(get($ids[0]), p('Erster') . "\n\n", $det, 0) . "\n\n" . p('Zweiter'))); $back(); $stale = get($ids[0]); $loose = array_column(qtrad_readable_questions($ids[0]), 'key', 'new');
qtrad_readable_answer($ids[0], $loose[p('Erster')], 'de'); set($ids[0], array('post_content' => $stale)); $state = qtrad_readable_answer($ids[0], $loose[p('Zweiter')], 'de');
check('The first answer is gone when the second one for the same language comes: asked, and the second one is there', array('review', true, true), array($state, in_array('changed', $still(), true), count(qtrad_originals_rows('post', $ids[0])) > 0));
$reset(); set($ids[0], array('post_content' => get($ids[0]) . "\n\n" . p('Wohin'))); $back(); $stale = get($ids[0]); $sent = false;
$late = function($query) use (&$late, &$sent, $wpdb, $ids, $stale) { if ($sent && strpos($query, 'SELECT ID, post_type') === 0) { remove_filter('query', $late); set($ids[0], array('post_content' => $stale)); } $sent = $sent || strpos($query, "UPDATE {$wpdb->posts} SET") === 0; return $query; };
add_filter('query', $late); $state = qtrad_readable_answer($ids[0], $key('loose'), 'de'); remove_filter('query', $late); check('The only answer is gone when it is read back: asked, the copies stay', array('review', array('changed'), true), array($state, $still(), count(qtrad_originals_rows('post', $ids[0])) > 0));
check('Two edits in paragraphs side by side do not count as apart, only with a word between them', array(null, p('A') . "\n\n" . p('b') . "\n\n" . p('C')), array(qtrad_readable_edits_apart(p('a') . "\n\n" . p('c'), p('A') . "\n\n" . p('c'), p('a') . "\n\n" . p('C')), qtrad_readable_edits_apart(p('a') . "\n\n" . p('b') . "\n\n" . p('c'), p('A') . "\n\n" . p('b') . "\n\n" . p('c'), p('a') . "\n\n" . p('b') . "\n\n" . p('C'))));
$reset(); set($ids[0], array('post_content' => get($ids[0]) . "\n\n" . p('Wohin'))); $back(); set($ids[0], array('post_content' => str_replace('One', str_repeat('One ', 3000000), get($ids[0])))); $large = qtrad_readable_answer($ids[0], $key('loose'), 'de');
check('Grown too large for an answer: refused before it is stored', array('large', array('review'), array('')), array($large, array_values(array_unique(array_column(qtrad_originals_rows('post', $ids[0]), 'state'))), array_column(qtrad_readable_questions($ids[0]), 'answer')));
$reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array_intersect_key($original[0], array('post_title' => 1, 'post_excerpt' => 1)) + array('post_content' => $three['post_content'])); qtrad_readable_save($ids[0] - 1, 1); set($ids[0], array('post_content' => str_replace('Zwei', str_repeat('<b>x</b>', 200000), $three['post_content']))); $report = qtrad_readable_write($ids[0] - 1, 1);
$wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_content' => 'Plain')); qtrad_readable_save($ids[0] - 1, 1); set($ids[0], array('post_content' => '[:en]One[:de]' . str_repeat('<b>x</b>', 200000) . '[:]')); $second = qtrad_readable_write($ids[0] - 1, 1); check('The same with a text that had no languages then', array(array($ids[0], '', 'large')), $second['skipped']);
check('Grown too large between saving and writing: listed', array(array($ids[0], '', 'large')), $report['skipped']); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_content' => $three['post_content'])); $forward();
// The eleventh review: an old text comes back while several questions are open.
$prices = whole(p('One'), p('Eins'), p('Uno')) . "\n\n" . p('Alpha bravo charlie') . "\n\n" . whole(p('Two'), p('Zwei'), p('Dos')) . "\n\n" . p('Delta echo foxtrot') . "\n\n" . whole(p('Three'), p('Drei'), p('Tres')) . "\n\n" . p('Golf hotel india') . "\n\n" . whole(p('Four'), p('Vier'), p('Cuatro'));
$begin = function($ends = "\n") use ($reset, $wpdb, $ids, $prices, $forward, $back) { $reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_content' => str_replace("\n", $ends, $ends === "\n" ? $prices : preg_replace('~<!-- /?wp:\w+ -->\n?~', '', $prices)))); $forward(); set($ids[0], array('post_content' => str_replace(array('Alpha bravo charlie', 'Delta echo foxtrot', 'Golf hotel india'), array('Neuer erster Satz', 'Zweiter ganz anderer', 'Dritte frische Zeile'), get($ids[0])))); $back(); return array_column(array_filter(qtrad_readable_questions($ids[0]), function($one) { return $one['reason'] === 'shared'; }), 'key'); };
$german = function() use ($ids) { return qtrad_readable_text(qtrad_language_blocks(get($ids[0])), 'de')['text']; }; $changed = function() use ($ids) { foreach (qtrad_readable_questions($ids[0]) as $one) if ($one['reason'] === 'changed' && $one['answer'] === '') return $one['key']; return ''; };
$three_keys = $begin(); check('Three shared paragraphs replaced: three questions', 3, count($three_keys)); $old_text = get($ids[0]);
qtrad_readable_answer($ids[0], $three_keys[0], 'all'); $sent = 0; $late = function($query) use (&$late, $wpdb, $ids, $old_text) { if (strpos($query, "UPDATE {$wpdb->prefix}qtrad_originals SET edited") === 0) { remove_filter('query', $late); set($ids[0], array('post_content' => $old_text)); } return $query; };
add_filter('query', $late); qtrad_readable_answer($ids[0], $three_keys[1], 'all'); remove_filter('query', $late); qtrad_readable_answer($ids[0], $three_keys[2], 'discard');
check('The old text is saved while the second answer is stored: asked about the first one', array(true, true), array($changed() !== '', count(qtrad_originals_rows('post', $ids[0])) > 0));
$three_keys = $begin(); $old_text = get($ids[0]); qtrad_readable_answer($ids[0], $three_keys[0], 'all'); set($ids[0], array('post_content' => $old_text)); $back(); qtrad_readable_answer($ids[0], $changed(), 'discard'); $none = $changed(); $back(); $none .= $changed(); qtrad_readable_answer($ids[0], $three_keys[1], 'all'); $there = strpos($german(), 'Zweiter ganz') !== false; set($ids[0], array('post_content' => $old_text)); $back();
check('Left as it was once, and a later answer is lost the same way: asked again', array('', true, true), array($none, $there, $changed() !== ''));
$three_keys = $begin(); $old_text = get($ids[0]); set($ids[0], array('post_content' => str_replace('One', 'One more', $old_text))); qtrad_readable_answer($ids[0], $three_keys[0], 'en'); set($ids[0], array('post_content' => $old_text)); $back(); check('A text older than the one before the answer comes back: asked', true, $changed() !== '');
$three_keys = $begin(); $old_text = get($ids[0]); qtrad_readable_answer($ids[0], $three_keys[0], 'en'); $english = function() use ($ids) { return qtrad_readable_text(qtrad_language_blocks(get($ids[0])), 'en')['text']; }; $good = $english(); set($ids[0], array('post_content' => $old_text)); $back(); set($ids[0], array('post_content' => str_replace('Uno', 'Uno nuevo', get($ids[0])))); $state = qtrad_readable_answer($ids[0], $changed(), 'restored'); $state = $state === 'edited' ? qtrad_readable_answer($ids[0], $changed(), 'restored') : $state;
check('The answer brought back: other languages keep what was written since', array('review', $good, true, true), array($state, $english(), strpos($good, 'Neuer erster') !== false, strpos(get($ids[0]), 'Uno nuevo') !== false));
$three_keys = $begin(); qtrad_readable_answer($ids[0], $three_keys[0], 'all'); set($ids[0], array('post_content' => str_replace(array('Neuer erster Satz', 'Drei'), array('Neuer zweiter Satz', 'Drei neu'), get($ids[0])))); $back(); check('An answer that somebody has only edited: not asked', '', $changed());
$reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_content' => $prices)); $forward(); set($ids[0], array('post_content' => preg_replace('~\s*<!-- wp:details \{"className":"qtrad-translation qtrad-lang-de"\} -->.*?<!-- /wp:details -->~s', '', str_replace('Alpha bravo charlie', 'Neuer erster Satz', get($ids[0]))) . "\n\n" . p('Wohin damit'))); $back();
$states = array(qtrad_readable_answer($ids[0], $key('loose'), 'de'), qtrad_readable_answer($ids[0], $key('removed'), 'remove')); set($ids[0], array('post_content' => str_replace('Four', 'Four more', get($ids[0])))); $back();
check('An answer that a later one has taken away in its language: not asked', array(array('review', 'review'), '', false), array($states, $changed(), strpos($german(), 'Drei')));
$three_keys = $begin("\r\n"); $edited = qtrad_language_blocks(get($ids[0])); set($ids[0], array('post_content' => str_replace(array("\r\n", 'Eins'), array("\n", 'Eins neu'), get($ids[0])))); $states = array(); foreach (array(1 => 'all', 2 => 'all', 0 => 'discard') as $i => $one) $states[] = qtrad_readable_answer($ids[0], $three_keys[$i], $one);
check('Line ends changed by a form, and an edit at another place: answered', array(array('review', 'review', 'done'), 1, 1), array($states, substr_count($german(), 'Eins neu'), substr_count($german(), 'Dritte frische')));
$three_keys = $begin(); foreach (array(0, 1) as $i) qtrad_readable_answer($ids[0], $three_keys[$i], 'all'); $halt = function($query) use ($wpdb) { if (strpos($query, "DELETE FROM {$wpdb->prefix}qtrad_originals") === 0) throw new Interrupted(); return $query; }; add_filter('query', $halt); try { qtrad_readable_answer($ids[0], $three_keys[2], 'all'); } catch (Interrupted $e) {} remove_filter('query', $halt);
check('The same answer again after it was stopped: done', array('done', 1), array(qtrad_readable_answer($ids[0], $three_keys[2], 'all'), substr_count($german(), 'Dritte frische')));
$reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_content' => $three['post_content'], 'post_excerpt' => 'Plain')); qtrad_readable_save($ids[0] - 1, 1); $halt = function($query) use ($wpdb) { if (strpos($query, "UPDATE {$wpdb->posts} SET") === 0) throw new Interrupted(); return $query; }; add_filter('query', $halt); try { qtrad_readable_write($ids[0] - 1, 1); } catch (Interrupted $e) {} remove_filter('query', $halt);
set($ids[0], array('post_excerpt' => '[:en]Ex[:de]Aus[:]')); $report = qtrad_readable_write($ids[0] - 1, 1); $plain_excerpt = get($ids[0], 'post_excerpt'); $back(); check('An excerpt translated after a stopped conversion: converted too, and back', array(1, 'Ex', '[:en]Ex[:de]Aus[:]'), array($report['written'], $plain_excerpt, get($ids[0], 'post_excerpt')));
$wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array_intersect_key($original[0], array('post_title' => 1, 'post_excerpt' => 1)) + array('post_content' => $three['post_content'])); $forward();
// The thirteenth review.
$plain_was = array('key' => 'k', 'written' => 1, 'was' => array('post_content' => qtrad_readable_was('One two', "One two\n\nLoose words here")));
$plain_row = function($restored) use ($plain_was) { return array('post_content' => array('restored' => $restored, 'questions' => json_encode(array($plain_was)))); };
check('An answer for all in a text without languages, and the text from before: lost', array(1, 0, 0), array(count(qtrad_readable_lost_languages($plain_row("One two\n\nLoose words here"), 'post_content', 'One two')), count(qtrad_readable_lost_languages($plain_row("One two\n\nLoose words here"), 'post_content', "One two three\n\nLoose words here")), count(qtrad_readable_lost_languages($plain_row('[:en]One[:de]Eins[:]'), 'post_content', 'One two'))));
$t13_long = str_repeat('word ', 20000); check('The size of an answer: nothing for a text that is there, or for "discard"', array(0, 0, true), array(qtrad_readable_answer_adds(array('reason' => 'changed', 'old' => $t13_long, 'new' => $t13_long), 'restored'), qtrad_readable_answer_adds(array('reason' => 'shared', 'old' => 'a', 'new' => $t13_long), 'discard'), qtrad_readable_answer_adds(array('reason' => 'shared', 'old' => 'a', 'new' => $t13_long), 'all') > strlen($t13_long)));
// The fourteenth review.
$t14_plain = "One two three\n\nFour five six"; $t14_loose = "$t14_plain\n\nLoose words";
check('An answer to a text without languages that was edited since', array("One two 3\n\nFour five six\n\nLoose words", "One two three\n\nFour five 6\n\nLoose words", null), array(qtrad_readable_later("One two 3\n\nFour five six", $t14_plain, $t14_loose), qtrad_readable_later("One two three\n\nFour five 6", $t14_plain, $t14_loose), qtrad_readable_later("One two 3\n\nFour five six", $t14_plain, $t14_loose, true)));
$t14_one = qtrad_language_blocks((string) qtrad_readable_later("One two 3\n\nFour five six", $t14_plain, "[:en]{$t14_plain}[:de]{$t14_loose}[:es]{$t14_plain}[:]"));
check('For one language: the edit for all, and the words for that one', array("One two 3\n\nFour five six", "One two 3\n\nFour five six\n\nLoose words"), array(qtrad_readable_text($t14_one, 'en')['text'], qtrad_readable_text($t14_one, 'de')['text']));
$t14_one = qtrad_language_blocks((string) qtrad_readable_later("[:en]{$t14_plain}[:de]Ganz anders[:]", $t14_plain, $t14_loose)); check('Translated since: behind each of them', array($t14_loose, "Ganz anders\n\nLoose words"), array(qtrad_readable_text($t14_one, 'en')['text'], qtrad_readable_text($t14_one, 'de')['text']));
check('Without languages, and translated since with the answer in it: not lost', array(0, 1), array(count(qtrad_readable_lost_languages($plain_row("One two\n\nLoose words here"), 'post_content', "[:en]One two\n\nLoose words here[:de]Eins zwei[:]")), count(qtrad_readable_lost_languages($plain_row("One two\n\nLoose words here"), 'post_content', '[:en]One two[:de]Eins zwei[:]'))));
$reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_type' => 'product', 'post_content' => p('One two three') . "\n\n" . p('Four five six'), 'post_title' => '[:en]Title[:de]Titel[:es]Título[:]', 'post_excerpt' => '[:en]Short[:de]Kurz[:es]Corto[:]')); $forward(); set($ids[0], array('post_content' => preg_replace('~\s*(?:<!-- wp:details[^>]*-->\s*)?<details[^>]*qtrad-lang-es.*?</details>(?:\s*<!-- /wp:details -->)?~s', '', get($ids[0])) . "\n\n" . p('Loose words here'))); $back(); $t14_old = get($ids[0]);
$t14_open = function($reason) use ($ids) { foreach (qtrad_readable_questions($ids[0]) as $one) if ($one['reason'] === $reason && $one['answer'] === '') return $one; return array('key' => '', 'answers' => array()); };
$t14_first = $t14_open('loose')['key'] ? qtrad_readable_answer($ids[0], $t14_open('loose')['key'], 'all') : 'not asked'; $t14_there = strpos(get($ids[0]), 'Loose words here') !== false;
set($ids[0], array('post_content' => $t14_old)); $back(); $t14_ask = $t14_open('changed'); $t14_state = $t14_ask['key'] ? qtrad_readable_answer($ids[0], $t14_ask['key'], 'restored') : 'not asked';
check('The old text of a product whose description has no languages: the answer can be brought back', array('review', true, array('restored', 'discard'), true), array($t14_first, $t14_there, $t14_ask['answers'], strpos(get($ids[0]), 'Loose words here') !== false));
$t14_note = array(); foreach ($wpdb->get_col("SELECT questions FROM {$wpdb->prefix}qtrad_originals WHERE questions <> ''") as $one) foreach ((array) json_decode($one, true) as $two) if ($two['reason'] === 'changed') $t14_note[] = array($two['old'], $two['new'], $two['bare']);
check('An answered "changed" does not keep two more copies of the text', array(array('', '', false)), $t14_note);
set($ids[0], array('post_type' => 'post')); check('Another text in a language without spaces, and one that was only edited', array(true, false), array(qtrad_readable_unrelated('営業時間は午前九時から午後五時まで', '新しい店舗を来月開店いたします'), qtrad_readable_unrelated('営業時間は午前九時から午後五時まで', '営業時間は午前十時から午後六時まで')));
// The fifteenth review.
$t15_shop = function($loose = array('First loose words', 'Second loose words', 'Third loose words')) use ($reset, $ids, $forward, $back, $wpdb) {
    $reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_type' => 'product', 'post_content' => p('One two three') . "\n\n" . p('Four five six'), 'post_title' => '[:en]Title[:de]Titel[:es]Título[:]', 'post_excerpt' => '[:en]Short[:de]Kurz[:es]Corto[:]')); $forward();
    $readable = get($ids[0]); foreach (array('de' => $loose[0], 'es' => $loose[1]) as $lang => $word) $readable = preg_replace('~<!-- wp:details \{"className":"qtrad-translation qtrad-lang-' . $lang . '~', p($word) . "\n\n$0", $readable); $readable .= "\n\n" . p($loose[2]); set($ids[0], array('post_content' => $readable)); $back(); return $readable; };
$t15_ask = function($word, $answer) use ($ids) { foreach (qtrad_readable_questions($ids[0]) as $one) if ($one['answer'] === '' && ($word === 'changed' ? $one['reason'] === 'changed' : strpos($one['new'] . $one['old'], $word) !== false && $one['reason'] !== 'changed')) return $answer === '' ? 'open' : qtrad_readable_answer($ids[0], $one['key'], $answer); return 'not asked'; };
$t15_shop(); $t15_old = get($ids[0]); $t15_got = array($t15_ask('First loose', 'all')); set($ids[0], array('post_content' => $t15_old)); $back(); $t15_got[] = $t15_ask('changed', 'discard'); $t15_got[] = $t15_ask('Second loose', 'de'); set($ids[0], array('post_content' => $t15_old)); $back(); $t15_got[] = $t15_ask('changed', '');
check('Left once, then an answer for one language, and the same old text again: asked again', array('review', 'review', 'review', 'open'), $t15_got);
$t15_shop(); $t15_old = get($ids[0]); $t15_ask('First loose', 'all'); set($ids[0], array('post_content' => $t15_old)); $back(); $t15_ask('Second loose', 'en'); for ($t15_i = 0; $t15_i < 3 && $t15_ask('changed', '') === 'open'; $t15_i++) $t15_ask('changed', 'restored');
check('An answer for all is lost, and one for a language came before it was asked about: brought back in each language', array(3, 'not asked'), array(substr_count(get($ids[0]), 'First loose words'), $t15_ask('changed', '')));
foreach (array('all' => 1, 'de' => 1, 'discard' => 0) as $t15_answer => $t15_times) { $t15_readable = $t15_shop(); set($ids[0], array('post_content' => $t15_readable)); $back(); $t15_ask('First loose', $t15_answer);
    check("An open editor puts the readable version of a text without languages back, answered $t15_answer: it goes again", array($t15_times, 0), array(substr_count(get($ids[0]), 'First loose words'), substr_count(get($ids[0]), 'qtrad-translations'))); }
$t15_five = ''; foreach (array(array('One', 'Eins', 'Uno'), array('Two', 'Zwei', 'Dos'), array('Three', 'Drei', 'Tres'), array('Four', 'Vier', 'Cuatro'), array('Five', 'Funf', 'Cinco')) as $t15_i => $one) $t15_five .= whole(p("$one[0] en text"), p("$one[1] de text"), p("$one[2] es text")) . ($t15_i < 4 ? "\n\n" . p(array('Alpha bravo charlie delta', 'Echo foxtrot golf hotel', 'India juliet kilo lima', 'Mike november oscar papa')[$t15_i]) . "\n\n" : '');
foreach (array('first' => 'Alpha bravo charlie delta', 'second' => 'Echo foxtrot golf hotel', 'last' => 'Mike november oscar papa') as $name => $one) {
    $reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_content' => $t15_five)); $forward(); set($ids[0], array('post_content' => preg_replace('~\s*<!-- wp:details \{"className":"qtrad-translation qtrad-lang-es"\} -->.*?<!-- /wp:details -->~s', '', str_replace($one, 'Neue ganz andere', get($ids[0]))))); $back();
    $t15_got = array(qtrad_readable_answer($ids[0], $key('removed'), 'remove'), qtrad_readable_answer($ids[0], $key('shared'), 'all'));
    check("A language is removed, then the $name change is for all languages: it has the shared text too, and nothing is asked", array('review', 'done', true), array($t15_got[0], $t15_got[1], strpos(qtrad_readable_text(qtrad_language_blocks(get($ids[0])), 'es')['text'], 'Neue ganz andere') !== false)); }
check('An answer for all languages is brought back as a whole', '[:en]A new[:de]B new[:]', qtrad_readable_answers_back('[:en]A edited[:de]B[:]', '[:en]A new[:de]B new[:]', array('', 'de')));
$t15_block = "\n\n<!-- wp:html -->\n<b>One</b>\n\n<i>Two</i>\n<!-- /wp:html -->";
check('Blank lines in a block do not divide it', array($t15_block, ''), array(qtrad_readable_not_there($t15_block, 'Text with <i>Two</i>' . "\n" . '<!-- /wp:html -->', ''), qtrad_readable_not_there($t15_block, "Text$t15_block", 'Text')));
$reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_content' => $prices)); $forward(); set($ids[0], array('post_content' => str_replace('Alpha bravo charlie', 'Neuer erster Satz', get($ids[0])))); $back(); $t15_tagged = get($ids[0]); $t15_got = array();
set($ids[0], array('post_content' => p('Only one text'))); $back(); $t15_got[] = $changed() !== ''; qtrad_readable_answer($ids[0], $changed(), 'discard'); $back(); $t15_got[] = $changed() !== ''; set($ids[0], array('post_content' => $t15_tagged)); $back(); set($ids[0], array('post_content' => p('Only one text'))); $back(); $t15_got[] = $changed() !== '';
check('Left without languages, then with them again, then without: asked again', array(true, false, true), $t15_got);
$t15_plain = "One two three"; $t15_all = "$t15_plain\n\nLoose words";
check('A paragraph that somebody has already put there is not added again', array("One 2 three\n\nLoose words", "One 2 three\n\nLoose words"), array(qtrad_readable_later("One 2 three\n\nLoose words", $t15_plain, $t15_all), qtrad_readable_text(qtrad_language_blocks((string) qtrad_readable_later("One 2 three\n\nLoose words", $t15_plain, "[:en]{$t15_plain}[:de]{$t15_all}[:es]{$t15_plain}[:]")), 'de')['text']));
check('Two answers at once, one of them already put there by hand', "$t15_plain 4\n\nLoose words\n\nMore words", qtrad_readable_later("$t15_plain 4\n\nLoose words", $t15_plain, "$t15_all\n\nMore words"));
check('Nothing before, a text for all since, and an answer for one language: not taken away from the others', null, qtrad_readable_later('New words for all', '', '[:de]Loose words[:]'));
check('Nothing before, a text for all since, and an answer for all', 'New words for all' . "\n\n" . 'Loose words', qtrad_readable_later('New words for all', '', "\n\nLoose words"));
// The sixteenth review.
$t16_tail = "\n\nFree shipping"; $t16_long = "Oak table\n\nFree shipping in Spain from 50 EUR\n\nMade by hand"; $t16_edit = str_replace('Oak', 'Solid oak', $t16_long);
check('A line that is part of a longer one in the text is added all the same', array("$t16_edit$t16_tail", "$t16_edit$t16_tail"), array(qtrad_readable_later($t16_edit, $t16_long, "$t16_long$t16_tail"), qtrad_readable_text(qtrad_language_blocks((string) qtrad_readable_later($t16_edit, $t16_long, "[:en]{$t16_long}[:de]$t16_long{$t16_tail}[:es]{$t16_long}[:]")), 'de')['text']));
$t16_line = "<!-- wp:separator -->\n<hr class=\"wp-block-separator\"/>\n<!-- /wp:separator -->"; $t16_with = p('One two three') . "\n\n" . h('Shipping') . "\n\n$t16_line\n\n" . p('Four five six'); $t16_more = "\n\n$t16_line\n\n" . h('Shipping') . "\n\n" . p('Loose words') . "\n\n$t16_line"; $t16_edit = str_replace('One', 'Eins', $t16_with);
$t16_edit = str_replace('Made', 'Free shipping worldwide. Made', $t16_long); check('Somebody has written the same words in a sentence: the line is added all the same', "$t16_edit$t16_tail", qtrad_readable_later($t16_edit, $t16_long, "$t16_long$t16_tail"));
$t16_edit = str_replace('One', 'Eins', $t16_with); check('A heading and separators like those in the text are added too', $t16_edit . $t16_more, qtrad_readable_later($t16_edit, $t16_with, $t16_with . $t16_more));
check('Already put there by hand, with separators: nothing is added', "$t16_edit\n\n" . p('Loose words'), qtrad_readable_later("$t16_edit\n\n" . p('Loose words'), $t16_with, "$t16_with\n\n$t16_line\n\n" . p('Loose words')));
foreach (array('exact' => array('', ''), 'line ends of a form' => array("\n", "\r\n"), 'a word changed' => array('One two', 'One 2'), 'a paragraph below' => array('$', "\n\n" . p('Order by phone'))) as $name => $one) foreach (array(true, false) as $t16_run) foreach (array('all' => 3, 'de' => 1) as $t16_answer => $t16_times) {
    $t16_text = $t15_shop(); set($ids[0], array('post_content' => $one[0] === '$' ? $t16_text . $one[1] : str_replace($one[0], $one[1], $t16_text))); if ($t16_run) $back(); $t15_ask('First loose', $t16_answer); $t15_ask('Second loose', 'discard'); $t15_ask('Third loose', 'discard');
    $t16_got = array(); foreach (array('en', 'de', 'es') as $lang) $t16_got[] = qtrad_readable_text(qtrad_language_blocks(get($ids[0])), $lang)['text'];
    check("The readable version of a text without languages again, $name, " . ($t16_run ? 'after' : 'without') . " a run, answered $t16_answer: no accordions, and the edit stays", array(0, $t16_times, 0, true, 0), array(substr_count(implode($t16_got), 'qtrad-translations'), substr_count(implode($t16_got), 'First loose'), substr_count(implode($t16_got), 'Second loose'), trim($one[1]) === '' || strpos($t16_got[2], trim($one[1])) !== false, count(originals()))); }
$t15_shop(); $t16_text = preg_replace('~(<details.*?)Kurz~s', '$1Kurz und gut', $t15_shop()); set($ids[0], array('post_content' => $t16_text)); $back(); check('The same with an edit in an accordion: asked', array('open', $t16_text), array($t15_ask('changed', ''), get($ids[0]))); $t15_ask('changed', 'restored'); check('Without the accordions again', 0, substr_count(get($ids[0]), 'qtrad-translations'));
$t16_base = p('One two three') . "\n\n" . p('Four five six'); $t16_one = "\n\n" . p('First loose'); $t16_two = "\n\n" . p('Second loose');
$t16_langs = function($de, $rest = '') { return '[:en]' . p('Hello') . "[:de]{$de}[:es]" . p('Hola') . "[:]$rest"; }; $t16_hallo = p('Hallo');
check('The first accepted paragraph is gone, and the second belongs before it', $t16_base . $t16_two, qtrad_readable_later($t16_base, $t16_base . $t16_one, $t16_base . $t16_two . $t16_one));
$t16_got = array(); foreach (array('en', 'de', 'es') as $lang) $t16_got[] = qtrad_readable_text(qtrad_language_blocks((string) qtrad_readable_later($t16_langs($t16_hallo . "\n\n" . p('Zuerst')), $t16_langs($t16_hallo, $t16_one), $t16_langs($t16_hallo, $t16_two . $t16_one))), $lang)['text'];
check('The same in a text with languages', array(p('Hello') . $t16_two, $t16_hallo . $t16_two . "\n\n" . p('Zuerst'), p('Hola') . $t16_two), $t16_got);
check('A paragraph at the end of one language, and an answer for its end', $t16_hallo . "\n\n" . p('Noch etwas') . $t16_one, qtrad_readable_text(qtrad_language_blocks((string) qtrad_readable_later($t16_langs($t16_hallo . "\n\n" . p('Noch etwas')), $t16_langs($t16_hallo), $t16_langs($t16_hallo . $t16_one))), 'de')['text']);
check('Between two paragraphs that are both others now: not certain', null, qtrad_readable_put_in($t16_base, p('One two three') . $t16_one . "\n\n" . p('Four five six'), p('Uno') . "\n\n" . p('Dos'), false));
check('One text for all languages since, and an answer for all of them', $t16_base . $t16_two, qtrad_readable_later($t16_base, "[:en]{$t16_base}[:de]$t16_base{$t16_one}[:es]{$t16_base}[:]", "[:en]$t16_base{$t16_two}[:de]$t16_base$t16_two{$t16_one}[:es]$t16_base{$t16_two}[:]"));
check('The same for one of them: not without the others', null, qtrad_readable_later($t16_base, "[:en]{$t16_base}[:de]$t16_base{$t16_one}[:es]{$t16_base}[:]", "[:en]{$t16_base}[:de]$t16_base$t16_two{$t16_one}[:es]{$t16_base}[:]"));
$t16_price = '[:en]Bed[:de]Bett[:es]Cama[:] 11 EUR [:de]nur heute[:]';
check('A language is removed after a price for all has changed', array('[:en]Bed[:es]Cama[:] 12 EUR ', null), array(qtrad_readable_later(str_replace('11', '12', $t16_price), $t16_price, '[:en]Bed[:es]Cama[:] 11 EUR '), qtrad_readable_later(str_replace('heute', 'morgen', $t16_price), $t16_price, '[:en]Bed[:es]Cama[:] 11 EUR ')));
$t15_shop(array('Pickup on Sundays', 'Parking costs seven euros', 'Holidays until September')); $t16_text = get($ids[0]); $t15_ask('Pickup', 'all'); set($ids[0], array('post_content' => $t16_text)); $t15_ask('Parking', 'en'); $t16_got = array($t15_ask('changed', 'discard')); $back(); foreach (qtrad_readable_questions($ids[0]) as $one) if ($one['reason'] === 'changed') $t16_got[] = $one['answer'];
check('Left once without an answer for all: not asked about again', array('review', 'discard'), $t16_got);
foreach (array('restored' => true, 'discard' => false) as $t16_answer => $t16_there) {
    $t15_shop(array('Pickup on Sundays', 'Parking costs seven euros', 'Holidays until September')); $t16_text = get($ids[0]); $t15_ask('Holidays', 'de'); set($ids[0], array('post_content' => $t16_text)); $back(); $t15_ask('changed', 'discard'); $t16_got = array($t15_ask('Pickup', 'all'), $t15_ask('changed', '')); set($ids[0], array('post_content' => $t16_text)); $back(); $t16_got[] = $t15_ask('changed', $t16_answer); $back(); $t16_got[] = $t15_ask('changed', ''); $t16_got[] = strpos(get($ids[0]), 'Pickup') !== false;
    check("Left without languages, an answer for all, and the old text again: asked, $t16_answer", array('review', 'not asked', 'review', 'not asked', $t16_there), $t16_got); }
// Seventeenth review: rows with the same new value, joined paragraphs, an amount written in another way, exchanged paragraphs.
$t17_rows = $t13_top_text . $ul("$t13_a: 9 EUR", "$t13_c: 9 EUR", "$t13_g: 9 EUR"); $t17_top = function($text) { return str_replace('9 EUR', '10 EUR', $text); };
foreach (array('' => 'Hallo Jugendliche: 9 EUR Kinder: 10 EUR Gruppen: 10 EUR', 'de' => 'Hallo Jugendliche: 10 EUR Kinder: 10 EUR Gruppen: 10 EUR', 'discard' => 'Hallo Jugendliche: 9 EUR Kinder: 10 EUR Gruppen: 10 EUR') as $t17_answer => $t17_text) {
    $merged = trip(row($t17_rows), $t14_both($t17_top, function($text) { return str_replace('Erwachsene', 'Jugendliche', $text); }), '' === $t17_answer ? array() : array('beside' => $t17_answer)); check("One row has another name, all have a new price: only that one waits, answer \"$t17_answer\"", array($t17_text, array('beside')), $t14_text($merged)); }
$merged = trip(row($t17_rows), $t14_both($t17_top, function($text) { return str_replace('Erwachsene', 'ERWACHSENE', $text); })); check('A name in capitals is the same name', array('Hallo ERWACHSENE: 10 EUR Kinder: 10 EUR Gruppen: 10 EUR', array()), $t14_text($merged));
$merged = trip(row($t13_top_text . $ul("$t13_a: 9 EUR") . "\n\n" . p(whole('Free shipping from', 'Versandkostenfrei ab', 'Envío gratis desde') . ' 9 EUR') . "\n\n" . p(whole('We ship daily', 'Wir versenden täglich', 'Enviamos cada día'))), $t14_both(function($text) { return str_replace('from 9 EUR', 'from 22 EUR', $text); }, function($text) { return preg_replace('~9 EUR</p>\s*<!-- /wp:paragraph -->\s*<!-- wp:paragraph -->\s*<p>Wir~', '9 EUR. Wir', $text); }));
check('Two paragraphs joined, and the old price also in another row: it is told', array('Hallo Erwachsene: 9 EUR Versandkostenfrei ab 9 EUR. Wir versenden täglich', array('missed')), $t14_text($merged));
foreach (array('9.00 EUR', '9,00 EUR', 'nur EUR 9') as $t17_price) { $merged = trip(row($t13_top_text . $t13_cell("<tr><td>$t13_a</td><td>7:30</td><td>9 EUR</td></tr>", "<tr><td>$t13_c</td><td>8:30</td><td>5 EUR</td></tr>")), $t14_both($t17_top, function($text) use ($t17_price) { return str_replace('9 EUR', $t17_price, $text); })); check("The same amount written as $t17_price: not silent", array(false, true), array(strpos(texts($merged)['de'], $t17_price) === false, (bool) $merged['questions'])); }
// The eighteenth review: a value for all, written in another way beside translated words.
$t18_trip = function($post, $edit, $choose = array()) { return trip($post, function(&$now) use ($edit) { $now['post_content'] = $edit($now['post_content']); }, $choose); };
$t18 = function($text, $from, $to) use ($t18_trip) { return $t18_trip(row($text), function($readable) use ($from, $to) { return preg_replace('~' . preg_quote($from, '~') . '~', str_replace('$', '\\$', $to), $readable, 1); }); };
$t18_tour = '[:en]The tour costs [:de]Die Tour kostet [:es]La ruta cuesta [:]12 €[:en] per person.[:de] pro Person.[:es] por persona.[:]';
foreach (array('€12', '€ 12', '$12') as $t18_price) foreach (array('a paragraph' => p($t18_tour), 'classic text' => $t18_tour) as $t18_name => $t18_text) { $merged = $t18($t18_text, '12 €', $t18_price); $t18_is = texts($merged);
    check("12 € becomes $t18_price on top, $t18_name: in each language", array(array(), true, true, true), array($merged['questions'], strpos($t18_is['en'], "costs $t18_price per") !== false, strpos($t18_is['de'], "kostet $t18_price pro") !== false, strpos($t18_is['es'], "cuesta $t18_price por") !== false)); }
$merged = $t18(p($t18_tour), '12 €', 'EUR 12'); check('12 € becomes EUR 12 on top: asked, nothing is taken from the others', array('shared', true), array($merged['questions'][0]['reason'], strpos(texts($merged)['de'], '12 € pro') !== false));
$merged = $t18(p('[:en]Call [:de]Rufen Sie [:es]Llame al [:]952 123 456[:en] now.[:de] an.[:es] ahora.[:]'), '952 123 456', '(952) 123 456'); check('A number gets brackets on top: both of them in each language', array(array(), true), array($merged['questions'], strpos(texts($merged)['de'], 'Rufen Sie (952) 123 456 an.') !== false));
$t18_offers = implode("\n\n", array_map(function($one) { return '<h3>' . whole(...$one) . "</h3>\n\n" . whole('Price: ', 'Preis: ', 'Precio: ') . '12 €'; }, array(array('Castle', 'Burg', 'Castillo'), array('Harbor', 'Hafen', 'Puerto'), array('Mill', 'Mühle', 'Molino'))));
$merged = $t18_trip(row($t18_offers), function($text) { $text = preg_replace('~12 €~', '22 €', $text, 1); return preg_replace('~(Burg.*?)12 €~s', '${1}12,00 €', $text, 1); });
check('Below headings, German writes 12,00 €, and the price changes on top: told', array(array('missed'), true), array(array_column($merged['questions'], 'reason'), strpos(texts($merged)['de'], '12,00 €') !== false));
// The nineteenth review: signs around translated words.
$t19_line = '12 € [:en]per person[:de]pro Person[:es]por persona[:], [:en]tax included[:de]inkl. MwSt.[:es]IVA incluido[:]';
$merged = $t18(p($t19_line), ', tax included', ' (tax included)'); check('A comma becomes brackets around translated words: asked, no language has half of them', array('shared', true), array($merged['questions'] ? $merged['questions'][0]['reason'] : '', strpos(texts($merged)['de'], '(') === false && strpos(texts($merged)['de'], 'Person, inkl.') !== false));
$merged = $t18(p('<strong>' . whole('Guided tour', 'Führung', 'Visita') . '</strong>: 12 €'), 'Guided tour</strong>:', 'Guided tour:</strong>'); check('The colon goes into the bold text: in each language', array(array(), true, true), array($merged['questions'], strpos(texts($merged)['de'], '<strong>Führung:</strong> 12 €') !== false, strpos(texts($merged)['es'], '<strong>Visita:</strong> 12 €') !== false));
$merged = $t18(p($t18_tour), '12 €', '15 €*'); check('A star behind a new price: the price for all, the star only on top', array(array(), true, true), array($merged['questions'], strpos(texts($merged)['en'], '15 €* per') !== false, strpos(texts($merged)['de'], 'kostet 15 € pro') !== false));
$merged = $t18(p(whole('Tour', 'Führung', 'Visita') . ': 9:00, 12:00, 17:00'), '12:00, 17:00', '12:00 and 17:00'); check('A word instead of a comma in a line with translated words: asked', array('shared', true), array($merged['questions'] ? $merged['questions'][0]['reason'] : '', strpos(texts($merged)['de'], ' and ') === false));
$merged = $t18_trip(row("Hello all\n\n" . whole('Garden', 'Der Garten', 'Jardín')), function($text) { return str_replace('Der Garten', 'Der Garten hier', $text) . "\n\nTyped below"; }, array('loose' => 'all')); check('A paragraph from below for all, and German was edited: no second question', array(1, true), array(count($merged['questions']), strpos(texts($merged)['de'], 'Typed below') !== false));
// The twentieth review: a lone bracket elsewhere, and other marks.
foreach (array('a list a) b)' => 'a) Choose<br>b) Call us', 'a smiley' => 'Welcome :)') as $name => $t20_lone) {
	$merged = $t18(p($t20_lone) . "\n\n" . p($t19_line), ', tax included', ' (tax included)'); check("A bracket around translated words, and $name in the post: asked", array('shared'), array_column($merged['questions'], 'reason'));
}
foreach (array('"tax included"', "'tax included'", '‘tax included’', '«tax included»') as $t20_mark) {
	$merged = $t18(p($t19_line), ', tax included', ' ' . $t20_mark); check("$t20_mark around translated words: asked", array('shared'), array_column($merged['questions'], 'reason'));
}
$merged = $t18(p('[:en]Tour[:de]Führung[:es]Visita[:] 12 €'), '12 €', '12 € ;)'); check('A smiley behind a common value: no question', array(), $merged['questions']);
$merged = $t18(p('[:en]Tour[:de]Führung[:es]Visita[:] (12 €)'), '(12 €)', '[12 €]'); check('Other brackets around a common value: in each language', array(array(), true), array($merged['questions'], strpos(texts($merged)['de'], '[12 €]') !== false));
$merged = $t18('<!-- wp:list -->' . "\n<ul><li>Rioja 18 €</li><li>Ribera 22 €</li><li>" . whole('House wine', 'Hauswein', 'Vino') . " 12 €</li></ul>\n<!-- /wp:list -->", '18 €', '18 EUR'); check('A word instead of a sign in an item without translated words: in each language', array(array(), true), array($merged['questions'], strpos(texts($merged)['de'], '18 EUR') !== false));
$merged = $t18_trip(row("<!-- wp:list -->\n<ul><li>$t19_line</li><li>Ribera 22 €</li><li>" . whole('Sold out', 'Ausverkauft', 'Agotado') . "</li></ul>\n<!-- /wp:list -->"), function($text) { return preg_replace(array('~, tax included~', '~Sold out~'), array(' (tax included)', 'Sold out :('), $text, 1); }); check('Brackets around translated words in one item, and a lone one on top in another: asked', array('shared'), array_column($merged['questions'], 'reason'));
$merged = $t18('<!-- wp:list -->' . "\n<ul><li>" . whole('House wine', 'Hauswein', 'Vino') . " 12 €</li><li>Ribera 22 €</li><li>Rioja 18 €</li></ul>\n<!-- /wp:list -->", '18 €', '18 EUR'); check('The same behind an item with translated words', array(array(), true), array($merged['questions'], strpos(texts($merged)['de'], '18 EUR') !== false));
$merged = $t18_trip(row(p(whole('Good bye', 'Auf Wiedersehen', 'Hasta luego')) . "\n\n" . p('Tel. 555 1234') . "\n\n" . p(whole('The end', 'Schluss', 'Fin'))), function($text) { return preg_replace('~<p>Good bye.*?The end</p>~s', '<p>Something else entirely</p>', $text, 1); }, array('shared' => 'all')); check('Several paragraphs replaced by one: not offered for all, the translations stay', array(false, true), array(in_array('all', array_merge(array(), ...array_column($merged['questions'], 'answers')), true), strpos(texts($merged)['de'], 'Auf Wiedersehen') !== false && strpos(texts($merged)['de'], 'Schluss') !== false));
// The twenty-first review: "all languages" row by row.
$t21 = function($text, $from, $to) use ($t18_trip) { $merged = $t18_trip(row($text), function($readable) use ($from, $to) { return preg_replace($from, $to, $readable, 1); }, array('shared' => 'all', 'moved' => 'all')); return array(trim(preg_replace('~\s+~', ' ', wp_strip_all_tags(str_replace('<', ' <', preg_replace('~<!--.*?-->~s', '', texts($merged)['de']))))), count(array_filter($merged['questions'], function($question) { return in_array('all', $question['answers'], true); }))); };
$t21_table = '<!-- wp:table -->' . "\n<figure class=\"wp-block-table\"><table><tbody><tr><td>" . whole('Castle', 'Burg', 'Castillo') . '</td><td>12 €</td></tr><tr><td>' . whole('Harbor', 'Hafen', 'Puerto') . "</td><td>15 €</td></tr><tr><td>Alhambra</td><td>30 €</td></tr></tbody></table></figure>\n<!-- /wp:table -->";
$t21_list = "<!-- wp:list -->\n<ul><li>" . whole('House wine', 'Hauswein', 'Vino') . ' 12 €</li><li>' . whole('Beer', 'Bier', 'Cerveza') . " 3 €</li><li>Cava 20 €</li></ul>\n<!-- /wp:list -->";
$t21_group = "<!-- wp:group -->\n<div class=\"wp-block-group\">" . p(whole('Our tours', 'Unsere Touren', 'Visitas')) . "\n\n" . p(whole('Price', 'Preis', 'Precio') . ': 12 €') . "\n\n" . p('Tel. 952 123 456') . "</div>\n<!-- /wp:group -->";
check('A table row deleted for all languages: the others keep their words', array('Burg 12 € Alhambra 30 €', 1), $t21($t21_table, '~<tr><td>Harbor.*?</tr>~', ''));
check('A paragraph in a group deleted for all languages: the others keep their words', array('Unsere Touren Tel. 952 123 456', 1), $t21($t21_group, '~<!-- wp:paragraph -->\s*<p>Price: 12 €</p>\s*<!-- /wp:paragraph -->\s*~', ''));
check('An item added that begins with a translated word, and another one changed: each keeps its words', array('Hauswein 12 € Bier 3 € Cava sold out Beer 0,0 4 €', 1), $t21($t21_list, '~Cava 20 €</li>~', 'Cava sold out</li><li>Beer 0,0 4 €</li>'));
check('A word that is part of a new one is not put into it', false, strpos($t21($t21_list, '~House wine (.*)Cava 20 €~', 'House wines $1Cava sold out')[0], 'Hausweins'));
check('A translated word that also stands inside a name: only the word itself', array('Porto: 9:00 bis 12:00 h', 1), $t21(p('Porto 9:00 ' . whole('to', 'bis', 'a') . ' 12:00'), '~Porto 9:00 to 12:00~', 'Porto: 9:00 to 12:00 h'));
check('Two items exchanged and one changed: not offered for all, nothing is lost', array('Hauswein 12 € Bier 3 € Cava 20 €', 0), $t21($t21_list, '~<li>House wine 12 €</li><li>Beer 3 €</li><li>Cava 20 €~', '<li>Beer 3 €</li><li>House wine 12 €</li><li>Cava sold out'));
check('A new line above a changed one, for all: each keeps its words', array("Neu Führung: free", 1), $t21(whole('Tour', 'Führung', 'Visita') . ': 12 €', '~Tour: 12 €~', "Neu\n\nTour: free"));
check('The end of a longer word is not the translated word', false, strpos($t21("<!-- wp:list -->\n<ul><li>" . whole('art', 'Kunst', 'arte') . ' 5 €</li><li>' . whole('Beer', 'Bier', 'Cerveza') . " 3 €</li><li>Cava 20 €</li></ul>\n<!-- /wp:list -->", '~art (.*)Cava 20 €~', 'cart $1Cava sold out')[0], 'cKunst'));
$t21_is = $t21(str_replace('<ul>', '<ul><li>Gin 8 €</li>', str_replace('</ul>', '<li>Port 6 €</li></ul>', $t21_list)), '~<li>House wine 12 €</li><li>Beer 3 €</li>~', '<li>Beer 3 €</li><li>House red wine 12 €</li>');
check('An item moved and changed: its translation is not replaced', true, false !== strpos($t21_is[0], 'Hauswein'));
$t21_hotel = p(whole('Our hotel lies five minutes from the beach.', 'Unser Hotel liegt fünf Minuten vom Strand.', 'Nuestro hotel está a cinco minutos.'));
$t21_early = p(whole('Breakfast is served until eleven.', 'Frühstück gibt es bis elf.', 'El desayuno se sirve hasta las once.'));
$t21_tel = p('Tel. 952 123 456');
$t21_is = $t21("$t21_hotel\n\n$t21_early\n\n$t21_tel", '~(.*?)(five)(.*?)(\s*<!-- wp:paragraph -->\s*<p>Tel.*?<!-- /wp:paragraph -->)~s', '$4' . "\n\n" . '$1ten$3');
check('A common line moved and a word changed next to it: no translation is replaced', array(true, true), array(false !== strpos($t21_is[0], 'Unser Hotel liegt fünf Minuten vom Strand.'), false !== strpos($t21_is[0], 'Frühstück gibt es bis elf.')));
$t21_img = '<img src="http://x.test/b.jpg" alt="" width="300" />';
$t21_was = whole('Our hotel lies five minutes from the beach.', 'Unser Hotel liegt fünf Minuten vom Strand.', 'Nuestro hotel está a cinco minutos.') . "\n\n$t21_img\n\n" . whole('Breakfast is served until eleven.', 'Frühstück gibt es bis elf.', 'El desayuno se sirve hasta las once.');
check('A paragraph moved above a picture, for all languages: its translations come with it', array('Unser Hotel liegt fünf Minuten vom Strand. Frühstück gibt es bis elf.', 1), $t21($t21_was, '~(<img[^>]*>)\n\n(Breakfast is served until eleven\.)~', "$2\n\n$1"));
// Each language with a copy of the common line: "all" would only change the one on top.
$t21_full = function($hotel) use ($t21_tel) { return p($hotel) . "\n\n" . $t21_tel; };
$t21_copy = '[:en]' . $t21_full('Our hotel lies near the beach.') . '[:de]' . $t21_full('Unser Hotel liegt am Strand.') . '[:es]' . $t21_full('Nuestro hotel está en la playa.') . '[:]';
$merged = $t18_trip(row($t21_copy), function($readable) { return preg_replace('~\s*<!-- wp:paragraph -->\s*<p>Tel\. 952 123 456</p>\s*<!-- /wp:paragraph -->~', '', $readable, 1) . "\n\n" . p('Closed in winter.'); }, array());
check('A copy of the common line in every language, deleted on top: not offered for all', array(), array_values(array_filter($merged['questions'], function($question) { return 'shared' === $question['reason'] && in_array('all', $question['answers'], true); })));
// The only text of the main language deleted: its page shows what all have in common, not another language.
foreach (array('blocks' => array($t21_tel, $t21_hotel, '~<!-- wp:paragraph -->\s*<p>Our hotel.*?<!-- /wp:paragraph -->\s*~s'), 'classic' => array('Tel. 952 123 456', strip_tags(preg_replace('~<!-- /?wp.*?-->\s*~', '', $t21_hotel)), '~Our hotel[^\n]*\n*~')) as $name => $one) {
	$merged = $t18_trip(row("$one[0]\n\n$one[1]\n\n$one[0]"), function($readable) use ($one) { return preg_replace($one[2], '', $readable, 1); }, array('shared' => 'en'));
	$t21_en = wp_strip_all_tags(qtrad_use_language($merged['fields']['post_content'], 'en'));
	check("The only text of the main language deleted ($name): no other language in its place", array(false, 2, true), array(false !== strpos($t21_en, 'Hotel') || false !== strpos($t21_en, 'hotel'), substr_count($t21_en, 'Tel. 952'), false !== strpos(texts($merged)['de'], 'Unser Hotel')));
}
$t21_goal = "$t21_hotel\n\n$t21_tel";
check('"Bring it back" when the language is there with nothing of its text: refused', array(null, $t21_goal), array(qtrad_readable_bring_back('[:en]' . $t21_full('Our hotel') . '[:de]' . p('Tel. 952 123 456 NEU') . '[:es]' . $t21_full('Hotel') . '[:]', $t21_goal, array('de'), true), qtrad_readable_bring_back($t21_goal, $t21_goal, array('de'), true)));
$t21_new = "$t21_goal\n\n" . p('[:de]Im November haben wir montags geschlossen.[:]');
check('An answer that was written and then edited: not a second time', array(str_replace('haben wir', 'haben wir immer', $t21_new), null), array(qtrad_readable_later(str_replace('haben wir', 'haben wir immer', $t21_new), $t21_goal, $t21_new, true), qtrad_readable_later(str_replace('haben wir', 'haben wir immer', $t21_new), $t21_goal, $t21_new)));
$merged = $t18(p(whole("Children's menu", 'Kindermenü', 'Menú infantil') . " L'Alhambra 12 €"), "Children's menu L'Alhambra", 'Children’s menu L’Alhambra'); check('Other apostrophes: no question', array(), $merged['questions']);
$t18_h3 = function($text) { return "<!-- wp:heading {\"level\":3} -->\n<h3>$text</h3>\n<!-- /wp:heading -->"; };
$t18_offers = p(whole('Our offers', 'Unsere Angebote', 'Ofertas')) . "\n\n" . implode("\n\n", array_map(function($one) use ($t18_h3) { return $t18_h3(whole($one[0], $one[1], $one[2])) . "\n\n" . p('20 €') . "\n\n" . p(whole($one[3], $one[4], $one[5])); }, array(array('Small package', 'Kleines Paket', 'Paquete chico', 'For one', 'Für einen', 'Para uno'), array('Medium package', 'Mittleres Paket', 'Paquete medio', 'For two', 'Für zwei', 'Para dos'), array('Large package', 'Großes Paket', 'Paquete grande', 'For four', 'Für vier', 'Para cuatro'))));
$merged = $t18_trip(row($t18_offers), function($text) use ($t18_h3) { return str_replace(array('20 €', $t18_h3('Kleines Paket') . "\n\n", p('Für einen') . "\n\n"), array('25 €', '', ''), $text); });
check('An offer removed in German, all prices changed on top: its old price that is left is told', array(1, array('missed')), array(substr_count(texts($merged)['de'], '20 €'), array_column($merged['questions'], 'reason')));
$t18_move = $t18_trip(row(whole('Red house', 'Rotes Haus', 'Casa') . "\n\n[gallery ids=\"1,2\"]\n\n" . whole('Blue boat', 'Blaues Boot', 'Barco')), function($text) { return str_replace(array('Rotes Haus', 'Blaues Boot', '@@'), array('@@', 'Rotes Haus', 'Blaues Boot'), $text); }, array('order' => 'de'));
check('Two paragraphs exchanged in classic text: asked once, one answer is enough', array(1, true), array(count($t18_move['questions']), strpos(texts($t18_move)['de'], 'Blaues Boot') < strpos(texts($t18_move)['de'], 'Rotes Haus')));
$t17_b = whole('Breakfast at eight', 'Frühstück um acht', 'Desayuno a las ocho'); $t17_d = whole('Dogs in the garden', 'Hunde im Garten', 'Perros en el jardín');
$merged = trip(row($t13_top_text . p('Tel. 952 123 456') . "\n\n" . p($t17_b) . "\n\n" . p($t17_d)), $t14_both(function($text) { return $text; }, function($text) { return str_replace(p('Frühstück um acht') . "\n\n" . p('Hunde im Garten'), p('Hunde im Garten') . "\n\n" . p('Frühstück um acht'), $text); }));
check('Two paragraphs exchanged below one for all languages: they stay below it', array('Hallo Tel. 952 123 456 Hunde im Garten Frühstück um acht', array()), $t14_text($merged));
$merged = trip(row($t13_top_text . p($t17_b) . "\n\n" . p('Tel. 952 123 456') . "\n\n" . p($t17_d)), $t14_both(function($text) { return $text; }, function($text) { return str_replace(p('Frühstück um acht') . "\n\n" . p('Hunde im Garten'), p('Hunde im Garten') . "\n\n" . p('Frühstück um acht'), $text); }));
check('Two paragraphs exchanged over one for all languages: still asked', array('order'), array_column($merged['questions'], 'reason'));
// Seventeenth round: a language with nothing but what is common to all.
$t17_p = function (...$texts) { return implode("\n\n", array_map(function ($text) { return "<!-- wp:paragraph -->\n<p>$text</p>\n<!-- /wp:paragraph -->"; }, $texts)); };
$t17_see = function ($text) { $seen = array(); foreach (array('en', 'de', 'es') as $lang) $seen[$lang] = null === $text ? null : trim(preg_replace('~\s+~', ' ', wp_strip_all_tags(preg_replace('~<!-- /?wp:.*?-->~s', ' ', qtrad_readable_text(qtrad_language_blocks($text), $lang)['text'])))); return $seen; };
check('An answer in one language, after an edit, leaves the others what is common to all', array('en' => 'Oak X1 table Copy Pickup', 'de' => 'Pickup', 'es' => 'Pickup'), $t17_see(qtrad_readable_later('[:en]' . $t17_p('Oak X1 table') . "[:]\n\n" . $t17_p('Pickup'), '[:en]' . $t17_p('Oak table') . "[:]\n\n" . $t17_p('Pickup'), '[:en]' . $t17_p('Oak table', 'Copy') . "[:]\n\n" . $t17_p('Pickup'))));
check('A language that goes, and the others keep what is common to all', array('en' => 'Oak X1 table Copy Parking', 'de' => 'Eiche Parking', 'es' => 'Parking'), $t17_see(qtrad_readable_later('[:en]' . $t17_p('Oak X1 table', 'Parking') . '[:de]' . $t17_p('Eiche', 'Parking') . '[:es]' . $t17_p('Oak table', 'Parking') . '[:]', '[:en]' . $t17_p('Oak table', 'Parking') . '[:de]' . $t17_p('Eiche', 'Parking') . '[:es]' . $t17_p('Oak table', 'Parking') . '[:]', '[:en]' . $t17_p('Oak table', 'Copy') . '[:de]' . $t17_p('Eiche') . "[:]\n\n" . $t17_p('Parking'))));
$t17_langs = array_keys(qtrad_readable_was('[:en]' . $t17_p('Oak table') . '[:]', '[:en]' . $t17_p('Oak table') . "[:]\n\n" . $t17_p('Pickup'))); sort($t17_langs);
check('An answer for all is noted for a language without a text of its own', array(), array_diff(array('de', 'en', 'es'), $t17_langs));
check('Giving one language another text changes no other', array('en' => 'New Common', 'de' => 'Common', 'es' => 'Common'), $t17_see(qtrad_readable_give('[:en]' . $t17_p('Old') . "[:]\n\n" . $t17_p('Common'), array('en' => $t17_p('New', 'Common')))));
$t15_kept = array('field' => 'post_content', 'restored' => '[:en]One[:de]Eins[:]', 'questions' => qtrad_readable_json(array(array('reason' => 'changed', 'field' => 'post_content', 'answer' => 'discard', 'bare' => true))));
check('A decision to go on without languages counts only where there were some', array(true, false), array(qtrad_readable_is_kept($t15_kept), qtrad_readable_is_kept(array('questions' => str_replace('"bare":true', '"bare":false', $t15_kept['questions'])) + $t15_kept)));
set($ids[0], array('post_type' => 'post'));
// The twelfth review.
foreach (array('a paragraph more' => array('Fin', 'Fin', "\n\n" . p('Noch einer')), 'a word more' => array('Vier', 'Vier neu', '')) as $label => $more) {
    $reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_content' => $prices)); $forward(); set($ids[0], array('post_content' => str_replace('Alpha bravo charlie', 'Neuer erster Satz', get($ids[0])) . "\n\n" . p('Neu eins'))); $back(); $old_text = get($ids[0]);
    qtrad_readable_answer($ids[0], $key('loose'), 'de'); $there = strpos($german(), 'Neu eins') !== false; $old_text = str_replace($more[0], $more[1], $old_text); set($ids[0], array('post_content' => $old_text . ($more[2] ? '[:de]' . $more[2] . '[:]' : ''))); $back();
    check("A short answer is lost and the old text comes back with $label: asked", array(true, true), array($there, $changed() !== ''));
}
$titles = array('post_title' => '[:en]Title[:de]Titel[:es]Título[:]', 'post_excerpt' => '[:en]Short[:de]Kurz[:es]Corto[:]');
$reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_content' => $prices) + $titles); $forward(); set($ids[0], array('post_content' => preg_replace('~\s*<!-- wp:details \{"className":"qtrad-translation qtrad-lang-es"\} -->.*?<!-- /wp:details -->~s', '', str_replace('Alpha bravo charlie', 'Neuer erster Satz', get($ids[0]))))); $back();
$old_text = array('post_title' => get($ids[0], 'post_title'), 'post_excerpt' => get($ids[0], 'post_excerpt')); qtrad_readable_answer($ids[0], $key('removed'), 'remove'); $without = get($ids[0], 'post_title'); set($ids[0], $old_text); $back(); $asked = array(); foreach (qtrad_readable_questions($ids[0]) as $one) if ($one['reason'] === 'changed') $asked[] = $one['field'];
sort($asked); check('An answer about the content changed title and excerpt, and their old texts come back: asked for both', array(false, array('post_excerpt', 'post_title')), array(strpos($without, 'Título'), $asked));
foreach (qtrad_readable_questions($ids[0]) as $one) if ($one['reason'] === 'changed') qtrad_readable_answer($ids[0], $one['key'], 'restored'); check('Brought back in the title too', $without, get($ids[0], 'post_title'));
$one = p('Open from Monday') . p('Two') . p('Parking behind'); $two = p('Two') . p('Open from Monday') . p('Parking behind'); $was = qtrad_readable_was("[:en]{$one}[:de]x[:]", "[:en]{$two}[:de]x[:]");
check('An answer that only moved something is recognized by the order of the words, also with an edit', array(array('en'), true, true, false), array(array_keys($was), qtrad_readable_is_before($was['en'], $one), qtrad_readable_is_before($was['en'], $one . p('more')), qtrad_readable_is_before($was['en'], $two . p('more'))));
$was = qtrad_readable_was('[:en]' . p('One two') . '[:de]x[:]', '[:en]' . p('One <strong>two</strong>') . '[:de]x[:]'); check('An answer that only changed tags is recognized by them', array(true, false), array(qtrad_readable_is_before($was['en'], p('One two three')), qtrad_readable_is_before($was['en'], p('One <strong>two</strong> three'))));
check('A space beside an inserted word is still there for the next edit', 'Neu Mitte vom X1 hier Ende neu', qtrad_readable_edits_apart('Neu Mitte vom hier Ende', 'Neu Mitte vom X1 hier Ende', 'Neu Mitte vom hier Ende neu'));
check('But not without a word between', null, qtrad_readable_edits_apart('Neu Mitte vom hier', 'Neu Mitte vom X1 hier', 'Neu Mitte vom dort'));
// Somebody's own accordion among the translations, and no copies.
$reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); $details = "<!-- wp:details -->\n<details class=\"wp-block-details\"><summary>Question nine</summary>" . p('Answer nine') . "</details>\n<!-- /wp:details -->"; set($ids[0], array('post_content' => str_replace('<!-- wp:details {"className":"qtrad-translation qtrad-lang-es', "$details\n\n<!-- wp:details {\"className\":\"qtrad-translation qtrad-lang-es", get($ids[0])))); qtrad_readable_rebuild_post($ids[0]);
check('Made from its accordions, one of them somebody\'s own: shown with what one clicks on', true, strpos(json_encode(qtrad_readable_questions($ids[0])) . get($ids[0]), 'Question nine') !== false); $reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); $forward();
$reset(); qtrad_readable_undo_post($ids[0]); $links = str_repeat('%', 300000); set($ids[0], array('post_content' => str_replace('Zwei', $links, $three['post_content']))); $report = array(qtrad_readable_save($ids[0] - 1, 1)['saved'], qtrad_readable_write($ids[0] - 1, 1)['written']); $back();
check('A text with very many percent signs', array(array(1, 1), str_replace('Zwei', $links, $three['post_content'])), array($report, get($ids[0])));
$reset(); $report = qtrad_readable_restore(0, '2'); check('A limit given as text', $ids[1], $report['next']); $back();
// Preview and save look at the size first.
$reset(); qtrad_readable_undo_post($ids[0]); $memory = ini_get('memory_limit'); add_filter('admin_memory_limit', $small = function() { return '1M'; }); set($ids[0], array('post_content' => '[:en]One[:de]' . str_repeat('<b>x</b>', 250000) . '[:]')); ini_set('memory_limit', '256M');
$report = array(qtrad_readable_preview($ids[0] - 1, 1)['skipped'], qtrad_readable_save($ids[0] - 1, 1)['skipped']); remove_filter('admin_memory_limit', $small); ini_set('memory_limit', $memory);
check('Too many tags for the memory: listed before it is parsed', array_fill(0, 2, array(array($ids[0], '', 'large'))), $report);

// An old posts table that is not in UTF-8.
$table = $wpdb->posts; $latin = $wpdb->prefix . 'latin_posts'; $wpdb->query("DROP TABLE IF EXISTS $latin"); $wpdb->query("CREATE TABLE $latin LIKE $table"); $wpdb->query("ALTER TABLE $latin CONVERT TO CHARACTER SET latin1"); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals");
$wpdb->posts = $latin; $umlauts = str_replace('Zwei', 'Größe', $three['post_content']); $greek = '[:en]One[:de]Eins[:]';
foreach (array($umlauts, $greek) as $i => $text) $wpdb->insert($latin, array('ID' => $first + 900 + $i, 'post_content' => $text) + $original[0]);
$report = qtrad_readable_save($first + 899, 1); qtrad_readable_write($first + 899, 1); $written = get($first + 900); set($first + 900, array('post_content' => str_replace('Größe', 'Höhe', $written))); $state = qtrad_readable_restore_post($first + 900);
check('A posts table in latin1', array(1, true, 'done', str_replace('Größe', 'Höhe', $umlauts)), array($report['saved'], strpos($written, 'qtrad-lang-de') !== false, $state['state'], get($first + 900)));
$report = qtrad_readable_save($first + 900, 1, 'Άλλες γλώσσες');
check('  which cannot hold the heading: not converted', array(array($first + 901, '', 'charset')), $report['skipped']);
$wpdb->posts = $table; $wpdb->query("DROP TABLE $latin");

// Two runs at the same post: whatever the other one does between two statements, no text may be lost.
$words = array('One', 'Two', 'Eins', 'Zwei', 'Uno', 'Dos', 'Title', 'Titel', 'Título', 'Kurz', 'Corto');
$one = $ids[0]; $question = function() use ($one) { foreach (qtrad_readable_questions($one) as $q) if ('' === $q['answer']) return $q['key']; return ''; };
$actions = array(
    'save' => function() use ($one) { qtrad_readable_save($one - 1, 1); }, 'write' => function() use ($one) { qtrad_readable_write($one - 1, 1); }, 'undo' => function() use ($one) { qtrad_readable_undo($one - 1, 1); },
    'restore' => function() use ($one) { qtrad_readable_restore_post($one); }, 'delete' => function() { qtrad_originals_delete(); }, 'rebuild' => function() use ($one) { qtrad_readable_rebuild_post($one); },
    'answer' => function() use ($one, $question) { qtrad_readable_answer($one, $question(), 'de'); },
    'edit' => function() use ($one) { static $n = 0; $text = get($one); set($one, array('post_content' => false === strpos($text, '[:') ? "$text\n\n" . p('Edit' . ++$n) : str_replace('One', 'One Edit' . ++$n, $text))); $GLOBALS['edits'][] = "Edit$n"; },
);
$starts = array('original' => array(), 'saved' => array('save'), 'written' => array('save', 'write'), 'edited' => array('save', 'write', 'edit'), 'asked' => array('save', 'write', 'edit', 'restore'), 'copies lost' => array('save', 'write', 'edit', 'lose'));
$others = array(array('save'), array('write'), array('save', 'write'), array('save', 'write', 'edit'), array('write', 'edit'), array('undo'), array('undo', 'edit'), array('restore'), array('restore', 'edit'), array('restore', 'answer'), array('delete'), array('edit'), array('answer'), array('rebuild'), array('restore', 'save', 'write', 'edit'));
$every = (int) (getenv('QTRAD_EVERY') ?: 12); $part = (int) getenv('QTRAD_PART'); $number = $met = 0; $lost = array();
$actions['lose'] = function() use ($wpdb) { $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); };
foreach ($starts as $start => $steps) foreach (array('save', 'write', 'undo', 'restore', 'delete', 'answer', 'rebuild') as $action) foreach ($others as $other) for ($at = 1; $at < 40; $at++) {
    $reached = false;
    foreach (array(false, true) as $edit) {
        // Every combination counts, but only some are run each time.
        if (++$number % $every !== $part % $every) { $reached = $reached || $at < 16; continue; }
        $GLOBALS['edits'] = array(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); $wpdb->update($wpdb->posts, array_intersect_key($original[0], array('post_title' => 1, 'post_content' => 1, 'post_excerpt' => 1)), array('ID' => $one));
        foreach ($steps as $step) $actions[$step]();
        $count = 0; $inside = false;
        $filter = function($query) use (&$count, &$inside, $at, $other, $edit, $actions) {
            if ($inside || (strpos($query, 'qtrad_originals') === false && strpos($query, 'posts') === false) || ++$count !== $at) return $query;
            $inside = true; foreach ($other as $step) $actions[$step](); if ($edit) $actions['edit'](); $inside = false;
            return $query;
        };
        add_filter('query', $filter); $actions[$action](); remove_filter('query', $filter);
        $reached = $count >= $at; $met += $reached;
        for ($round = 0; $round < 2; $round++) {
            $all = implode(' ', array_intersect_key(qtrad_readable_stored_post($one), array('post_title' => 1, 'post_content' => 1, 'post_excerpt' => 1))) . ' ' . implode(' ', $wpdb->get_col("SELECT CONCAT(original, ' ', edited, ' ', questions) FROM {$wpdb->prefix}qtrad_originals"));
            foreach (array_merge('copies lost' === $start ? array_diff($words, array('Kurz', 'Corto')) : $words, $GLOBALS['edits']) as $word) if (strpos($all, $word) === false) { $lost[] = "$start: $action, at $at " . implode('+', $other) . ($edit ? '+edit' : '') . ", round $round: $word"; break 2; }
            // And what the next run makes of it.
            qtrad_readable_restore_post($one); qtrad_readable_rebuild_post($one);
        }
    }
    if (!$reached) break;
}
check('Two runs at the same post: nothing is lost', array(true, array()), array($met > 100, array_slice($lost, 0, 12)));
if (getenv('QTRAD_EVERY')) fwrite(STDERR, "$met combinations, " . count($lost) . " with a loss\n");

// The seventeenth review: saved the way qTrad's own editor does, with the common text in each language.
$t17_edit = function($lang, $edit) use ($ids) { $text = get($ids[0]); $all = qtrad_split($text, null, false); $is = isset($all[$lang]) ? $all[$lang] : ''; set($ids[0], array('post_content' => qtrad_merge_edits($text, array($lang => array('from' => $is, 'sent' => array(), 'to' => $edit($is))), 'content', false)['value'])); };
$t17_start = function($text, $readable) use ($reset, $ids, $wpdb, $forward, $back) { $reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_content' => $text)); $forward(); set($ids[0], array('post_content' => $readable(get($ids[0])))); $back(); };
$t17_word = function($from, $to) { return function($text) use ($from, $to) { return str_replace($from, $to, $text); }; };
$t17_has = function($word) use ($ids) { $has = array(); foreach (array('en', 'de', 'es') as $lang) { $all = qtrad_split(get($ids[0]), null, false); $has[$lang] = substr_count($all[$lang], $word); } return $has; };
$t17_langs = function() use ($ids) { $langs = array_keys(array_filter(qtrad_readable_languages(get($ids[0])))); sort($langs); return $langs; };
$t17_two = '[:en]' . p('Morning walk') . '[:de]' . p('Morgens am Fluss') . "[:]\n\n" . p('Common middle') . "\n\n" . p('Opening hours') . "\n\n[:en]" . p('Good bye') . '[:de]' . p('Auf Wiedersehen') . '[:]';
$t17_three = whole(p('Morning walk'), p('Morgens am Fluss'), p('Paseo junto')) . "\n\n" . p('Common middle') . "\n\n" . whole(p('Good bye'), p('Auf Wiedersehen'), p('Hasta luego'));
$t17_new = $t17_word('Opening hours', 'Closed today');

$t17_start($t17_two, $t17_new); $t17_edit('en', $t17_word('Morning', 'Early morning')); $t17_edit('de', $t17_word('Morgens', 'Früh morgens')); $answer = qtrad_readable_answer($ids[0], $key('shared'), 'all');
check('In two of three languages, both edited, then "all": in each language, the edits stay', array('done', array('en' => 1, 'de' => 1, 'es' => 1), array('en' => 0, 'de' => 0, 'es' => 0), 1, 1), array($answer, $t17_has('Closed today'), $t17_has('Opening hours'), $t17_has('Early morning')['en'], $t17_has('Früh morgens')['de']));
$t17_start($t17_two, $t17_new); $t17_edit('es', function($text) { return p('Paseo nuevo') . "\n\n" . trim($text); }); $answer = qtrad_readable_answer($ids[0], $key('shared'), 'all');
check('A first Spanish text since the copy, then "all": in Spanish too', array('done', array('en' => 1, 'de' => 1, 'es' => 1), 1), array($answer, $t17_has('Closed today'), $t17_has('Paseo nuevo')['es']));
$t17_start($t17_two, $t17_new); $t17_edit('en', $t17_word('Morning', 'Early morning')); $t17_edit('de', $t17_word('Morgens', 'Früh morgens')); $answer = qtrad_readable_answer($ids[0], $key('shared'), 'en');
check('The same, for one language: only there', array('done', 1, 0, 1), array($answer, $t17_has('Closed today')['en'], $t17_has('Closed today')['de'], $t17_has('Opening hours')['de']));

$t17_start($t17_three, $spanish); $t17_edit('en', $t17_word('Morning', 'Early morning')); $answer = qtrad_readable_answer($ids[0], $key('removed'), 'remove');
check('A word edited in English, then Spanish is removed: no Spanish version with only the common text', array('done', array('de', 'en'), 1), array($answer, $t17_langs(), $t17_has('Early morning')['en']));
$t17_start($t17_three, $spanish); $t17_edit('es', function($text) { return ''; }); $t17_edit('de', $t17_word('Morgens', 'Früh morgens')); $t17_was = get($ids[0]); $answer = qtrad_readable_answer($ids[0], $key('removed'), 'discard');
check('A removed accordion can also be left as the post is now: it ends, nothing changes', array('done', true, 0), array($answer, $t17_was === get($ids[0]), count(qtrad_originals_rows('post', $ids[0]))));

$t17_start($t17_three, function($text) { return "$text\n\n" . p('First loose') . "\n\n" . p('Second loose') . "\n\n"; }); $t17_was = get($ids[0]); $t17_loose = array_values(qtrad_readable_questions($ids[0]));
check('Two paragraphs below the accordions: asked', true, count($t17_loose) > 0);
$answer = array(qtrad_readable_answer($ids[0], $t17_loose[0]['key'], 'en')); $t17_edit('de', $t17_word('Morgens', 'Früh morgens')); $back(); $t17_now = get($ids[0]);
foreach (qtrad_readable_questions($ids[0]) as $one) if ('changed' === $one['reason'] && '' === $one['answer']) qtrad_readable_answer($ids[0], $one['key'], 'restored');
check('Edited after an answer: "restored" never takes the edit away', array(1, true), array($t17_has('Früh morgens')['de'], $t17_now === get($ids[0])));
$reset(); $wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); set($ids[0], array('post_content' => $t17_three, 'post_excerpt' => whole('Short', 'Kurz', 'Corto'))); $forward(); set($ids[0], array('post_content' => get($ids[0]) . "\n\n" . p('Loose words'))); $back(); set($ids[0], array('post_excerpt' => '')); $t17_edit('de', $t17_word('Morgens', 'Früh morgens')); qtrad_readable_answer($ids[0], $key('loose'), 'en'); $t17_asked = array(); foreach (qtrad_readable_questions($ids[0]) as $one) if ('changed' === $one['reason']) $t17_asked[] = $one['field'];
check('The short text emptied, the content only edited, then an answer: asked about the short text alone', array(array('post_excerpt'), 1), array($t17_asked, $t17_has('Früh morgens')['de']));
$t17_given = qtrad_readable_give("[:en]" . p('A') . '[:de]' . p('B') . "[:]\n\n" . p('Common one') . "\n\n" . p('Common two') . "\n\n[:en]" . p('C') . '[:de]' . p('D') . '[:]', array('en' => p('A new') . "\n\n" . p('Common one') . "\n\n" . p('Common two') . "\n\n" . p('C')));
check('Another text for one language: what is common to all stays in one piece', array(1, 1, true), array(substr_count((string) $t17_given, 'Common one'), substr_count((string) $t17_given, 'Common two'), strpos((string) $t17_given, 'A new') !== false));
$t17_start($t17_three, function($text) use ($spanish) { return $spanish($text) . "\n\n" . p('Loose words'); }); $t17_edit('de', $t17_word('Common', 'Very common')); $answer = array(qtrad_readable_answer($ids[0], $key('loose'), 'all'), qtrad_readable_answer($ids[0], $key('removed'), 'remove')); $back();
check('An answer for all, then a language is removed: nothing is missing in it', array(array('review', 'done'), array('de', 'en'), array(1, 1)), array($answer, $t17_langs(), array($t17_has('Loose words')['en'], $t17_has('Loose words')['de'])));
// The eighteenth review.
$t18_german = function($text) { return preg_replace('~\s*<!-- wp:details \{"className":"qtrad-translation qtrad-lang-de"\} -->.*?<!-- /wp:details -->~s', '', $text); };
foreach (array(array('shared' => 'en', 'removed' => 'remove'), array('removed' => 'remove', 'shared' => 'en')) as $t18_order) { $t17_start($t17_three, function($text) use ($t18_german) { return str_replace('Common middle', 'Closed today', $t18_german($text)); }); $answer = array(); foreach ($t18_order as $reason => $one) $answer[] = qtrad_readable_answer($ids[0], $key($reason), $one);
    check('A common paragraph only for English, and German is removed, ' . key($t18_order) . ' first: nothing of German is left', array(array('review', 'done'), array('en', 'es'), 1), array($answer, $t17_langs(), $t17_has('Common middle')['es'])); }
$t17_start($t17_three, $t18_german); $t17_edit('de', $t17_word('Common', 'Very common')); $answer = qtrad_readable_answer($ids[0], $key('removed'), 'remove');
check('German is to be removed, but a common paragraph was edited in it since: not done, everything stays', array('edited', 1, 1), array($answer, $t17_has('Very common')['de'], $t17_has('Morgens am Fluss')['de']));
$t17_start('[:en]' . p('Morning walk') . "[:]\n\n" . p('Common middle') . "\n\n" . p('Opening hours'), $t17_word('Common middle', 'Closed today')); $t17_edit('es', function($text) { return rtrim($text) . "\n\n" . p('Hasta luego'); }); $answer = qtrad_readable_answer($ids[0], $key('shared'), 'en');
check('Only for English, and Spanish was begun since: Spanish keeps what it showed', array('done', 1, 1, 1), array($answer, $t17_has('Closed today')['en'], $t17_has('Common middle')['es'], $t17_has('Hasta luego')['es']));
$t17_start($t17_two, $t17_new); $t17_edit('es', function($text) { return p('Paseo') . "\n\n" . p('Common middle') . "\n\n" . p('Opening hours') . "\n\n" . p('Hasta luego'); }); $answer = qtrad_readable_answer($ids[0], $key('shared'), 'all');
check('Spanish was translated completely since, then "all": in each language, in its place', array('done', array('en' => 1, 'de' => 1, 'es' => 1), true), array($answer, $t17_has('Closed today'), strpos(get($ids[0]), 'Hasta luego') > strpos(get($ids[0]), 'Paseo')));
// The nineteenth review.
$t19_es = function($text) { return p('Paseo junto X1') . "\n\n" . p('Hasta luego X2'); };
$t17_start($t17_two, function($text) { return preg_replace('~<!-- wp:details~', p('Pickup') . "\n\n$0", $text, 1) . "\n\n" . p('Parking'); });
$t19_open = array_column(array_filter(qtrad_readable_questions($ids[0]), function($question) { return 'loose' === $question['reason']; }), 'key');
if (count($t19_open) > 1) { qtrad_readable_answer($ids[0], $t19_open[0], 'all'); }
$t17_edit('es', $t19_es); $back(); $t19_key = function($reason) use ($ids) { return implode(' ', array_column(array_filter(qtrad_readable_questions($ids[0]), function($question) use ($reason) { return $reason === $question['reason'] && '' === $question['answer']; }), 'key')); }; $answer = qtrad_readable_answer($ids[0], $t19_key('changed'), 'restored');
check('A translation begun after an answer has lost it, "restored": the language has what the question shows, and it is not asked again', array('review', '', 1, 1), array($answer, $t19_key('changed'), $t17_has('Common middle')['es'], $t17_has('Parking')['es'] + $t17_has('Pickup')['es']));
$t17_start($t17_three, function($text) use ($t18_german) { return str_replace('Common middle', 'Closed today', $t18_german($text)); });
$t19_old = get($ids[0]); qtrad_readable_answer($ids[0], $key('removed'), 'remove'); set($ids[0], array('post_content' => $t19_old)); $back(); qtrad_readable_answer($ids[0], $t19_key('changed'), 'discard');
$answer = qtrad_readable_answer($ids[0], $key('shared'), 'en');
check('A removed language is put back and stays, then an answer only for English: it keeps the common paragraph', array('done', array('en' => 0, 'de' => 1, 'es' => 1), array('en' => 1, 'de' => 0, 'es' => 0)), array($answer, $t17_has('Common middle'), $t17_has('Closed today')));
$t19_was = $t17_three; $t19_new = $t17_three . "\n\n" . p('Parking behind the house');
$t19_now = qtrad_merge_edits($t19_new, array('en' => array('from' => qtrad_split($t19_new, null, false)['en'], 'sent' => array(), 'to' => str_replace('Morning', 'Early', qtrad_split($t19_new, null, false)['en']))), 'content', false)['value'];
check('An answer was written, the run stopped, and the text was saved in the editor: not a second time', $t19_now, qtrad_readable_later($t19_now, $t19_was, $t19_new, true));
// The twentieth review.
$t17_start($t17_three . "\n\n" . p('Tel. 555 1234'), function($text) { return str_replace(p('Tel. 555 1234') . "\n\n", '', $text) . "\n\n" . p('Closed on Mondays'); });
$answer = $t19_key('shared') ? qtrad_readable_answer($ids[0], $t19_key('shared'), 'all') : ''; $t20_loose = qtrad_readable_answer($ids[0], $t19_key('loose'), 'all');
check('A common paragraph deleted and another typed at the end, both for all languages: every translation is still there', array('review', 'done', array('en' => 0, 'de' => 0, 'es' => 0), array('en' => 1, 'de' => 1, 'es' => 1), 1, 1), array($answer, $t20_loose, $t17_has('Tel. 555'), $t17_has('Closed on Mondays'), $t17_has('Morgens am Fluss')['de'], $t17_has('Hasta luego')['es']));
$merged = $t18_trip(row(p($t19_line)), function($text) { return preg_replace('~, tax included~', ' (tax included)', $text, 1); }, array('shared' => 'all')); check('Brackets around translated words for all languages: each keeps its own words', true, strpos(texts($merged)['de'], '12 € pro Person (inkl. MwSt.)') !== false);
$t20_edit = function($text, $lang, $from, $to) { $is = qtrad_split($text, null, false)[$lang]; return qtrad_merge_edits($text, array($lang => array('from' => $is, 'sent' => array(), 'to' => str_replace($from, $to, $is))), 'content', false)['value']; };
foreach (array('translated' => array(p('Parking behind the house'), p('Parkplatz hinter dem Haus')), 'taken out' => array(p('Parking behind the house'), '')) as $name => $one) {
	$t20_now = $t20_edit($t19_new, 'de', $one[0], $one[1]);
	check("An answer was written, the run stopped, and its paragraph was $name in German: not a second time", $t20_now, qtrad_readable_later($t20_now, $t19_was, $t19_new, true));
}
$t20_less = qtrad_readable_without_language($t17_three, 'de');
check('A language to be removed, the run stopped before that, and English was edited: it goes completely', array(false, true), array(isset(array_filter(qtrad_readable_languages((string) qtrad_readable_later($t20_edit($t17_three, 'en', 'Morning', 'Early'), $t17_three, $t20_less, true)))['de']), strpos((string) qtrad_readable_later($t20_edit($t17_three, 'en', 'Morning', 'Early'), $t17_three, $t20_less, true), 'Early walk') !== false));
check('A removed language is back with an old text: "restored" takes it out completely, edits of the others stay', '[:en]A edited' . "\n\nCommon" . '[:es]C' . "\n\nCommon" . '[:]', qtrad_readable_answers_back("[:en]A edited\n\nCommon[:de]B\n\nCommon[:es]C\n\nCommon[:]", "[:en]A[:es]C[:]\n\nCommon", array('de'), true, array('de')));
check('Nothing is missing any more: "restored" keeps the text as it is', '[:en]A edited[:de]B[:]', qtrad_readable_answers_back('[:en]A edited[:de]B[:]', '[:en]A new[:de]B[:]', array(), true));

// The twenty-second review: what "all languages" may take away, edits in the accordions beside it, and the classic visual tab.
$t22 = function($text, $from, $to, $lang = 'de', $choose = array('shared' => 'all')) use ($t18_trip) { $merged = $t18_trip(row($text), function($readable) use ($from, $to) { foreach ((array) $from as $i => $one) { $readable = preg_replace($one, ((array) $to)[$i], $readable, 1); } return $readable; }, $choose); return array(trim(preg_replace('~\s+~', ' ', wp_strip_all_tags(str_replace('<', ' <', preg_replace('~<!--.*?-->~s', '', isset(texts($merged)[$lang]) ? texts($merged)[$lang] : $merged['fields']['post_content']))))), count(array_filter($merged['questions'], function($question) { return in_array('all', $question['answers'], true); }))); };
$t22_title = function($title, $new) { $rows = array('post_title' => array('original' => $title) + copies(row('x', $title))['post_title']); $now = array('post_title' => $new); $merged = qtrad_readable_merge($rows, $now); $choose = array(); foreach ($merged['questions'] as $question) { $choose[$question['key']] = in_array('all', $question['answers'], true) ? 'all' : $question['answers'][0]; } $value = qtrad_readable_merge($rows, $now, $choose)['fields']['post_title']; return array_map(function($lang) use ($value) { return qtrad_use_language($value, $lang); }, array('en' => 'en', 'de' => 'de', 'es' => 'es')); };
check('A title of which only common words are left: every language shows them', array('en' => '2026', 'de' => '2026', 'es' => '2026'), $t22_title('[:en]Our rooms[:de]Zimmer[:es]Cuartos[:] 2026', '2026'));
check('A title written anew for all languages', array('en' => 'Rooms 2026', 'de' => 'Rooms 2026', 'es' => 'Rooms 2026'), $t22_title('[:en]Our rooms[:de]Zimmer[:es]Cuartos[:] 2025', 'Rooms 2026'));
check('One word of a line deleted for all: the translations are not replaced', array('Täglich offen – 12 €', 1), $t22(p(whole('Open daily', 'Täglich offen', 'Abierto') . ' – ' . whole('in summer', 'im Sommer', 'en verano') . ' – 12 €'), '~ – in summer~', ''));
check('The first row of a table deleted for all', array('Hafen 15 € Alhambra 30 €', 1), $t22($t21_table, '~<tr><td>Castle.*?</tr>~', ''));
check('Two rows of a table deleted for all, and a price changed', array('Alhambra 35 €', 1), $t22($t21_table, array('~<tr><td>Castle.*?</tr><tr><td>Harbor.*?</tr>~', '~30 €~'), array('', '35 €')));
check('Two rows change places and a price changes: no row gets lost', array('Burg 12 € Hafen 15 € Alhambra 30 €', 0), $t22($t21_table, array('~(<tr><td>Castle.*?</tr>)(<tr><td>Harbor.*?</tr>)~', '~30 €~'), array('$2$1', '35 €')));
$t22_two = p(whole('Intro', 'Einleitung', 'Prólogo')) . "\n\n" . p('Málaga – Sevilla') . "\n\n" . p(whole('Please book early.', 'Bitte früh buchen.', 'Reserve con tiempo.'));
check('Two paragraphs joined for all languages: each keeps its sentence', array('Einleitung Málaga – Sevilla. Bitte früh buchen.', 1), $t22($t22_two, '~Sevilla</p>\n<!-- /wp:paragraph -->\s*<!-- wp:paragraph -->\s*<p>Please~', 'Sevilla. Please'));
check('A sentence corrected beside a deleted common word: no "all" that would replace the translations', array('Bitte früh buchen.', 0), $t22(p('Tel. 5 – ' . whole('Please book your tour early.', 'Bitte früh buchen.', 'Reserve con tiempo.')), '~Tel. 5 – Please book your tour early~', 'Please book the tour early'));
// Deleted for all, and edited in an accordion.
$t22_list = p(whole('Morning', 'Morgen', 'Mañana')) . "\n\n" . $t21_list . "\n\n" . p('Tel. 5');
$t22_kept = function($from, $to) use ($t18_trip, $t22_list) { $merged = $t18_trip(row($t22_list), function($readable) use ($from, $to) { return preg_replace($from, $to, preg_replace('~<!-- wp:list -->.*?<!-- /wp:list -->\s*~s', '', $readable, 1), 1); }, array('shared' => 'all')); $text = texts($merged); return array(strpos($text['de'], 'Bier') !== false, strpos($text['es'], 'Cerveza') !== false, array_map(function($question) { return array($question['language'], strpos($question['old'], 'Hauswein') !== false); }, array_values(array_filter($merged['questions'], function($question) { return 'missed' === $question['reason']; })))); };
check('A list deleted for all, only indented differently in the German text: gone there too', array(false, false, array()), $t22_kept('~<li>Bier~', "\n \t<li>Bier"));
check('A list deleted for all, an item reworded in German: German keeps it, and that is said', array(true, false, array(array('de', true))), $t22_kept('~<li>Bier~', '<li>Helles Bier'));
$t22_end = $t18_trip(row(p(whole('Morning', 'Morgen', 'Mañana')) . "\n\n" . p('Tel. 5')), function($readable) { return preg_replace('~^.*?(?=<!-- wp:group|<div)~s', '', $readable, 1) . "\n\n" . p('Closed in January'); }, array('shared' => 'all', 'loose' => 'de'));
check('Everything deleted for all, and a new paragraph for German: only that one is there', array('de' => 'Closed in January'), array_map(function($text) { return trim(wp_strip_all_tags($text)); }, texts($t22_end)));
$t22_end = $t18_trip(row(whole('Our hotel.', 'Unser Hotel.', 'Nuestro hotel.') . "\n\n" . whole('Breakfast until ten.', 'Frühstück bis zehn.', 'Desayuno hasta las diez.')), function($readable) { return substr($readable, strpos($readable, '<div')) . "\n\nClosed in January"; }, array('shared' => 'all', 'loose' => 'de'));
check('The same without anything common at the end: no question, and no deleted text comes back', array('de' => 'Closed in January'), array_map(function($text) { return is_array($text) ? $text : trim(wp_strip_all_tags($text)); }, texts($t22_end)));
$t22_blank = $t18_trip(row(whole('Our hotel.', 'Unser Hotel.', 'Nuestro hotel.') . "\n\n" . whole('<h2>Times</h2>', '<h2>Zeiten</h2>', '<h2>Horario</h2>') . "\n\nTel. 5"), function($readable) { return str_replace(array("Our hotel.\n\n<h2>", "Unser Hotel.\n\n<h2>", "Nuestro hotel.\n\n<h2>"), array("Our hotel.\n<h2>", "Unser Hotel.\n<h2>", "Nuestro hotel.\n\nCerrado en enero.\n<h2>"), $readable); }, array('shared' => 'all'));
check('One blank line less for all, and a new paragraph there in Spanish: it stays a paragraph', array(true, true), array(strpos(texts($t22_blank)['es'], "Nuestro hotel.\n\nCerrado en enero.\n") !== false, strpos(texts($t22_blank)['de'], "Unser Hotel.\n<h2>") !== false));

// The visual tab puts other white space around headings and lists, in every accordion.
$t22_visual = function($text) { return preg_replace(array('~\n\n(?=<(?:h2|ul)>)~', '~\n(?=<li>)~', '~(</(?:h2|ul)>)\n\n~'), array("\n", "\n \t", "$1\n"), $text); };
$t22_page = row(whole("Hours\n\n<h2>Rooms</h2>\n\nOur hotel lies near the beach.", "Zeiten\n\n<h2>Zimmer</h2>\n\nUnser Hotel liegt am Strand.", "Horario\n\n<h2>Cuartos</h2>\n\nHotel en la playa.") . "\n\n<ul>\n<li>" . whole('Book now', 'Jetzt buchen', 'Reservar') . " – 5 €</li>\n<li>" . whole('Old town', 'Altstadt', 'Casco antiguo') . " – 7 €</li>\n</ul>\n\nTel. 5");
$t22_add = function($edit) use ($t18_trip, $t22_page, $t22_visual) { $merged = $t18_trip($t22_page, function($readable) use ($edit, $t22_visual) { return $t22_visual($edit($readable)); }, array('shared' => 'all')); return array_map(function($text) { return array(preg_match('~\n\s*Closed on Mondays\.\s*\n~', $text), preg_match('~\S\n?Closed~', $text)); }, array_intersect_key(texts($merged), array('en' => 1, 'de' => 1, 'es' => 1))); };
$t22_put = function($text) { return preg_replace('~near the beach\.~', "near the beach.\n\nClosed on Mondays.", $text, 1); };
check('A new paragraph above a list for all, saved in the visual tab: every language gets it as a paragraph', array('de' => array(1, 0), 'en' => array(1, 0), 'es' => array(1, 0)), $t22_add($t22_put));
check('The same, and Spanish has deleted its paragraph above it: Spanish gets it too', 1, $t22_add(function($text) use ($t22_put) { return str_replace("Hotel en la playa.\n\n", '', $t22_put($text)); })['es'][0]);
$t22_product = row(whole("<ul>\n<li>Oak</li>\n<li>Steel</li>\n</ul>\n\nMade by hand.", "<ul>\n<li>Eiche</li>\n<li>Stahl</li>\n</ul>\n\nVon Hand gemacht.", "<ul>\n<li>Roble</li>\n<li>Acero</li>\n</ul>\n\nHecho a mano."), whole('Table', 'Tisch', 'Mesa'), whole('Sturdy and light', 'Stabil und leicht', 'Firme y ligera'), 'product');
$merged = $t18_trip($t22_product, $t22_visual);
check('A product with a list behind its short description, saved in the visual tab without an edit: no question about the border', array(array(), whole('Sturdy and light', 'Stabil und leicht', 'Firme y ligera')), array(array_values(array_filter(array_column($merged['questions'], 'reason'), function($reason) { return 'part' === $reason; })), $merged['fields']['post_excerpt']));
$merged = $t18_trip($t22_product, function($text) use ($t22_visual) { return str_replace(array('Stabil und leicht', 'Von Hand gemacht'), array('Sehr Stabil und leicht', 'Von Hand gefertigt'), $t22_visual($text)); });
check('The same with both texts edited in German: each edit goes where it belongs', array(true, true), array(strpos($merged['fields']['post_excerpt'], 'Sehr Stabil und leicht') !== false && strpos($merged['fields']['post_excerpt'], 'Eiche') === false, strpos($merged['fields']['post_content'], 'Von Hand gefertigt') !== false && strpos($merged['fields']['post_content'], 'Eiche') !== false));

$t22_open = whole('Open daily', 'Täglich offen', 'Abierto'); $t22_cash = '[:de]Nur bar[:es]Solo efectivo[:]'; $t22_summer = whole('in summer', 'im Sommer', 'en verano');
foreach (array(
	'Words of another language would stay behind' => array($t22_open . ' ' . $t22_cash . ' 12 €', '~Open daily +12 €~', 'Closed', 'Täglich offen Nur bar 12 €'),
	'Translated words change places' => array($t22_open . ' – ' . $t22_summer . ' – 12 €', '~Open daily – in summer~', 'in summer – Open daily', 'Täglich offen – im Sommer – 12 €'),
	'A sentence corrected, a common text deleted' => array(whole('Please book your tour early.', 'Bitte früh buchen.', 'Reserve con tiempo.') . ' Tel. 5', '~Please book your tour early\. Tel\. 5~', 'Please book the tour early', 'Bitte früh buchen. Tel. 5'),
	'Lines deleted between which only others have one' => array($t22_open . '<br>Tel. 5<br>' . $t22_cash . '<br>' . $t22_summer, '~Open daily<br>.*?in summer~', 'Open daily', 'Täglich offen Tel. 5 Nur bar im Sommer'),
) as $name => $one) {
	check("$name: \"all\" is not offered, and nothing is lost", array($one[3], 0), $t22(p($one[0]), $one[1], $one[2]));
}
$merged = $t18_trip(row(whole('Our hotel lies near the beach.', 'Unser Hotel liegt am Strand.', 'Hotel en la playa.') . "\n\n<ul>\n<li>" . whole('Book now', 'Jetzt buchen', 'Reservar') . "</li>\n</ul>\n\nTel. 5"), function($text) use ($t22_visual, $t22_put) { return $t22_visual($t22_put($text)); }, array('shared' => 'all'));
check('A sentence, a new paragraph and a list, saved in the visual tab: the new paragraph is not joined to the German sentence', 1, preg_match('~Strand\.\n\nClosed on Mondays\.\n~', texts($merged)['de']));
$t22_nest = function($a, $b, $c) { return "<ul>\n<li>$a\n<ul>\n<li>$b: 5 €</li>\n</ul>\n</li>\n<li>$c</li>\n</ul>"; };
$merged = $t18_trip(row("WLAN: 1\n\n" . whole('<h2>Rooms</h2>', '<h2>Zimmer</h2>', '<h2>Cuartos</h2>') . "\n\n" . whole('<h2>Late</h2>', '<h2>Spät</h2>', '<h2>Tarde</h2>') . "\n\n" . whole('Our hotel lies near the beach.', 'Unser Hotel liegt am Strand.', 'Hotel en la playa.') . "\n\n" . whole($t22_nest('Book now', 'Transfer', 'Old town'), $t22_nest('Jetzt buchen', 'Fahrt', 'Altstadt'), $t22_nest('Reservar', 'Traslado', 'Casco antiguo')), 'Name'), function($text) use ($t22_visual, $t22_put) { return preg_replace('~(</h2>)(?=[^\s])~', "$1\n", $t22_visual(str_replace("<h2>Zimmer</h2>", "<h2>Zimmer</h2>\n\nHeute Fest.\n\n", $t22_put($text)))); }, array('shared' => 'all'));
check('The same with headings and an edit in German: as in the text tab, English alone has the new paragraph', array(array(), 1, 0, 0, 1), array($merged['questions'], substr_count(texts($merged)['en'], 'Closed on Mondays.'), preg_match('~Strand\.\n\n?Closed on Mondays\.\n~', texts($merged)['de']), preg_match('~playa\.\n\n?Closed on Mondays\.\n~', texts($merged)['es']), substr_count(texts($merged)['de'], 'Heute Fest.')));
check('The white space inside the English list does not end up behind the others', '</ul>[:]', substr($merged['fields']['post_content'], -8));

$merged = $t18_trip(row("<!-- wp:group -->\n<div class=\"wp-block-group\">" . p(whole('Address', 'Adresse', 'Dirección') . ': Calle Real 5') . "\n\n" . p('Tel. 958 100') . "\n\n" . p(whole('Welcome', 'Willkommen', 'Bienvenidos')) . "</div>\n<!-- /wp:group -->"), function($text) { return str_replace('Adresse:', 'Anschrift:', preg_replace(array('~<!-- wp:paragraph -->\s*<p>Address: Calle Real 5</p>\s*<!-- /wp:paragraph -->\s*~', '~958 100~'), array('', '958 200'), $text, 1)); }, array('shared' => 'all'));
check('A paragraph deleted for all and the number below changed, the deleted one edited in German: whole paragraphs there', array(1, 1, true, true), array(substr_count(texts($merged)['de'], '<p>Anschrift: Calle Real 5</p>'), substr_count(texts($merged)['de'], '<p>Tel. 958 200</p>'), qtrad_readable_is_balanced(texts($merged)['de']), strpos(texts($merged)['es'], 'Calle Real') === false));
$t22_menu = p(whole('Fresh', 'Frisch', 'Fresco')) . "\n\n" . str_replace(array('<tr><td>Alhambra</td><td>30 €</td></tr>'), array('<tr><td>Paella</td><td>14 €</td></tr><tr><td>' . whole('Coffee', 'Kaffee', 'Café') . '</td><td>2 €</td></tr>'), $t21_table) . "\n\n" . p('Tel. 5');
check('Rows change places, two prices and the number below change: no row gets lost', array(true, true), array_map(function($word) use ($t22, $t22_menu) { return strpos($t22($t22_menu, array('~(<tr><td>)Castle(</td><td>)12 €(</td></tr>)(<tr><td>Harbor.*?</tr>)~', '~14 €~', '~Tel\. 5~'), array('$4$1Castle$2 13 €$3', '15 €', 'Tel. 6'))[0], $word) !== false; }, array('Burg', 'Hafen')));

// The twenty-third review: white space beside a changed value, elements that stay whole, and the visual tab without an edit.
$t23 = function($text, $top, $german, $choose = array('shared' => 'all')) use ($t18_trip) { return $t18_trip(row($text), function($readable) use ($top, $german) { $at = strpos($readable, 'qtrad-lang-de'); $main = substr($readable, 0, $at); $rest = substr($readable, $at); foreach ($top as $from => $to) { $main = preg_replace('~' . preg_quote($from, '~') . '~', str_replace('$', '\\$', $to), $main, 1); } foreach ($german as $from => $to) { $rest = preg_replace('~' . preg_quote($from, '~') . '~', str_replace('$', '\\$', $to), $rest, 1); } return $main . $rest; }, $choose); };
$t23_card = whole('Intro', 'Einleitung', 'Prólogo') . "\n\n" . whole('Soup', 'Suppe', 'Sopa') . " 5,50\n" . whole('Salad', 'Salat', 'Ensalada') . " 7,50\n" . whole('Coffee', 'Kaffee', 'Café') . " 2,00\n\n" . whole('Bye', 'Bis bald', 'Adiós');
$merged = $t23($t23_card, array('7,50' => '8,50'), array("7,50\nKaffee" => "7,50\n\nKaffee"));
check('A price changed for all beside a blank line that German has put in: both are there', array(array(), true, true), array($merged['questions'], strpos(texts($merged)['de'], "Salat 8,50\n\nKaffee 2,00") !== false, strpos(texts($merged)['es'], "Ensalada 8,50\nCafé 2,00") !== false));
$merged = $t23(whole('Call us today', 'Rufen Sie heute an', 'Llámenos hoy') . "\n952123456\n\n" . whole('Bye', 'Bis bald', 'Adiós'), array('952123456' => '952999888'), array("an\n952" => "an\n\n952"));
check('The same above a phone number', true, strpos(texts($merged)['de'], "an\n\n952999888") !== false);
$t23_lines = p(whole('Intro', 'Einleitung', 'Prólogo')) . "\n\n" . p(whole('Meeting point', 'Treffpunkt', 'Punto de encuentro') . ': 20:00<br>' . whole('Garden', 'Garten', 'Jardín') . ' Tel. 952 123<br>' . whole('Closed on Mondays', 'Montag Ruhetag', 'Lunes cerrado')) . "\n\n" . p(whole('Bye', 'Bis bald', 'Adiós'));
foreach (array('edited' => array('Montag Ruhetag' => 'Montags geschlossen'), 'a new line above it' => array('952 123<br>' => '952 123<br>Auch am Abend<br>'), 'the line above it deleted' => array('Garten Tel. 952 123<br>' => '')) as $t23_name => $t23_german) {
	$merged = $t23($t23_lines, array('<br>Closed on Mondays' => ''), $t23_german); $t23_is = texts($merged);
	check("The last line of a paragraph deleted for all, in German $t23_name: whole paragraphs, and it is said once", array(true, true, 1, false, true), array(qtrad_readable_is_sound($t23_is['de']), strpos($t23_is['de'], key($t23_german) === 'Montag Ruhetag' ? 'Montags geschlossen</p>' : 'Montag Ruhetag</p>') !== false, count(array_filter($merged['questions'], function($question) { return 'missed' === $question['reason']; })), strpos($t23_is['es'], 'Lunes cerrado'), qtrad_readable_is_sound($t23_is['es'])));
}
$merged = $t23(str_replace(' 2,00', ' 2,00', $t23_card), array("\nCoffee 2,00" => ''), array("Salat 7,50\n" => ''));
check('The last line of a classic paragraph deleted for all, the one above it in German: the next paragraph stays one', true, strpos(texts($merged)['de'], "\n\nBis bald") !== false);
$t23_h2 = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Duration: 2 h</h2>\n<!-- /wp:heading -->";
$t23_page = p(whole('Intro', 'Einleitung', 'Prólogo')) . "\n\n" . p(whole('Duration', 'Dauer', 'Duración') . ': 2 h') . "\n\n" . p(whole('Bye', 'Bis bald', 'Adiós'));
foreach (array('edited' => array('Dauer' => 'Zeit'), 'deleted' => array(p('Dauer: 2 h') . "\n\n" => '')) as $t23_name => $t23_german) foreach (array('discard', 'de') as $t23_answer) {
	$merged = $t23($t23_page, array(p('Duration: 2 h') => $t23_h2), $t23_german, array('shared' => 'all', 'beside' => $t23_answer, 'missed' => 'discard')); $t23_is = texts($merged);
	check("A paragraph becomes a heading for all, in German $t23_name, further question $t23_answer: whole blocks", array(true, true, 'edited' === $t23_name, true), array(qtrad_readable_is_sound($t23_is['de']), qtrad_readable_is_sound($t23_is['es']), strpos($t23_is['de'], 'Zeit: 2 h</') !== false, strpos($t23_is['es'], '>Duración: 2 h</h2>') !== false));
}
foreach (array('B neu' => 'all', 'B' => 'all') as $t23_new => $t23_answer) {
	$merged = $t23("<p>" . whole('Intro', 'Einleitung', 'Prólogo') . "</p>\n<p>5 €: " . whole('A</p><p>B', 'C', 'D</p><p>E') . "</p>\n<p>" . whole('Bye', 'Bis bald', 'Adiós') . '</p>', array('<p>B</p>' => $t23_new), array()); $t23_is = texts($merged);
	check("A paragraph that only English and Spanish have loses its element ($t23_new): German stays whole", array(true, true, true), array(qtrad_readable_is_sound($t23_is['de']), qtrad_readable_is_sound($t23_is['es']), strpos($t23_is['de'], '5 €: C') !== false));
}
$merged = $t23('<p>' . whole('Intro', 'Einleitung', 'Prólogo') . "</p>\n<p>" . whole('in <em>summer</em>', 'im Sommer', 'en verano') . "</p>\n<p>" . whole('A</p><p>B', 'C', 'D</p><p>E') . "</p>\n<p>" . whole('Bye', 'Bis bald', 'Adiós') . '</p>', array("<p>B</p>\n" => "<em><p>B</p>\n</em>"), array());
check('The same with an element around it: German stays whole', array(true, true), array(qtrad_readable_is_sound(texts($merged)['de']), qtrad_readable_is_sound(texts($merged)['es'])));
check('Elements and blocks that are closed or not', array(true, true, false, false, false, true), array_map('qtrad_readable_is_sound', array(p('A<br>B') . '<img src="a.jpg"><hr/>', '<a title="1 > 0" href="#">A</a> 2 < 3', '<p>A<br><!-- /wp:paragraph -->', '<td><td>A</td>', '<p>A</p>B</p>', '<!-- wp:more /--><!--more-->')));
$t23_text = whole('We cook.', 'Wir kochen.', 'Cocinamos.') . "\n\nCalle Mayor 8\n\n" . whole('<h2>Menu</h2>', '<h2>Speisekarte</h2>', '<h2>Carta</h2>') . "\n\n" . whole('Closed.', 'Zu.', 'Cerrado.') . "\n\nTel. 5\n\n" . whole("<ul>\n<li>Soup</li>\n</ul>", "<ul>\n<li>Suppe</li>\n</ul>", "<ul>\n<li>Sopa</li>\n</ul>");
foreach (array('all', 'en', 'discard') as $t23_answer) {
	$merged = $t18_trip(row($t23_text, 'Name'), function($text) use ($t22_visual) { return preg_replace('~(</h2>)(?=[^\s])~', "$1\n", $t22_visual($text)); }, array('shared' => $t23_answer)); $t23_is = texts($merged);
	check("Saved in the visual tab without an edit, answer $t23_answer: what is for all stays a paragraph of its own", array(1, 1, 1, 1), array(preg_match('~kochen\.\s*\n\s*\n\s*Calle~', $t23_is['de']), preg_match('~Cocinamos\.\s*\n\s*\n\s*Calle~', $t23_is['es']), preg_match('~Zu\.\s*\n\s*\n\s*Tel\. 5~', $t23_is['de']), preg_match('~Cerrado\.\s*\n\s*\n\s*Tel\. 5~', $t23_is['es'])));
}
$t23_old = "[:en]One\n\n<h2>A</h2>\n\nTwo[:de]Eins\n\n<h2>B</h2>\n\nZwei[:]"; $t23_new = "[:en]One\n\n<h2>A</h2>\n\nTwo[:de]Eins\n\n<h2>B</h2>\n\nNeu\n\nZwei[:]"; $t23_now = str_replace(array("\n\n<h2>B</h2>\n\n"), array("\r\n<h2>B</h2>\r\n"), $t23_old);
check('An answer after a save in the visual tab without an edit is not refused', true, strpos((string) qtrad_readable_later($t23_now, $t23_old, $t23_new), 'Neu') !== false);
$t23_old = '[:en]<h2>Menu</h2>[:de]<h2>Speisekarte</h2>[:]'; $t23_put = "[:en]<h2>Menu</h2>[:de]<h2>Speisekarte</h2>\r\nBitte zweimal am Tor klingeln.[:]"; $t23_now = str_replace('zweimal am', 'dreimal am', $t23_put);
check('A stopped answer below a heading, the paragraph edited since: not a second time', 1, substr_count(qtrad_readable_later($t23_now, $t23_old, $t23_put, true) ?: $t23_now, 'am Tor klingeln'));
check('White space that changes the page is an edit', array(true, false, false, false), array(qtrad_readable_looks_same("A\n\n<h2>B</h2>\n\nC", "A\r\n<h2>B</h2>\r\nC"), qtrad_readable_looks_same("A\nB", "A\n\nB"), qtrad_readable_looks_same("<pre>A\n\nB</pre>", "<pre>A\nB</pre>"), qtrad_readable_looks_same(p('A'), p('A') . "\n")));

// The twenty-fourth review: only what is common goes to the others, together with its whole element, and nobody is asked for nothing.
$t24_h = function($text) { return "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">$text</h2>\n<!-- /wp:heading -->"; };
$t24_img = function($id) { return "<!-- wp:image {\"id\":$id} -->\n<figure class=\"wp-block-image\"><img src=\"http://x.test/$id.jpg\" alt=\"\" class=\"wp-image-$id\"/></figure>\n<!-- /wp:image -->"; };
$t24_ask = function($merged) { return array_map(function($question) { return $question['reason'] . ' ' . $question['language']; }, array_values($merged['questions'])); };
$t24_offer = function($merged) { $all = array(); foreach ($merged['questions'] as $question) { $all[] = in_array('all', $question['answers'], true); } return $all; };
$t24_two = p(whole('Prices', 'Preise', 'Precios') . ' 2027'); $t24_end = p(whole('Bye', 'Bis bald', 'Adiós'));
foreach (array('beside each other' => '', 'apart' => p(whole('Ask us', 'Fragen Sie', 'Pregunte')) . "\n\n") as $t24_name => $t24_between) {
	$merged = $t23("$t24_two\n\n$t24_between" . $t24_img(7) . "\n\n$t24_end", array(p('Prices 2027') => $t24_h('Prices 2027'), $t24_img(7) => $t24_img(8)), array(p('Preise 2027') => $t24_h('Preise 2027'))); $t24_is = texts($merged);
	check("The same heading on top and in German, and another picture for all, $t24_name: the whole picture, and nobody asks German", array(1, 2, 0, 1, false), array(substr_count($t24_is['de'], $t24_h('Preise 2027')), substr_count($t24_is['de'], '8.jpg') + substr_count($t24_is['de'], '{"id":8}'), substr_count($t24_is['de'], '7'  . '.jpg'), substr_count($t24_is['es'], '8.jpg'), in_array('missed de', $t24_ask($merged), true)));
}
$merged = $t23('<p>' . whole('Duration', 'Dauer', 'Duración') . ": 2 h</p>\n<p>Tel. 952 123 456</p>\n<p>" . whole('Bye', 'Bis bald', 'Adiós') . '</p>', array('<p>Duration: 2 h</p>' => '<p><strong>Duration: 2 h</strong></p>', "<p>Tel. 952 123 456</p>\n" => ''), array('<p>Dauer: 2 h</p>' => '<p><strong>Dauer: 2 h</strong></p>'));
check('Bold on top and in German, and the paragraph below deleted for all: it is gone in German', array("<p><strong>Dauer: 2 h</strong></p>\n<p>Bis bald</p>", false), array(preg_replace('~\n+~', "\n", texts($merged)['de']), in_array('missed de', $t24_ask($merged), true)));
$t24_li = function($text) { return "<!-- wp:list-item -->\n<li>$text</li>\n<!-- /wp:list-item -->"; };
$t24_list = "<!-- wp:list -->\n<ul class=\"wp-block-list\">" . $t24_li(whole('Lunch', 'Mittagessen', 'Comida') . ': 20 €') . "\n\n" . $t24_li(whole('Dogs welcome', 'Hunde willkommen', 'Perros bienvenidos')) . "</ul>\n<!-- /wp:list -->";
$t24_rows = "<!-- wp:table -->\n<figure class=\"wp-block-table\"><table><tbody><tr><td>" . whole('Soup', 'Suppe', 'Sopa') . '</td><td>5 €</td></tr><tr><td>' . whole('Salad', 'Salat', 'Ensalada') . "</td><td>7 €</td></tr></tbody></table></figure>\n<!-- /wp:table -->";
foreach (array('item' => array($t24_list, array($t24_li('Dogs welcome') => $t24_li('Dogs welcome') . "\n\n" . $t24_li('WhatsApp 600 1')), array("\n\n" . $t24_li('Hunde willkommen') => ''), 'WhatsApp 600 1', 'Hunde'), 'row' => array($t24_rows, array('7 €</td></tr>' => '7 €</td></tr><tr><td>Paella</td><td>14 €</td></tr>'), array('<tr><td>Salat</td><td>7 €</td></tr>' => ''), 'Paella', 'Salat')) as $t24_name => $t24_case) {
	$merged = $t23($t24_case[0], $t24_case[1], $t24_case[2]); $t24_is = texts($merged);
	// "Salat 7 €" gone in German and "Paella 14 €" new on top in a table: alike enough to be one row that was moved and changed.
	$t24_alike = 'row' === $t24_name;
	check("A new $t24_name for all below one that German has deleted: " . ($t24_alike ? 'much like the deleted one, so the post stays as it was, one entry' : 'it is there in all, and German has its deletion'), $t24_alike ? true : array(1, 1, 0, true), $t24_alike ? policy($merged) : array(substr_count($t24_is['de'], $t24_case[3]), substr_count($t24_is['es'], $t24_case[3]), substr_count($t24_is['de'], $t24_case[4]), qtrad_readable_is_sound($t24_is['de'])));
	$merged = $t23($t24_case[0], $t24_case[1], array(str_replace(array('Dogs welcome', 'Salad'), array('Hunde willkommen', 'Salat'), key($t24_case[1])) => str_replace(array('Dogs welcome', 'Salad'), array('Hunde willkommen', 'Salat'), current($t24_case[1]))));
	check("The same new $t24_name on top and in German: once, and no question to German", array(1, 1, false), array(substr_count(texts($merged)['de'], $t24_case[3]), substr_count(texts($merged)['es'], $t24_case[3]), in_array('missed de', $t24_ask($merged), true)));
}
$merged = $t23(p(whole('Intro', 'Einleitung', 'Prólogo')) . "\n\n" . p(whole('Small groups', 'Kleine Gruppen', 'Grupos') . '<br>' . whole('Call us', 'Rufen Sie an', 'Llame') . ': Tel. 952 123<br>Granada') . "\n\n$t24_end", array('<br>Granada' => ''), array('952 123<br>' => '952 123<br>Ganz neuer Satz<br>'));
check('The last line deleted for all below a new line of German: it is gone, the new one stays in the paragraph', array(true, false, true), array(strpos(texts($merged)['de'], 'Ganz neuer Satz</p>') !== false, strpos(texts($merged)['de'], 'Granada'), qtrad_readable_is_sound(texts($merged)['de'])));
$t24_open = "<!-- wp:html -->\n<p>Tel. 952\n<!-- /wp:html -->";
foreach (array('the same' => $t24_h('Preise 2027') . "\n\n", 'deleted' => '') as $t24_name => $t24_german) {
	$merged = $t23("$t24_two\n\n$t24_open\n\n$t24_end", array(p('Prices 2027') => $t24_h('Prices 2027')), array(p('Preise 2027') . "\n\n" => $t24_german)); $t24_is = texts($merged);
	check("An unclosed element elsewhere in the post, a paragraph becomes a heading, in German $t24_name: whole blocks", array(substr_count($t24_german, 'wp:heading'), substr_count($t24_german, 'h2'), 1), array(substr_count($t24_is['de'], 'wp:heading'), substr_count($t24_is['de'], 'h2'), substr_count($t24_is['es'], $t24_h('Precios 2027'))));
}
$merged = $t18_trip(row("$t24_two\n\n$t24_end"), function($text) use ($t24_h) { return str_replace(array(p('Prices 2027'), p('Preise 2027'), p('Precios 2027')), array($t24_h('Prices 2027'), $t24_h('Preise 2027'), $t24_h('Precios 2027')), $text); }, array('shared' => 'all'));
check('The same change in every language: no further question', array(), array_filter($t24_ask($merged), function($ask) { return strpos($ask, 'missed') === 0; }));
$t24_ul = function($text) { return "<!-- wp:list -->\n<ul class=\"wp-block-list\"><!-- wp:list-item -->\n<li>$text</li>\n<!-- /wp:list-item --></ul>\n<!-- /wp:list -->"; };
foreach (array('a list a paragraph' => array($t24_ul('Free parking'), $t24_ul('Gratis parken'), $t24_ul('Aparcamiento gratuito'), p('Free parking')), 'a heading a list' => array($t24_h('Free parking'), $t24_h('Gratis parken'), $t24_h('Aparcamiento gratuito'), $t24_ul('Free parking')), 'a paragraph a button' => array(p('Free parking'), p('Gratis parken'), p('Aparcamiento gratuito'), "<!-- wp:buttons -->\n<div class=\"wp-block-buttons\"><!-- wp:button -->\n<div class=\"wp-block-button\"><a class=\"wp-block-button__link\">Free parking</a></div>\n<!-- /wp:button --></div>\n<!-- /wp:buttons -->")) as $t24_name => $t24_case) {
	$merged = $t23(whole($t24_case[0], $t24_case[1], $t24_case[2]) . "\n\n$t24_end", array($t24_case[0] => $t24_case[3]), array()); $t24_is = texts($merged);
	check("Two words of each language, on top $t24_name: English does not go to the others", array(1, 0, 1, 0), array(substr_count($t24_is['de'], 'Gratis parken'), substr_count($t24_is['de'], 'Free'), substr_count($t24_is['es'], 'Aparcamiento gratuito'), substr_count($t24_is['es'], 'Free')));
}
$t24_en = array(p('Our hotel lies near the beach.'), $t24_h('Opening times')); $t24_de = array(p('Unser Hotel liegt am Strand.'), $t24_h('Öffnungszeiten')); $t24_es = array(p('Nuestro hotel.'), $t24_h('Horario'));
foreach (array('Opening times' => 'as it was', 'Opening times today' => 'with a new word') as $t24_new => $t24_name) {
	$merged = $t18_trip(row($t24_img(7) . "\n\n" . whole(implode("\n\n", $t24_en), implode("\n\n", $t24_de), implode("\n\n", $t24_es))), function($text) use ($t24_img, $t24_en, $t24_h, $t24_new) { return str_replace($t24_img(7) . "\n\n" . implode("\n\n", $t24_en), $t24_h($t24_new) . "\n\n" . $t24_en[0], $text); }, array('shared' => 'all', 'moved' => 'all')); $t24_is = texts($merged);
	check("A picture deleted and a heading moved up, $t24_name: English does not go to the others", array(0, 1, 0, 1), array(substr_count($t24_is['de'], 'Opening'), substr_count($t24_is['de'], 'Öffnungszeiten'), substr_count($t24_is['es'], 'Opening'), substr_count($t24_is['es'], 'Horario')));
}
$t24_all = function($n, $l) use ($t24_img) { return implode("\n\n", array(p($n[0]), $t24_img(7), p($n[1]))); };
$merged = $t18_trip(row(whole($t24_all(array('Good to know', 'Dogs are welcome here.'), 0) . "\n\n" . $t24_img(9), $t24_all(array('Gut zu wissen', 'Hunde sind willkommen.'), 0) . "\n\n" . $t24_img(9), $t24_all(array('Conviene saber', 'Se admiten perros.'), 0) . "\n\n" . $t24_img(9))), function($text) use ($t24_img) { return preg_replace('~^(.*?)' . preg_quote($t24_img(7), '~') . '\s*(.*?)' . preg_quote($t24_img(9), '~') . '~s', '$1' . $t24_img(9) . "\n\n" . '$2', $text, 1); }, array('shared' => 'all', 'moved' => 'all'));
check('A picture that every language has in its own text moved to the place of another: not twice', array(true, true), array(substr_count(texts($merged)['de'], 'x.test/9.jpg') < 2, substr_count(texts($merged)['es'], 'x.test/9.jpg') < 2));
$t24_a = whole("Our hotel lies near the beach.\n\nDogs are welcome everywhere here.", "Unser Hotel liegt am Strand.\n\nHunde sind überall willkommen.", "Nuestro hotel.\n\nSe admiten perros."); $t24_c = whole('Breakfast until eleven.', 'Frühstück bis elf.', 'Desayuno hasta las once.');
$merged = $t23("$t24_a\n\nCalle Mayor 8\n\n$t24_c", array("Dogs are welcome everywhere here.\n\nCalle Mayor 8" => "Calle Mayor 8\n\nDogs are welcome everywhere here."), array(), array('shared' => 'all', 'moved' => 'all'));
check('A classic paragraph moved below the address: the address stays a paragraph of its own', array(1, 1), array(preg_match('~Strand\.\n\s*\nCalle Mayor 8\n\s*\nHunde~', texts($merged)['de']), preg_match('~hotel\.\n\s*\nCalle Mayor 8\n\s*\nSe admiten~', texts($merged)['es'])));
$merged = $t23("$t24_a\n\nCalle Mayor 8\n\n$t24_c", array("Dogs are welcome everywhere here.\n\nCalle Mayor 8\n\n" => ''), array());
check('It and the address deleted: what is left stays two paragraphs', array(1, 1), array(preg_match('~\n\s*\nFrühstück~', texts($merged)['de']), preg_match('~\n\s*\nDesayuno~', texts($merged)['es'])));
$merged = $t23('<p>' . whole('Duration', 'Dauer', 'Duración') . " <img src=\"http://x.test/7.jpg\"></p>\n<p>" . whole('Bye', 'Bis bald', 'Adiós') . '</p>', array('<p>Duration <img src="http://x.test/7.jpg"></p>' => '<h2>Duration <img src="http://x.test/8.jpg"></h2>'), array('<p>Dauer <img src="http://x.test/7.jpg"></p>' => '<h2>Dauer <img src="http://x.test/7.jpg"></h2>'));
check('A paragraph with a picture becomes a heading on top and in German, and the picture another one: German gets it, or it is said', true, strpos(texts($merged)['de'], '8.jpg') !== false || in_array('missed de', $t24_ask($merged), true));
$t24_mid = $t24_li('WhatsApp 600 1') . "\n\n";
$merged = $t18_trip(row(str_replace($t24_li(whole('Dogs welcome', 'Hunde willkommen', 'Perros bienvenidos')), $t24_li(whole('Meeting point', 'Treffpunkt', 'Punto de encuentro') . ': Plaza Mayor 3') . "\n\n" . $t24_li(whole('Dogs welcome', 'Hunde willkommen', 'Perros bienvenidos')), $t24_list)), function($text) use ($t24_li, $t24_mid) { foreach (array('Dogs welcome', 'Hunde willkommen', 'Perros bienvenidos') as $item) { $text = str_replace($t24_li($item), $t24_mid . $t24_li($item), $text); } return $text; }, array('shared' => 'all'));
check('The same new item in the middle of a list in every language: once in each, and no further question', array(1, 1, array()), array(substr_count(texts($merged)['de'], 'WhatsApp'), substr_count(texts($merged)['es'], 'WhatsApp'), array_values(array_filter($t24_ask($merged), function($ask) { return strpos($ask, 'missed') === 0; }))));
$t24_table = function($name) { return "<!-- wp:table -->\n<figure class=\"wp-block-table\"><table class=\"has-fixed-layout\"><tbody><tr><td>$name</td><td>30 €</td></tr></tbody></table></figure>\n<!-- /wp:table -->"; };
$t24_page = function(...$parts) { return implode("\n\n", $parts); };
$merged = $t23(whole($t24_page(p('Dogs are welcome everywhere here.'), $t24_h('Our prices'), $t24_table('Boat trip'), $t24_img(7)), $t24_page(p('Hunde sind überall willkommen.'), $t24_h('Unsere Preise'), $t24_table('Bootsfahrt'), $t24_img(7)), $t24_page(p('Se admiten perros.'), $t24_h('Tarifas'), $t24_table('Paseo en barco'), $t24_img(7))), array($t24_page($t24_h('Our prices'), $t24_table('Boat trip'), $t24_img(7)) => $t24_page($t24_img(7), $t24_table('Boat trip'))), array(), array('shared' => 'all', 'moved' => 'all'));
check('A picture in the text of each language moved up to a deleted heading: not twice in the others', array(1, 1), array(substr_count(texts($merged)['de'], 'x.test/7.jpg'), substr_count(texts($merged)['es'], 'x.test/7.jpg')));
$merged = $t23($t24_page(whole(p('Children travel free.'), p('Kinder fahren kostenlos.'), p('Los niños viajan gratis.')), $t24_img(7), whole($t24_table('Boat trip'), $t24_table('Bootsfahrt'), $t24_table('Paseo en barco')), p('Tel. 5'), whole($t24_page(p('Breakfast until eleven.'), $t24_h('Good to know')), $t24_page(p('Frühstück bis elf.'), $t24_h('Gut zu wissen')), $t24_page(p('Desayuno hasta las once.'), $t24_h('Conviene saber')))), array($t24_page(p('Children travel free.'), $t24_img(7), $t24_table('Boat trip'), p('Tel. 5'), p('Breakfast until eleven.'), $t24_h('Good to know')) => $t24_page($t24_h('Good to know'), p('Children travel free.'), $t24_table('Boat trip'), p('Tel. 5'), p('Breakfast until eleven.'), $t24_img(7))), array(), array('shared' => 'all', 'moved' => 'all'));
check('A heading moved to the top and a picture to the end: English does not go to the others', array(0, 1, 0, 1), array(substr_count(texts($merged)['de'], 'Good'), substr_count(texts($merged)['de'], 'Gut zu wissen'), substr_count(texts($merged)['es'], 'Good'), substr_count(texts($merged)['es'], 'Conviene saber')));
$t24_b = whole("Dogs are welcome everywhere here.\n\nOur hotel lies near the beach.", "Hunde sind überall willkommen.\n\nUnser Hotel liegt am Strand.", "Se admiten perros.\n\nNuestro hotel."); $t24_pic = '<img src="http://x.test/7.jpg" alt="" width="300" />';
$merged = $t18_trip(row("$t24_b\n\n$t24_pic"), function($text) use ($t22_visual, $t24_pic) { return $t22_visual(str_replace("Our hotel lies near the beach.\n\n$t24_pic", "$t24_pic\n\nOur hotel lies near the beach.", str_replace("\r", '', $text))); }, array('shared' => 'all', 'moved' => 'all'));
check('A classic picture moved between two paragraphs of a language: a paragraph of its own in the others', array(1, 0, 0), array(substr_count(texts($merged)['de'], '7.jpg'), preg_match('~\.[ \t]*\n?[ \t]*<img~', texts($merged)['de']), preg_match('~\.[ \t]*\n?[ \t]*<img~', texts($merged)['es'])));
$t24_x = "[:en]Children travel free of charge.[:es]Los niños viajan gratis.[:]";
$merged = $t18_trip(row("$t24_x\n\n" . whole("<h2>Good to know</h2>\n\nDogs are welcome everywhere here.", "<h2>Gut zu wissen</h2>\n\nHunde sind überall willkommen.", "<h2>Conviene saber</h2>\n\nSe admiten perros en todas partes.") . "\n\n" . whole('Breakfast is served until eleven.', 'Frühstück gibt es bis elf Uhr.', 'El desayuno es hasta las once.')), function($text) use ($t22_visual) { return $t22_visual(str_replace("Children travel free of charge.\n\n<h2>Good to know</h2>\n\nDogs are welcome everywhere here.\n\nBreakfast is served until eleven.", "Dogs are welcome everywhere here.\n\n<h2>Good to know</h2>", str_replace("\r", '', $text))); }, array('shared' => 'all', 'moved' => 'all'));
check('A paragraph moved to where a deleted one was, the last one deleted: English does not go to the others', array(0, 0), array(substr_count(texts($merged)['de'], 'Dogs'), substr_count(texts($merged)['es'], 'Dogs')));
$merged = $t23($t24_c . "\n\n<img src=\"http://x.test/7.jpg\" alt=\"\">", array("Breakfast until eleven.\n\n<img src=\"http://x.test/7.jpg\" alt=\"\">" => "<img src=\"http://x.test/7.jpg\" alt=\"\">\n\nBreakfast until eleven."), array());
check('A classic picture moved above the text: paragraphs of their own', array(0, 0), array(preg_match('~\S[ \t]*\n?<img|>[ \t]*\n?\S~', trim(texts($merged)['de'])), preg_match('~\S[ \t]*\n?<img|>[ \t]*\n?\S~', trim(texts($merged)['es']))));
$merged = $t18_trip(row("[:de]Hinweis nur für Gäste.[:]\n\n$t24_c"), function($text) use ($t22_visual) { return ltrim($t22_visual($text)); });
check('A paragraph of German only at the very top, saved in the visual tab: it stays a paragraph of its own', 1, preg_match('~Gäste\.\s*\n\s*\n\s*Frühstück~', texts($merged)['de']));
$merged = $t18_trip(row('<ul>' . "\n<li>" . whole('A', 'D', 'E') . "</li>\n</ul>\n\nTel. 5\n\n$t24_c"), function($text) use ($t22_visual) { return $t22_visual(preg_replace('~Tel\. 5\s*(Breakfast until eleven\.)~', "$1\n\nNew words.", $text, 1)); }, array('shared' => 'all'));
check('Something deleted and a new paragraph at the end, saved in the visual tab: it is a paragraph of its own', array(1, 1), array(preg_match('~eleven\.\s*\n\s*\n\s*New words~', texts($merged)['en']), preg_match('~elf\.New words~', texts($merged)['de']) ? 0 : 1));
check('White space in code, in shortcodes and in elements is more than a look', array(false, false, false, true), array(qtrad_readable_looks_same("A\n\n[code]a  b[/code]", "A\n[code]a b[/code]"), qtrad_readable_looks_same('<textarea>a  b</textarea>', '<textarea>a b</textarea>'), qtrad_readable_looks_same('<img alt="a  b">', '<img alt="a b">'), qtrad_readable_looks_same('[gallery ids="1"]' . "\n\nA", '[gallery ids="1"]' . "\r\n\r\nA")));
check('What a language has already made itself: the same heading, but not one that is bold as well or has another picture', array(true, false, false, true), array(qtrad_readable_has_already('<p>Preise</p>', '<h2>Preise</h2>', '<p>Preise</p>', '<h2>Preise</h2>'), qtrad_readable_has_already('<p>Preise</p>', '<h2><strong>Preise</strong></h2>', '<p>Preise</p>', '<h2>Preise</h2>'), qtrad_readable_has_already('<p>Preise <img src="7.jpg"></p>', '<h2>Preise <img src="8.jpg"></h2>', '<p>Preise <img src="7.jpg"></p>', '<h2>Preise <img src="7.jpg"></h2>'), qtrad_readable_has_already('<p>Preise</p>', '<h2>Preise</h2>', '<p>Preise</p>', '')));

// The twenty-fifth review: a line for all that would be there twice or not at all, and the place of what came or went.
$t25_each = function($merged) { $texts = texts($merged); return array($texts['en'], $texts['de'], $texts['es']); };
$t25_all = array('shared' => 'all', 'moved' => 'all', 'repeated' => 'all');
$t25_dog = whole("<h2>Opening times</h2>\n\nDogs are welcome.", "<h2>Öffnungszeiten</h2>\n\nHunde sind willkommen.", "<h2>Horario</h2>\n\nSe admiten perros.");
$t25_eat = whole('Breakfast until eleven.', 'Frühstück bis elf.', 'Desayuno hasta las once.');
$t25_img = '<img src="http://x.test/haus.jpg" alt="" width="300" />';
foreach (array($t25_img => 'haus.jpg', 'Tel. 555 1234' => '555 1234') as $t25_line => $t25_name) {
	$merged = $t23("$t25_dog\n\n$t25_line\n\n$t25_eat", array("\n\nDogs are welcome.\n\n$t25_line" => "\n$t25_line"), array("\n\nHunde sind willkommen.\n\n" => "\n"), $t25_all);
	check("A paragraph above $t25_name deleted in two languages: once in each", array(array(), 1, 1, 1, 0, 1), array($t24_ask($merged), substr_count(texts($merged)['en'], $t25_name), substr_count(texts($merged)['de'], $t25_name), substr_count(texts($merged)['es'], $t25_name), substr_count(texts($merged)['de'], 'Hunde'), substr_count(texts($merged)['es'], 'perros')));
}
$t25_doc = "$t25_dog\n\n$t25_img\n\n$t25_eat"; $t25_en = qtrad_readable_text(qtrad_language_blocks($t25_doc), 'en')['text']; $t25_old = "\n\nDogs are welcome.\n\n$t25_img\n\n"; $t25_at = strpos($t25_en, $t25_old);
$t25_is = qtrad_readable_text(qtrad_language_blocks(qtrad_readable_apply($t25_doc, array(qtrad_readable_change('en', $t25_at, $t25_at + strlen($t25_old), "\n$t25_img\n\n", array('all' => true, 'everything' => 'x', 'not' => array('de' => true)))), 'en')), 'de')['text'];
check('A change that is not for German: it does not get a copy of its own either', 1, substr_count($t25_is, 'haus.jpg'));
$t25_abc = whole('Our hotel.', 'Unser Hotel.', 'Nuestro hotel.') . "\n\n" . whole('Dogs are welcome.', 'Hunde sind willkommen.', 'Se admiten perros.') . "\n\nTel. 555 1234\n\n$t25_eat";
foreach (array('<blockquote>Tel. 555 1234</blockquote>', '<h3>Tel. 555 1234</h3>') as $t25_new) {
	$merged = $t23($t25_abc, array("\n\nTel. 555 1234\n\n" => "\n$t25_new\n"), array("Hunde sind willkommen.\n\n" => ''), $t25_all);
	check("The number as $t25_new, German deleted the paragraph above: once in each", array(1, 1, 1), array_map(function($text) { return substr_count($text, '555 1234'); }, $t25_each($merged)));
}
$t25_hours = whole('Opening hours', 'Öffnungszeiten', 'Horario') . ": 9:00\ninfo@x.test\n" . whole('Groups', 'Gruppen', 'Grupos') . ": 20\n\n$t25_eat";
$merged = $t23($t25_hours, array("info@x.test\nGroups: 20" => "Groups: 20\ninfo@x.test"), array('Gruppen: 20' => 'Gruppen: 25'), $t25_all);
check('Two lines exchanged for all, one of them edited in German: nothing is lost, and it is said', array(1, 1, 1, 1, true), array(substr_count(texts($merged)['de'], 'info@x.test'), substr_count(texts($merged)['de'], 'Gruppen: 25'), substr_count(texts($merged)['es'], 'info@x.test'), preg_match('~Grupos: 20\s+info@x~', texts($merged)['es']), in_array('missed de', $t24_ask($merged), true)));
$t25_menu = "<ul>\n<li>" . whole('Breakfast', 'Frühstück', 'Desayuno') . ": 12 €</li>\n<li>Paella: 14 €</li>\n<li>" . whole('Dogs', 'Hunde', 'Perros') . ": 5 €</li>\n</ul>\n\n$t25_eat";
$merged = $t23($t25_menu, array("<li>Paella: 14 €</li>\n<li>Dogs: 5 €</li>" => "<li>Dogs: 5 €</li>\n<li>Paella: 14 €</li>"), array('Paella: 14' => 'Paella: 16'), $t25_all);
$t25_told = array_values(array_filter($merged['questions'], function($question) { return 'missed' === $question['reason']; }));
check('Two items exchanged for all, German has another price: not both prices, and told once with each row once', array(1, 0, 1, 1, 1), array(substr_count(texts($merged)['de'], 'Paella'), substr_count(texts($merged)['de'], '14 €'), count($t25_told), substr_count($t25_told ? $t25_told[0]['old'] : '', 'Paella'), substr_count($t25_told ? $t25_told[0]['old'] : '', 'Hunde')));
$t25_g = '[gallery ids="1,2,3"]'; $t25_full = function($glue = "\n\n") use ($t25_g) { return whole(implode($glue, array('We show the town.', 'Bring good shoes.', $t25_g, 'See you soon!')), implode($glue, array('Wir zeigen die Stadt.', 'Gute Schuhe mitbringen.', $t25_g, 'Bis bald!')), implode($glue, array('Mostramos la ciudad.', 'Traiga buen calzado.', $t25_g, 'Hasta pronto!'))); };
$merged = $t23(str_replace(array('We show the town.', 'Bring good shoes.', 'See you soon!', 'Wir zeigen die Stadt.', 'Gute Schuhe mitbringen.', 'Bis bald!', 'Mostramos la ciudad.', 'Traiga buen calzado.', 'Hasta pronto!'), array('<p>We show the town.</p>', '<p>Bring good shoes.</p>', '<p>See you soon!</p>', '<p>Wir zeigen die Stadt.</p>', '<p>Gute Schuhe mitbringen.</p>', '<p>Bis bald!</p>', '<p>Mostramos la ciudad.</p>', '<p>Traiga buen calzado.</p>', '<p>Hasta pronto!</p>'), $t25_full()), array("<p>Bring good shoes.</p>\n\n$t25_g" => "$t25_g\n\n<p>Bring good shoes.</p>"), array(), $t25_all);
check('A gallery that every language has moved one up: between the same paragraphs in each', array(1, 1, 1, 1), array(preg_match('~Stadt\.</p>\s*\[gallery[^\]]*\]\s*<p>Gute~', texts($merged)['de']), substr_count(texts($merged)['de'], '[gallery'), preg_match('~ciudad\.</p>\s*\[gallery[^\]]*\]\s*<p>Traiga~', texts($merged)['es']), substr_count(texts($merged)['es'], '[gallery')));
$merged = $t23($t25_full(), array("$t25_g\n\nSee you soon!" => '<h3>See you soon!</h3>'), array(), $t25_all);
check('The gallery deleted and the next paragraph made a heading: no half of a heading in the others', array(0, 0, 1, 1), array(substr_count(texts($merged)['de'], 'h3>'), substr_count(texts($merged)['es'], 'h3>'), substr_count(texts($merged)['de'], 'Bis bald!'), substr_count(texts($merged)['es'], 'Hasta pronto!')));
$t25_tour = whole('We show the town.', 'Wir zeigen die Stadt.', 'Mostramos la ciudad.') . "\n\n" . whole('Price', 'Preis', 'Precio') . ": 25 €\n\nMálaga – Ronda\n\n" . whole('Bring good shoes.', 'Gute Schuhe mitbringen.', 'Traiga buen calzado.');
foreach (array('h3', 'strong') as $t25_tag) {
	$merged = $t23($t25_tour, array(), array("Preis: 25 €\n\nGute Schuhe mitbringen." => "<$t25_tag>Gute Schuhe mitbringen.</$t25_tag>"), $t25_all);
	check("German deleted the price and put $t25_tag around the next paragraph: not around the one for all", array(1, 1), array(substr_count(texts($merged)['de'], "<$t25_tag>Gute Schuhe mitbringen.</$t25_tag>"), substr_count(texts($merged)['de'], 'Málaga')));
	$merged = $t23($t25_tour, array('Price: 25 €' => "<$t25_tag>Price: 25 €</$t25_tag>"), array('Preis: 25 €' => "Ganz neu.\n\nPreis: 25 €"), $t25_all);
	check("The price with $t25_tag for all, a new German paragraph above it: that one stays outside", array(1, 1, 1), array(substr_count(texts($merged)['de'], "Ganz neu.\n\n<$t25_tag>Preis: 25 €</$t25_tag>"), substr_count(texts($merged)['de'], 'Ganz neu.'), substr_count(texts($merged)['es'], "<$t25_tag>Precio: 25 €</$t25_tag>")));
	$merged = $t23($t25_tour, array('We show the town.' => "<$t25_tag>We show the town.</$t25_tag>", 'Price: 25 €' => "<$t25_tag>Price: 25 €</$t25_tag>"), array('Preis: 25 €' => "Preis: 25 €\n\nGanz neu."), $t25_all);
	check("  and below it", array(1, 0), array(substr_count(texts($merged)['de'], 'Ganz neu.'), preg_match("~<$t25_tag>(?:(?!</$t25_tag>).)*Ganz neu~s", texts($merged)['de'])));
}
$merged = $t23($t25_tour, array("\n\nMálaga – Ronda\n\n" => "\n<h2>Málaga – Ronda</h2>\n"), array("Wir zeigen die Stadt.\n\nPreis: 25 €" => "Preis: 25 €\n\nWir zeigen die Stadt."), $t25_all);
check('A paragraph for all made a heading, German exchanged the two above: once in each, and it is said', array(1, 1, 1, true), array(substr_count(texts($merged)['en'], 'Málaga'), substr_count(texts($merged)['de'], 'Málaga'), substr_count(texts($merged)['es'], 'Málaga'), false !== strpos(texts($merged)['de'], '<h2>') || in_array('missed de', $t24_ask($merged), true)));
$t25_list = '<h2>' . whole('Prices', 'Preise', 'Precios') . "</h2>\n\n<ul><li>" . whole('Breakfast', 'Frühstück', 'Desayuno') . ": 12 €</li><li>Paella: 14 €</li><li>" . whole('Dogs', 'Hunde', 'Perros') . ": 5 €</li></ul>\n\nTel. 555 1234\n\n$t25_eat";
$merged = $t23($t25_list, array("<ul><li>Breakfast: 12 €</li><li>Paella: 14 €</li><li>Dogs: 5 €</li></ul>\n\n" => "<ul>\n \t<li>Breakfast: 12 €</li>\n \t<li>Paella: 14 €</li>\n \t<li>Cava: 3 €</li>\n \t<li>Dogs: 5 €</li>\n</ul>\n"), array(), $t25_all);
check('A new item in a list that the visual editor has written anew: inside the list', array(0, 0, 1), array_merge(array_map('qtrad_readable_strays', array(texts($merged)['de'], texts($merged)['es'])), array(substr_count(texts($merged)['en'], 'Cava'))));
$merged = $t23(whole("Hours: 9:00\ninfo@x.test\nGroups: 20", "Zeiten: 9:00\ninfo@x.test\nGruppen: 20", "Horario: 9:00\ninfo@x.test\nGrupos: 20") . "\n\n$t25_img", array("Hours: 9:00\ninfo@x.test\nGroups: 20\n\n$t25_img" => "$t25_img\n\nHours: 9:00\ninfo@x.test\nCava Brut\nGroups: 20"), array(), $t25_all);
check('A new line in lines that were moved for all: a line of its own at the same place', array(1, 1), array(substr_count(texts($merged)['de'], "info@x.test\nCava Brut\nGruppen: 20"), substr_count(texts($merged)['es'], "info@x.test\nCava Brut\nGrupos: 20")));
$merged = $t23($t25_menu, array("<li>Paella: 14 €</li>\n" => "<li>Paella: 14 €</li>\n<li>Gazpacho: 4 €</li>\n"), array(), $t25_all);
check('A new item for all still comes to every language', array(1, 1, 1), array_map(function($text) { return substr_count($text, 'Gazpacho: 4 €'); }, $t25_each($merged)));
$t25_hotel = whole('We are small.', 'Wir sind klein.', 'Somos chicos.') . "\n\n<ul>\n<li>" . whole('Breakfast', 'Frühstück', 'Desayuno') . ": 12 €</li>\n<li>Paella: 14 €</li>\n</ul>"; $t25_bye = whole('Bye all!', 'Bis bald!', 'Adiós a todos!');
foreach (array("\n\nTel. 555 1234", '') as $t25_tel) {
	$merged = $t18_trip(row("$t25_hotel$t25_tel\n\n$t25_bye"), function($readable) { $at = strpos($readable, 'qtrad-lang-de'); return substr($readable, 0, $at) . preg_replace('~<ul>.*?</ul>\s*(.*?)Bis bald!~s', '$1<strong>Bis bald!</strong>', substr($readable, $at), 1); });
	check('German deleted a list and made the paragraph below bold: only that one is bold' . ('' === $t25_tel ? '' : ', with a number between them'), array(array(), 1, 0), array($t24_ask($merged), substr_count(texts($merged)['de'], '<strong>Bis bald!</strong>'), substr_count(texts($merged)['de'], 'Paella')));
}
$merged = $t18_trip(row("$t25_abc\n\n$t25_hotel\n\n$t25_img\n\n$t25_bye"), function($readable) { $at = strpos($readable, 'qtrad-lang-es'); $rest = str_replace("Se admiten perros.\n\n", '', substr($readable, $at)); return substr($readable, 0, $at) . str_replace('Adiós a todos!', "Se admiten perros.\n\nAdiós a todos!", $rest); });
check('A Spanish paragraph moved down between two others: a paragraph of its own', array(1, 0), array(substr_count(texts($merged)['es'], 'Se admiten perros.'), preg_match('~perros\.\S|\S(?<!\n)Se admiten~', texts($merged)['es'])));
$t25_mon = whole('Closed on Mondays.', 'Montags geschlossen.', 'Cerrado los lunes.') . "\n\n" . whole('Opening hours', 'Öffnungszeiten', 'Horario') . ": 9:00\ninfo@x.test\n" . whole('Groups', 'Gruppen', 'Grupos') . ": 20"; $t25_o = "Opening hours: 9:00\ninfo@x.test\nGroups: 20"; $t25_z = "Öffnungszeiten: 9:00\ninfo@x.test\nGruppen: 20";
$merged = $t23("$t25_mon\n\n$t25_img", array("$t25_o\n\n$t25_img" => "$t25_img\n\n$t25_o"), array("Montags geschlossen.\n\n$t25_z" => "$t25_z\n\nMontags geschlossen."), $t25_all);
check('A picture moved up for all, German exchanged the paragraphs beside it: not glued to one of them', array(1, 0), array(substr_count(texts($merged)['de'], 'haus.jpg'), preg_match('~\S<img|/>\S~', texts($merged)['de'])));
update_option('qtranslate_default_language', 'de'); qtrad_reset_config();
$t25_first = "[:en]The last bus leaves shortly after midnight.[:es]El último autobús sale poco después de medianoche.[:]\n\ninfo@x.test\n\n[:de]Bitte reservieren Sie Ihren Tisch mindestens einen Tag vorher.[:en]Please book your table at least one day before.[:es]Por favor reserve su mesa al menos un día antes.[:]";
$merged = $t18_trip(row($t25_first), function($readable) use ($t22_visual) { return ltrim($t22_visual(str_replace("info@x.test\n\nBitte reservieren Sie Ihren", "Bitte reservieren Sie\n\nIhren", $readable))); });
check('The line that opens the German page is deleted, below a paragraph German does not have: that one is not glued to the next', array(array(), "The last bus leaves shortly after midnight.\n\nPlease book your table at least one day before."), array($t24_ask($merged), trim(texts($merged)['en'])));
$t25_hidden = "Tel. 555 1234\n\n[:en]Breakfast until eleven.[:es]Desayuno hasta las once.[:]\n\n" . whole('The tour shows the harbor.', 'Die Führung zeigt den Hafen.', 'La visita enseña el puerto.') . "\n\ninfo@x.test\n\n[:en]Dogs are welcome.[:es]Se admiten perros.[:]\n\n" . whole('See you soon!', 'Bis bald!', 'Hasta pronto!');
foreach (array('without an edit' => array(), 'and the address deleted' => array("info@x.test\n\n\n\n" => '')) as $t25_name => $t25_edit) {
	$merged = $t18_trip(row($t25_hidden), function($readable) use ($t25_edit) { return str_replace("\n\n\n\n", "\r\n\r\n", strtr($readable, $t25_edit)); });
	check("German lacks two paragraphs, only blank lines go in the visual editor, $t25_name: no two paragraphs are joined in the others", array($t25_edit ? array('shared de') : array(), 0, 1), array($t24_ask($merged), preg_match('~\.(?=[A-Z])|4(?=[A-Z])|\.info|test[A-Z]~', texts($merged)['en']), substr_count(texts($merged)['es'], 'info@x.test')));
}
$t25_last = whole('Opening times', 'Öffnungszeiten', 'Horario') . "\n\ninfo@x.test\n\n[:en]Dogs are welcome.[:es]Se admiten perros.[:]";
$merged = $t18_trip(row($t25_last), function($readable) { return preg_replace('~\n{3,}~', "\n\n", $readable) . "\n\nTel. 555 1234"; }, array('loose' => 'all'));
check('German has no last paragraph, and one for all is added below everything: it is the last one in each', array("Opening times\n\ninfo@x.test\n\nDogs are welcome.\n\nTel. 555 1234", "Öffnungszeiten\n\ninfo@x.test\n\nTel. 555 1234"), array(trim(texts($merged)['en']), trim(texts($merged)['de'])));
update_option('qtranslate_default_language', 'en'); qtrad_reset_config();
$t25_was = "[:en]<h2>Opening times</h2>[:de]<h2>Öffnungszeiten</h2>[:es]<h2>Horario</h2>[:]\n\nTel. 555 1234\n\n$t25_eat"; $t25_then = str_replace('555 1234', '555 1234 (mornings only)', $t25_was);
$t25_saved = "[:en]<h2>Opening times</h2>\r\nTel. 555 1234\r\n\r\nBreakfast until eleven.[:de]<h2>Öffnungszeiten</h2>\n\nTel. 555 1234\n\nFrühstück bis elf.[:es]<h2>Horario</h2>\n\nTel. 555 1234\n\nDesayuno hasta las once.[:]";
$t25_later = qtrad_readable_later($t25_saved, $t25_was, $t25_then);
check('Only saved again in the visual editor: the answer is still possible', array(1, 1, 1), null === $t25_later ? null : array_map(function($lang) use ($t25_later) { return substr_count(qtrad_readable_text(qtrad_language_blocks($t25_later), $lang)['text'], '(mornings only)'); }, array('en', 'de', 'es')));
$t25_two = '[:en]One. [:de]<h2>Zwei</h2>' . "\n\nDrei.[:]"; $t25_none = '[:en]One. [:]';
check('A language is to be taken out, and its text was only saved again in the visual editor: it is taken out', array(true, false), array(strpos((string) qtrad_readable_later("[:en]One. [:de]<h2>Zwei</h2>\r\nDrei.[:]", $t25_two, $t25_none), 'One.') !== false, strpos((string) qtrad_readable_later("[:en]One. [:de]<h2>Zwei</h2>\r\nDrei.[:]", $t25_two, $t25_none), 'Drei') !== false));
check('  and with a word changed in it: not possible', null, qtrad_readable_later("[:en]One. [:de]<h2>Zwei</h2>\r\nDrei und vier.[:]", $t25_two, $t25_none));
$t25_table = function($one, $two, $head) { return "<table>\n<tbody>\n<tr><td>$one</td><td>31 €</td></tr>\n<tr><td>$two</td><td>47 €</td></tr>\n</tbody>\n</table>\n\n<h2>$head</h2>"; }; $t25_ul = function($one, $two) { return "<ul>\n \t<li>$one</li>\n \t<li>$two</li>\n</ul>\n\n"; };
$t25_product = row(whole($t25_table('Late checkout', 'Our kitchen', 'Sea view'), $t25_table('Späte Abreise', 'Unsere Küche', 'Meerblick'), $t25_table('Salida tardía', 'Nuestra cocina', 'Vista al mar')), 'T', whole($t25_ul('Half board', 'Book now') . "Every room has a desk and a quiet corner.\n\nThe museum shop sells postcards and old maps.", $t25_ul('Halbpension', 'Jetzt buchen') . "Jedes Zimmer hat einen Schreibtisch und eine ruhige Ecke.\n\nIm Museumsladen gibt es Postkarten und alte Karten.", $t25_ul('Media pensión', 'Reservar ahora') . "Cada habitación tiene escritorio y un rincón tranquilo.\n\nLa tienda del museo vende postales y mapas antiguos."), 'product');
$merged = $t18_trip($t25_product, function($readable) { return preg_replace(array('~(?<=<tr>|</td>)(?=<)~', '~\n\n(?=<(?:table|h[23]|ul|div)\b)~', '~(</(?:h[23]|ul|table)>)\n\n~', '~\n\n(?=</details>)~', '~(?=<summary)~', '~\n(?=</div>)~'), array("\n", "\n", "$1\n", "\n", "\n", ''), str_replace(array('La tienda del', 'mapas antiguos.'), array('La tienda nueva del', "mapas antiguos.\n\nTambién libros."), $readable)); }, array('part' => 'post_content'));
check('The short description and the text behind it are no longer told apart, saved in the visual editor: told apart again, and nothing is glued', array(array(), 1, 0), array($merged['questions'], substr_count(texts($merged)['es'] . texts($merged, 'post_excerpt')['es'], 'La tienda nueva del'), preg_match('~\SLa tienda~', texts($merged)['es'])));
check('  but not when the number was changed since', null, qtrad_readable_later(str_replace('555 1234', '555 1299', $t25_saved), $t25_was, $t25_then));

$t25_saw = function($readable) { return preg_replace(array('~(?<=<tr>|</td>)(?=<)~', '~\n\n(?=<(?:table|h[23]|ul|div)\b)~', '~(</(?:h[23]|ul|table)>)\n\n~', '~\n(?=<li>)~'), array("\n", "\n", "$1\n", "\n \t"), $readable); };
$t25_cut = function($readable, $top, $german) { $at = strpos($readable, 'qtrad-lang-de'); return strtr(substr($readable, 0, $at), $top) . substr_replace(substr($readable, $at), strtr(substr($readable, $at, strpos($readable, '</details>', $at) - $at), $german), 0, strpos($readable, '</details>', $at) - $at); };
$t25_ul3 = function($one, $two) { return "<ul>\n<li>$one: 12 €</li>\n<li>Paella: 14 €</li>\n<li>$two: 5 €</li>\n</ul>"; };
$t25_para = whole('<h2>Prices</h2>', '<h2>Preise</h2>', '<h2>Precios</h2>') . "\n\n" . whole($t25_ul3('Breakfast', 'Dogs'), $t25_ul3('Frühstück', 'Hunde'), $t25_ul3('Desayuno', 'Perros')) . "\n\nTel. 952 123 456\n\n" . whole('We show you the old town.', 'Wir zeigen die Altstadt.', 'Mostramos el casco antiguo.') . "\n\n" . whole('See you soon!', 'Bis bald!', 'Hasta pronto!');
$merged = $t18_trip(row($t25_para), function($readable) use ($t25_saw, $t25_cut) { return $t25_saw($t25_cut($readable, array("<li>Dogs" => "<li>Cava: 3 €</li>\n<li>Dogs"), array())); }, array('shared' => 'all'));
check('A new item, each language with a list of its own, saved in the visual editor: as in the text tab, an item of the English list, and none stands outside a list', array(array(), 1, 0, 0), array($t24_ask($merged), substr_count(texts($merged)['en'], '<li>Cava: 3 €</li>'), preg_match('~</ul>\s*<li>~', texts($merged)['de']), preg_match('~</ul>\s*<li>~', texts($merged)['es'])));
$merged = $t18_trip(row($t25_para), function($readable) use ($t25_saw, $t25_cut) { return $t25_saw($t25_cut($readable, array("\n\nSee you" => "\n\n<h3>Cava Brut</h3>\n\nSee you"), array("Wir zeigen die Altstadt.\n\n" => ''))); }, array('shared' => 'all'));
check('A new heading between two paragraphs of English, German has deleted one of its own: as in the text tab', array(array(), 1, 0, 0, 0), array($t24_ask($merged), substr_count(texts($merged)['en'], '<h3>Cava Brut</h3>'), substr_count(texts($merged)['de'], 'Cava'), substr_count(texts($merged)['es'], 'Cava'), substr_count(texts($merged)['de'], 'Altstadt')));
$t25_sheet = '<h2>' . whole('Prices', 'Preise', 'Precios') . "</h2>\n\n<table>\n<tbody>\n<tr><td>" . whole('Soup', 'Suppe', 'Sopa') . "</td><td>5 €</td></tr>\n<tr><td>Paella</td><td>14 €</td></tr>\n</tbody>\n</table>\n\n<p>" . whole('Closed on Mondays.', 'Montags geschlossen.', 'Cerrado los lunes.') . "</p>\n\n<p>" . whole('Opening hours', 'Öffnungszeiten', 'Horario') . ": 9:00\ninfo@x.test</p>";
$merged = $t18_trip(row($t25_sheet), function($readable) use ($t25_cut) { return preg_replace('~(<h2>Preise</h2>)\s*(<table>.*?</table>)~s', "$2\n\n$1", $t25_cut($readable, array('<h2>Prices</h2>' => '<p>Prices</p>', "9:00\n" => "9:00\nCava Brut\n"), array()), 1); }, array('shared' => 'all', 'moved' => 'all'));
check('The heading becomes a paragraph for all, German has moved it below the table: no paragraph around the table', array(1, 0), array(substr_count(texts($merged)['de'], 'Preise'), preg_match('~<p>(?:(?!</p>).)*<table~s', texts($merged)['de'])));
$merged = $t18_trip(row($t25_sheet), function($readable) use ($t25_cut) { return preg_replace('~(<h2>Preise</h2>)\s*(<table>.*?</table>)~s', "$2\n\n$1", $t25_cut($readable, array('<h2>Prices</h2>' => '<p>Prices</p>'), array()), 1); }, array('shared' => 'all'));
check('The same without another change: the heading below the table is a paragraph too, and nothing is asked again', array(true, array('shared en')), array(strpos(texts($merged)['de'], '<p>Preise</p>') !== false, $t24_ask($merged)));
$t25_go = function($alt, $one, $two, $three) { return "<img src=\"http://x.test/burg.jpg\" alt=\"$alt\" />\n<p>$one</p>\n<p>$two: 25 €</p>\n<p>Málaga – Ronda</p>\n<p>$three</p>\n[gallery ids=\"1,2,3\"]"; };
$t25_trip = whole($t25_go('Castle', 'We show you the old town.', 'Price', 'Bring good shoes.'), $t25_go('Burg', 'Wir zeigen die Altstadt.', 'Preis', 'Gute Schuhe mitbringen.'), $t25_go('Castillo', 'Mostramos el casco antiguo.', 'Precio', 'Traiga buen calzado.'));
$merged = $t18_trip(row($t25_trip), function($readable) use ($t25_cut) { return $t25_cut($readable, array("<p>Bring good shoes.</p>\n[gallery ids=\"1,2,3\"]" => "[gallery ids=\"1,2,3\"]\n<p>Bring good shoes.</p>"), array('<img' => "<p>Ganz neu.</p>\n<img")); }, array('moved' => 'all', 'shared' => 'all'));
check('A gallery moved up for all, German has a new first paragraph: the gallery is once in each', array(1, 1, 1), array(substr_count(texts($merged)['en'], '[gallery'), substr_count(texts($merged)['de'], '[gallery'), substr_count(texts($merged)['es'], '[gallery')));
$t25_tail = whole('Opening times', 'Öffnungszeiten', 'Horario') . "\n\ninfo@x.test\n\n[:de]Hunde sind willkommen.[:es]Se admiten perros.[:]";
$merged = $t18_trip(row($t25_tail), function($readable) { return preg_replace('~\s+info@x\.test\s+(?=<div)~', "\n\n", $readable, 1); }, array('shared' => 'all'));
check('The last line of the English page is deleted, above a paragraph English does not have: the one before it is not glued to that', "Öffnungszeiten\n\nHunde sind willkommen.", trim(texts($merged)['de']));
$t25_call = "[:de]Rufen Sie an[:es]Llame[:]\ninfo@x.test\n\n$t25_eat"; $merged = $t18_trip(row($t25_call), 'ltrim');
check('A line end at the start of the English page goes when it is saved: the original stays as it was', array(array(), $t25_call), array($t24_ask($merged), $merged['fields']['post_content']));
$merged = $t18_trip(row($t25_menu), function($readable) use ($t25_cut) { return $t25_cut($readable, array("\n<li>Dogs: 5 €</li>" => ''), array()); }, array());
check('A list item with a common price is deleted: the question shows the whole list', array('<ul>', '</ul>'), array(substr(trim($merged['questions'][0]['old']), 0, 4), substr(trim($merged['questions'][0]['old']), -5)));
$merged = $t18_trip(row("[:de]Hunde sind willkommen.[:es]Se admiten perros.[:]\n\nTel. 555 1234\n\n" . whole('<h2>Prices</h2>', '<h2>Preise</h2>', '<h2>Precios</h2>')), function($readable) use ($t25_saw) { return ltrim($t25_saw($readable)); }, array('shared' => 'all'));
check('English has no first paragraph, the page is only saved in the visual editor: the common line below is not glued to it', array("Hunde sind willkommen.\n\nTel. 555 1234\n<h2>Preise</h2>", "Se admiten perros.\n\nTel. 555 1234\n<h2>Precios</h2>"), array(texts($merged)['de'], texts($merged)['es']));
$t25_was = "[:en]A.\n\n<h2>B</h2>\n\nDogs are welcome in the hotel.[:]"; $t25_then = "[:en]A.\n\n<h2>B</h2>\nDogs are not welcome in the hotel.[:]";
check('An answer that joins two paragraphs, the text only saved again in the visual editor: possible', "[:en]A.\r\n\r\n<h2>B</h2>\r\nDogs are not welcome in the hotel.[:]", qtrad_readable_later("[:en]A.\r\n<h2>B</h2>\r\nDogs are welcome in the hotel.[:]", $t25_was, $t25_then));
// The twenty-sixth review.
$t26_top = function($pairs) { return function($readable) use ($pairs) { $at = strpos($readable, 'qtrad-lang-de'); return strtr(substr($readable, 0, $at), $pairs) . substr($readable, $at); }; };
$t26_hotel = whole('We are a small hotel.', 'Wir sind ein kleines Hotel.', 'Somos un hotel pequeño.');
$t26_big = '<p><img src="data:image/png;base64,' . str_repeat('iVBORw0KGgo', 6000) . '" alt="" /></p>';
$merged = $t18_trip(row("<p>$t26_hotel</p>\n\n$t26_big\n\n<p>Tel. 952 123 456</p>\n\n<p>$t25_eat</p>"), function($readable) use ($t26_big) { return str_replace(array("$t26_big\n\n", 'kleines'), array('', 'feines'), $readable); }, array('shared' => 'all'));
check('A picture of 60 KB written into the page is deleted, and a German word is another one: both, in each language', array(0, 0, 0, true), array(substr_count(texts($merged)['en'], 'base64'), substr_count(texts($merged)['de'], 'base64'), substr_count(texts($merged)['es'], 'base64'), strpos(texts($merged)['de'], 'Wir sind ein feines Hotel.') !== false));
check('A piece of text is found as whole words only', array(array(array(6, 9)), array(array(0, 3)), array()), array(qtrad_readable_stands('Zimt, Zim', 'Zim'), qtrad_readable_stands('20 €, 1.20 €', '20 €') ? array(array(0, 3)) : array(), qtrad_readable_stands('Tür Türe', 'ür')));
$merged = $t18_trip(row("[:en]We are small.\n\n<h2>Prices</h2>[:de]Wir sind klein.\n\n<h2>Preise</h2>\n\nBis bald![:es]Somos pequeños.\n\n<h2>Precios</h2>\n\nHasta pronto.[:]\n\nTel. 952 123 456"), $t25_saw);
check('German has a paragraph more below the last heading, only saved in the visual editor: it is not glued to the common line', array(1, 1), array(preg_match('~Bis bald!\n\nTel~', texts($merged)['de']), preg_match('~Hasta pronto\.\n\nTel~', texts($merged)['es'])));
$merged = $t18_trip(row("[:en]We are small.\n\n<h2>Prices</h2>[:de]Wir sind klein.[:es]Somos pequeños.\n\n<h2>Precios</h2>[:]\n\nTel. 952 123 456"), function($readable) use ($t25_saw) { return str_replace('952 123 456', '951 999 000', $t25_saw($readable)); }, array('shared' => 'all'));
check('German lacks the last heading, and the number is a new one: not glued either', 1, preg_match('~klein\.\n\nTel\. 951 999 000~', texts($merged)['de']));
$t26_moved = "$t26_hotel\n\nTel. 952 123 456\n\n" . whole("Bring good shoes.\n\nSee you soon!", "Gute Schuhe mitbringen.\n\nBis bald!", "Traiga buen calzado.\n\nHasta pronto.");
$merged = $t18_trip(row($t26_moved), $t26_top(array("Tel. 952 123 456\n\n" => '', "shoes.\n\n" => "shoes.\n\nTel. 951 999 000\n\n")), array('moved' => 'all', 'shared' => 'all'));
check('A phone line is moved and gets another number: it is asked, and nothing disappears', array(array('moved en'), true, true), array($t24_ask($merged), strpos(texts($merged)['de'], 'Tel. 951 999 000') !== false, strpos(texts($merged)['es'], 'Tel. 951 999 000') !== false));
foreach (array('all', 'en') as $answer) {
    $merged = $t18_trip(row("$t26_hotel\n\n$t25_img\n\n" . whole('Bring good shoes.', "Gute Schuhe mitbringen.\n\nBis bald!", "Traiga buen calzado.\n\nHasta pronto.") . "\n\nTel. 952 123 456"), $t26_top(array("$t25_img\n\nBring good shoes.\n\n" => '')), array('shared' => $answer));
    check("A picture and a paragraph are deleted where German has one more, answer $answer: that one stays, and \"all\" is not offered", array(false, true), array(in_array('all', $merged['questions'][0]['answers'], true), strpos(texts($merged)['de'], 'Bis bald!') !== false));
}
$merged = $t18_trip(row("$t26_hotel\n\nTel. 952 123 456\n\n" . whole('<h2>Prices</h2>', '<h2>Preise</h2>', '<h2>Precios</h2>')), function($readable) use ($t25_saw) { return $t25_saw(str_replace('kleines Hotel.', 'kleines Hotel. Sehr ruhig.', $readable)); });
check('Words at the end of a German paragraph above a common line, saved in the visual editor: the line stays a paragraph', 1, preg_match('~Sehr ruhig\.\n\nTel~', texts($merged)['de']));
$t26_first = "[:de]Nur auf Deutsch.[:es]Solo en castellano.[:]\n\n" . whole('<h2>Prices</h2>', '<h2>Preise</h2>', '<h2>Precios</h2>') . "\n\n$t26_hotel";
$merged = $t18_trip(row($t26_first), function($readable) use ($t25_saw) { return "Fresh towels daily.\n" . ltrim($t25_saw($readable)); }, array('shared' => 'all'));
check('A new paragraph at the top for all, German has one there that English lacks: they stay apart', 1, preg_match('~Nur auf Deutsch\.\n\nFresh towels daily\.\n~', texts($merged)['de']));
foreach (array('below' => array("</div>\n<!-- /wp:html --></details>", "</div>\n<!-- /wp:html -->\n\n<!-- wp:paragraph -->\n<p>Neu dabei.</p>\n<!-- /wp:paragraph --></details>"), 'above' => array("</summary><!-- wp:html", "</summary><!-- wp:paragraph -->\n<p>Neu dabei.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:html"), 'below, an HTML block' => array("</div>\n<!-- /wp:html --></details>", "</div>\n<!-- /wp:html -->\n\n<!-- wp:html -->\n<div>Neu dabei.</div>\n<!-- /wp:html --></details>")) as $where => $pair) {
    $merged = $t18_trip(row("<!-- wp:paragraph -->\n<p>$t26_hotel</p>\n<!-- /wp:paragraph -->"), function($readable) use ($pair) { return preg_replace('~' . preg_quote($pair[0], '~') . '~', str_replace('$', '\\$', $pair[1]), $readable, 1); });
    check("A block $where the locked boxes of an accordion: it is in the German text, and the boxes are not", array(true, 0, 0), array(strpos(texts($merged)['de'], 'Neu dabei.') !== false, substr_count($merged['fields']['post_content'], '"lock"'), substr_count($merged['fields']['post_content'], 'dir="ltr"')));
}
// The twenty-seventh review.
$t27_p = function($text) { return "<!-- wp:paragraph -->\n<p>$text</p>\n<!-- /wp:paragraph -->"; };
$t27_page = $t27_p($t26_hotel) . "\n\n" . $t27_p('Tel. 952 123 456') . "\n\n" . $t27_p($t25_eat);
foreach (array('both' => '~(<!-- wp:details (?:(?!-->).)*qtrad-lang-de.*<!-- /wp:details -->)~s', 'German' => '~(<!-- wp:details (?:(?!-->).)*qtrad-lang-de.*?<!-- /wp:details -->)~s') as $which => $pattern) {
    $merged = $t18_trip(row($t27_page), function($readable) use ($pattern) { return preg_replace($pattern, "<!-- wp:details -->\n<details class=\"wp-block-details\"><summary>Translations</summary>\$1</details>\n<!-- /wp:details -->", str_replace(array('kleines', 'pequeño'), array('feines', 'grande'), $readable), 1); });
    check("Somebody's own accordion around ours ($which): each edit is in its language, and nothing is asked", array(array(), true, true, 0), array($merged['questions'], strpos(texts($merged)['de'], 'feines') !== false && strpos(texts($merged)['de'], 'grande') === false, strpos(texts($merged)['es'], 'grande') !== false && strpos(texts($merged)['es'], 'feines') === false, substr_count(implode('', $merged['fields']), 'details')));
}
$merged = $t18_trip(row($t27_page), function($readable) { return preg_replace('~</div>\n<!-- /wp:html --></details>~', "</div>\n<!-- /wp:html -->\n\n<!-- wp:html -->\n<div class=\"warn\">\n<!-- /wp:html -->\n\n<!-- wp:paragraph -->\n<p>Neu dabei.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:html -->\n</div>\n<!-- /wp:html --></details>", $readable, 1); });
check("Somebody's own pair of HTML blocks below ours: that pair stays, ours does not", array(0, 1, 1), array(substr_count($merged['fields']['post_content'], '"lock"'), substr_count(texts($merged)['de'], '<div class="warn">'), substr_count(texts($merged)['de'], '</div>')));
$t27_both = $t27_p('Kurze Worte.') . "\n\n" . $t27_p('Wir sind ein kleines Hotel.');
foreach (array('group' => array("<!-- wp:group -->\n<div class=\"wp-block-group\">", "</div>\n<!-- /wp:group -->"), 'quote' => array("<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\">", "</blockquote>\n<!-- /wp:quote -->"), 'paragraph' => null) as $kind => $box) {
    $put = $box ? $box[0] . $t27_both . $box[1] : $t27_p('Kurze Worte. Wir sind ein kleines Hotel.');
    $merged = $t18_trip(row($t27_page, 'T', $t27_p(whole('Short words.', 'Kurze Worte.', 'Palabras cortas.')), 'product'), function($readable) use ($t27_both, $put) { return str_replace($t27_both, $put, $readable); });
    check("The German short description and the first paragraph are one $kind now: it is asked, and neither is cut in half", array(array('part de'), true, true), array($t24_ask($merged), strpos(json_encode($merged['fields']['post_excerpt'], 320), 'Kurze Worte.') !== false, qtrad_readable_is_balanced(texts($merged)['de'])));
}
$t27_book = whole('Please book early in summer.', 'Bitte im Sommer früh buchen.', 'En verano reserve con tiempo.');
$t27_img8 = str_replace(array('src="', '.jpg'), array('src="', '-2.jpg'), $t25_img);
foreach (array('a phone line with another label and number' => array('Tel. 952 123 456', 'Phone 611 999 000', 'Please book early in summer.'), 'a phone line, and a word in the paragraph it passes' => array('Tel. 952 123 456', 'Tel. 952 999 000', 'Please book very early in summer.'), 'an address' => array('Calle Real 5, 29610 Ojén', 'Plaza Mayor 3, 29601 Marbella', 'Please book early in summer.'), 'a picture, and a word in the paragraph it passes' => array($t25_img, $t27_img8, 'Please book very early in summer.')) as $what => $one) {
    $merged = $t18_trip(row("$t26_hotel\n\n$one[0]\n\n$t27_book\n\nHotel Sol, Ojén"), $t26_top(array("$one[0]\n\nPlease book early in summer." => "$one[2]\n\n$one[1]")));
    check("Moved and replaced, $what: it is asked, and until then the other languages keep the old one", array(true, true, true), array((bool) $merged['questions'], strpos(texts($merged)['de'], $one[0]) !== false, strpos(texts($merged)['es'], $one[0]) !== false));
}
$merged = $t18_trip(row("$t26_hotel\n\nTel. 952 123 456\n\n$t27_book\n\nHotel Sol, Ojén"), $t26_top(array("Tel. 952 123 456\n\nPlease book early in summer." => "Please book early in summer.\n\nDogs are welcome.")));
check('A phone line deleted, and something else written below: no question', array(array(), false), array($merged['questions'], strpos(texts($merged)['de'], 'Tel.') !== false));
foreach (array('h2', 'blockquote', 'p') as $t27_tag) {
    $t27_in = function($text) use ($t27_tag) { return "<$t27_tag>$text</$t27_tag>"; };
    $t27_old = "Tel. 952 123 456\n\n" . whole($t27_in('Our hotel'), $t27_in('Unser Hotel'), $t27_in('Nuestro hotel'));
    $t27_now = "[:en]Tel. 952 123 456\r\n" . $t27_in('Our hotel') . "[:de]Tel. 952 123 456\n\n" . $t27_in('Unser Hotel') . "[:es]Tel. 952 123 456\n\n" . $t27_in('Nuestro hotel') . '[:]';
    $t27_new = texts(array('questions' => array(), 'fields' => array('post_content' => (string) qtrad_readable_later($t27_now, $t27_old, 'Tel. 952 123 456'))));
    check("All languages lose their only own text ($t27_tag), saved in the editor before the answer: what they have in common stays", array('Tel. 952 123 456', 'Tel. 952 123 456', 'Tel. 952 123 456'), array_map('trim', array($t27_new['en'], $t27_new['de'], $t27_new['es'])));
    $t27_new = qtrad_readable_later($t27_now, $t27_old, 'Tel. 952 123 456', true);
    check("The same, a second try ($t27_tag): it is not clear, or the text stays", true, null === $t27_new || 3 === substr_count($t27_new, 'Tel. 952 123 456'));
    check("The same, but German was edited since ($t27_tag): its words are not lost", true, null === ($t27_new = qtrad_readable_later(str_replace('Unser Hotel', 'Unser neues Hotel', $t27_now), $t27_old, 'Tel. 952 123 456')) || strpos($t27_new, 'neues') !== false);
}
$t27_table = function($a, $b) { return "<table>\n<tbody>\n<tr><td>$a</td><td>31 €</td></tr>\n<tr><td>$b</td><td>47 €</td></tr>\n</tbody>\n</table>"; };
$t27_saved = function($readable) use ($t25_saw) {
    $readable = str_replace(array('<tr><td>', '</td><td>', '</td></tr>'), array("<tr>\n<td>", "</td>\n<td>", "</td>\n</tr>"), $readable);
    $readable = preg_replace(array('~\s*(<(?:table|h2|ul|div|img|summary|/?details)\b)~', '~(</(?:h2|ul|table|summary)>|<img[^>]*>)\s*~', '~</details>\s*</div>~'), array("\n$1", "$1\n", '</details></div>'), $readable);
    return str_replace("\n", "\r\n", trim(preg_replace('~\n{3,}~', "\n\n", $readable)));
};
foreach (array(array('<h2>Transfer</h2>', '<h2>Fahrten</h2>', '<h2>Traslado</h2>'), array("<ul>\n \t<li>Late checkout</li>\n</ul>", "<ul>\n \t<li>Späte Abreise</li>\n</ul>", "<ul>\n \t<li>Salida</li>\n</ul>")) as $t27_n => $t27_short) {
    $merged = $t18_trip(row(whole("The last bus leaves shortly after midnight.\n\n" . $t27_table('Boat', 'Book'), "Der letzte Bus fährt kurz nach Mitternacht.\n\n" . $t27_table('Boot', 'Buchen'), "El último autobús sale poco después de medianoche.\n\n" . $t27_table('Barco', 'Reservar')) . "\n\n$t25_img\n\n" . whole('<h2>Tennis court</h2>', '<h2>Tennisplatz</h2>', '<h2>Pista de tenis</h2>'), 'T', whole($t27_short[0], $t27_short[1], $t27_short[2]), 'product'), function($readable) use ($t27_saved) { return $t27_saved(str_replace('Der letzte Bus', "Jeden Tag frisch.\n\nDer letzte Bus", $readable)); });
    check("A new first paragraph in the German text of a product, below its short description ($t27_n), saved in the visual editor: it is a paragraph", array(1, 1), array(preg_match('~Jeden Tag frisch\.\r?\n[ \t]*\r?\nDer letzte Bus~', texts($merged)['de']), preg_match('~Fahrten|Abreise~', texts($merged, 'post_excerpt')['de'])));
}
// The twenty-eighth review.
$t28_glued = function($text) { return preg_match('~[^\s>]\s?(?:Rufen Sie|Bitte sehr|Tel\. 952)|(?:Rufen Sie uns an\.|/>)[ \t]*\r?\n?(?=[^\s<])~u', $text); };
foreach (array('heading' => array('<h2>Contact</h2>', '<h2>Kontakt</h2>', '<h2>Contacto</h2>'), 'quote' => array('<blockquote>Welcome.</blockquote>', '<blockquote>Willkommen.</blockquote>', '<blockquote>Bienvenidos.</blockquote>')) as $t28_n => $t28_e) {
    foreach (array('Tel. 952 123 456', $t25_img) as $t28_common) {
        $merged = $t18_trip(row(whole($t28_e[0], $t28_e[1], $t28_e[2]) . "\n\n$t28_common"), function($readable) use ($t27_saved, $t28_e) { return $t27_saved(str_replace($t28_e[1], "$t28_e[1]\n\nRufen Sie uns an.\n\n", $readable)); });
        check("A new German paragraph below its $t28_n, a line for all follows, saved in the visual editor: a paragraph of its own", array(1, array(), false), array(preg_match('~Rufen Sie uns an\.\r?\n\r?\n' . preg_quote(substr($t28_common, 0, 8), '~') . '~', texts($merged)['de']), $merged['questions'], strpos(texts($merged)['es'], 'Rufen')));
    }
}
$merged = $t18_trip(row("[:en]<h2>Contact</h2>\n\n[gallery ids=\"1,2\"]\n\n<h2>Hours</h2>[:de]<h2>Kontakt</h2>\n\n[gallery ids=\"1,2\"]\n\n<h2>Zeiten</h2>[:es]<h2>Contacto</h2>\n\n[gallery ids=\"1,2\"]\n\n<h2>Horario</h2>[:]"), function($readable) use ($t27_saved) { return $t27_saved(str_replace('<h2>Zeiten</h2>', "\n\nRufen Sie uns an.\n\n<h2>Zeiten</h2>", $readable)); });
check('The same above the second heading of a page with one text per language and a gallery between: not glued to the gallery', 1, preg_match('~Rufen Sie uns an\.\r?\n\r?\n(?:\[gallery|<h2>Zeiten)~', preg_replace('~(?<=\n)\n(?=\n)~', '', texts($merged)['de'])));
$t28_last = row(whole('Welcome.', 'Willkommen.', 'Bienvenidos.') . "\n\n$t25_img\n\n" . whole('Please book early.', 'Bitte früh buchen.', 'Reserve con tiempo.'));
foreach (array(false, true) as $t28_visual) {
    $merged = $t18_trip($t28_last, function($readable) use ($t27_saved, $t28_visual) { $readable = str_replace(array("\n\nPlease book early.", 'Bitte früh'), array('', 'Bitte sehr früh'), $readable); return $t28_visual ? $t27_saved($readable) : $readable; }, array('shared' => 'all'));
    check('The last paragraph deleted for all, and edited in German' . ($t28_visual ? ', visual editor' : '') . ': it stays a paragraph below the picture', array(1, false), array(preg_match('~/>\r?\n\r?\nBitte sehr früh buchen\.~', texts($merged)['de']), strpos(texts($merged)['es'], 'Reserve')));
}
$merged = trip(row(whole("Hours.\n\nCall us.", "Zeiten.\n\nRufen Sie an.", "Horario.\n\nLlame.") . "\n\nTel. 952 123 456"), function(&$now) { $now['post_content'] = str_replace("\n\nTel. 952", "\nTel. 952", $now['post_content']); });
check('A blank line on top made a line end between two lines of text: that is meant, and nothing puts it back', array(0, 0), array(preg_match('~\n\nTel\.~', texts($merged)['en']), $merged['questions'] ? 0 : preg_match('~\n\nTel\.~', texts($merged)['de'])));
$t28_bag = row(whole("<h2>The bag is light.</h2>\n\nOrder now.", "<h2>Die Tasche ist leicht.</h2>\n\nJetzt bestellen.", "<h2>El bolso es ligero.</h2>\n\nPida ahora."), 'T', whole('Handmade.', 'Handgemacht.', 'Hecho a mano.'), 'product');
$t28_list = row(whole("The bag is light.\n\nOrder now.", "Die Tasche ist leicht.\n\nJetzt bestellen.", "El bolso es ligero.\n\nPida ahora."), 'T', whole("<ul>\n<li>Leather</li>\n</ul>", "<ul>\n<li>Leder</li>\n</ul>", "<ul>\n<li>Cuero</li>\n</ul>"), 'product');
foreach (array(array($t28_bag, 'ist leicht', 'ist sehr leicht', 'Handgemacht'), array($t28_list, 'ist leicht', 'ist sehr leicht', 'Leder'), array($t28_list, 'Jetzt', 'Bitte jetzt', 'Leder'), array($t28_bag, 'Die Tasche ist leicht', 'Die Tasche ist nicht schwer, sondern leicht', 'Handgemacht')) as $t28_n => $t28_case) {
    $merged = $t18_trip($t28_case[0], function($readable) use ($t27_saved, $t28_case) { return $t27_saved(str_replace($t28_case[1], $t28_case[2], $readable)); });
    check("A German word edited beside the border of the short description, visual editor ($t28_n): not asked, and each stays in its field", array(array(), 1, 0, 1, 0), array($merged['questions'], substr_count(texts($merged)['de'], $t28_case[2]), substr_count(texts($merged)['de'], $t28_case[3]), substr_count(texts($merged, 'post_excerpt')['de'], $t28_case[3]), substr_count(texts($merged, 'post_excerpt')['de'], $t28_case[2])));
}
foreach (array('a new paragraph at the border' => array('Handgemacht.', "Handgemacht.\n\nGanz neu."), 'joined' => array("Handgemacht.\n\n<h2>Die Tasche ist leicht.</h2>", 'Handgemacht. Die Tasche ist leicht.'), 'in one group' => array("Handgemacht.\n\n<h2>Die Tasche ist leicht.</h2>\n\nJetzt bestellen.", "<div>Handgemacht.\n\n<h2>Die Tasche ist leicht.</h2>\n\nJetzt bestellen.</div>")) as $t28_n => $t28_case) {
    $merged = $t18_trip($t28_bag, function($readable) use ($t27_saved, $t28_case) { return $t27_saved(str_replace($t28_case[0], $t28_case[1], $readable)); });
    check("  and with $t28_n: nothing lost, and no half in the wrong field without a question", true, (bool) array_filter($merged['questions'], function($question) { return $question['reason'] === 'part'; }) || (substr_count(texts($merged, 'post_excerpt')['de'], 'Handgemacht') === 1 && strpos(texts($merged, 'post_excerpt')['de'], 'Tasche') === false && substr_count(texts($merged)['de'], 'Die Tasche ist leicht') === 1));
}
check('Where the short description ends, line by line', array(null, null, strlen("One.\nTwo two.\n"), 0), array(qtrad_readable_border_line('One.', 'Three.', "One.\nNew.\nThree."), qtrad_readable_border_line("One.\n\nTwo.", '<h2>Three</h2>', "One.\n<h2>Three</h2>\nTwo."), qtrad_readable_border_line("One.\n\nTwo.", '<h2>Three</h2>', "One.\nTwo two.\n<h2>Three</h2>"), qtrad_readable_border_line("One.", '<h2>Three</h2>', "<h2>Three</h2>")));
foreach (array('14 €' => '16 €', '25 %' => '30 %', '2026' => '2027') as $t28_was => $t28_is) {
    $merged = $t18_trip(row(whole('Welcome.', 'Willkommen.', 'Bienvenidos.') . "\n\n$t28_was\n\n" . whole('Book early.', 'Früh buchen.', 'Reserve ya.') . "\n\n" . whole('Bye.', 'Tschüss.', 'Adiós.')), function($readable) use ($t28_was, $t28_is) { return str_replace(array("$t28_was\n\nBook early.", "Book early.\n\nBye."), array('Book early.', "Book early.\n\n$t28_is\n\nBye."), $readable); });
    check("A number for all moved and changed ($t28_was): asked", array('moved'), array_column($merged['questions'], 'reason'));
}
check('Dates and a name with @ are no new phone number or address', array(false, false, true, true), array(qtrad_readable_same_kind('Tel. 952 123 456', 'We are open from 1.5.2026 to 30.6.2026.'), qtrad_readable_same_kind('info@hotel-sol.es', 'Follow us @hotelsol.'), qtrad_readable_same_kind('Tel. 952 123 456', 'Phone 951 999 888'), qtrad_readable_same_kind('info@hotel-sol.es', 'Mail: hola@hotel-luna.es')));
foreach (array('a word edited' => array('[:de]<h2>Unser Haus</h2>' . "\n\nEin feines Hotel am Meer.", true), 'saved in the visual editor' => array('[:de]<h2>Unser Haus</h2>' . "\r\nEin kleines Hotel am Meer.", true), 'another text' => array('[:de]Seit gestern geschlossen.', false)) as $t28_n => $t28_case) {
    $t28_goal = whole("<h2>Our house</h2>\n\nA small hotel by the sea.", "<h2>Unser Haus</h2>\n\nEin kleines Hotel am Meer.", "<h2>Nuestra casa</h2>\n\nUn hotel pequeño.") . "\n\nTel. 952 123 456"; $t28_now = "[:en]<h2>Our house</h2>\n\nA small hotel by the sea.\n\nTel. 952 123 456$t28_case[0]\n\nTel. 952 123 456[:]";
    check("\"Bring it back\" when the language is there, $t28_n", $t28_case[1] ? $t28_now : null, qtrad_readable_bring_back($t28_now, $t28_goal, array('de'), true));
}
// The twenty-ninth review, and what was decided on 2026-12-27.
$t29_vis = function($text) { // The visual tab: paragraphs made by WordPress, then taken away again by its editor script.
    $text = preg_replace('~(<p [^>]*>(?:(?!</?p\b).)*)</p>~s', '$1</P>', wpautop($text)); $b = 'blockquote|ul|ol|li|table|thead|tbody|tr|th|td|h[1-6]|figure|div|p';
    $text = preg_replace(array("~\s*</($b)>\s*~", "~\s*<((?:$b)(?: [^>]*)?)>~", '~\s*<p>~', '~\s*</p>\s*~', '~\n\s+\n~', '~\s*<br ?/?>\s*~', "~\s*<((?:pre|$b)(?: [^>]*)?)>~", "~\s*</(pre|$b)>\s*~", '~<(li[^>]*)>~'), array("</$1>\n", "\n<$1>", '', "\n\n", "\n\n", "\n", "\n<$1>", "</$1>\n", " \t<$1>"), $text);
    return trim(preg_replace('~\s*</P>\s*~', "</p>\n", $text)); // Only plain paragraphs lose their tags.
};
$t29_pages = array(
    'headings' => whole('<h2>Rooms</h2>', '<h2>Zimmer</h2>', '<h2>Cuartos</h2>') . "\n\n" . whole('We have rooms.', 'Wir haben Zimmer.', 'Tenemos cuartos.') . "\n\nTel. 952 123 456\n\n" . whole('<h2>Food</h2>', '<h2>Essen</h2>', '<h2>Comida</h2>') . "\n\n" . whole('Dinner.', 'Abendessen.', 'Cena.'),
    'one text per language' => whole("<h2>Rooms</h2>\n\nWe have rooms.\n\n<ul>\n<li>One</li>\n</ul>\n\nBye.", "<h2>Zimmer</h2>\n\nWir haben Zimmer.\n\n<ul>\n<li>Eins</li>\n</ul>\n\nTschüss.", "<h2>Cuartos</h2>\n\nTenemos cuartos.\n\n<ul>\n<li>Uno</li>\n</ul>\n\nAdiós."),
    'p tags' => whole('<p>We have rooms.</p>', '<p>Wir haben Zimmer.</p>', '<p>Tenemos cuartos.</p>') . "\n\n<p>Tel. 952 123 456</p>\n\n" . whole('<p>Bye.</p>', '<p>Tschüss.</p>', '<p>Adiós.</p>'),
    'a table' => whole("<table>\n<tbody>\n<tr>\n<td>Room</td>\n<td>5 €</td>\n</tr>\n</tbody>\n</table>\n\nBye.", "<table>\n<tbody>\n<tr>\n<td>Zimmer</td>\n<td>5 €</td>\n</tr>\n</tbody>\n</table>\n\nTschüss.", "<table>\n<tbody>\n<tr>\n<td>Cuarto</td>\n<td>5 €</td>\n</tr>\n</tbody>\n</table>\n\nAdiós."),
    'a poem' => whole("Roses are red\nviolets are blue\n\nThe end.", "Rosen sind rot\nVeilchen sind blau\n\nEnde.", "Rosas rojas\nvioletas azules\n\nFin."),
);
foreach ($t29_pages as $t29_n => $t29_page) {
    $merged = $t18_trip(row($t29_page), $t29_vis);
    check("Only saved in the visual editor, $t29_n: nothing is asked, and the white space is as before", array(array(), $t29_page), array($t24_ask($merged), $merged['fields']['post_content']));
    $merged = $t18_trip(row($t29_page), function($readable) use ($t29_vis) { return $t29_vis(preg_replace('~(Tschüss|Abendessen|Ende)\.~', '$1 neu.', $readable)); });
    check("  and with a German word more: only that", array(array(), preg_replace('~(Tschüss|Abendessen|Ende)\.~', '$1 neu.', $t29_page)), array($t24_ask($merged), $merged['fields']['post_content']));
}
$t29_space = function($was, $is) { return qtrad_readable_editor_space($was, $is); };
foreach (array(
    'a line break made between two lines' => array("One.\n\nTwo.", "One.\nTwo."), 'a paragraph made of two lines' => array("One.\nTwo.", "One.\n\nTwo."), 'lines of a poem joined' => array("Roses are red\nviolets are blue\n\nEnd.", "Roses are red violets are blue\n\nEnd."),
    'a blank line in code' => array("A.\n\n<pre>a\n\nb</pre>\n\nB.", "A.\n\n<pre>a\nb</pre>\n\nB."), 'a line in a shortcode' => array("[box]\nA\n\nB\n[/box]\n\nC", "[box]\nA\nB\n[/box]\n\nC"), 'a script' => array("A.\n\n<script>a\n\nb</script>", "A.\n\n<script>a\nb</script>"),
    'a paragraph beginning in a box' => array('<div>One</div>', "<div>\n\nOne\n\n</div>"), 'a paragraph with a style of its own' => array("<p style=\"color: red\">One</p>\n\nTwo", "One\n\nTwo"), 'blocks' => array(p('One') . "\n\n" . p('Two'), p('One') . "\n" . p('Two')), 'tags that are not closed' => array("<p>One\n\nTwo", "One\n\nTwo"),
) as $t29_n => $t29_case) check("White space that means something stays as it is now: $t29_n", $t29_case[1], $t29_space($t29_case[0], $t29_case[1]));
foreach (array(
    'around a heading' => array("One.\n\n<h2>A</h2>\n\nTwo.", "One.\n<h2>A</h2>\nTwo."), 'around code' => array("One.\n\n<pre>a\n\nb</pre>\n\nTwo.", "One.\n<pre>a\n\nb</pre>\nTwo."), 'a list' => array("One.\n\n<ul>\n<li>a</li>\n<li>b</li>\n</ul>\n\nTwo.", "One.\n<ul>\n \t<li>a</li>\n \t<li>b</li>\n</ul>\nTwo."), 'p tags side by side' => array('<p>One</p><p>Two<br />three</p>', "One\n\nTwo\nthree"),
) as $t29_n => $t29_case) check("The visual editor has only written it in another way: $t29_n", $t29_case[0], $t29_space($t29_case[0], $t29_case[1]));
check('  a paragraph becomes a heading, and only that', "<p>One</p>\n\n<h2>Two</h2>\n\n<p>Three</p>", $t29_space("<p>One</p>\n\n<p>Two</p>\n\n<p>Three</p>", "One\n<h2>Two</h2>\nThree"));
check('  a heading becomes a paragraph', "One.\n\nA\n\nTwo.", $t29_space("One.\n\n<h2>A</h2>\n\nTwo.", "One.\n\nA\n\nTwo."));
// A paragraph dragged out of its accordion is never lost in its own language.
$t29_dogs = 'Los perros son bienvenidos si van atados.';
foreach (array('one text per language' => "[:en]www.casa-azul.test\n\nCasa Azul GmbH, HRB 4711[:de]www.casa-azul.test\n\nCasa Azul GmbH, HRB 4711\n\nHunde sind angeleint willkommen.[:es]www.casa-azul.test\n\nCasa Azul GmbH, HRB 4711\n\n{$t29_dogs}[:]", 'paragraph by paragraph' => "www.casa-azul.test\n\nCasa Azul GmbH, HRB 4711\n\n" . whole('Dogs are welcome on a lead.', 'Hunde sind angeleint willkommen.', $t29_dogs)) as $t29_n => $t29_page) {
    foreach (array('' => array(), ', answered "all"' => array('shared' => 'all', 'moved' => 'all', 'loose' => 'all'), ', left' => array('shared' => 'discard', 'moved' => 'discard')) as $t29_a => $t29_choose) {
        foreach (array(false, true) as $t29_head) {
            $merged = $t18_trip(row($t29_page), function($readable) use ($t29_dogs, $t29_head) { $readable = preg_replace('~\s*' . preg_quote($t29_dogs) . '~', '', $readable); $readable = preg_replace('~\s*<div class="qtrad-translations~', "\n\n$t29_dogs$0", $readable, 1); return $t29_head ? preg_replace('~^Casa Azul GmbH, HRB 4711~m', '<h2>Casa Azul GmbH, HRB 4711</h2>', $readable, 1) : $readable; }, $t29_choose);
            check('A Spanish paragraph dragged into the main text' . ($t29_head ? ', and a common line made a heading' : '') . ", $t29_n$t29_a: Spanish still has it once", 1, substr_count(texts($merged)['es'], $t29_dogs));
            check("A Spanish paragraph dragged into the main text" . ($t29_head ? ', and a common line made a heading' : '') . ", $t29_n$t29_a" . ': the post stays as it was, one entry', true, policy($merged));
        }
    }
}
$t29_wifi = whole("<ul>\n<li>Welcome to our house.</li>\n<li>Wifi 21</li>\n</ul>", "<ul>\n<li>Willkommen in unserem Haus.</li>\n<li>Wifi 24</li>\n</ul>", "<ul>\n<li>Bienvenidos a nuestra casa.</li>\n<li>Wifi 27</li>\n</ul>");
$merged = $t18_trip(row($t29_wifi), function($readable) { return str_replace(array('Wifi 27', 'Bienvenidos a', 'Wifi 21'), array('Wifi 33', 'Bienvenidos todos a', 'Wifi 27'), $readable); });
check('The same short words in two languages by chance: the Spanish edit is not taken for a dragged line', array(array(), 1, 1), array($t24_ask($merged), substr_count(texts($merged)['es'], 'Wifi 33'), substr_count(texts($merged)['es'], 'Bienvenidos todos a')));
// A tag pair is not cut apart around something for all languages.
$merged = $t18_trip(row(whole('<h2>Welcome.</h2>', '<h2>Willkommen.</h2>', '<h2>Bienvenidos.</h2>') . "\n\n$t25_img\n\n" . whole('The garden is large.', 'Der Garten ist groß.', 'El jardín es grande.')), function($readable) use ($t29_vis) { return $t29_vis(str_replace(array('<h2>Willkommen.</h2>', 'Der Garten ist groß.'), array("Willkommen.\n\n", '<h2>Der Garten ist groß.</h2>'), $readable)); });
check('Heading and paragraph exchanged in German, a picture for all between them: asked, and the picture is not in a heading', array(array('order de'), true), array($t24_ask($merged), qtrad_readable_is_sound(texts($merged)['de'])));
$merged = $t18_trip(row(whole("<h3>Care and cleaning</h3>\n\nWith a damp cloth.", "<h3>Pflege und Reinigung</h3>\n\nMit einem feuchten Tuch.", "<h3>Limpieza</h3>\n\nCon un paño húmedo."), 'T', whole('Good for children.', 'Auch für Kinder geeignet.', 'Apto para niños.'), 'product'), function($readable) { return str_replace("Auch für Kinder geeignet.\n\n<h3>Pflege und Reinigung</h3>", '<h3>Auch für Kinder geeignet.</h3>', $readable); });
check('The short description made a heading and the heading below deleted: no half of a heading in either field', array(true, true), array(qtrad_readable_is_sound(texts($merged)['de']), qtrad_readable_is_sound(texts($merged, 'post_excerpt')['de'])));
$t29_li = function($items) { return "<!-- wp:list -->\n<ul class=\"wp-block-list\">" . implode("\n\n", array_map(function($item) { return "<!-- wp:list-item -->\n<li>$item</li>\n<!-- /wp:list-item -->"; }, $items)) . "</ul>\n<!-- /wp:list -->"; };
$merged = $t18_trip(row(whole($t29_li(array('Soup', 'Ideal for the garden.', 'Good for children.')), $t29_li(array('Suppe', 'Ideal für den Garten.', 'Auch für Kinder geeignet.')), $t29_li(array('Sopa', 'Ideal para el jardín.', 'Apto para niños.')))), function($readable) use ($t29_li) { return str_replace($t29_li(array('Suppe', 'Ideal für den Garten.', 'Auch für Kinder geeignet.')), p('Neu im Angebot.') . "\n\n" . $t29_li(array('Suppe', 'Ideal für den Garten.')), $readable); });
check('A German item deleted and a paragraph put above the list: no blank line in the item before it', array(array(), 1), array($t24_ask($merged), substr_count(texts($merged)['de'], '<li>Ideal für den Garten.</li>')));
$merged = $t18_trip(row(whole('Welcome.', 'Willkommen.', 'Bienvenidos.') . "\n\n@hotelsol\n\n" . whole('Book early.', 'Früh buchen.', 'Reserve ya.') . "\n\n" . whole('Bye.', 'Tschüss.', 'Adiós.')), function($readable) { return str_replace(array("@hotelsol\n\nBook early."), array("Book early.\n\n@hotelsol_ojen"), $readable); });
check('A name with @ for all moved and changed: asked', array('moved'), array_column($merged['questions'], 'reason'));
foreach (array('blocks' => array(p('We are closed in January.') . "\n\n", '~(?=<!-- wp:heading[^>]*-->\s*<h2[^>]*>Other languages)~', row($de_page = whole(p('One'), p('Eins'), p('Uno')))), 'classic' => array("We are closed in January.\n\n", '~(?=<h2>Other languages)~', row(whole('One', 'Eins', 'Uno')))) as $t29_n => $t29_case) {
    $merged = $t18_trip($t29_case[2], function($readable) use ($t29_case) { return preg_replace($t29_case[1], $t29_case[0], $readable, 1); }, array('loose' => 'en'));
    check("A new paragraph above the heading of the accordions, $t29_n: the heading does not come into the post", array(1, 0), array(substr_count(texts($merged)['en'], 'closed in January'), substr_count(texts($merged)['en'], 'Other languages')));
}
// An answer that was lost, and one that would leave nothing.
$t29_one = whole("Alpha beta gamma.\n\nDelta epsilon.", 'Eins.', 'Uno.'); $t29_two = whole("Delta epsilon.\n\nAlpha beta gamma.", 'Eins.', 'Uno.'); $t29_none = whole('Delta epsilon.', 'Eins.', 'Uno.'); $t29_twice = whole("Alpha beta gamma.\n\nDelta epsilon.\n\nAlpha beta gamma.", 'Eins.', 'Uno.');
$t29_rows = array('post_content' => array('field' => 'post_content', 'restored' => $t29_two, 'questions' => wp_json_encode(array(array('key' => 'a', 'reason' => 'loose', 'field' => 'post_content', 'language' => '', 'answer' => 'en', 'written' => true, 'was' => array('post_content' => qtrad_readable_was($t29_one, $t29_twice))), array('key' => 'b', 'reason' => 'shared', 'field' => 'post_content', 'language' => 'en', 'answer' => 'en', 'written' => true, 'was' => array('post_content' => qtrad_readable_was($t29_twice, $t29_two)))))));
check('A paragraph moved with two answers, and one of them lost: seen, and not when both are there', array(array('a en' => 'en'), array()), array(qtrad_readable_lost_languages($t29_rows, 'post_content', $t29_none), qtrad_readable_lost_languages($t29_rows, 'post_content', $t29_two)));
$t29_head = array(p('Calle Mayor 8'), "<!-- wp:heading -->\n<h2>Calle Mayor 8</h2>\n<!-- /wp:heading -->"); $t29_was = qtrad_readable_was($t29_head[0], $t29_head[1])[''];
check('A paragraph made a heading, and another paragraph written since: the answer is still there', array(false, true), array(qtrad_readable_is_before($t29_was, "$t29_head[1]\n\n" . p('New'), $t29_head[1]), qtrad_readable_is_before($t29_was, "$t29_head[0]\n\n" . p('New'), $t29_head[1])));
$t29_ask = function($reason, $answer, $new = 'Other words.') { return array(array('key' => $reason, 'reason' => $reason, 'field' => 'post_content', 'language' => 'en', 'new' => $new, 'answer' => $answer)); }; $t29_full = whole('One.', 'Eins.', 'Uno.');
check('An answer that would leave nothing, or a language without its text, while another text is open or was not taken', array(true, true, true, false, false, false), array(
    qtrad_readable_empties('post_content', $t29_full, '', $t29_ask('loose', ''), array(), 'en'), qtrad_readable_empties('post_content', $t29_full, '[:de]Eins.[:es]Uno.[:]', $t29_ask('loose', ''), array(), 'en'), qtrad_readable_empties('post_content', $t29_full, '[:de]Eins.[:es]Uno.[:]', $t29_ask('loose', ''), array('loose' => 'discard'), 'en'),
    qtrad_readable_empties('post_content', $t29_full, '[:de]Eins.[:es]Uno.[:]', $t29_ask('loose', ''), array('loose' => 'en'), 'en'), qtrad_readable_empties('post_content', $t29_full, whole('Two.', 'Eins.', 'Uno.'), $t29_ask('loose', ''), array(), 'en'), qtrad_readable_empties('post_content', $t29_full, '[:en]One.[:es]Uno.[:]', array_merge($t29_ask('loose', ''), array(array('key' => 'r', 'reason' => 'removed', 'field' => 'post_content', 'language' => 'de', 'new' => '', 'answer' => 'remove'))), array('r' => 'remove'), 'en')));
$t29_later = array("[:en]<h2>A</h2>\n\nOne.\n\n<h2>B</h2>\n\nTwo.[:de]<h2>C</h2>\n\nDrei.[:]", "[:en]<h2>A</h2>\n\nOne.\n\n<h2>B</h2>\n\nTwo changed.[:de]<h2>C</h2>\n\nDrei.[:]", "[:en]<h2>A</h2>\nOne more.\n<h2>B</h2>\nTwo.[:de]<h2>C</h2>\nDrei.[:]");
$t29_got = qtrad_readable_later($t29_later[2], $t29_later[0], $t29_later[1]);
check('A word edited far away in the visual editor while a question is open: the answer is still possible', array(1, 1), array(substr_count((string) $t29_got, 'One more.'), substr_count((string) $t29_got, 'Two changed.')));
$t29_goal = whole('Call us: 555 1234 Tel', 'Tel 555 1234', 'Tel 555 1234 ES') . "\n\nTel. +34 555 1234";
check('"Bring it back" when all words of the language are in the common text too, and it was replaced', null, qtrad_readable_bring_back(whole('Call us: 555 1234 Tel', 'Ganz anderer Text.', 'Tel 555 1234 ES') . "\n\nTel. +34 555 1234", $t29_goal, array('de'), true));
$t29_deep = whole(p('Our small hotel lies near the beach.') . "\n\n" . p('Please book your table early.'), p('Unser kleines Hotel liegt am Strand.') . "\n\n" . p('Bitte reservieren Sie früh.'), p('Nuestro hotel está cerca de la playa.') . "\n\n" . p('Reserve su mesa pronto.'));
$t29_apart = whole(p('Our small hotel lies near the beach.'), p('Unser kleines Hotel liegt am Strand.'), p('Nuestro hotel está cerca de la playa.')) . "\n\n" . whole(p('Please book your table early.'), p('Bitte reservieren Sie früh.'), p('Reserve su mesa pronto.'));
foreach (array('one text per language' => $t29_deep, 'paragraph by paragraph' => $t29_apart) as $t29_n => $t29_page) {
    foreach (array(array('shared=all', 'loose=discard'), array('loose=discard', 'shared=all'), array('shared=en', 'loose=discard'), array('loose=discard', 'shared=en'), array('shared=en', 'loose=en')) as $t29_path) {
        $t17_start($t29_page, function($text) { return str_replace(array(p('Our small hotel lies near the beach.') . "\n\n", p('Please book your table early.') . "\n\n"), '', $text) . "\n\n" . p('Completely different words stand down here.') . "\n\n" . p('Nothing above can be recognized.'); });
        $t29_least = 9; $t29_states = array();
        foreach (array_merge($t29_path, $t29_path) as $t29_step) {
            list($t29_reason, $t29_answer) = explode('=', $t29_step); $t29_key = $t19_key($t29_reason); $t29_was = get($ids[0]);
            $t29_states[] = $t29_key ? qtrad_readable_answer($ids[0], $t29_key, $t29_answer) : 'closed'; $t29_least = min($t29_least, count($t17_langs()), 'empties' !== end($t29_states) || $t29_was === get($ids[0]) ? 9 : 0);
        }
        check("The whole main text written anew below the accordions, $t29_n, answered " . implode(', then ', $t29_path) . ', twice: no language ever loses its text', array(3, true), array($t29_least, (bool) array_intersect(array('empties', 'invalid'), $t29_states)));
        $t29_open = $t19_key('shared'); $t29_done = $t29_open ? qtrad_readable_answer($ids[0], $t29_open, 'discard') : 'done';
        check('  and it can be left as it was', array('done', array('en', 'de', 'es'), 0), array($t19_key('loose') ? qtrad_readable_answer($ids[0], $t19_key('loose'), 'discard') : $t29_done, array_values(array_intersect(array('en', 'de', 'es'), $t17_langs())), count(originals())));
    }
}
check('  nothing at all is left, and what is open is something else', true, qtrad_readable_empties('post_content', 'One.', '', $t29_ask('new', '', 'Entirely different.'), array(), 'en'));
// Round 30: whatever else was edited, text dragged out of an accordion stays in its language, and nothing beside it goes.
$t30_gone = 'Unser Hotel liegt nah am Strand.';
$t30_page = whole("<h2>Prices</h2>\n\nOur hotel is near the beach.\n\nDogs are welcome here on a lead.\n\nSee you soon in our house.", "<h2>Preise</h2>\n\n$t30_gone\n\nHunde sind hier angeleint willkommen.\n\nBis bald in unserem Haus.", "<h2>Precios</h2>\n\nNuestro hotel está en la playa.\n\nLos perros van atados aquí.\n\nHasta pronto en nuestra casa.");
$t30_drag = function($text, $where, $edit) { return function($readable) use ($text, $where, $edit) {
    $at = strpos($readable, 'qtrad-lang-de'); $readable = substr($readable, 0, $at) . str_replace(array_keys($edit), array_values($edit), substr_replace(substr($readable, $at), '', strpos(substr($readable, $at), $text), strlen($text)));
    return 'top' === $where ? preg_replace('~\s*(?:<!-- wp:group (?:(?!-->).)*-->\s*)?<div class="(?:wp-block-group )?qtrad-translations~s', "\n\n" . addcslashes($text, '\\$') . '$0', $readable, 1) : str_replace($where, "$where $text", $readable);
}; };
foreach (array('a word changed in the next paragraph' => array('Hunde sind' => 'Hunde und Katzen sind'), 'the last paragraph deleted' => array('Bis bald in unserem Haus.' => ''), 'the next paragraph rewritten' => array('Hunde sind hier angeleint willkommen.' => 'Katzen schlafen draußen.')) as $t30_n => $t30_edit) {
    foreach (array('<h2>Preise</h2>' => 'Preise', $t30_gone => $t30_gone) as $t30_text => $t30_words) {
        foreach (array('left' => array('shared' => 'discard', 'missed' => 'discard'), 'all' => array('shared' => 'all', 'missed' => 'discard')) as $t30_a => $t30_choose) {
            $merged = $t18_trip(row($t30_page), $t30_drag($t30_text, 'top', $t30_edit), $t30_choose); $t30_de = texts($merged)['de'];
            check("$t30_words dragged on top, $t30_n, $t30_a: German has it, and the paragraph between", array(1, true), array(substr_count($t30_de, $t30_words), false !== strpos($t30_de, 'willkommen') || false !== strpos($t30_de, 'Katzen')));
            check("$t30_words dragged on top, $t30_n, $t30_a" . ': the post stays as it was, one entry', true, policy($merged));
        }
    }
}
foreach (array('Our hotel is near the beach.', 'Nuestro hotel está en la playa.') as $t30_where) {
    $merged = $t18_trip(row($t30_page), $t30_drag($t30_gone, $t30_where, array()));
    check("A German paragraph dropped into \"$t30_where\" stays in German", qtrad_split($t30_page, array('en', 'de', 'es'))['de'], texts($merged)['de']);
    check("A German paragraph dropped into \"$t30_where\"" . ': the post stays as it was, one entry', true, policy($merged));
}
$t30_two = whole('Our house is large. Dogs are always welcome here.', 'Unser Haus ist groß. Hunde sind hier immer willkommen.', 'La casa es grande. Los perros son siempre bienvenidos.');
$merged = $t18_trip(row($t30_two), $t30_drag(' Hunde sind hier immer willkommen.', 'siempre bienvenidos.', array()));
check('A sentence of a paragraph dropped into the Spanish text: the post stays as it was, one entry', true, policy($merged));
$t30_list = whole("Welcome to us.\n\n<ul>\n<li>Room</li>\n<li>WLAN</li>\n</ul>\n\nBye to all.", "Willkommen.\n\n<ul>\n<li>Zimmer</li>\n<li>WLAN</li>\n</ul>\n\nTschüss.", "Hola a todos.\n\n<ul>\n<li>Cuarto</li>\n<li>WLAN</li>\n</ul>\n\nAdiós.");
$merged = $t18_trip(row($t30_list), $t30_drag("<ul>\n<li>Zimmer</li>\n<li>WLAN</li>\n</ul>", 'top', array()), array('shared' => 'discard'));
check('A short list with an item other languages have too, dragged on top: German keeps it', array(1, 1), array(substr_count(texts($merged)['de'], 'Zimmer'), substr_count(texts($merged)['de'], 'WLAN')));
check('A short list with an item other languages have too, dragged on top' . ': the post stays as it was, one entry', true, policy($merged));
$t30_swap = whole('Prices are low.', 'Die Preise sind niedrig.', 'Los precios son bajos.') . "\n\n" . whole('The garden is large and green.', 'Der Garten ist groß und grün.', 'El jardín es grande y verde.') . "\n\n" . whole('Our house is near the beach.', 'Unser Haus steht am Strand.', 'Nuestra casa está en la playa.') . "\n\nHotel Sol";
$merged = $t18_trip(row($t30_swap), function($readable) { return str_replace(array("The garden is large and green.\n\nOur house is near the beach.", "niedrig.\n\nDer"), array("Our house is near the beach.\n\nThe garden is large and green.", 'niedrig. Der'), $readable); }, array('moved' => 'all', 'missed' => 'discard'));
check('Two paragraphs exchanged on top for all, two others joined in German: nobody took the third one away', 1, substr_count(texts($merged)['de'], 'Unser Haus steht am Strand.'));
check('  the answer for all could not be applied safely there: the text is as it was, and one entry says so', array($t30_swap, array('unsafe')), array($merged['fields']['post_content'], array_values(array_column(array_filter($merged['questions'], function($q) { return '' === $q['answer']; }), 'reason'))));
// White space beside code, shortcodes and videos, and paragraphs with a class.
$t30_button = whole("Welcome.\n\n[button url=\"/a\"]Book[/button] [button url=\"/b\"]Call[/button]", "Willkommen.\n\n[button url=\"/a\"]Buchen[/button] [button url=\"/b\"]Anrufen[/button]", "Hola.\n\n[button url=\"/a\"]Reservar[/button] [button url=\"/b\"]Llamar[/button]");
$merged = $t18_trip(row($t30_button), function($readable) use ($t29_vis) { return $t29_vis(str_replace('Buchen[/button] ', "Buchen[/button]\n", $readable)); });
check('A line break between two buttons, saved in the visual editor, is kept', 1, substr_count(texts($merged)['de'], "Buchen[/button]\n[button"));
foreach (array('a centered paragraph' => '<p style="text-align: center;">%s</p>', 'a paragraph with a class' => '<p class="lead">%s</p>', 'code in a line' => '<p>%s Type <code>a  b</code> here.</p>', 'a shortcode in a line' => '<p>%s [b]x[/b] here.</p>', 'a comment in a line' => '<p>%s <!-- note --></p>') as $t30_n => $t30_p) {
    $t30_page2 = whole('<h2>Prices</h2>', '<h2>Preise</h2>', '<h2>Precios</h2>') . "\n\n" . whole(sprintf($t30_p, 'Our rooms.'), sprintf($t30_p, 'Unsere Zimmer.'), sprintf($t30_p, 'Los cuartos.')) . "\n\n<p>Tel. 952 123 456</p>\n\n" . whole('<p>The garden is large.</p>', '<p>Der Garten ist groß.</p>', '<p>El jardín es grande.</p>');
    $merged = $t18_trip(row($t30_page2), $t29_vis);
    check("A page with $t30_n saved in the visual editor without an edit: nothing changes, and no question", array(array(), $t30_page2), array($t24_ask($merged), $merged['fields']['post_content']));
    $merged = $t18_trip(row($t30_page2), function($readable) use ($t29_vis) { return $t29_vis(preg_replace('~456~', '999', $readable, 1)); }, array('shared' => 'all'));
    check("  and a new phone number on top, $t30_n, reaches German and Spanish", array(1, 1), array(substr_count(texts($merged)['de'], '999'), substr_count(texts($merged)['es'], '999')));
}
$merged = $t18_trip(row(whole('Hotel Sol Marbella, rooms', 'Hotel Sol Marbella, Zimmer', 'Hotel Sol Marbella, habitaciones') . "\n\n" . whole('See you soon in Ojén.', 'Bis bald in Ojén.', 'Hasta pronto en Ojén.')), function($readable) { $readable = str_replace("Hotel Sol Marbella, rooms\n\n", '', $readable); return substr_replace($readable, "\n\nHotel Sol Marbella, große Zimmer", strrpos($readable, '</details>') + 10, 0); });
check('A German line typed below the accordions, like one deleted on top: not taken for English, the post stays as it was, one entry', array(0, true), array(substr_count(texts($merged)['en'], 'große'), policy($merged)));
$t30_near = whole("Quiet rooms with a view.\n\nOur small hotel lies near the beach.\n\nDogs are welcome everywhere here.", "Ruhige Zimmer mit Blick.\n\nUnser kleines Hotel liegt am Strand.\n\nHunde sind überall willkommen.", "Cuartos con buena vista.\n\nNuestro hotel está en la playa.\n\nSe admiten perros aquí.");
$t30_blocks = preg_replace('~(?<=\]|\n)([^\[\]\n]+)(?=\n|\[)~', "<!-- wp:paragraph -->\n<p>$1</p>\n<!-- /wp:paragraph -->", $t30_near);
foreach (array('classic' => $t30_near, 'blocks' => $t30_blocks) as $t30_n => $t30_doc) {
    $t30_in = function($text) use ($t30_n) { return 'blocks' === $t30_n ? p($text) : $text; };
    $merged = $t18_trip(row($t30_doc), $t30_drag($t30_in('Unser kleines Hotel liegt am Strand.'), 'top', array('Hunde sind' => 'Hunde und Katzen sind')), array('shared' => 'discard', 'missed' => 'discard'));
    check("The paragraph above the last one dragged on top, and a word changed in the last, $t30_n: German has both", array(1, 1), array(substr_count(texts($merged)['de'], 'Unser kleines Hotel'), substr_count(texts($merged)['de'], 'willkommen')));
    check("The paragraph above the last one dragged on top, and a word changed in the last, $t30_n" . ': the post stays as it was, one entry', true, policy($merged));
    $merged = $t18_trip(row($t30_doc), $t30_drag($t30_in('Ruhige Zimmer mit Blick.'), 'top', array($t30_in('Hunde sind überall willkommen.') => '')), array('shared' => 'discard', 'missed' => 'discard'));
    check("  the first dragged on top, the last deleted, $t30_n: the middle one stays", array(1, 1), array(substr_count(texts($merged)['de'], 'Ruhige Zimmer'), substr_count(texts($merged)['de'], 'Unser kleines Hotel')));
    check("  the first dragged on top, the last deleted, $t30_n" . ': the post stays as it was, one entry', true, policy($merged));
}
$merged = $t18_trip(row($t30_near), function($readable) { $readable = str_replace('Hunde sind überall', 'Hunde und Katzen sind überall', $readable); return preg_replace('~\s*<div class="qtrad-translations~', "\n\nHunde sind überall willkommen.$0", $readable, 1); }, array('shared' => 'discard'));
check('A German paragraph copied on top, and a word changed in it in the accordion: the change arrives', 1, substr_count(texts($merged)['de'], 'Hunde und Katzen sind überall willkommen.'));
$merged = $t18_trip(row(whole('Type <code>a  b</code> here.', 'Tippe <code>a  b</code> hier.', 'Escribe <code>a  b</code> aquí.')), function($readable) use ($t29_vis) { return $t29_vis(str_replace('Tippe <code>a  b', 'Tippe <code>a b', $readable)); });
check('A space taken out of code in a line is an edit', 1, substr_count(texts($merged)['de'], '<code>a b</code>'));
$t30_rows = copies(row($t30_page, 'T', whole('Quiet rooms with a view.', 'Ruhige Zimmer mit Blick aufs Meer.', 'Cuartos tranquilos con vista.'), 'product'));
$t30_now = array_column($t30_rows, 'written'); $t30_now = array_combine(array_keys($t30_rows), $t30_now); $t30_now['post_content'] = call_user_func($t30_drag('Ruhige Zimmer mit Blick aufs Meer.', 'top', array()), $t30_now['post_content']);
$t30_rows = array('post_excerpt' => $t30_rows['post_excerpt']) + $t30_rows;
$merged = qtrad_readable_merge($t30_rows, $t30_now); $t30_all = array(); foreach ($merged['questions'] as $question) $t30_all[$question['key']] = 'shared' === $question['reason'] ? 'all' : 'discard';
$merged = qtrad_readable_merge($t30_rows, $t30_now, $t30_all);
check('A German short description dragged on top, with the short description first in the table: both stay as they were, one entry', true, policy($merged));
// The short description of a product, dragged out of its accordion.
foreach (array('into the main text' => 'top', 'into the Spanish accordion' => 'Nuestro hotel está en la playa.') as $t30_n => $t30_where) {
    foreach (array('discard', 'all') as $t30_a) {
        $merged = trip(row($t30_page, 'T', whole('Quiet rooms with a view.', 'Ruhige Zimmer mit Blick aufs Meer.', 'Cuartos tranquilos con vista.'), 'product'), function(&$now) use ($t30_drag, $t30_where) { $now['post_content'] = call_user_func($t30_drag('Ruhige Zimmer mit Blick aufs Meer.', $t30_where, array()), $now['post_content']); }, array('shared' => $t30_a));
        // For all languages it is on top as well, and the short description is never emptied by that answer.
        $t30_top = 'top' === $t30_where && 'all' === $t30_a;
        check("A German short description dragged $t30_n, $t30_a: both stay as they were, one entry", true, policy($merged));
    }
}
// The whole post, or a language somebody keeps, is not emptied by an answer for all languages.
$t30_q = function($languages, $answer) { return array(array('key' => 'removed', 'reason' => 'removed', 'field' => 'post_content', 'language' => $languages, 'new' => '', 'answer' => $answer)); };
$t30_all = "Tel. 952\n\n" . whole('One two three.', 'Eins zwei drei.', 'Uno dos tres.');
check('Answers that would empty a post: only when every other language was given up by name', array(true, true, true, false, false), array(
    qtrad_readable_empties('post_content', $t30_all, '', array(), array(), 'en'), qtrad_readable_empties('post_content', $t30_all, '', $t30_q('es', 'remove'), array('removed' => 'remove'), 'en'), qtrad_readable_empties('post_content', $t30_all, '', $t30_q('de es', 'keep'), array('removed' => 'keep'), 'en'),
    qtrad_readable_empties('post_content', $t30_all, '', $t30_q('de es', 'remove'), array('removed' => 'remove'), 'en'), qtrad_readable_empties('post_excerpt', $t30_all, '', array(), array(), 'en')));
check('  and a language that is kept, or not decided yet, keeps its text', array(true, true, false, false), array(
    qtrad_readable_empties('post_content', $t30_all, 'Tel. 952', $t30_q('es', 'keep'), array('removed' => 'keep'), 'en'), qtrad_readable_empties('post_content', $t30_all, 'Tel. 952', $t30_q('es', ''), array(), 'en'),
    qtrad_readable_empties('post_content', $t30_all, 'Tel. 952', $t30_q('es', 'remove'), array('removed' => 'remove'), 'en'), qtrad_readable_empties('post_content', $t30_all, 'Tel. 952', array(), array(), 'en')));
// Round 31. Dragged into the short description, or a short line into a paragraph.
foreach (array('classic' => false, 'blocks' => true) as $t31_n => $t31_b) {
    $t31_p = function($text) use ($t31_b) { return $t31_b ? p($text) : $text; };
    $t31_c = whole($t31_p('Made by hand.') . "\n\n" . $t31_p('We ship within two working days.'), $t31_p('Von Hand gemacht.') . "\n\n" . $t31_p('Wir versenden innerhalb von zwei Werktagen.'), $t31_p('Hecho a mano.') . "\n\n" . $t31_p('Enviamos en dos días laborables.'));
    $t31_e = whole($t31_p('Soft cotton shirt.'), $t31_p('Weiches Baumwollhemd.'), $t31_p('Camisa de algodón.'));
    $t31_line = $t31_p('Wir versenden innerhalb von zwei Werktagen.');
    $merged = trip(row($t31_c, 'T', $t31_e, 'product'), function(&$now) use ($t31_line) { $now['post_content'] = str_replace($t31_line, '', $now['post_content']); $now['post_excerpt'] .= "\n\n" . $t31_line; });
    check("A German paragraph put into the short description box, $t31_n: both stay as they were, one entry", true, policy($merged));
    $merged = trip(row($t31_c, 'T', $t31_e, 'product'), function(&$now) use ($t31_line, $t31_p) { $now['post_content'] = str_replace(array($t31_line, $t31_p('Weiches Baumwollhemd.')), array('', $t31_line . "\n\n" . $t31_p('Weiches Baumwollhemd.')), $now['post_content']); });
    check("  moved above the short text in its own accordion, $t31_n: both stay as they were, one entry", true, policy($merged));
}
foreach (array('classic' => false, 'blocks' => true) as $t31_n => $t31_b) {
    $t31_p = function($text) use ($t31_b) { return $t31_b ? p($text) : $text; };
    $t31_line = $t31_p('Von Hand gemacht.');
    $merged = trip(row(whole($t31_p('Runs small.') . "\n\n" . $t31_p('Made by hand.'), $t31_p('Fällt klein aus.') . "\n\n" . $t31_line, $t31_p('Talla pequeña.') . "\n\n" . $t31_p('Hecho a mano.')), 'T', whole($t31_p('Our promise.') . "\n\n" . $t31_p('We ship within two days.'), $t31_p('Unser Versprechen.') . "\n\n" . $t31_p('Versand in zwei Tagen.'), $t31_p('Nuestra promesa.') . "\n\n" . $t31_p('Enviamos en dos días.')), 'product'),
        function(&$now) use ($t31_line, $t31_p) { $now['post_content'] = str_replace($t31_line, '', $now['post_content']); $now['post_excerpt'] = str_replace($t31_p('We ship within two days.'), $t31_p('Something else entirely.') . "\n\n" . $t31_line, $now['post_excerpt']); }, array('shared' => 'all'));
    check("A German paragraph put into the short description, and a paragraph there rewritten for all, $t31_n: German has it once", 1, substr_count(texts($merged)['de'] . texts($merged, 'post_excerpt')['de'], 'Von Hand gemacht.'));
    check("A German paragraph put into the short description, and a paragraph there rewritten for all, $t31_n" . ': the post stays as it was, one entry', true, policy($merged));
}
$merged = trip(row(whole("Runs small.\n\nMade by hand.\n\nOur promise.", "Fällt klein aus.\n\nVon Hand gemacht.\n\nUnser Versprechen.", "Talla pequeña.\n\nHecho a mano.\n\nNuestra promesa."), 'T', whole('Care', 'Pflege', 'Cuidados') . "\n\nArt. 4711-B", 'product'),
    function(&$now) { $now['post_content'] = str_replace("Von Hand gemacht.\n\n", '', $now['post_content']); $now['post_excerpt'] = "Care tips\n\nArt. 4711-B\n\nVon Hand gemacht."; }, array('shared' => 'all'));
check('  and a word changed there, which cannot go to all: German has it still', 1, substr_count(texts($merged)['de'] . (texts($merged, 'post_excerpt')['de'] ?? ''), 'Von Hand gemacht.'));
$merged = $t18_trip(row(whole("Our rooms are quiet.\n\nPrices", "Unsere Zimmer sind ruhig.\n\nPreise", "Cuartos tranquilos.\n\nPrecios")), function($readable) { $readable = str_replace("\n\nPreise", '', $readable); return preg_replace('~\nPrices~', "\nPrices Preise", $readable, 1); }, array('shared' => 'discard'));
check('A single German word dropped into a paragraph on top stays in German', 1, substr_count(texts($merged)['de'], 'Preise'));
check('A single German word dropped into a paragraph on top' . ': the post stays as it was, one entry', true, policy($merged));
// Only half of what belongs together is not put back.
$merged = $t18_trip(row(whole("Our small hotel.\n\nThe guided tour shows the town.\n\nDogs are welcome on the lead.", "Unser kleines Hotel.\n\nDie Führung zeigt die Altstadt.\n\nHunde sind an der Leine willkommen.", "Nuestro hotel.\n\nLa visita muestra la ciudad.\n\nSe admiten perros con correa.")), $t30_drag('Hunde sind an der Leine willkommen.', 'top', array('Die Führung zeigt' => 'Die neue Führung zeigt')), array('shared' => 'discard'));
check('The last German paragraph dragged on top, and a word changed before it: two paragraphs', 1, preg_match('~Altstadt\.\n\n+Hunde sind~', texts($merged)['de']));
check('The last German paragraph dragged on top, and a word changed before it' . ': the post stays as it was, one entry', true, policy($merged));
$merged = $t18_trip(row(whole("Our small hotel.\n\nDogs are welcome on the lead.\n\nThe guided tour shows the town.", "Unser kleines Hotel.\n\nHunde sind an der Leine willkommen.\n\nDie Führung zeigt die Altstadt.", "Nuestro hotel.\n\nSe admiten perros con correa.\n\nLa visita muestra la ciudad.")), $t30_drag('Hunde sind an der Leine willkommen.', 'top', array('Die Führung zeigt die Altstadt.' => "<ul>\n<li>Die Führung zeigt die Altstadt.</li>\n</ul>")), array('shared' => 'discard'));
check('  and the next one made a list: no half of a list', array(true, 1), array(qtrad_readable_is_sound(texts($merged)['de']), substr_count(texts($merged)['de'], 'Hunde sind')));
// The visual editor, with something for all languages in the same paragraph, or a tag of its own.
$t31_film = '[:en]Our film:[:de]Unser Film:[:es]Nuestra película:[:]'; $t31_video = '<iframe src="http://v/1" width="5"></iframe>'; $t31_rooms = '<p>[:en]We have rooms.[:de]Wir haben Zimmer.[:es]Tenemos cuartos.[:]</p>';
foreach (array('a video below it, last' => "$t31_rooms\n<p>$t31_film<br />\n$t31_video</p>\n<p>Tel. 1</p>", 'a video below it, first' => "<p>$t31_film<br />\n$t31_video</p>\n$t31_rooms\n<p>Tel. 1</p>", 'a video above it' => "<p>$t31_video<br />\n$t31_film</p>\n$t31_rooms\n<p>Tel. 1</p>", 'a video and a heading' => "<p>$t31_film<br />\n$t31_video</p>\n<h2>[:en]Our house[:de]Unser Haus[:es]Nuestra casa[:]</h2>\n<p>$t31_video<br />\n$t31_film</p>",
    'the more tag' => whole("<p>One two.</p>\n<p><!--more--></p>\n<p>Three four.</p>", "<p>Eins zwei.</p>\n<p><!--more--></p>\n<p>Drei vier.</p>", "<p>Uno dos.</p>\n<p><!--more--></p>\n<p>Tres cuatro.</p>"), 'an empty paragraph' => whole("<p>One two.</p>\n<p></p>\n<p>Three four.</p>", "<p>Eins zwei.</p>\n<p></p>\n<p>Drei vier.</p>", "<p>Uno dos.</p>\n<p></p>\n<p>Tres cuatro.</p>")) as $t31_n => $t31_doc) {
    $merged = $t18_trip(row($t31_doc), $t29_vis);
    check("Only saved in the visual editor, $t31_n: nothing changes, and nothing is asked", array(texts(array('fields' => array('post_content' => $t31_doc), 'questions' => array())), array()), array(texts($merged), $merged['questions']));
}
$merged = $t18_trip(row(whole("One two.\n[box]a\n\nb[/box]\nThree.", "Eins zwei.\n[box]c\n\nd[/box]\nDrei.", "Uno dos.\n[box]e\n\nf[/box]\nTres.")), function($readable) use ($t29_vis) { return $t29_vis(str_replace("Eins zwei.\n[box]", 'Eins zwei. [box]', $readable)); });
check('A line break taken away before a box shortcode stays away', 1, substr_count(texts($merged)['de'], 'Eins zwei. [box]'));
$t31_long = "[gallery ids=\"1,2\"]\n\n" . str_repeat("The garden is large and the beach is near.\n\n", 1500);
check('A long text behind a shortcode without an end is still read', true, is_array(qtrad_readable_spaced($t31_long)) && 1000 < count(qtrad_readable_spaced($t31_long)['items']));
// Round 32. The same line joined with its paragraph in two languages.
foreach (array('classic' => false, 'blocks' => true) as $t32_n => $t32_b) {
    $t32_p = function($text) use ($t32_b) { return $t32_b ? p($text) : $text; };
    $t32_two = function($one, $two) use ($t32_p) { return $t32_p($one) . "\n\n" . $t32_p($two); };
    $t32_join = function($text) use ($t32_two, $t32_p) { foreach (array('Our boat leaves at nine.', 'Unser Boot fährt um neun.') as $line) $text = str_replace($t32_two($line, 'Tel. 952 123 456'), $t32_p($line . ' Tel. 952 123 456'), $text); return $text; };
    $merged = $t18_trip(row(whole($t32_two('Our boat leaves at nine.', 'Tel. 952 123 456'), $t32_two('Unser Boot fährt um neun.', 'Tel. 952 123 456'), $t32_two('El barco sale a las nueve.', 'Tel. 952 123 456'))), $t32_join, array('shared' => 'en'));
    check("A phone number joined with the text above it in English and German, $t32_n: once in each", array(1, 1, 1, 0), array(substr_count(texts($merged)['en'], 'Tel. 952'), substr_count(texts($merged)['de'], 'Tel. 952'), substr_count(texts($merged)['es'], 'Tel. 952'), count(array_filter($merged['questions'], function($question) { return 'missed' === $question['reason']; }))));
    // A line for all languages moved on top from one field to the other.
    $t32_tel = $t32_p('Tel. 952 123 456'); $t32_long = whole($t32_p('We ship it.'), $t32_p('Wir versenden es.'), $t32_p('Lo enviamos.')); $t32_short = whole($t32_p('Soft shirt.'), $t32_p('Weiches Hemd.'), $t32_p('Camisa suave.'));
    foreach (array('to the text' => array($t32_long, $t32_short . "\n\n" . $t32_tel, 'post_excerpt', 'post_content'), 'to the short description' => array($t32_long . "\n\n" . $t32_tel, $t32_short, 'post_content', 'post_excerpt')) as $t32_k => $t32_one) {
        $merged = trip(row($t32_one[0], 'T', $t32_one[1], 'product'), function(&$now) use ($t32_one, $t32_tel) { $at = strpos($now[$t32_one[2]], $t32_tel); $now[$t32_one[2]] = rtrim(substr($now[$t32_one[2]], 0, $at)) . substr($now[$t32_one[2]], $at + strlen($t32_tel)); $now[$t32_one[3]] = $t32_tel . "\n\n" . $now[$t32_one[3]]; });
        check("  moved on top $t32_k, $t32_n: both stay as they were, one entry", true, policy($merged));
    }
    // The border between short description and text.
    $merged = trip(row(whole($t32_p('This table is made of oak.'), $t32_p('Dieser Tisch ist aus Eiche.'), $t32_p('Mesa de roble.')), 'T', whole($t32_two('Two days.', 'Ten years.'), $t32_two('Zwei Tage.', 'Zehn Jahre.'), $t32_two('Dos días.', 'Diez años.')), 'product'), function(&$now) use ($t32_two, $t32_p) { $now['post_content'] = preg_replace('~(' . preg_quote($t32_p('Zehn Jahre.'), '~') . ')(.*?)(' . preg_quote($t32_p('Dieser Tisch ist aus Eiche.'), '~') . ')~s', '$3$2$1', $now['post_content']); });
    check("The last short line moved below the only paragraph of the text in German, $t32_n: neither is empty, and it is asked", array(true, true, true), array('' !== trim(texts($merged)['de'] ?? ''), '' !== trim(texts($merged, 'post_excerpt')['de'] ?? ''), (bool) $merged['questions']));
    check("The last short line moved below the only paragraph of the text in German, $t32_n" . ': the post stays as it was, one entry', true, policy($merged));
}
// As often as before, and also when it was changed on the way.
$t32_twice = whole("Our small hotel.\n\nBook now\n\nDogs are welcome here.\n\nBook now", "Unser kleines Hotel.\n\nJetzt buchen\n\nHunde sind hier willkommen.\n\nJetzt buchen", "Nuestro hotel.\n\nReservar\n\nSe admiten perros aquí.\n\nReservar");
$merged = $t18_trip(row($t32_twice), function($readable) { $at = strrpos($readable, "\n\nJetzt buchen"); return "Jetzt buchen\n\n" . substr($readable, 0, $at) . substr($readable, $at + strlen("\n\nJetzt buchen")); }, array('shared' => 'discard'));
check('One of two equal German lines dragged on top: German has both', 2, substr_count(texts($merged)['de'], 'Jetzt buchen'));
check('One of two equal German lines dragged on top' . ': the post stays as it was, one entry', true, policy($merged));
$merged = $t18_trip(row($t32_twice), function($readable) { return "Hunde sind hier immer willkommen.\n\n" . str_replace("Hunde sind hier willkommen.\n\n", '', $readable); }, array('shared' => 'en'));
check('A German paragraph dragged on top and changed there: the text stays as it was, one entry', true, policy($merged));
$t32_lists = function($one, $two) { return "<ul>\n<li>$one</li>\n<li>WLAN</li>\n</ul>\n\n<ul>\n<li>$two</li>\n<li>WLAN</li>\n</ul>"; };
$merged = $t18_trip(row(whole($t32_lists('The garden is large.', 'We have twelve rooms.'), $t32_lists('Der Garten ist sehr groß.', 'Wir haben zwölf Zimmer.'), $t32_lists('El jardín es grande.', 'Tenemos doce cuartos.'))), $t30_drag("<ul>\n<li>Der Garten ist sehr groß.</li>\n<li>WLAN</li>\n</ul>", 'top', array('zwölf Zimmer' => 'zwölf ruhige Zimmer')), array('shared' => 'discard'));
check('One of two lists with the same last item dragged on top, a word changed in the other: nothing twice', array(1, 2, true), array(substr_count(texts($merged)['de'], 'Der Garten'), substr_count(texts($merged)['de'], 'WLAN'), 1 === preg_match_all('~Zimmer~', texts($merged)['de'])));
check('One of two lists with the same last item dragged on top, a word changed in the other' . ': the post stays as it was, one entry', true, policy($merged));
// The visual editor.
$t32_crlf = str_replace("\n", "\r\n", "[:en]<p>One two.</p>[:de]<p>Eins zwei.</p>[:es]<p>Uno dos.</p>[:]\n\nhttps://v.test/1\n\n[:en]<p>Three four.</p>[:de]<p>Drei vier.</p>[:es]<p>Tres cuatro.</p>[:]");
$merged = $t18_trip(row($t32_crlf), function($readable) use ($t29_vis) { return $t29_vis(str_replace("\r\n", "\n", $readable)); });
check('A text with Windows line ends only saved in the visual editor: nothing changes, and nothing is asked', array($t32_crlf, array()), array($merged['fields']['post_content'], $merged['questions']));
$merged = $t18_trip(row(whole("<div class=\"box\">\n<p>The bakery opens at seven.</p>\n<p>Bikes are free.</p>\n</div>", "<div class=\"box\">\n<p>Die Bäckerei öffnet um sieben.</p>\n<p>Räder sind frei.</p>\n</div>", "<div class=\"box\">\n<p>La panadería abre a las siete.</p>\n<p>Bicis gratis.</p>\n</div>")), function($readable) use ($t29_vis) { return $t29_vis(str_replace('Die Bäckerei', 'Die <strong>Bäckerei</strong>', $readable)); });
check('A word made bold in a box: the paragraph keeps its tags', "<div class=\"box\"><p>Die <strong>Bäckerei</strong> öffnet um sieben.</p><p>Räder sind frei.</p></div>", str_replace("\n", '', texts($merged)['de']));
foreach (array('bold' => '<strong>Unser Haus am Meer</strong>', 'other words' => 'Ganz etwas anderes steht jetzt da', 'nothing' => '') as $t32_n => $t32_to) {
    foreach (array('before' => "<p>[:en]Our house by the sea[:de]Unser Haus am Meer[:es]Nuestra casa junto al mar[:]<br />\n$t31_video</p>", 'after' => "<p>$t31_video<br />\n[:en]Our house by the sea[:de]Unser Haus am Meer[:es]Nuestra casa junto al mar[:]</p>") as $t32_k => $t32_doc) {
        $merged = $t18_trip(row("$t31_rooms\n$t32_doc\n<p>[:en]Bye for now.[:de]Bis bald also.[:es]Hasta pronto.[:]</p>"), function($readable) use ($t29_vis, $t32_to) { return $t29_vis(str_replace('Unser Haus am Meer', $t32_to, $readable)); });
        check("Words $t32_k a video in the same paragraph made $t32_n: no tag is missing, and it is still one paragraph", array(true, 3), array(qtrad_readable_is_sound(texts($merged)['de']), substr_count(texts($merged)['de'], '<p>')));
    }
}
$merged = trip(row("Price 40 €\n\n" . whole('We ship it.', 'Wir versenden es.', 'Lo enviamos.') . "\n\nTel. 952 123 456", 'T', whole('Soft shirt.', 'Weiches Hemd.', 'Camisa suave.'), 'product'), function(&$now) { $now['post_content'] = str_replace(array("\n\nTel. 952 123 456", '40 €'), array('', '45 €'), $now['post_content']); $now['post_excerpt'] .= "\n\nTel. 952 123 456"; });
check('A phone number moved to the short description on top, and a price changed for all: both stay as they were, one entry', true, policy($merged));
$merged = trip(row(whole("We ship it.\n\nHotel Sol", "Wir versenden es.\n\nHotel Sol", "Lo enviamos.\n\nHotel Sol"), 'T', whole('Soft shirt.', 'Weiches Hemd.', 'Camisa suave.'), 'product'), function(&$now) { $now['post_content'] = preg_replace('~Wir versenden es\.\s+Hotel Sol~', 'Wir versenden es.', preg_replace('~\n\nHotel Sol~', '', $now['post_content'], 1)); $now['post_excerpt'] .= "\n\nHotel Sol"; });
check('A name moved to the short description on top, and deleted in the German accordion: both stay as they were, one entry', true, policy($merged));
// Round 33. A line for all languages that stands in both fields, and one of the two is moved to the other on top.
foreach (array('classic' => false, 'blocks' => true) as $t33_n => $t33_b) {
    $t33_p = function($text) use ($t33_b) { return $t33_b ? p($text) : $text; };
    $t33_tel = $t33_p('Tel. 952 123 456'); $t33_doc = array('post_content' => whole($t33_p('We ship it.'), $t33_p('Wir versenden es.'), $t33_p('Lo enviamos.')) . "\n\n" . $t33_tel, 'post_excerpt' => whole($t33_p('Soft shirt.'), $t33_p('Weiches Hemd.'), $t33_p('Camisa suave.')) . "\n\n" . $t33_tel);
    foreach (array('post_excerpt' => 'post_content', 'post_content' => 'post_excerpt') as $t33_from => $t33_to) {
        $merged = trip(row($t33_doc['post_content'], 'T', $t33_doc['post_excerpt'], 'product'), function(&$now) use ($t33_from, $t33_to, $t33_tel) { $at = strpos($now[$t33_from], $t33_tel); $now[$t33_from] = rtrim(substr($now[$t33_from], 0, $at)) . substr($now[$t33_from], $at + strlen($t33_tel)); $now[$t33_to] = $t33_tel . "\n\n" . $now[$t33_to]; });
        check("A phone number in both fields, the one in $t33_from moved to the other on top, $t33_n: both stay as they were, one entry", true, policy($merged));
    }
}
$t33_wash = whole("We ship it within two days.\n\nWash it cold and dry it outside.", "Wir versenden es in zwei Tagen.\n\nBitte kalt waschen und draußen trocknen.", "Lo enviamos en dos días.\n\nLavar en frío y secar al aire libre.");
$t33_tel = 'Tel. 952 123 456';
$t33_short = whole('Soft cotton shirt.', 'Weiches Baumwollhemd.', 'Camisa de algodón.');
foreach (array('the text' => 'post_content', 'the short description' => 'post_excerpt') as $t33_n => $t33_to) {
    $t33_rows = row($t33_wash, 'T', $t33_short . "\n\n" . $t33_tel, 'product');
    $t33_edit = function(&$now) use ($t33_to, $t33_tel) { $now['post_excerpt'] = str_replace("\n\n" . $t33_tel, '', $now['post_excerpt']); $now['post_content'] = $t33_tel . "\n\n" . $now['post_content']; $now[$t33_to] = "Bitte kalt waschen und draußen trocknen.\n\n" . str_replace("Bitte kalt waschen und draußen trocknen.", '', $now[$t33_to]); $now['post_content'] = preg_replace('~(Wir versenden es in zwei Tagen\.)\s+Bitte kalt waschen und draußen trocknen\.~', '$1', $now['post_content']); };
    foreach (array(array(), array('shared' => 'en'), array('shared' => 'all'), array('shared' => 'discard')) as $t33_answer) {
        $merged = trip($t33_rows, $t33_edit, $t33_answer);
        $t33_de = (texts($merged)['de'] ?? '') . (texts($merged, 'post_excerpt')['de'] ?? '');
        check("A phone number moved to the text on top and a German paragraph dragged into $t33_n, answer " . ($t33_answer ? current($t33_answer) : 'none') . ': German has both', array(true, true), array(false !== strpos($t33_de, 'Bitte kalt waschen'), false !== strpos($t33_de, 'Tel. 952')));
        check("A phone number moved to the text on top and a German paragraph dragged into $t33_n, answer " . ($t33_answer ? current($t33_answer) : 'none') . ': the post stays as it was, one entry', true, policy($merged));
    }
}
$merged = trip(row(whole(p('We ship it within two working days.'), p('Wir versenden es innerhalb von zwei Werktagen.'), p('Lo enviamos en dos días laborables.')) . "\n\n" . whole(p('Wash it cold and dry it outside.'), p('Bitte kalt waschen und draußen trocknen.'), p('Lavar en frío y secar al aire libre.')), 'T', whole('Soft cotton shirt for the summer.', 'Weiches Baumwollhemd für den Sommer.', 'Camisa de algodón suave para el verano.') . "\n\n" . $t33_tel, 'product'), function(&$now) use ($t33_tel) { $now['post_excerpt'] = str_replace($t33_tel, 'Bitte kalt waschen und draußen trocknen.', $now['post_excerpt']); $now['post_content'] = p($t33_tel) . "\n\n" . preg_replace('~' . preg_quote(p('Bitte kalt waschen und draußen trocknen.'), '~') . '\s*~', '', $now['post_content'], 1); }, array('shared' => 'all'));
$t33_de = (texts($merged)['de'] ?? '') . (texts($merged, 'post_excerpt')['de'] ?? '');
check('A German paragraph dragged to where the phone number of the short description was, which was moved to the text, all: German has both', array(true, true), array(false !== strpos($t33_de, 'Bitte kalt waschen'), false !== strpos($t33_de, 'Tel. 952')));
check('A German paragraph dragged to where the phone number of the short description was, which was moved to the text' . ': the post stays as it was, one entry', true, policy($merged));
$merged = trip(row(whole('We ship it.', 'Wir versenden es.', 'Lo enviamos.'), 'T', $t33_tel . "\n\n" . $t33_short, 'product'), function(&$now) use ($t33_tel) { $now['post_excerpt'] = str_replace($t33_tel . "\n\n", '', $now['post_excerpt']); $now['post_content'] = $t33_tel . "\n\n" . $now['post_content']; }, array('shared' => 'discard'));
check('A phone number moved to the text on top: both stay as they were, one entry', true, policy($merged));
$merged = $t18_trip(row(whole("Our hotel is by the sea.\n\nClosed on Mondays.", "Unser Hotel liegt am Meer.\n\nMontags geschlossen.", "Nuestro hotel está junto al mar.\n\nCerrado los lunes.")), function($readable) { return "Montags immer geschlossen.\n\n" . str_replace("\n\nMontags geschlossen.", '', $readable); }, array('shared' => 'en'));
check('Two German words dragged on top and changed there: German keeps its own', 1, substr_count(texts($merged)['de'], 'Montags geschlossen.'));
check('Two German words dragged on top and changed there' . ': the post stays as it was, one entry', true, policy($merged));
$merged = $t18_trip(row(whole("Welcome.\n\nWifi 21\n\nBye.", "Willkommen.\n\nWifi 24\n\nTschüss.", "Bienvenidos a casa.\n\nWifi 27\n\nAdiós a todos.")), function($readable) { return str_replace(array("Wifi 27\n\nAdiós a todos.", 'Wifi 21'), array('', 'Wifi 27'), $readable); });
check('Two Spanish paragraphs deleted, and English has the words of the short one by chance: asked about the English line, and they stay deleted', array(array('shared en'), 0, 0), array($t24_ask($merged), substr_count(texts($merged)['es'], 'Wifi 27'), substr_count(texts($merged)['es'], 'Adiós')));
check('  a heading becomes a paragraph, with more blank lines below it', "One.\n\nA\n\n\nTwo.", $t29_space("One.\n\n<h2>A</h2>\n\n\nTwo.", "One.\n\nA\n\nTwo."));
$t29_h = function($text) { return "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">$text</h2>\n<!-- /wp:heading -->"; };
$merged = $t18_trip(row($t29_li(array(whole('Breakfast', 'Frühstück', 'Desayuno') . ': 28 €')) . "\n\n" . $t29_h(whole('Parking', 'Parkplatz', 'Aparcamiento') . ': 36 €')), function($readable) use ($t29_li, $t29_h) { return str_replace(array('Parking: 36', $t29_li(array('Frühstück: 28 €')) . "\n\n" . $t29_h('Parkplatz: 36 €')), array('Parking: 116', $t29_li(array('Frühstück: 28 €', 'Parkplatz: 36 €'))), $readable); }, $t25_all);
check('German makes one list of a list and a heading, and the price in it changes for all: one list with the new price', array(array(), $t29_li(array('Frühstück: 28 €', 'Parkplatz: 116 €')), 1), array($t24_ask($merged), texts($merged)['de'], substr_count(texts($merged)['es'], 'Aparcamiento: 116 €')));
// I2, I3, I5.
$reset(); $fail = function($query) use ($wpdb) { return strpos($query, "UPDATE {$wpdb->posts} SET") === 0 ? 'UPDATE no_such_table SET a = 1' : $query; };
add_filter('query', $fail); $wpdb->suppress_errors(true); $report = $back(); remove_filter('query', $fail); $wpdb->suppress_errors(false); $stopped = dump(); $back();
check('I3 a database error: every post is listed and stays, a later run brings them back', array(array_fill(0, count($ids), 'database'), 0, $converted, $original, array()), array(array_column($report['skipped'], 2), $report['written'], $stopped, dump(), originals()));
$reset(); $fail = function($query) use ($wpdb, $ids) { return strpos($query, "UPDATE {$wpdb->posts} SET") === 0 && strpos($query, "WHERE ID = {$ids[0]} ") ? 'UPDATE no_such_table SET a = 1' : $query; };
add_filter('query', $fail); $wpdb->suppress_errors(true); $report = $back(); remove_filter('query', $fail); $wpdb->suppress_errors(false);
check('I3 one post always fails: the ones after it are restored', array(array(array($ids[0], '', 'database')), array_slice($original, 1)), array($report['skipped'], array_slice(dump(), 1))); $back();
$reset(); $fail = function($query) use ($wpdb) { return strpos($query, "UPDATE {$wpdb->posts} SET") === 0 || $query === 'SELECT 1' ? 'SELECT 1 FROM no_such_table' : $query; };
add_filter('query', $fail); $wpdb->suppress_errors(true); $report = $back(); remove_filter('query', $fail); $wpdb->suppress_errors(false);
check('I3 the database is gone: the run stops', array(false, $converted), array($report, dump())); $back();
$wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); qtrad_readable_save($first, 50); $back();
check('I5 only saved, never written: the copies go, the posts stay', array($original, array()), array(dump(), originals()));

// Moved text with the database, 1.15.0: the post keeps its translations, one entry holds the edited version until
// somebody closes it, and what has nothing to do with it is merged as always.
$wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); $wpdb->query("DELETE FROM {$wpdb->posts} WHERE ID > $first");
$d_add = function($post) use ($wpdb) { $wpdb->insert($wpdb->posts, $post + array('post_status' => 'publish', 'post_author' => 1, 'post_date' => '2020-01-01 00:00:00', 'post_date_gmt' => '2020-01-01 00:00:00', 'post_modified' => '2020-01-02 00:00:00', 'post_modified_gmt' => '2020-01-02 00:00:00', 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => '')); return (int) $wpdb->insert_id; };
$d_text = whole("The lamp is made of brass.\n\nIt weighs two kilos.", "Die Lampe ist aus Messing.\n\nSie wiegt zwei Kilo.", "La lámpara es de latón.\n\nPesa dos kilos.");
$d_lamp = row($d_text, whole('Lamp', 'Lampe', 'Lámpara'), whole('Handmade brass lamp', 'Handgefertigte Messinglampe', 'Lámpara de latón hecha a mano'), 'product');
$d_page = row($d_text, whole('Lamp', 'Lampe', 'Lámpara'), '', 'page');
$d_bare = row($d_text, whole('Lamp', 'Lampe', 'Lámpara'), 'A lamp for every room.', 'product');
$d = array('drag' => $d_add($d_lamp), 'plain' => $d_add($d_page), 'revised' => $d_add($d_page), 'bare' => $d_add($d_bare), 'border' => $d_add($d_lamp));
$d_first = min($d) - 1;
qtrad_readable_save($d_first, 50); qtrad_readable_write(0, 50);
$d_up = function($id) use ($r34_cut) { set($id, array('post_content' => "Sie wiegt zwei Kilo.\n\n" . $r34_cut(get($id), "\n\nSie wiegt zwei Kilo."))); };
// A German paragraph dragged on top, and the title changed on top in the same save.
$d_up($d['drag']); set($d['drag'], array('post_title' => 'Brass lamp'));
// An edit where the text stands, in the accordion and on top.
edit($d['plain'], 'Sie wiegt zwei Kilo.', 'Sie wiegt drei Kilo.'); edit($d['plain'], 'It weighs two kilos.', 'It weighs three kilos.');
$d_up($d['revised']);
// Into a short description that has no languages, so that qTrad never wrote it.
set($d['bare'], array('post_content' => $r34_cut(get($d['bare']), "\n\nSie wiegt zwei Kilo."), 'post_excerpt' => "A lamp for every room.\n\nSie wiegt zwei Kilo."));
// Inside the German accordion, from the text to above the short description.
set($d['border'], array('post_content' => str_replace("Handgefertigte Messinglampe\n\nDie Lampe ist aus Messing.", "Die Lampe ist aus Messing.\n\nHandgefertigte Messinglampe", get($d['border']))));
$d_edited = array(); foreach ($d as $name => $id) $d_edited[$name] = array(get($id), get($id, 'post_excerpt'));
$d_report = qtrad_readable_restore(0, 50);
$d_open = function($id) { $questions = qtrad_readable_questions($id); return array_values(array_map(function($q) { return $q['reason']; }, array_filter($questions ? $questions : array(), function($q) { return '' === $q['answer']; }))); };
$d_copies = function($id) { return array_values(array_filter(originals(), function($row) use ($id) { return (int) $row['object_id'] === $id; })); };
sort($d_report['review']);
check('Moved text, database: the four posts with moved text wait, all five are written, none is skipped', array(array($d['drag'], $d['revised'], $d['bare'], $d['border']), 5, array()), array($d_report['review'], $d_report['written'], $d_report['skipped']));
check('  a paragraph dragged on top: text and short description as they were, the title changed on top is merged', array($d_lamp['post_content'], $d_lamp['post_excerpt'], '[:en]Brass lamp[:de]Lampe[:es]Lámpara[:]'), array(get($d['drag']), get($d['drag'], 'post_excerpt'), get($d['drag'], 'post_title')));
$d_q = qtrad_readable_questions($d['drag']);
check('  one entry, for text and short description, that can only be closed, and it names the line and its places', array(array('dragged'), array('post_content', 'post_excerpt'), array('discard'), array(array('Sie wiegt zwei Kilo.', 'de', 'text'))), array($d_open($d['drag']), $d_q[0]['fields'], $d_q[0]['answers'], $d_q[0]['lines']));
$d_kept = $wpdb->get_var($wpdb->prepare("SELECT edited FROM {$wpdb->prefix}qtrad_originals WHERE object_id = %d AND field = 'post_content'", $d['drag']));
check('  the version saved without qTrad is kept with the entry', $d_edited['drag'][0], $d_kept);
check('  the post edited where the text stands: merged in both languages, no copy left', array(str_replace(array('two kilos', 'zwei Kilo'), array('three kilos', 'drei Kilo'), $d_page['post_content']), array()), array(get($d['plain']), $d_copies($d['plain'])));
$d_rev = function($id, $text) use ($wpdb) { return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision' AND post_content = %s", $id, $text)); };
check('  a page keeps revisions: one has the version saved without qTrad', array(1, $d_page['post_content']), array($d_rev($d['revised'], $d_edited['revised'][0]), get($d['revised'])));
check('  a product keeps none, and none is made', 0, (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision'", $d['drag'])));
check('  into a short description without languages: the text as it was, the short description as somebody saved it, one entry for the text', array($d_bare['post_content'], $d_edited['bare'][1], array('dragged'), array('post_content')), array(get($d['bare']), get($d['bare'], 'post_excerpt'), $d_open($d['bare']), qtrad_readable_questions($d['bare'])[0]['fields']));
check('  across the border inside the German accordion: both as they were, one entry', array($d_lamp['post_content'], $d_lamp['post_excerpt'], array('dragged')), array(get($d['border']), get($d['border'], 'post_excerpt'), $d_open($d['border'])));
ob_start(); qtrad_readable_page_review(array(), 0, ''); $d_html = ob_get_clean();
check('  the page shows the line, where it went, both versions of the text, and only the button that closes', array(true, true, true, true, 0, 0), array(false !== strpos($d_html, '&quot;Sie wiegt zwei Kilo.&quot;, from the accordion of Deutsch to the main text'), false !== strpos($d_html, 'As qTrad had written it'), false !== strpos($d_html, 'I have what I need, close this entry'), false !== strpos($d_html, 'this page is the only place that has it'), substr_count($d_html, 'All languages'), substr_count($d_html, 'Discard the edit')));
$d_few = function() { return 1; }; add_filter('wp_revisions_to_keep', $d_few); ob_start(); qtrad_readable_page_review(array(), 0, ''); $d_html = ob_get_clean(); remove_filter('wp_revisions_to_keep', $d_few);
check('  where only a few revisions are kept, the page does not promise that the revision stays', array(0, true), array(substr_count($d_html, 'and stays after this entry is closed'), false !== strpos($d_html, 'keeps only a few revisions')));
ob_start(); qtrad_readable_page_review(array(), 0, ''); $d_html = ob_get_clean();
check('  without a limit it says once that the revision stays, for the page', 1, substr_count($d_html, 'and stays after this entry is closed'));
check('  the page names the lines that differ before the whole texts, and says not to restore the revision', array(true, true), array(false !== strpos($d_html, 'Lines of the edit, none of which was applied'), false !== strpos($d_html, 'do not restore it')));
ob_start(); qtrad_readable_show_text('<p>a &lt;b&gt; &amp;amp; c</p>'); $d_box = ob_get_clean();
check('  the HTML is shown as it is stored, with its entities', true, false !== strpos($d_box, '&lt;p&gt;a &amp;lt;b&amp;gt; &amp;amp;amp; c&lt;/p&gt;'));
$d_again = qtrad_readable_restore(0, 50);
check('  another run changes nothing and opens nothing new', array(array('dragged'), $d_lamp['post_content'], 1), array($d_open($d['drag']), get($d['drag']), count(qtrad_readable_questions($d['drag']))));
check('  an answer for all languages is refused', array('invalid', array('dragged')), array(qtrad_readable_answer($d['drag'], $d_q[0]['key'], 'all'), $d_open($d['drag'])));
// Somebody copies what was needed into the post with qTrad while the entry is open.
set($d['drag'], array('post_content' => str_replace('Sie wiegt zwei Kilo.', 'Sie wiegt genau zwei Kilo.', get($d['drag']))));
check('  closed after an edit made by hand with qTrad: done, the edit by hand stays, the title too, no copy left', array('done', str_replace('Sie wiegt zwei Kilo.', 'Sie wiegt genau zwei Kilo.', $d_lamp['post_content']), $d_lamp['post_excerpt'], '[:en]Brass lamp[:de]Lampe[:es]Lámpara[:]', array()), array(qtrad_readable_answer($d['drag'], $d_q[0]['key'], 'discard'), get($d['drag']), get($d['drag'], 'post_excerpt'), get($d['drag'], 'post_title'), $d_copies($d['drag'])));
$d_key = qtrad_readable_questions($d['revised'])[0]['key'];
check('  the page closed: done, the text as it was, and the revision with the version saved without qTrad is still there', array('done', $d_page['post_content'], 1, array()), array(qtrad_readable_answer($d['revised'], $d_key, 'discard'), get($d['revised']), $d_rev($d['revised'], $d_edited['revised'][0]), $d_copies($d['revised'])));
foreach (array('bare', 'border') as $d_name) qtrad_readable_answer($d[$d_name], qtrad_readable_questions($d[$d_name])[0]['key'], 'discard');
check('  all closed: no copies left, and nothing to restore', array(array(), array('next' => 0, 'written' => 0, 'review' => array(), 'skipped' => array())), array(originals(), qtrad_readable_restore(0, 50)));

// A long post whose merge once ended the whole request (time limit, memory limit): decided 2027-01-02, the way back
// must get past it. It keeps its original, one entry holds the edited version, and the posts after it come back.
$wpdb->query("DELETE FROM {$wpdb->prefix}qtrad_originals"); $wpdb->query("DELETE FROM {$wpdb->posts} WHERE ID > $first");
$s_lines = function($lang) { $list = array(); for ($i = 0; $i < 400; $i++) $list[] = "$lang line number $i of the long page."; return implode("\n\n", $list); };
$s_long = row(whole($s_lines('English'), $s_lines('Deutsch'), $s_lines('Español')), whole('Long', 'Lang', 'Largo'), '', 'page');
$s = array('long' => $d_add($s_long), 'after' => $d_add($d_page), 'fine' => $d_add($s_long));
qtrad_readable_save(min($s) - 1, 50); qtrad_readable_write(0, 50);
foreach (array('long', 'fine') as $s_name) edit($s[$s_name], 'Deutsch line number 7 of', 'Deutsch line number seven of');
edit($s['after'], 'Sie wiegt zwei Kilo.', 'Sie wiegt drei Kilo.');
$s_edited = get($s['long']);
// As a request leaves it that died in the merge of this post.
update_option('qtrad_readable_slow', array($s['long'] => time()), false);
$s_report = qtrad_readable_restore(0, 50);
check('A long post that once ended the request: it waits with one entry, the post after it and another long one are merged, nothing is skipped', array(array($s['long']), 3, array(), str_replace('zwei Kilo', 'drei Kilo', $d_page['post_content']), str_replace('Deutsch line number 7 of', 'Deutsch line number seven of', $s_long['post_content'])), array($s_report['review'], $s_report['written'], $s_report['skipped'], get($s['after']), get($s['fine'])));
$s_q = qtrad_readable_questions($s['long']);
check('  it has its original, the entry can only be closed, and the edited version is kept with it and in a revision', array($s_long['post_content'], array('slow'), array('discard'), array('post_content'), $s_edited, 1), array(get($s['long']), array_column($s_q, 'reason'), $s_q[0]['answers'], $s_q[0]['fields'], $wpdb->get_var($wpdb->prepare("SELECT edited FROM {$wpdb->prefix}qtrad_originals WHERE object_id = %d AND field = 'post_content'", $s['long'])), $d_rev($s['long'], $s_edited)));
check('  the note about the request that died is gone', false, get_option('qtrad_readable_slow'));
ob_start(); qtrad_readable_page_review(array(), 0, ''); $s_html = ob_get_clean();
check('  the page says why, shows the line that differs and both versions', array(true, true, true), array(false !== strpos($s_html, 'too long to merge by itself'), false !== strpos($s_html, 'Deutsch line number seven of the long page.'), false !== strpos($s_html, 'As qTrad had written it')));
check('  another run leaves it as it is, and closing it ends it: done, the original stays, no copies', array(array($s['long']), 'done', $s_long['post_content'], array()), array(qtrad_readable_restore(0, 50)['review'], qtrad_readable_answer($s['long'], $s_q[0]['key'], 'discard'), get($s['long']), originals()));

$wpdb->query("DROP TABLE {$wpdb->prefix}qtrad_originals");
$wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE post_id > $first");
$wpdb->query("DELETE FROM {$wpdb->posts} WHERE ID > $first");

$failed = array_filter($results, function($r) { return !$r['pass']; });
foreach ($before as $name => $value) false === $value ? delete_option($name) : update_option($name, $value);
echo json_encode(array('environment' => array('wordpress' => get_bloginfo('version'), 'php' => PHP_VERSION), 'passed' => count($results) - count($failed), 'total' => count($results), 'cases' => $results), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n";
exit($failed ? 1 : 0);
