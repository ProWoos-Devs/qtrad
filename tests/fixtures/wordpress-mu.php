<?php
// Disposable test fixture only; never distributed with qTrad.
add_filter('use_block_editor_for_post', function($use) { return isset($_GET['qtrad_classic']) ? false : $use; });
add_action('edit_form_top', function() { if(isset($_GET['qtrad_classic'])) echo '<input type="hidden" name="qtrad_classic" value="1" />'; });
add_filter('redirect_post_location', function($url) { return isset($_POST['qtrad_classic']) ? add_query_arg('qtrad_classic',1,$url) : $url; });
add_action('init', function() { register_post_type('qtrad_book', array('public'=>true,'show_in_rest'=>true,'rest_base'=>'books','supports'=>array('title','editor','excerpt'))); });
// For tests/query-urls-http.py: the links WordPress builds on the requested page, and what an address resolved to.
add_action('template_redirect', function() {
    global $post, $page, $more, $wp_query;
    if (isset($_SERVER['HTTP_X_QTRAD_RESOLVED'])) {
        header('X-Qtrad-Resolved: ' . json_encode(array('lang'=>qtrad_current_language(), 'id'=>get_queried_object_id(), 'paged'=>(int) get_query_var('paged'), 'page'=>(int) get_query_var('page'), 'cpage'=>(int) get_query_var('cpage'), 'feed'=>is_feed(), 'embed'=>is_embed(), '404'=>is_404())));
    }
    if (empty($_SERVER['HTTP_X_QTRAD_LINKS'])) return;
    $f = get_option('qtrad_query_urls_fixture'); $links = array(); $queried = is_singular() ? get_queried_object() : null;
    $href = function($html, $which = 0) { return preg_match_all('/href="([^"]*)"/', (string) $html, $m) && isset($m[1][$which]) ? html_entity_decode($m[1][$which], ENT_QUOTES) : null; };
    foreach (array('post', 'page', 'child') as $name) {
        $links[$name] = get_permalink($f[$name]);
        $links[$name . ' feed'] = get_post_comments_feed_link($f[$name]);
        $post = get_post($f[$name]); setup_postdata($post); $page = 1; $more = 1;
        $links[$name . ' part 2'] = $href(wp_link_pages(array('echo'=>0)));
    }
    $links['attachment'] = get_permalink($f['attachment']);
    $links['embed'] = get_post_embed_url($f['post']);
    $links['category'] = get_category_link($f['category']); $links['category feed'] = get_term_feed_link($f['category'], 'category');
    $links['tag'] = get_tag_link($f['tag']); $links['tag feed'] = get_term_feed_link($f['tag'], 'post_tag');
    $links['author'] = get_author_posts_url(1); $links['author feed'] = get_author_feed_link(1);
    $links['year'] = get_year_link(2026); $links['search'] = get_search_link('queryurls');
    $links['comment on page 1'] = get_comment_link($f['comments'][0]); $links['comment on page 3'] = get_comment_link($f['comments'][4]);
    $post = $queried;
    if ($queried) {
        setup_postdata($post); $wp_query->comments = get_comments(array('post_id'=>$queried->ID));
        $links['here: canonical'] = wp_get_canonical_url();
        $links['here: comments page 2'] = get_comments_pagenum_link(2);
        $links['here: list of comment pages'] = $href(paginate_comments_links(array('echo'=>false, 'total'=>3, 'current'=>1)));
    } elseif ($wp_query->max_num_pages > 1) {
        $links['here: page 2'] = get_pagenum_link(2, false);
        $links['here: list of pages'] = $href(paginate_links());
        // The way the paginate_links() documentation shows themes.
        $links['here: list of pages of a theme'] = $href(paginate_links(array('base'=>str_replace('999999999', '%#%', esc_url(get_pagenum_link(999999999))), 'format'=>'?paged=%#%', 'current'=>1, 'total'=>3)));
    }
    wp_send_json(array_filter($links));
}, 0);
