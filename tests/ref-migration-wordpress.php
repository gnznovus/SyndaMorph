<?php
/** Run through stdin in the disposable REF migration WordPress container. */
if ( 'cli' !== PHP_SAPI ) { exit( 1 ); }
$mode = getenv( 'SYNDAMORPH_REF_TEST_MODE' ) ?: 'transport';
if ( 'install' === $mode ) { define( 'WP_INSTALLING', true ); }
require '/var/www/html/wp-load.php';

function require_ref_migration( bool $condition, string $message ): void {
    if ( $condition ) { return; }
    fwrite( STDERR, $message . PHP_EOL );
    exit( 1 );
}

require_ref_migration( defined( 'WP_ENVIRONMENT_TYPE' ) && 'local' === WP_ENVIRONMENT_TYPE &&
    defined( 'SYNDAMORPH_SHARED_BACKEND_URL' ) && 'https://shared-backend.test:8443' === SYNDAMORPH_SHARED_BACKEND_URL,
    'This test requires the disposable REF migration Compose stack.' );
if ( 'install' === $mode ) {
    if ( ! is_blog_installed() ) {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        wp_install( 'SyndaMorph REF test', 'ref_test_admin', 'ref-test@example.invalid', false, '', 'ref-local-editor-fixture-password' );
    }
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    require_ref_migration( ! is_wp_error( activate_plugin( 'syndamorph/syndamorph.php' ) ), 'SyndaMorph activation failed.' );
    require_ref_migration( syndamorph_history_install(), 'SyndaMorph history setup failed.' );
    echo "PASS: disposable WordPress and SyndaMorph installed.\n";
    exit( 0 );
}
require_ref_migration( syndamorph_internal_token( 'backend' ) === null && syndamorph_internal_token( 'renderer' ) === null,
    'Legacy capture or renderer credentials are present.' );

$status = syndamorph_transport_self_test();
require_ref_migration( $status['Capture'] === 'Verified' && $status['Renderer'] === 'Verified',
    'Capture or Renderer failed: ' . wp_json_encode( array_intersect_key( $status, array( 'Capture' => true, 'Renderer' => true ) ) ) );
foreach ( array( 'capture', 'renderer' ) as $tool ) {
    $anonymous = wp_remote_get( SYNDAMORPH_SHARED_BACKEND_URL . '/api/capabilities/' . $tool . '/healthz',
        array( 'redirection' => 0, 'timeout' => 5 ) );
    require_ref_migration( 403 === wp_remote_retrieve_response_code( $anonymous ), 'Anonymous ' . $tool . ' request was not denied.' );
}
echo "PASS: WordPress TLS transport verified for Capture and Chromium inspection. Anonymous requests denied.\n";

if ( 'transport' === $mode ) { exit( 0 ); }
if ( 'discover' === $mode ) {
    $url = 'https://www.syndacast.com/2026/BKKGOPrototype1/index.html';
    $source = syndamorph_production_source_capture( $url, null );
    require_ref_migration( ! is_wp_error( $source ), 'BKKGO discovery failed: ' .
        ( is_wp_error( $source ) ? $source->get_error_code() : '' ) );
    $manifest = $source['manifest'];
    require_ref_migration( $manifest['viewportWidths'] === SYNDAMORPH_SOURCE_WIDTHS,
        'BKKGO discovery did not preserve all required viewport widths.' );
    $capture = syndamorph_capture_page( $url, 'browser', true );
    require_ref_migration( ! is_wp_error( $capture ), 'Fresh responsive BKKGO archive failed: ' .
        ( is_wp_error( $capture ) ? $capture->get_error_code() : '' ) );
    $scope = syndamorph_scope_open( 'page', $capture );
    require_ref_migration( ! is_wp_error( $scope ) && count( $scope['regions'] ?? array() ) === 16 &&
        array_column( $scope['captures'], 'width' ) === SYNDAMORPH_SOURCE_WIDTHS,
        'Fresh Full Page intake did not save the 16 BKKGO regions and all three viewports.' );
    echo 'PASS: fresh BKKGO Full Page intake saved ' . $scope['jobId'] . ' (internal ID ' . $scope['id'] .
        ") with 16 regions at 1440, 768 and 375 px.\n";
    exit( 0 );
}
require_ref_migration( in_array( $mode, array( 'assemble', 'editor-copy', 'stage-header' ), true ), 'Unknown REF migration test mode.' );
$job = (int) getenv( 'SYNDAMORPH_REF_TEST_JOB_ID' );
$manifest = syndamorph_history_latest( $job, 'scope_manifest' );
$admin = get_user_by( 'login', 'ref_test_admin' );
require_ref_migration( $admin instanceof WP_User, 'The isolated fixture administrator is missing.' );
wp_set_current_user( $admin->ID );
if ( 'stage-header' === $mode ) {
    $key = array_key_first( $manifest['regions'] ?? array() );
    require_ref_migration( $manifest && $manifest['jobId'] !== 'REF-000030' &&
        ( $manifest['sourceUrl'] ?? '' ) === 'https://www.syndacast.com/2026/BKKGOPrototype1/index.html' &&
        ( $manifest['regions'][ $key ]['kind'] ?? '' ) === 'header', 'Select the freshly captured BKKGO Full Page reference.' );
    $staged = syndamorph_scope_stage_header( $manifest, $key );
    require_ref_migration( ! is_wp_error( $staged ), 'Fresh Recorded Header staging failed: ' .
        ( is_wp_error( $staged ) ? $staged->get_error_code() : '' ) );
    $candidate = syndamorph_scope_candidate( syndamorph_history_latest( $job, 'scope_manifest' ), $key );
    require_ref_migration( ! empty( $candidate['eligible'] ), 'Fresh Recorded Header source or functional QA is pending.' );
    echo 'PASS: fresh BKKGO Recorded Header staged with independent source and functional QA for ' . $manifest['jobId'] . ".\n";
    exit( 0 );
}
require_ref_migration( ( $manifest['jobId'] ?? '' ) === 'REF-000030' && count( $manifest['regions'] ?? array() ) === 16,
    'Seed the accepted BKKGO reference and its 16 saved Patterns into the disposable site.' );
