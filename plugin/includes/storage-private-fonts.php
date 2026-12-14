<?php
/** Preview-only fonts. Bytes live in the site database, not a web-served directory. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/internal-transport.php';

const SYNDAMORPH_PRIVATE_FONT_PREFIX = '_sm_private_font_v1_';
const SYNDAMORPH_PRIVATE_FONT_LIMIT = 262144;
const SYNDAMORPH_PRIVATE_FONT_COUNT = 40;

function syndamorph_private_fonts_allowed(): bool {
    return current_user_can( 'manage_options' ) && current_user_can( 'upload_files' );
}

function syndamorph_private_font_ids(): array {
    global $wpdb;
    $names = $wpdb->get_col( $wpdb->prepare(
        "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name LIMIT %d",
        $wpdb->esc_like( SYNDAMORPH_PRIVATE_FONT_PREFIX ) . '%', SYNDAMORPH_PRIVATE_FONT_COUNT + 1
    ) );
    $ids = array_map( static fn( string $name ): string => substr( $name, strlen( SYNDAMORPH_PRIVATE_FONT_PREFIX ) ), (array) $names );
    return array_values( array_filter( $ids, static fn( string $id ): bool => preg_match( '/\A[a-f0-9]{64}\z/', $id ) === 1 ) );
}

function syndamorph_private_font_format( string $bytes ): ?string {
    $size = strlen( $bytes );
    if ( $size < 28 || $size > SYNDAMORPH_PRIVATE_FONT_LIMIT ) { return null; }
    $type = array( 'wOF2'=>'woff2', 'wOFF'=>'woff', 'OTTO'=>'otf', "\x00\x01\x00\x00"=>'ttf' )[substr( $bytes, 0, 4 )] ?? null;
    if ( in_array( $type, array( 'woff', 'woff2' ), true ) ) {
        $header = $type === 'woff2' ? 48 : 44;
        if ( $size < $header || unpack( 'N', substr( $bytes, 8, 4 ) )[1] !== $size ||
            unpack( 'n', substr( $bytes, 12, 2 ) )[1] < 1 ) { return null; }
    } elseif ( $type !== null ) {
        $tables = unpack( 'n', substr( $bytes, 4, 2 ) )[1];
        if ( $tables < 1 || 12 + $tables * 16 >= $size ) { return null; }
    }
    return $type;
}

/** Site-scoped immutable face, independent of production jobs. No attachment or REST record. */
function syndamorph_private_font_store( string $family, string $weight, string $style, string $ext, string $bytes ) {
    if ( ! syndamorph_private_fonts_allowed() ) { return new WP_Error( 'sm_private_font_forbidden', 'Not authorized.' ); }
    $family = trim( $family );
    $weight = trim( $weight );
    if ( ! preg_match( '/\A[A-Za-z0-9][A-Za-z0-9 ._-]{0,63}\z/', $family ) ||
        ! preg_match( '/\A(?:[1-9][0-9]{0,2}|1000)\z/', $weight ) ||
        ! in_array( $style, array( 'normal', 'italic' ), true ) ||
        $ext !== syndamorph_private_font_format( $bytes ) ) {
        return new WP_Error( 'sm_private_font_type', 'The font file or face settings are invalid.' );
    }
    $id = hash( 'sha256', strtolower( $family ) . "\n" . $style . "\n" . $weight );
    $sha = hash( 'sha256', $bytes );
    $key = SYNDAMORPH_PRIVATE_FONT_PREFIX . $id;
    global $wpdb;
    $lock = 'sm_priv_font_' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->prefix ), 0, 46 );
    if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,3)', $lock ) ) !== 1 ) {
        return new WP_Error( 'sm_private_font_busy', 'Private font storage is busy. Retry shortly.' );
    }
    try {
        $existing = get_option( $key, null );
        if ( ! $existing && count( syndamorph_private_font_ids() ) < SYNDAMORPH_PRIVATE_FONT_COUNT ) {
            if ( add_option( $key, array( 'family'=>$family, 'weight'=>$weight, 'style'=>$style,
                'format'=>$ext, 'sha256'=>$sha, 'data'=>base64_encode( $bytes ) ), '', false ) ) { return $id; }
            $existing = get_option( $key, null );
        }
        if ( is_array( $existing ) && ( $existing['sha256'] ?? '' ) === $sha &&
            ( $existing['data'] ?? '' ) === base64_encode( $bytes ) ) { return $id; }
        return new WP_Error( $existing ? 'sm_private_font_conflict' : 'sm_private_font_capacity',
            $existing ? 'A different file is already stored for this face.' : 'Private font storage is full or unavailable.' );
    } finally {
        $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
    }
}

