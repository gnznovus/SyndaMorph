<?php
/** Read-only private typography comparisons; not part of the production acceptance path. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/storage-private-fonts.php';

function syndamorph_private_typography_error( string $code, string $message, array $data = array() ): WP_Error {
    return new WP_Error( 'sm_private_typography_' . $code, $message, $data );
}

/** Compile the same isolated, networkless markup twice; only the private font CSS differs. */
function syndamorph_private_typography_compare( string $native_html, array $requirements, array $widths,
    array $reference = array(), ?array $frames = null ) {
    if ( ! syndamorph_private_fonts_allowed() ) { return syndamorph_private_typography_error( 'forbidden', 'Not authorized.' ); }
    if ( ! $requirements || ! $widths || ! array_is_list( $widths ) || count( $widths ) > 3 ||
        array_unique( $widths ) !== $widths || array_filter( $widths, static fn( $w ) => ! is_int( $w ) || $w < 320 || $w > 1920 ) ||
        ( $reference && array_column( $reference, 'width' ) !== $widths ) ||
        ( null !== $frames && array_keys( $frames ) !== $widths ) ) {
        return syndamorph_private_typography_error( 'input', 'The comparison widths or checkpoint are invalid.' );
    }
    // Native fragment only. Inspect also disables JavaScript, blocks requests and
    // blocks WebSockets. Reject active elements before the private bytes join it.
    if ( strlen( $native_html ) > 150000 || preg_match( '~<\s*(?:script|meta|base|iframe|object|embed|link|form|svg|math)\b|data-sm-installed-fonts~i',
        $native_html ) ) { return syndamorph_private_typography_error( 'markup', 'Only passive native preview markup is accepted.' ); }
    $missing = $families = array();
    $font_css = '';
    $total = 0;
    foreach ( $requirements as $family => $weights ) {
        if ( ! is_string( $family ) || ! is_array( $weights ) || ! preg_match( '/\A[A-Za-z0-9][A-Za-z0-9 ._-]{0,63}\z/', $family ) ) {
            return syndamorph_private_typography_error( 'input', 'A requested font face is invalid.' );
        }
        foreach ( $weights as $weight ) {
            if ( ! is_int( $weight ) || $weight < 1 || $weight > 1000 ) { return syndamorph_private_typography_error( 'input', 'A requested font weight is invalid.' ); }
            $id = hash( 'sha256', strtolower( $family ) . "\nnormal\n" . $weight );
            $face = syndamorph_private_font_record( $id );
            if ( ! $face ) { $missing[] = $family . ' ' . $weight; continue; }
            $total += strlen( $face['data'] );
            if ( $total > 1048576 ) { return syndamorph_private_typography_error( 'budget', 'The selected faces exceed the private compare byte limit.' ); }
            $ext = $face['format'];
            $format = array( 'otf'=>'opentype', 'ttf'=>'truetype' )[$ext] ?? $ext;
            $font_css .= '@font-face{font-family:"' . $family . '";font-style:normal;font-weight:' . $weight .
                ';src:url(data:font/' . $ext . ';base64,' . $face['data'] . ') format("' . $format . '")}';
            $families[$family] = true;
        }
    }
    if ( $missing || ! $font_css ) {
        return syndamorph_private_typography_error( 'missing', 'The private font shelf is missing exact faces.', array( 'missing'=>$missing ) );
    }
    $policy = '<!doctype html><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="' .
        "default-src 'none'; script-src 'none'; style-src 'unsafe-inline'; font-src data:; img-src data:; base-uri 'none'; form-action 'none'" . '">';
    $hash = hash( 'sha256', $font_css );
    $variants = array( $policy . $native_html, $policy . '<style data-sm-installed-fonts="' . $hash . '">' . $font_css . '</style>' . $native_html );
    $report = $observed = array();
    $build = null;
    foreach ( $widths as $index => $width ) {
        $shots = array();
        foreach ( $variants as $leg => $html ) {
            $request = array( 'html'=>$html, 'viewports'=>array( $width ), 'inspectionProtocol'=>2, 'extent'=>'section' );
            if ( null !== $frames ) { $request['sourceFrames'] = (object) array( $width=>$frames[$width] ); }
            $response = syndamorph_private_font_inspect_local( wp_json_encode( $request, JSON_UNESCAPED_SLASHES ) ?: '' );
            $build = $build ?? ( $response['localRendererBuild'] ?? null );
            if ( ! $build || ( $response['localRendererBuild'] ?? null ) !== $build ) {
                return syndamorph_private_typography_error( 'build', 'The local renderer is unavailable or changed during the comparison.' );
            }
            $view = $response['evidence'][0] ?? array();
            if ( ( $view['width'] ?? null ) !== $width || ! is_int( $view['extent'] ?? null ) ||
                ! is_string( $view['screenshot'] ?? null ) || strlen( $view['screenshot'] ) > 400000 ) {
                return syndamorph_private_typography_error( 'inspect', 'Local inspection did not produce a comparable frame.', array( 'width'=>$width ) );
            }
            $loaded = $view['snapshot']['installedFonts'] ?? array();
            if ( $leg === 1 ) {
                if ( ( $loaded['status'] ?? null ) !== 'ready' || ( $loaded['sha256'] ?? null ) !== $hash ||
                    ! is_array( $loaded['loaded'] ?? null ) || ! $loaded['loaded'] ) {
                    return syndamorph_private_typography_error( 'receipt', 'The selected private font did not load.', array( 'width'=>$width ) );
                }
                foreach ( $loaded['loaded'] as $name ) {
                    $family = is_string( $name ) ? trim( $name, "\"'" ) : '';
                    if ( isset( $families[$family] ) ) { $observed[$family] = true; }
                }
            } elseif ( $loaded ) {
                return syndamorph_private_typography_error( 'baseline', 'The fallback frame unexpectedly included private font evidence.' );
            }
            $shots[] = array_intersect_key( $view, array( 'width'=>true,'extent'=>true,'screenshot'=>true ) );
        }
        $cases = array( 'fontOnly'=>$shots );
        if ( $reference ) {
            $source = array_intersect_key( $reference[$index], array( 'width'=>true,'extent'=>true,'screenshot'=>true ) );
            $cases += array( 'fallbackAgainstCapture'=>array( $source, $shots[0] ), 'privateAgainstCapture'=>array( $source, $shots[1] ) );
        }
        $row = array( 'width'=>$width, 'fallbackHeight'=>$shots[0]['extent'], 'privateHeight'=>$shots[1]['extent'] );
        foreach ( $cases as $key => [$before,$after] ) {
            $comp = syndamorph_private_font_inspect_local( wp_json_encode( array( 'reference'=>array( $before ),
                'native'=>array( $after ), 'fitExtent'=>true ), JSON_UNESCAPED_SLASHES ) ?: '', '/compare' );
            $ratio = $comp['comparison'][0]['pixelDifferenceRatio'] ?? null;
            if ( ( $comp['localRendererBuild'] ?? null ) !== $build || ( $comp['comparison'][0]['width'] ?? null ) !== $width ||
                ! is_numeric( $ratio ) || $ratio < 0 || $ratio > 1 ) {
                return syndamorph_private_typography_error( 'compare', 'Local screenshot comparison failed.', array( 'width'=>$width ) );
            }
            $row[$key] = (float) $ratio;
        }
        $report[] = $row;
    }
    if ( array_diff_key( $families, $observed ) ) {
        return syndamorph_private_typography_error( 'receipt', 'Some selected families were not observed in the rendered content.' );
    }
    return array( 'status'=>'diagnostic_only', 'observedFamilies'=>array_keys( $observed ), 'rendererBuild'=>$build, 'views'=>$report );
}