$draft = get_post( $manifest['page']['id'] );
require_ref_migration( $draft && $draft->post_status === 'draft' &&
    hash_equals( $manifest['page']['contentSha256'], hash( 'sha256', $draft->post_content ) ),
    'The saved BKKGO draft differs from its accepted bytes.' );

if ( 'editor-copy' === $mode ) {
    $copy = wp_insert_post( wp_slash( array( 'post_type' => 'page', 'post_status' => 'draft',
        'post_title' => 'BKKGO REF migration editor copy', 'post_content' => $draft->post_content ) ), true );
    require_ref_migration( ! is_wp_error( $copy ) && $copy > 0 && get_post( $copy )->post_content === $draft->post_content,
        'Could not create an editable copy of the exact accepted bytes.' );
    echo wp_json_encode( array( 'acceptedDraft' => $draft->ID, 'editorCopy' => $copy ) ) . PHP_EOL;
    exit( 0 );
}

foreach ( SYNDAMORPH_SOURCE_WIDTHS as $width ) {
    $touch = syndamorph_production_touch( array( 'width' => $width, 'actions' => array() ), $manifest['referenceArchive'] );
    require_ref_migration( ! is_wp_error( $touch ) && ( $touch['evidence']['status'] ?? '' ) === 'observed' &&
        ( $touch['evidence']['width'] ?? 0 ) === $width && ( $touch['receipt']['cache'] ?? '' ) === 'miss',
        'Sealed BKKGO replay failed at ' . $width . ' px: ' . ( is_wp_error( $touch ) ? $touch->get_error_code() :
            ( $touch['evidence']['reason'] ?? 'missing observation' ) ) );
}
echo "PASS: sealed BKKGO source replay observed at all three required widths.\n";

$result = syndamorph_scope_assemble( $manifest );
require_ref_migration( ! is_wp_error( $result ), 'Assembly failed: ' . ( is_wp_error( $result ) ?
    $result->get_error_code() . ' ' . $result->get_error_message() : '' ) );
$page = $result['page'];
$qa = $page['qa'];
$summary = array( 'draft' => $page['id'], 'status' => $result['status'], 'placements' => count( $page['placements'] ),
    'blockCount' => $page['blockCount'] ?? null, 'contentSha256' => $page['contentSha256'],
    'visual' => $qa['passed'] ?? false, 'responsive' => $qa['continuousResponsive']['status'] ?? null,
    'reason' => $qa['reason'] ?? null, 'inspection' => $qa['inspection']['code'] ?? null,
    'rasterReplay' => $qa['visualRasterReplay']['status'] ?? null,
    'rasterReason' => $qa['visualRasterReplay']['reason'] ?? null,
    'fullExtent' => array_column( $qa['fullExtent']['views'] ?? array(), 'pixelDifferenceRatio', 'width' ),
    'firstFold' => array_column( $qa['firstFold']['views'] ?? array(), 'pixelDifferenceRatio', 'width' ) );
echo wp_json_encode( $summary, JSON_UNESCAPED_SLASHES ) . PHP_EOL;
require_ref_migration( $result['status'] === 'completed' && $summary['placements'] === 16 &&
    $summary['blockCount'] === 501 && $page['contentSha256'] === $manifest['page']['contentSha256'],
    'BKKGO full-page assembly did not reproduce its accepted quality gates and bytes.' );