function syndamorph_private_font_record( string $id ): ?array {
    if ( ! syndamorph_private_fonts_allowed() || ! preg_match( '/\A[a-f0-9]{64}\z/', $id ) ) { return null; }
    $row = get_option( SYNDAMORPH_PRIVATE_FONT_PREFIX . $id, null );
    if ( ! is_array( $row ) || ! is_string( $row['data'] ?? null ) || strlen( $row['data'] ) > 4 * ceil( SYNDAMORPH_PRIVATE_FONT_LIMIT / 3 ) ||
        ! is_string( $row['family'] ?? null ) || ! preg_match( '/\A[A-Za-z0-9][A-Za-z0-9 ._-]{0,63}\z/', $row['family'] ) ||
        ! is_string( $row['weight'] ?? null ) || ! preg_match( '/\A(?:[1-9][0-9]{0,2}|1000)\z/', $row['weight'] ) ||
        ! in_array( $row['style'] ?? null, array( 'normal', 'italic' ), true ) ||
        hash( 'sha256', strtolower( $row['family'] ) . "\n" . $row['style'] . "\n" . $row['weight'] ) !== $id ) { return null; }
    $bytes = base64_decode( $row['data'], true );
    if ( ! is_string( $bytes ) || ! is_string( $row['sha256'] ?? null ) ||
        ! hash_equals( $row['sha256'], hash( 'sha256', $bytes ) ) ||
        ( $row['format'] ?? null ) === null || syndamorph_private_font_format( $bytes ) !== $row['format'] ) { return null; }
    return $row;
}

/** Host-owned transport, not the ordinary bridge, renderer fallback or WP HTTP debug hooks. */
function syndamorph_private_font_inspect_local( string $payload, string $route = '/inspect' ): ?array {
    if ( ! in_array( $route, array( '/inspect', '/compare', '/check-rooms' ), true ) ||
        strlen( $payload ) > ( $route !== '/compare' ? 2097152 : 811008 ) ) { return null; }
    $base = syndamorph_internal_base( 'renderer' );
    $token = syndamorph_internal_token( 'renderer' );
    if ( ! $base || ! $token || ! function_exists( 'curl_init' ) ) { return null; }
    $host = parse_url( $base, PHP_URL_HOST );
    $port = parse_url( $base, PHP_URL_PORT );
    if ( $host !== '127.0.0.1' && $host !== 'renderer' ) { return null; }
    $url = $base . $route;
    $policy = new WP_Http();
    $proxy = new WP_HTTP_Proxy();
    if ( $policy->block_request( $url ) || ( $proxy->is_enabled() && $proxy->send_through_proxy( $url ) ) ) { return null; }
    $output = '';
    $build = null;
    $protocol = null;
    $options = array(
        CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$payload, CURLOPT_CONNECTTIMEOUT=>4, CURLOPT_TIMEOUT=>35,
        CURLOPT_PROXY=>'', CURLOPT_NOPROXY=>'*', CURLOPT_FOLLOWLOCATION=>false, CURLOPT_IPRESOLVE=>CURL_IPRESOLVE_V4,
        CURLOPT_VERBOSE=>false, CURLOPT_HTTPHEADER=>array(
            'Content-Type: application/json', 'Accept-Encoding: identity', 'Expect:',
            'X-SyndaMorph-Renderer-Token: ' . $token,
        ),
        CURLOPT_HEADERFUNCTION=>static function( $handle, string $line ) use ( &$build, &$protocol ): int {
            if ( preg_match( '/\Ax-syndamorph-inspection-protocol:\s*([0-9]{1,3})\s*\z/i', $line, $pm ) ) { $protocol = $pm[1]; }
            if ( preg_match( '/\Ax-syndamorph-renderer-build:\s*([a-f0-9]{64})\s*\z/i', $line, $match ) ) { $build = strtolower( $match[1] ); }
            return strlen( $line );
        },
        CURLOPT_WRITEFUNCTION=>static function( $handle, string $chunk ) use ( &$output ): int {
            if ( strlen( $output ) + strlen( $chunk ) > 725000 ) { return 0; }
            $output .= $chunk;
            return strlen( $chunk );
        },
    );
    if ( $host === 'renderer' ) {
        $address = syndamorph_internal_docker_address( $host );
        if ( ! $address ) { return null; }
        $options[CURLOPT_RESOLVE] = array( $host . ':' . $port . ':' . $address );
    }
    $handle = curl_init( $url );
    if ( ! $handle ) { return null; }
    try {
        if ( ! curl_setopt_array( $handle, $options ) || curl_exec( $handle ) === false ||
            curl_getinfo( $handle, CURLINFO_HTTP_CODE ) !== 200 ) { return null; }
    } finally {
        curl_close( $handle );
    }
    $decoded = json_decode( $output, true, 48 );
    return is_array( $decoded ) && is_string( $build ) ? array( 'localRendererBuild'=>$build, 'localRendererProtocol'=>$protocol ) + $decoded : null;
}


