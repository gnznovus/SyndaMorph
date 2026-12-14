<?php
declare(strict_types=1);
/** Read-only synthetic transfer test. Uses actual WordPress permissions and block parser. */
$root = getenv('SM_PRIVATE_TEST_WP_ROOT');
$module = getenv('SM_PRIVATE_TEST_MODULE');
if (!$root || !$module) throw new RuntimeException('Missing disposable test options.');
$GLOBALS['wp_filter']['option_active_plugins'][5][] = ['function'=>static fn() => [], 'accepted_args'=>0];
require rtrim($root, '/') . '/wp-load.php';
require_once $module . '/storage-private-font-compare.php';
const SYNDAMORPH_SOURCE_WIDTHS = [1440,768,375];
const TEST_REF = 'REF-000008';
const TEST_REGION = 'aaaaaaaaaaaaaaaaaaaaaaaa';
const TEST_CONTENT = '<!-- wp:group {"className":"sm-rooms-layout","layout":{"type":"default"}} --><div class="wp-block-group sm-rooms-layout"><!-- wp:paragraph --><p>Room specimen</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
function packet_check(bool $ok,string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function syndamorph_history_latest(int $id,string $type): ?array {
    return $id===27 && $type==='scope_manifest' ? [
        'selected'=>TEST_REGION,'jobId'=>TEST_REF,'regions'=>[TEST_REGION=>['roomsReplayAvailable'=>true,'checkpoint'=>33]],
    ] : null;
}
function syndamorph_scope_checkpoint(int $id,int $event): ?array {
    if ($id!==27 || $event!==33) return null;
    return ['variants'=>array_fill_keys(SYNDAMORPH_SOURCE_WIDTHS, [
        'bounds'=>['height'=>140,'y'=>20],'screenshot'=>'/9j/AAAA',
        'html'=>'PRIVATE_RAW_SOURCE_MUST_NOT_TRAVEL',
    ])];
}
function syndamorph_scope_reveal_receipt(array $manifest,array $region,array $source,bool $rooms): ?array {
    return $rooms && isset($source['variants'][1440]) ?
        ['archiveId'=>str_repeat('b',64),'sourceSha256'=>str_repeat('c',64),'other'=>'PRIVATE_RECEIPT_MUST_NOT_TRAVEL'] : null;
}
function syndamorph_rooms_content(array $source,array $receipt): string { return TEST_CONTENT; }
function syndamorph_native_core_preview(array $blocks): string { return '<div class="sm-rooms-layout"><p>Room specimen</p></div>'; }
function syndamorph_rooms_visual_slide(string $markup): ?string { return $markup; }

$admins = get_users(['role'=>'administrator','number'=>1]);
wp_set_current_user(0);
$blocked = syndamorph_private_rooms_typography_packet(27,TEST_REF);
packet_check(is_wp_error($blocked) && $blocked->get_error_code()==='sm_private_typography_forbidden','Anonymous export allowed');
wp_set_current_user((int)$admins[0]->ID);
$wrong = syndamorph_private_rooms_typography_packet(27,'REF-000009');
packet_check(is_wp_error($wrong) && $wrong->get_error_code()==='sm_private_typography_job','Wrong export identity allowed');
$packet = syndamorph_private_rooms_typography_packet(27,TEST_REF);
packet_check(is_array($packet),'Verified source did not yield transfer packet');
$wire = wp_json_encode($packet);
packet_check(!str_contains($wire,'PRIVATE_RAW_SOURCE') && !str_contains($wire,'PRIVATE_RECEIPT') &&
    !str_contains($wire,'data:font') && count($packet['reference'])===3,'Extra source data leaked');
$decoded = json_decode($wire,true);
$okay = syndamorph_private_rooms_compare_packet($decoded,TEST_REF);
packet_check(is_wp_error($okay) && $okay->get_error_code()==='sm_private_typography_missing','Valid transfer should reach the exact-face gate');
$decoded['reference'][0]['screenshot'] = '/9j/AAAB';
$bad = syndamorph_private_rooms_compare_packet($decoded,TEST_REF);
packet_check(is_wp_error($bad) && $bad->get_error_code()==='sm_private_typography_packet','Changed frame allowed');
$bad = syndamorph_private_rooms_compare_packet($packet,'REF-000009');
packet_check(is_wp_error($bad) && $bad->get_error_code()==='sm_private_typography_packet','Wrong local REF identity allowed');
$packet['content'] = str_replace('</div>','<script>0</script></div>',$packet['content']);
$packet['artifactSha256'] = hash('sha256',$packet['content']);
unset($packet['packetSha256']);
$packet['packetSha256'] = hash('sha256',wp_json_encode($packet,JSON_UNESCAPED_SLASHES));
$bad = syndamorph_private_rooms_compare_packet($packet,TEST_REF);
packet_check(is_wp_error($bad) && $bad->get_error_code()==='sm_private_typography_packet','Rehashed active packet allowed');
echo "PASS: administrator-only export, correct REF, three frames, no raw source/font, exact-face gate, tamper and active markup rejected\n";
