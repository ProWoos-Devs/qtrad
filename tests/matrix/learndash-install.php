<?php
// LearnDash creates its tables during the first wp-admin request after activation; this is that request.
$root = isset($argv[1]) ? $argv[1] : '';
if (!is_file($root . '/.qtrad-disposable')) { exit(2); }
define('WP_CLI', false);
define('WP_ADMIN', true);
$_SERVER['HTTP_HOST'] = '127.0.0.1:8931'; $_SERVER['REQUEST_URI'] = '/wp-admin/'; $_SERVER['HTTP_USER_AGENT'] = 'qTrad tests';
require $root . '/wp-load.php';
// That request also schedules the one-time redirect to LearnDash's setup wizard, which an administrator would see next.
delete_option('learndash_setup_wizard_redirect');
global $wpdb;
$table = LDLMS_DB::get_table_name('user_activity');
$exists = $table === $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
echo json_encode(array('user_activity_table' => $exists)) . "\n";
exit($exists ? 0 : 1);