/** Office opt-in: assemble a render-only frame. Never put this HTML in job or provider payloads. */
function syndamorph_private_rooms_font_frame(array $requirements) {
    $denied=static fn()=>new WP_Error('sm_rooms_private_fonts','The office renderer needs the exact private Rooms font faces.');
    if(!syndamorph_private_fonts_allowed())return $denied();
    $css='';$total=0;
    foreach($requirements as $family=>$weights)foreach($weights as $weight){
        if(!preg_match('/\A[A-Za-z0-9][A-Za-z0-9 ._-]{0,63}\z/',$family)||!is_int($weight)||$weight<1||$weight>1000)
            return $denied();
        $face=syndamorph_private_font_record(hash('sha256',strtolower($family)."\nnormal\n".$weight));
        if(!$face||($total+=strlen($face['data']))>1048576)return $denied();
        $ext=$face['format'];
        $format=array('otf'=>'opentype','ttf'=>'truetype')[$ext]??$ext;
        $css.='@font-face{font-family:"'.$family.'";font-style:normal;font-weight:'.$weight.
            ';src:url(data:font/'.$ext.';base64,'.$face['data'].') format("'.$format.'")}';
    }
    if(!$css)return $denied();
    $sha=hash('sha256',$css);
    return static function(string $html)use($css,$sha,$denied){
        if(strlen($html)>150000||preg_match('~<\s*(?:script|meta|base|iframe|object|embed|link|form|svg|math)\b|data-sm-installed-fonts|@font-face|data\s*:\s*font/|\son[a-z]+\s*=~i',$html))
            return $denied();
        $style='<style data-sm-installed-fonts="'.$sha.'">'.$css.'</style>';
        $offset=preg_match('/^\s*<!doctype\s+html\s*>/i',$html,$match)?strlen($match[0]):0;
        return array('html'=>substr_replace($html,$style,$offset,0),'sha256'=>$sha);
    };
}

/** Preserve real renderer protocol and pin its build across visual, responsive and functional checks. */
function syndamorph_private_rooms_renderer(): callable {
    $pinned=null;
    return static function(string $path,$payload)use(&$pinned){
        if(!is_string($payload))return new WP_Error('sm_rooms_private_payload','Invalid office renderer input.');
        $parsed=syndamorph_private_font_inspect_local($payload,$path);
        $build=$parsed['localRendererBuild']??null;
        if(!is_string($build)||($pinned!==null&&$build!==$pinned)||($parsed['localRendererProtocol']??null)!=='2')
            return new WP_Error('sm_rooms_private_transport','The pinned office renderer is not available.');
        $pinned=$build;
        unset($parsed['localRendererBuild'],$parsed['localRendererProtocol']);
        $body=wp_json_encode($parsed,JSON_UNESCAPED_SLASHES);
        if(!is_string($body))return new WP_Error('sm_rooms_private_payload','Invalid office renderer evidence.');
        return array('response'=>array('code'=>200),'headers'=>array('content-type'=>'application/json',
            'x-syndamorph-renderer-build'=>$build,'x-syndamorph-inspection-protocol'=>'2'),'body'=>$body);
    };
}