/** Uses only an already verified Rooms checkpoint on this WordPress; never replays or writes history. */
function syndamorph_private_rooms_typography_packet( int $history_id, string $expected_job ) {
    if ( ! syndamorph_private_fonts_allowed() ) { return syndamorph_private_typography_error( 'forbidden', 'Not authorized.' ); }
    if ( $history_id < 1 || ! preg_match( '/\AREF-[0-9]{6,}\z/', $expected_job ) ) {
        return syndamorph_private_typography_error( 'job', 'Provide the expected REF identity.' );
    }
    $manifest = syndamorph_history_latest( $history_id, 'scope_manifest' );
    $key = $manifest['selected'] ?? null;
    $region = is_string( $key ) ? ( $manifest['regions'][$key] ?? null ) : null;
    if ( ( $manifest['jobId'] ?? null ) !== $expected_job || ! is_array( $region ) || empty( $region['roomsReplayAvailable'] ) ||
        ! is_int( $region['checkpoint'] ?? null ) ) {
        return syndamorph_private_typography_error( 'job', 'This local REF does not have the selected Rooms checkpoint.' );
    }
    $source = syndamorph_scope_checkpoint( $history_id, $region['checkpoint'] );
    $receipt = $source ? syndamorph_scope_reveal_receipt( $manifest, $region, $source, true ) : null;
    $content = $receipt ? syndamorph_rooms_content( $source, $receipt ) : null;
    if ( ! is_string( $content ) ) { return syndamorph_private_typography_error( 'checkpoint', 'Verified Rooms evidence is missing or stale.' ); }
    $reference = $frames = array();
    foreach ( SYNDAMORPH_SOURCE_WIDTHS as $width ) {
        $view = $source['variants'][$width] ?? array();
        $bound = $view['bounds']['height'] ?? null;
        $top = $view['bounds']['y'] ?? null;
        $shot = $view['screenshot'] ?? null;
        if ( ! is_numeric( $bound ) || ! is_numeric( $top ) || ! is_string( $shot ) || $bound < 1 || $top < 0 ||
            $bound > 36000 || $top > 36000 || strlen( $shot ) > 400000 ) {
            return syndamorph_private_typography_error( 'checkpoint', 'The stored source image is unavailable.', array( 'width'=>$width ) );
        }
        $frames[] = array( 'width'=>$width, 'top'=>(float) $top );
        $reference[] = array( 'width'=>$width, 'extent'=>(int) round( $bound ), 'screenshot'=>$shot );
    }

    $packet = array( 'type'=>'sm-private-rooms-diagnostic-v1', 'jobId'=>$expected_job,
        'region'=>$key, 'archiveId'=>$receipt['archiveId'], 'sourceSha256'=>$receipt['sourceSha256'],
        'artifactSha256'=>hash('sha256',$content), 'content'=>$content,
        'frames'=>$frames, 'reference'=>$reference );
    return $packet + array( 'packetSha256'=>hash( 'sha256', wp_json_encode( $packet, JSON_UNESCAPED_SLASHES ) ) );
}

