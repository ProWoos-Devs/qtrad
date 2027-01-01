<?php
// Complianz adapter checks and the fixture for complianz-http.py: run on the matrix fixture with Complianz and the installed qTrad copy active.
if (empty($argv[1]) || !is_file($argv[1] . '/.qtrad-disposable')) { fwrite(STDERR, "Supply a matrix fixture.\n"); exit(2); }
define('WP_CLI', false);
$host = getenv('QTRAD_TEST_HOST') ?: '127.0.0.1:8931';
$_SERVER['HTTP_HOST'] = $host; $_SERVER['REQUEST_URI'] = '/';
require $argv[1] . '/wp-load.php';
if (!class_exists('COMPLIANZ') || !function_exists('qtrad_cmplz_translate')) { fwrite(STDERR, "Complianz and qTrad must both be active.\n"); exit(2); }
add_filter('pre_wp_mail', '__return_false', PHP_INT_MAX);
wp_set_current_user(1);
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
$cases = array();
function cmplz_case($name, $expected, $actual) {
    global $cases; $cases[] = array('case'=>$name, 'pass'=>$expected === $actual, 'expected'=>$expected, 'actual'=>$actual);
}
function cmplz_ml($text) { return "[:en]{$text} EN[:de]{$text} DE[:es]{$text} ES[:]"; }
update_option('qtranslate_enabled_languages', array('en','de','es'));
update_option('qtranslate_default_language', 'en');
update_option('qtranslate_url_mode', 2);
update_option('qtranslate_hide_default_language', '1');
update_option('qtranslate_show_displayed_language_prefix', '1');
update_option('qtranslate_text_field_filters', array());
update_option('qtrad_settings', array('write_format'=>'keep', 'extra_fields'=>'', 'translate_meta'=>false, 'translate_options'=>'none'));
update_option('permalink_structure', '/%postname%/');
qtrad_reset_config();
if (($argv[2] ?? '') === '--clean-up') {
    // The pages would show in the menus of later suites.
    foreach (get_posts(array('post_type'=>'page', 'numberposts'=>-1, 'meta_key'=>'_qtrad_cmplz_fixture')) as $page) wp_delete_post($page->ID, true);
    exit(0);
}
// Complianz creates its tables in wp-admin or cron only.
add_filter('wp_doing_cron', '__return_true'); do_action('cmplz_install_tables'); remove_filter('wp_doing_cron', '__return_true');
if (!cmplz_get_default_banner_id()) { $new = new CMPLZ_COOKIEBANNER(); $new->save(); }
$options = array_merge((array) get_option('cmplz_options', array()), array('regions'=>'eu', 'eu_consent_regions'=>'no', 'uses_cookies'=>'yes', 'uses_social_media'=>'no', 'uses_thirdparty_services'=>'yes', 'thirdparty_services_on_site'=>array('youtube'=>1), 'enable_cookie_banner'=>'yes', 'compile_statistics'=>'no', 'cookie-statement'=>'generated', 'organisation_name'=>cmplz_ml('Hotel'), 'blocked_content_text'=>cmplz_ml('Click {category}'), 'enable_cookie_blocker'=>'yes', 'cookie_expiry'=>365));
update_option('cmplz_options', $options);
update_option('cmplz_wizard_completed_once', true);
$banner = cmplz_get_cookiebanner(cmplz_get_default_banner_id());
foreach (array('revoke', 'accept', 'view_preferences', 'save_preferences', 'category_functional') as $field) $banner->$field = cmplz_ml($field);
foreach (array('header', 'dismiss', 'category_prefs', 'category_stats', 'category_all', 'functional_text', 'preferences_text', 'statistics_text', 'marketing_text') as $field) $banner->$field = array('text'=>cmplz_ml($field), 'show'=>true);
$banner->message_optin = '[:en]<p>Message EN</p>[:de]<p>Message DE</p>[:es]<p>Message ES</p>[:]';
$banner->save();
$policy = wp_insert_post(array('post_type'=>'page', 'post_status'=>'publish', 'post_title'=>cmplz_ml('Policy'), 'post_name'=>'qtrad-cookie-policy', 'post_content'=>'[cmplz-document type="cookie-statement" region="eu"]'));
$area = wp_insert_post(array('post_type'=>'page', 'post_status'=>'publish', 'post_title'=>'Consent area', 'post_name'=>'qtrad-consent-area', 'post_content'=>'[cmplz-consent-area id="qta" category="marketing"]' . cmplz_ml('Waiting') . '[/cmplz-consent-area]'));
// The same consent area in the content of every language, as when a translation starts as a copy.
$areas = array();
foreach (array('block'=>'<!-- wp:complianz/consent-area {"blockId":"qtb","consentedContent":"block %1$s"} /-->', 'shortcode'=>'[cmplz-consent-area id="qts"]shortcode %1$s[/cmplz-consent-area]', 'default'=>'[cmplz-consent-area]default %1$s[/cmplz-consent-area]') as $kind => $text) {
    $areas[$kind] = wp_insert_post(wp_slash(array('post_type'=>'page', 'post_status'=>'publish', 'post_title'=>$kind, 'post_content'=>'[:en]' . sprintf($text, 'EN') . '[:de]' . sprintf($text, 'DE') . '[:es]' . sprintf($text, 'ES') . '[:]')));
}
foreach (array_merge(array($policy, $area), $areas) as $page) add_post_meta($page, '_qtrad_cmplz_fixture', 1);
delete_option('cmplz_transients');
delete_option('rewrite_rules');
wp_cache_flush();