/** Fixed, passive specimen only. Never return response HTML, screenshots, or font bytes. */
function syndamorph_private_font_proof( string $id ) {
    $face = syndamorph_private_font_record( $id );
    if ( ! $face ) { return new WP_Error( 'sm_private_font_missing', 'The private font is unavailable.' ); }
    $alias = 'SyndaMorphPrivateProof';
    $ext = $face['format'];
    $format = array( 'otf'=>'opentype', 'ttf'=>'truetype' )[$ext] ?? $ext;
    $css = '@font-face{font-family:' . $alias . ';font-style:' . $face['style'] . ';font-weight:' . $face['weight'] .
        ';src:url(data:font/' . $ext . ';base64,' . $face['data'] . ') format("' . $format . '")}';
    $hash = hash( 'sha256', $css );
    $html = '<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" ' .
        'content="default-src \'none\'; style-src \'unsafe-inline\'; font-src data:"><style data-sm-installed-fonts="' . $hash . '">' .
        $css . '</style><style>main{padding:24px;font:'.$face['style'].' '.$face['weight'].' 32px '.$alias.
        ',serif}</style></head><body><main>Independent typography preview Aa Bb 123</main></body></html>';
    $payload = wp_json_encode( array( 'html'=>$html, 'viewports'=>array( 768 ), 'extent'=>'page', 'inspectionProtocol'=>2 ),
        JSON_UNESCAPED_SLASHES );
    $evidence = is_string( $payload ) ? syndamorph_private_font_inspect_local( $payload ) : null;
    $view = $evidence['evidence'][0] ?? array();
    $receipt = $view['snapshot']['installedFonts'] ?? array();
    if ( ( $view['width'] ?? null ) !== 768 || ( $receipt['status'] ?? null ) !== 'ready' ||
        ( $receipt['sha256'] ?? null ) !== $hash || ! in_array( $alias, (array) ( $receipt['loaded'] ?? array() ), true ) ) {
        return new WP_Error( 'sm_private_font_renderer', 'The local renderer could not verify this font.' );
    }
    return array( 'status'=>'ready', 'fontSha256'=>$face['sha256'], 'width'=>768 );
}

function syndamorph_private_font_action(): void {
    if ( ! syndamorph_private_fonts_allowed() ) { wp_die( 'Not authorized.', '', array( 'response'=>403 ) ); }
    if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' ) { wp_die( 'Use the private font form.', '', array( 'response'=>405 ) ); }
    check_admin_referer( 'syndamorph_private_font' );
    $field = static function( string $key ): string {
        return is_string( $_POST[$key] ?? null ) ? wp_unslash( $_POST[$key] ) : '';
    };
    $result = 'invalid';
    $operation = $field( 'operation' );
    $id = $field( 'font_id' );
    if ( $operation === 'preview' && preg_match( '/\A[a-f0-9]{64}\z/', $id ) ) {
        $result = is_wp_error( syndamorph_private_font_proof( $id ) ) ? 'renderer' : 'verified';
    } elseif ( $operation === 'remove' && preg_match( '/\A[a-f0-9]{64}\z/', $id ) ) {
        $result = delete_option( SYNDAMORPH_PRIVATE_FONT_PREFIX . $id ) ? 'removed' : 'invalid';
    } elseif ( $operation === 'upload' ) {
        $file = $_FILES['private_font'] ?? array();
        $tmp = $file['tmp_name'] ?? null;
        if ( ( $file['error'] ?? null ) === UPLOAD_ERR_OK && is_string( $file['name'] ?? null ) &&
            is_string( $tmp ) && is_uploaded_file( $tmp ) ) {
            $bytes = @file_get_contents( $tmp, false, null, 0, SYNDAMORPH_PRIVATE_FONT_LIMIT + 1 );
            $saved = is_string( $bytes ) ? syndamorph_private_font_store( $field( 'family' ), $field( 'weight' ),
                $field( 'face_style' ), strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) ), $bytes ) : null;
            $result = is_string( $saved ) ? 'saved' : ( is_wp_error( $saved ) ? $saved->get_error_code() : 'invalid' );
        }
    }
    wp_safe_redirect( syndamorph_storage_url( 'fonts', array( 'private_result'=>$result ) ), 303 );
    exit;
}
add_action( 'admin_post_syndamorph_private_font', 'syndamorph_private_font_action' );
