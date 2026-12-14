<?php
declare(strict_types=1);
/** Use a disposable WordPress with an authenticated private renderer. */
$root = getenv('SM_PRIVATE_TEST_WP_ROOT');
$module = getenv('SM_PRIVATE_TEST_MODULE');
$stage = $argv[1] ?? '';
if (!$root || !$module || !in_array($stage, ['setup','again','cleanup'], true)) throw new RuntimeException('Missing disposable test options.');
$GLOBALS['wp_filter']['option_active_plugins'][5][] = ['function'=>static fn() => [], 'accepted_args'=>0];
require rtrim($root, '/') . '/wp-load.php';
require_once $module . '/storage-private-fonts.php';
require_once $module . '/production-fonts.php';

function priv_check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
$family = 'SM Private Manrope Proof 2401';
$id = hash('sha256', strtolower($family)."\nnormal\n400");
$key = SYNDAMORPH_PRIVATE_FONT_PREFIX . $id;
$file = ABSPATH . 'wp-content/themes/twentytwentyfive/assets/fonts/manrope/Manrope-VariableFont_wght.woff2';
$bytes = file_get_contents($file);
$admins = get_users(['role'=>'administrator','number'=>1]);
$admin = (int) $admins[0]->ID;
wp_set_current_user($admin);
if ($stage === 'cleanup') {
    delete_option($key);
    exit;
}
if ($stage === 'setup') {
    priv_check(!get_option($key), 'Refusing to alter a pre-existing fixture.');
    $saved = syndamorph_private_font_store($family, '400', 'normal', 'woff2', $bytes);
    priv_check($saved === $id, is_wp_error($saved) ? $saved->get_error_message() : 'Fixture upload failed');
    priv_check(syndamorph_private_font_store($family, '400', 'normal', 'woff2', $bytes) === $id, 'Identical bytes must reuse same face');
    priv_check(is_wp_error(syndamorph_private_font_store($family, '400', 'normal', 'woff2', 'wOF2 malformed')), 'Malformed font accepted');
    priv_check(is_wp_error(syndamorph_private_font_store($family, '400', 'normal', 'otf', $bytes)), 'Mismatched extension accepted');
}
global $wpdb;
$loaded = $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $key));
priv_check(in_array($loaded, ['no','off','auto-off'], true), 'Private bytes must not autoload');
priv_check(!in_array($family, array_column(syndamorph_production_font_families(), 'name'), true), 'Public production registry inherited a private face');
wp_set_current_user(0);
priv_check(syndamorph_private_font_record($id) === null, 'Anonymous private read accepted');
priv_check(is_wp_error(syndamorph_private_font_store('No Public', '400', 'normal', 'woff2', $bytes)), 'Anonymous upload accepted');
priv_check(is_wp_error(syndamorph_private_font_proof($id)), 'Anonymous private render accepted');
wp_set_current_user($admin);
// Deliberately trip the old bridge if accidentally called. The local renderer path must not use it.
add_filter('pre_http_request', static function() { throw new RuntimeException('WordPress/shared HTTP transport received the private proof.'); });
$receipt = syndamorph_private_font_proof($id);
priv_check(is_array($receipt) && $receipt === ['status'=>'ready','fontSha256'=>hash('sha256',$bytes),'width'=>768],
    is_wp_error($receipt) ? $receipt->get_error_message() : 'Unexpected proof');
echo "PASS $stage: private site option, anonymous denied, isolated Chromium loaded face, metadata-only receipt\n";