/** A checksum detects transit damage; it is not remote authority or a production receipt. */
function syndamorph_private_rooms_compare_packet( array $packet, string $expected_job ) {
    if ( ! syndamorph_private_fonts_allowed() ) { return syndamorph_private_typography_error( 'forbidden', 'Not authorized.' ); }
    $expected_keys = array( 'type','jobId','region','archiveId','sourceSha256','artifactSha256','content','frames','reference','packetSha256' );
    if ( array_keys( $packet ) !== $expected_keys || $packet['type'] !== 'sm-private-rooms-diagnostic-v1' ||
        ! preg_match( '/\AREF-[0-9]{6,}\z/', $expected_job ) || $packet['jobId'] !== $expected_job ||
        ! is_string( $packet['region'] ) || ! preg_match( '/\A[a-f0-9]{24}\z/', $packet['region'] ) ||
        ! is_string( $packet['content'] ) || strlen( $packet['content'] ) > 100000 ||
        ! is_array( $packet['frames'] ) || array_column( $packet['frames'], 'width' ) !== SYNDAMORPH_SOURCE_WIDTHS ||
        ! is_array( $packet['reference'] ) || array_column( $packet['reference'], 'width' ) !== SYNDAMORPH_SOURCE_WIDTHS ) {
        return syndamorph_private_typography_error( 'packet', 'Invalid or wrong REF transfer packet.' );
    }
    foreach ( array( 'archiveId','sourceSha256','artifactSha256','packetSha256' ) as $key ) {
        if ( ! is_string( $packet[$key] ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $packet[$key] ) ) {
            return syndamorph_private_typography_error( 'packet', 'The transfer packet does not identify its evidence.' );
        }
    }
    $digest = $packet['packetSha256'];
    unset( $packet['packetSha256'] );
    $encoded = wp_json_encode( $packet, JSON_UNESCAPED_SLASHES );
    if ( ! is_string( $encoded ) || ! hash_equals( $digest, hash( 'sha256', $encoded ) ) ||
        ! hash_equals( $packet['artifactSha256'], hash( 'sha256', $packet['content'] ) ) ) {
        return syndamorph_private_typography_error( 'packet', 'The Rooms transfer packet checksum does not match.' );
    }
    $frames = array();
    foreach ( $packet['reference'] as $index => $ref ) {
        $frame = $packet['frames'][$index];
        $top = $frame['top'] ?? null;
        if ( array_keys( $frame ) !== array( 'width','top' ) ||
            array_keys( $ref ) !== array( 'width','extent','screenshot' ) || ! is_int( $ref['extent'] ) ||
            $ref['extent'] < 1 || $ref['extent'] > 36000 || ! is_string( $ref['screenshot'] ) ||
            strlen( $ref['screenshot'] ) > 400000 || ! preg_match( '~\A/9j/[A-Za-z0-9+/=]+\z~', $ref['screenshot'] ) ||
            ( ! is_int( $top ) && ! is_float( $top ) ) || $top < 0 || $top > 36000 ) {
            return syndamorph_private_typography_error( 'packet', 'The Rooms transfer packet contains invalid source frames.' );
        }
        $frames[$ref['width']] = $top;
    }
    $blocks = parse_blocks( $packet['content'] );
    $stack = $blocks;
    $count = 0;
    while ( $stack ) {
        $block = array_pop( $stack );
        if ( ++$count > 350 || ( null === $block['blockName'] ? trim( $block['innerHTML'] ) !== '' :
            ! in_array( $block['blockName'], array( 'core/group','core/heading','core/paragraph' ), true ) ) ) {
            return syndamorph_private_typography_error( 'packet', 'The Rooms transfer packet contains unexpected blocks.' );
        }
        array_push( $stack, ...$block['innerBlocks'] );
    }
    if ( ! str_contains( $packet['content'], '"className":"sm-rooms-layout"' ) ||
        preg_match( '~<\s*(?!/?(?:div|h2|p)\b|!--)[!/a-z]|\bon[a-z]+\s*=|\bstyle\s*=~i', $packet['content'] ) ) {
        return syndamorph_private_typography_error( 'packet', 'The Rooms transfer packet is not a passive native layout.' );
    }
    $native = syndamorph_native_core_preview( $blocks );
    $native = syndamorph_rooms_visual_slide( $native );
    if ( null === $native ) { return syndamorph_private_typography_error( 'markup', 'The native carousel visual state could not be pinned.' ); }
    $out = syndamorph_private_typography_compare( $native, array( 'Beausite Classic'=>array(400,600,700),
        'Beausite Grand'=>array(400), 'Beausite Fit'=>array(700) ), SYNDAMORPH_SOURCE_WIDTHS,
        $packet['reference'], $frames );
    return is_wp_error( $out ) ? $out : $out + array( 'jobId'=>$expected_job, 'artifactSha256'=>$packet['artifactSha256'] );
}

function syndamorph_private_rooms_typography_compare( int $history_id, string $expected_job ) {
    $packet = syndamorph_private_rooms_typography_packet( $history_id, $expected_job );
    return is_wp_error( $packet ) ? $packet : syndamorph_private_rooms_compare_packet( $packet, $expected_job );
}
