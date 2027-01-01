<?php
/** Fixture for tests/query-urls-http.py: a site with the language in the query. Disposable sites only. Usage: query-urls.php <site> <permalink structure>|--clean-up */
$root = rtrim($argv[1], '/');
if (!is_file($root . '/.qtrad-disposable')) { fwrite(STDERR, "Refusing a site without the disposable marker\n"); exit(2); }
$_SERVER['HTTP_HOST'] = '127.0.0.1:8931'; $_SERVER['REQUEST_URI'] = '/';
define('WP_ADMIN', true); define('WP_CLI', true);
require $root . '/wp-load.php';
add_filter('pre_wp_mail', '__return_false', PHP_INT_MAX);
$options = array('page_comments'=>1, 'comments_per_page'=>2, 'default_comments_page'=>'oldest', 'posts_per_page'=>2, 'posts_per_rss'=>2, 'wp_attachment_pages_enabled'=>1, 'show_on_front'=>'posts',
    'qtranslate_enabled_languages'=>array('en','de','es'), 'qtranslate_default_language'=>'en', 'qtranslate_url_mode'=>1, 'qtranslate_hide_default_language'=>'1', 'qtranslate_hide_untranslated'=>'0', 'qtranslate_domains'=>array(),
    'qtranslate_module_slugs'=>array('taxonomy_category'=>array('de'=>'kategorie')), 'qtrad_slugs_present'=>1, 'permalink_structure'=>$argv[2]);
$fixture = get_option('qtrad_query_urls_fixture');
if ('--clean-up' === $argv[2]) {
    foreach (array('attachment', 'child', 'page', 'post') as $name) wp_delete_post($fixture[$name], true);
    foreach ($fixture['posts'] as $id) wp_delete_post($id, true);
    wp_delete_term($fixture['category'], 'category'); wp_delete_term($fixture['tag'], 'post_tag');
    foreach ($fixture['options'] as $name => $value) null === $value ? delete_option($name) : update_option($name, $value);
    delete_option('qtrad_query_urls_fixture'); delete_option('rewrite_rules');
    exit;
}
if (!$fixture) {
    $before = array();
    foreach ($options as $name => $value) $before[$name] = get_option($name, null);
    $content = '[:en]EN one[:de]DE one[:es]ES one[:]<!--nextpage-->[:en]EN two[:de]DE two[:es]ES two[:]';
    $category = wp_insert_term('[:en]Query category[:de]Kategorie[:]', 'category', array('slug'=>'qtrad-query-category'))['term_id'];
    $tag = wp_insert_term('Query tag', 'post_tag', array('slug'=>'qtrad-query-tag'))['term_id'];
    $create = function ($fields) { return wp_insert_post(wp_slash($fields + array('post_status'=>'publish', 'post_author'=>1, 'comment_status'=>'open')), true); };
    $fixture = array('options'=>$before, 'category'=>$category, 'tag'=>$tag, 'posts'=>array(), 'comments'=>array());
    $fixture['post'] = $create(array('post_title'=>'[:en]Query post[:de]Beitrag[:]', 'post_name'=>'qtrad-query-post', 'post_content'=>$content, 'post_category'=>array($category), 'post_date'=>'2026-01-01 00:00:00'));
    for ($i = 0; $i < 5; $i++) {
        $fixture['posts'][] = $id = $create(array('post_title'=>"queryurls $i", 'post_content'=>'[:en]EN[:de]DE[:]', 'post_category'=>array($category), 'post_date'=>'2026-01-0' . ($i + 2) . ' 00:00:00'));
        wp_set_object_terms($id, array($tag), 'post_tag');
        $fixture['comments'][] = wp_insert_comment(array('comment_post_ID'=>$fixture['post'], 'comment_content'=>"Comment $i", 'comment_author'=>'Test', 'comment_approved'=>1, 'comment_date'=>'2026-01-0' . ($i + 1) . ' 00:00:00', 'comment_date_gmt'=>'2026-01-0' . ($i + 1) . ' 00:00:00'));
    }
    $fixture['page'] = $create(array('post_type'=>'page', 'post_title'=>'Query page', 'post_name'=>'qtrad-query-page', 'post_content'=>$content));
    $fixture['child'] = $create(array('post_type'=>'page', 'post_title'=>'Query child', 'post_name'=>'qtrad-query-child', 'post_parent'=>$fixture['page'], 'post_content'=>$content));
    $fixture['attachment'] = wp_insert_attachment(array('post_title'=>'Query file', 'post_name'=>'qtrad-query-file', 'post_status'=>'inherit', 'post_mime_type'=>'image/png', 'post_author'=>1), false, 0);
    update_option('qtrad_query_urls_fixture', $fixture);
}
foreach ($options as $name => $value) update_option($name, $value);
delete_option('rewrite_rules');
echo json_encode(array('structure'=>$argv[2], 'fixtures'=>array_diff_key($fixture, array('options'=>1)))) . "\n";