// Settings screens and visitors.
$GLOBALS['qtrad_translates_values'] = false;
qtrad_set_language('de');
cmplz_case('settings screens read the stored banner texts', cmplz_ml('accept'), apply_filters('cmplz_cookiebanner_settings', array('accept'=>cmplz_ml('accept')), null)['accept']);
cmplz_case('settings screens read the stored WPML strings', cmplz_ml('x'), cmplz_translate(cmplz_ml('x'), 'x'));
$GLOBALS['qtrad_translates_values'] = true;
cmplz_case('visitors read banner texts in their language', array('accept'=>'accept DE', 'header'=>array('text'=>'header DE', 'show'=>1)), apply_filters('cmplz_cookiebanner_settings', array('accept'=>cmplz_ml('accept'), 'header'=>array('text'=>cmplz_ml('header'), 'show'=>1)), null));
cmplz_case('texts sent through the WPML filter', 'x DE', cmplz_translate(cmplz_ml('x'), 'x'));
cmplz_case('WPML strings of other plugins stay as they are', cmplz_ml('x'), apply_filters('wpml_translate_single_string', cmplz_ml('x'), 'other', 'x'));
cmplz_case('an address without a translation gets no language name', 'https://example.com/', cmplz_translate('[:en]https://example.com/[:]', 'x'));

// Complianz's options, as a page for a visitor registers them.
qtrad_register_complianz_hooks();
cmplz_case('options in the language of the visitor', array('Hotel DE', 'Click {category} DE'), array(cmplz_get_option('organisation_name'), cmplz_get_option('blocked_content_text')));
$read = get_option('cmplz_options'); $read['cookie_expiry'] = 180;
update_option('cmplz_options', $read);
$stored = qtrad_raw_option('cmplz_options');
cmplz_case('options written back by a visitor page keep every language', array(cmplz_ml('Hotel'), cmplz_ml('Click {category}'), 180), array($stored['organisation_name'], $stored['blocked_content_text'], $stored['cookie_expiry']));
$GLOBALS['qtrad_raw_options'] = true; $only = get_option('cmplz_options'); $GLOBALS['qtrad_raw_options'] = false;
$only['blocked_content_text'] = '[:en]Only {category}[:]'; update_option('cmplz_options', $only);
cmplz_case('options without a translation get no language name', 'Only {category}', get_option('cmplz_options')['blocked_content_text']);
update_option('cmplz_options', get_option('cmplz_options'));
cmplz_case('and written back they stay as stored', '[:en]Only {category}[:]', qtrad_raw_option('cmplz_options')['blocked_content_text']);
$only['blocked_content_text'] = cmplz_ml('Click {category}'); update_option('cmplz_options', $only);
// The settings an earlier answer recommended may stay on.
add_filter('wpml_translate_single_string', 'qtranxf_useCurrentLanguageIfNotFoundUseDefaultLanguage');
cmplz_case('the text filter setting may stay on', array('Hotel DE', 'x DE'), array(cmplz_get_option('organisation_name'), cmplz_translate(cmplz_ml('x'), 'x')));

remove_filter('wpml_translate_single_string', 'qtranxf_useCurrentLanguageIfNotFoundUseDefaultLanguage');

// Consent path.
$home = get_option('home');
cmplz_case('consent path without a language', '/', apply_filters('cmplz_cookie_path', '/de/'));
$sub = function () { return 'https://example.com/sub'; };
add_filter('option_home', $sub);
cmplz_case('consent path of a site in a subdirectory', '/sub/', apply_filters('cmplz_cookie_path', '/sub/de/'));
cmplz_case('consent for the whole domain stays', '/', apply_filters('cmplz_cookie_path', '/'));
remove_filter('option_home', $sub);

// The REST language ends with its request.
$GLOBALS['qtrad_translates_values'] = false;
qtrad_set_language('en');
$request = new WP_REST_Request('GET', '/complianz/v1/manage_consent_html'); $request->set_param('lang', 'es');
// The texts themselves are checked over HTTP: this process keeps the banner it first read.
cmplz_case('the policy page can ask for its checkboxes', 200, rest_do_request($request)->get_status());
add_shortcode('qtrad_nested', function () { rest_do_request(new WP_REST_Request('GET', '/wp/v2/types')); return cmplz_translate(cmplz_ml('nested'), 'x'); });
$nested = wp_insert_post(array('post_type'=>'page', 'post_status'=>'publish', 'post_title'=>'Nested', 'post_content'=>'[cmplz-consent-area id="n"][qtrad_nested][/cmplz-consent-area]'));
$inner = new WP_REST_Request('GET', '/complianz/v1/consent-area/' . $nested . '/n'); $inner->set_param('lang', 'de');
cmplz_case('content that makes REST requests of its own', 'nested DE', rest_do_request($inner)->get_data());
wp_update_post(wp_slash(array('ID'=>$nested, 'post_content'=>'[:en][cmplz-consent-area id="n"]EN [qtrad_count][/cmplz-consent-area][:de][cmplz-consent-area id="n"]DE [qtrad_count][/cmplz-consent-area][:]')));
$runs = 0; add_shortcode('qtrad_count', function () use (&$runs) { return 'run ' . ++$runs; });
cmplz_case('a shortcode in translated consented content runs once', 'DE run 1', rest_do_request($inner)->get_data());
cmplz_case('and shortcodes work afterwards', 'run 2', do_shortcode('[qtrad_count]'));
wp_update_post(array('ID'=>$nested, 'post_status'=>'private')); wp_set_current_user(0);
cmplz_case('consented content of a private post is refused', 403, rest_do_request($inner)->get_status());
cmplz_case('and shortcodes still work', 'run 3', do_shortcode('[qtrad_count]'));
wp_delete_post($nested, true); wp_set_current_user(1);
cmplz_case('afterwards the request has its own language and stored values', array('en', cmplz_ml('x')), array(qtrad_current_language(), cmplz_translate(cmplz_ml('x'), 'x')));
unset($GLOBALS['qtrad_translates_values']);
delete_option('cmplz_transients');
$failed = array_filter($cases, function ($case) { return !$case['pass']; });
echo json_encode(array('passed'=>count($cases) - count($failed), 'total'=>count($cases), 'fixtures'=>array('policy'=>$policy, 'area'=>$area) + $areas, 'cases'=>$cases), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
exit($failed ? 1 : 0);
