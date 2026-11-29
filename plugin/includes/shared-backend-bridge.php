<?php
/**
 * Opt-in staging transport for the shared backend. No UI or agent modifications.
 * Configure only in the disposable Playground wp-config.php.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function syndamorph_shared_backend_enabled(): bool {
    if ( defined( 'SYNDAMORPH_SHARED_BACKEND_ENABLED' ) ) {
        return true === SYNDAMORPH_SHARED_BACKEND_ENABLED;
    }
    return '1' === (string) get_option( 'syndamorph_shared_backend_enabled', '0' );
}

function syndamorph_shared_backend_config() {
    if ( ! syndamorph_shared_backend_enabled() ) {
        return new WP_Error( 'sm_shared_disabled', 'Shared backend is disabled.' );
    }
    $origin = defined( 'SYNDAMORPH_SHARED_BACKEND_URL' ) ?
        (string) SYNDAMORPH_SHARED_BACKEND_URL :
        (string) get_option( 'syndamorph_shared_backend_url', 'https://poc.syndacast.com' );
    if ( defined( 'SYNDAMORPH_SHARED_BACKEND_CONSUMER_KEY' ) ) {
        $key = (string) SYNDAMORPH_SHARED_BACKEND_CONSUMER_KEY;
    } else {
        $stored = get_option( 'syndamorph_shared_backend_key', '' );
        $key = is_string( $stored ) && function_exists( 'syndamorph_ai_decrypt' ) ?
            syndamorph_ai_decrypt( $stored ) : '';
    }
    $parsed = wp_parse_url( $origin );
    if ( ! is_array( $parsed ) || 'https' !== ( $parsed['scheme'] ?? '' ) ||
        ! is_string( $parsed['host'] ?? null ) ||
        ! preg_match( '/^[a-z0-9.-]+$/iD', $parsed['host'] ) ||
        isset( $parsed['user'] ) || isset( $parsed['pass'] ) ||
        isset( $parsed['query'] ) || isset( $parsed['fragment'] ) ||
        ! in_array( $parsed['path'] ?? '', array( '', '/' ), true ) ||
        ! preg_match( '/^[A-Za-z0-9_-]{24,256}$/D', $key ) ) {
        return new WP_Error( 'sm_shared_config', 'Shared backend URL or consumer key is invalid.' );
    }
    // Host comes only from server-side constants; never accept a client-supplied target.
    return array( 'origin' => rtrim( $origin, '/' ), 'key' => $key );
}

/**
 * Protocol v2 renderer transport: preserve the original renderer HTTP envelope
 * and headers so existing inspection/visual QA validation remains authoritative.
 * Never tunnel arbitrary URLs or expose renderer secrets in the browser.
 */
function syndamorph_shared_backend_renderer_request( string $method, string $path, array $args = array() ) {
    $routes = array( '/healthz', '/render', '/inspect', '/compare', '/crop',
        '/check-tabs', '/check-scroll-strips', '/check-disclosures',
        '/check-image-strip', '/check-reveal-cards', '/check-rooms',
        '/check-compact-booking', '/check-header', '/check-offer',
        '/check-first-fold', '/check-footer', '/check-newsletter' );
    if ( ! in_array( $path, $routes, true ) ||
        ( '/healthz' === $path ? 'GET' !== $method : 'POST' !== $method ) ) {
        return new WP_Error( 'sm_shared_renderer_route', 'Renderer operation is not allowed.' );
    }
    return syndamorph_shared_backend_tool_request( 'renderer', $method, $path, $args, 8 * 1024 * 1024,
        4 * 1024 * 1024, 100, 75 );
}

function syndamorph_shared_backend_capture_request( string $method, string $path, array $args = array() ) {
    $limits = array( '/healthz' => 2048, '/capture' => 24000000, '/production-source' => 2400000,
        '/production-touch' => 2600000 );
    if ( ! isset( $limits[ $path ] ) || $method !== ( '/healthz' === $path ? 'GET' : 'POST' ) ) {
        return new WP_Error( 'sm_shared_capture_route', 'Capture operation is not allowed.' );
    }
    return syndamorph_shared_backend_tool_request( 'capture', $method, $path, $args, 8192,
        $limits[ $path ] + 1, 120, 70 );
}

/** Send a previously allowlisted tool operation with the caller's evidence limits. */
function syndamorph_shared_backend_tool_request( string $tool, string $method, string $path, array $args,
    int $request_limit, int $response_limit, int $max_timeout, int $default_timeout ) {
    $config = syndamorph_shared_backend_config();
    if ( is_wp_error( $config ) ) { return $config; }
    $body = $args['body'] ?? '';
    if ( 'POST' === $method && ( ! is_string( $body ) || strlen( $body ) > $request_limit ) ) {
        return new WP_Error( 'sm_shared_' . $tool . '_payload', 'Tool request exceeds the transport limit.' );
    }
    // Preserve caller-provided response limit and inspection request data.
    $headers = array(
        'X-Consumer-Key' => $config['key'],
        'Accept' => 'application/json',
    );
    if ( 'POST' === $method ) { $headers['Content-Type'] = 'application/json'; }
    if ( 'capture' === $tool ) { $headers['Accept-Encoding'] = 'identity'; }
    $minimum_response_limit = 'renderer' === $tool ? 2049 : 1;
    return wp_remote_request(
        $config['origin'] . '/api/capabilities/' . $tool . $path,
        array(
            'method' => $method,
            'headers' => $headers,
            'body' => 'POST' === $method ? $body : null,
            'timeout' => min( $max_timeout, max( 5, (int) ( $args['timeout'] ?? $default_timeout ) ) ),
            'redirection' => 0,
            'sslverify' => true,
            'limit_response_size' => min( $response_limit,
                max( $minimum_response_limit, (int) ( $args['limit_response_size'] ?? $response_limit ) ) ),
        )
    );
}

function syndamorph_shared_backend_request( string $method, string $route, ?array $payload = null ) {
    $config = syndamorph_shared_backend_config();
    if ( is_wp_error( $config ) ) { return $config; }
    if ( ! in_array( $method . ' ' . $route, array(
        'GET /api/capabilities/ai/settings',
        'GET /api/capabilities/ai/catalog',
        'GET /api/capabilities/ai/usage',
        'POST /api/capabilities/ai/generate',
    ), true ) ) { return new WP_Error( 'sm_shared_route', 'Unsupported shared backend route.' ); }
    $headers = array( 'X-Consumer-Key' => $config['key'], 'Accept' => 'application/json' );
    if ( null !== $payload ) { $headers['Content-Type'] = 'application/json'; }
    if ( 'POST' === $method ) { $headers['X-Request-Id'] = wp_generate_uuid4(); }
    $response = wp_remote_request( $config['origin'] . $route, array(
        'method' => $method, 'headers' => $headers,
        'body' => null === $payload ? null : wp_json_encode( $payload ),
        'timeout' => 'POST' === $method ? 90 : 18,
        'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 262144,
    ) );
    if ( is_wp_error( $response ) ) {
        return new WP_Error( 'sm_shared_transport', 'Shared backend connection failed.', array( 'status' => 502 ) );
    }
    $status = wp_remote_retrieve_response_code( $response );
    $json = json_decode( wp_remote_retrieve_body( $response ), true );
    if ( $status < 200 || $status >= 300 || ! is_array( $json ) ) {
        return new WP_Error( 'sm_shared_upstream', 'Shared backend request was rejected.', array(
            'status' => 502, 'backendStatus' => (int) $status,
            'backendError' => is_string( $json['error'] ?? null ) ?
                sanitize_key( $json['error'] ) : 'backend_unavailable',
        ) );
    }
    return $json;
}

function syndamorph_shared_backend_settings() {
    $raw = syndamorph_shared_backend_request( 'GET', '/api/capabilities/ai/settings' );
    if ( is_wp_error( $raw ) ) { return $raw; }
    $price = $raw['pricing'] ?? null;
    if ( ( $raw['provider'] ?? '' ) !== 'anthropic' ||
        ! is_string( $raw['selectedModel'] ?? null ) ||
        ! preg_match( '/^[a-z0-9._-]{3,128}$/iD', $raw['selectedModel'] ) ||
        ! is_array( $price ) || ! is_numeric( $price['input'] ?? null ) ||
        ! is_numeric( $price['output'] ?? null ) ||
        (float) $price['input'] <= 0 || (float) $price['output'] <= 0 ||
        ! is_numeric( $raw['maxJobBudgetUsd'] ?? null ) ) {
        return new WP_Error( 'sm_shared_settings', 'Shared backend settings are invalid.' );
    }
    if ( true !== ( $raw['enabled'] ?? false ) || true !== ( $raw['configured'] ?? false ) ) {
        return new WP_Error( 'sm_shared_disabled', 'Paid inference is not enabled on the shared backend.' );
    }
    return array(
        'provider' => 'anthropic',
        'model' => $raw['selectedModel'],
        'inputPrice' => (float) $price['input'],
        'outputPrice' => (float) $price['output'],
        'maxJobUsd' => min( 100.0, (float) $raw['maxJobBudgetUsd'] ),
        'pricingSource' => 'shared-backend-reference',
    );
}

function syndamorph_shared_backend_catalog( string $provider ) {
    if ( 'anthropic' !== $provider ) {
        return new WP_Error( 'sm_model_unsupported', 'Shared backend only supports Anthropic.' );
    }
    $raw = syndamorph_shared_backend_request( 'GET', '/api/capabilities/ai/catalog' );
    if ( is_wp_error( $raw ) ) { return $raw; }
    if ( ( $raw['provider'] ?? '' ) !== 'anthropic' || ! is_array( $raw['models'] ?? null ) ) {
        return new WP_Error( 'sm_shared_catalog', 'Shared backend returned an invalid model catalog.' );
    }
    $models = array();
    foreach ( $raw['models'] as $model ) {
        if ( ! is_array( $model ) || ! is_string( $model['id'] ?? null ) ||
            ! preg_match( '/^[a-z0-9._-]{3,128}$/iD', $model['id'] ) ) { continue; }
        $models[] = array(
            'id' => $model['id'],
            'name' => sanitize_text_field( (string) ( $model['name'] ?? $model['id'] ) ),
            'pricing' => is_array( $model['pricing'] ?? null ) ? $model['pricing'] : null,
            'maxOutputTokens' => max( 0, (int) ( $model['maxOutputTokens'] ?? 0 ) ),
        );
    }
    if ( ! $models ) { return new WP_Error( 'sm_shared_catalog', 'Shared backend has no available models.' ); }
    return array( 'provider' => 'anthropic', 'models' => $models,
        'stale' => false, 'has_more' => true, 'checked_at' => time() );
}

/** Preserve all SyndaMorph agent calls and their original signature. */
function syndamorph_shared_backend_generate( string $provider, string $model, string $system,
    string $input, int $max_tokens, bool $stream, ?callable $on_delta,
    array $images, string $cache_prefix ) {
    if ( 'anthropic' !== $provider ) {
        return new WP_Error( 'sm_provider_unsupported', 'Shared backend provider unsupported.' );
    }
    $payload = array( 'provider' => $provider, 'model' => $model, 'system' => $system,
        'input' => $input, 'maxTokens' => $max_tokens, 'stream' => $stream,
        'images' => $images, 'cachePrefix' => $cache_prefix );
    if ( $stream ) { return syndamorph_shared_backend_stream( $payload, $on_delta ); }
    $reply = syndamorph_shared_backend_request( 'POST', '/api/capabilities/ai/generate', $payload );
    return is_wp_error( $reply ) ? $reply : syndamorph_shared_backend_result( $reply );
}

function syndamorph_shared_backend_result( array $reply ) {
    $usage = array();
    foreach ( array( 'inputTokens', 'outputTokens', 'cacheReadTokens', 'cacheWriteTokens' ) as $key ) {
        $v = $reply['usage'][$key] ?? 0;
        if ( ! is_int( $v ) || $v < 0 ) {
            return new WP_Error( 'sm_generation_invalid', 'Shared backend returned invalid token usage.' );
        }
        $usage[$key] = $v;
    }
    $stop = $reply['stopReason'] ?? null;
    if ( 'end_turn' !== $stop || ! empty( $reply['error'] ) ) {
        return new WP_Error(
            'max_tokens' === $stop ? 'sm_generation_token_limit' : 'sm_generation_incomplete',
            'Shared backend generation did not finish.',
            array( 'status' => 502, 'stopReason' => $stop,
                'outputTokens' => $usage['outputTokens'], 'usage' => $usage )
        );
    }
    $text = $reply['text'] ?? null;
    $model = $reply['model'] ?? null;
    if ( ! is_string( $text ) || '' === trim( $text ) ||
        strlen( $text ) > 120000 || ! is_string( $model ) || $model === '' ) {
        return new WP_Error( 'sm_generation_invalid', 'Shared backend returned invalid output.',
            array( 'status' => 502, 'usage' => $usage ) );
    }
    return array( 'text' => $text, 'model' => sanitize_text_field( $model ),
        'usage' => $usage, 'metering' => ( $reply['metering'] ?? '' ) === 'provider_reported'
            ? 'provider_reported' : 'unavailable' );
}

function syndamorph_shared_backend_stream( array $payload, ?callable $on_delta = null ) {
    if ( ! function_exists( 'curl_init' ) ) {
        return new WP_Error( 'sm_stream_unavailable', 'PHP cURL is required for shared streaming.' );
    }
    $config = syndamorph_shared_backend_config();
    if ( is_wp_error( $config ) ) { return $config; }
    $h = curl_init( $config['origin'] . '/api/capabilities/ai/generate-stream' );
    if ( false === $h ) { return new WP_Error( 'sm_generation_transport', 'Cannot initialize streaming.' ); }
    $pending = ''; $bytes = 0; $deltaBytes = 0; $error = false; $complete = false; $result = null;
    $process = static function ( string $frame ) use ( &$complete, &$result, &$error, &$deltaBytes, $on_delta ): void {
        $lines = preg_split( '/\r?\n/', $frame ); $data = array();
        foreach ( $lines as $line ) {
            if ( str_starts_with( $line, 'data:' ) ) { $data[] = ltrim( substr( $line, 5 ), ' ' ); }
        }
        if ( ! $data ) { return; }
        $event = json_decode( implode( "\n", $data ), true );
        if ( ! is_array( $event ) ) { $error = true; return; }
        if ( 'delta' === ( $event['type'] ?? '' ) && is_string( $event['text'] ?? null ) && ! $complete ) {
            $deltaBytes += strlen( $event['text'] );
            if ( $deltaBytes > 120000 ) { $error = true; return; }
            if ( $on_delta ) { $on_delta( $event['text'] ); }
        } elseif ( 'final' === ( $event['type'] ?? '' ) && ! $complete &&
            is_array( $event['result'] ?? null ) ) {
            $complete = true; $result = $event['result'];
        } else { $error = true; }
    };
    $writer = static function ( $curl, string $chunk ) use ( &$pending, &$bytes, &$error, $process ): int {
        $length = strlen( $chunk ); $bytes += $length;
        if ( $bytes > 1000000 ) { $error = true; return 0; }
        // CRLF can be split across arbitrary cURL writes; parse accumulated raw bytes.
        $pending .= $chunk;
        if ( strlen( $pending ) > 65536 ) { $error = true; return 0; }
        while ( preg_match( '/\\r?\\n\\r?\\n/', $pending, $match, PREG_OFFSET_CAPTURE ) ) {
            $pos = $match[0][1];
            $width = strlen( $match[0][0] );
            $frame = substr( $pending, 0, $pos );
            $pending = substr( $pending, $pos + $width );
            $process( $frame );
            if ( $error ) { return 0; }
        }
        return $length;
    };
    $ready = curl_setopt_array( $h, array(
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => wp_json_encode( $payload ),
        CURLOPT_HTTPHEADER => array(
            'X-Consumer-Key: ' . $config['key'],
            'X-Request-Id: ' . wp_generate_uuid4(),
            'Content-Type: application/json', 'Accept: text/event-stream',
        ),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_WRITEFUNCTION => $writer,
        CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 250,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ) );
    if ( ! $ready ) { curl_close( $h ); return new WP_Error( 'sm_stream_unavailable', 'Cannot configure stream.' ); }
    if ( ! $on_delta ) { ob_start(); }
    try { $ok = curl_exec( $h ); }
    finally { if ( ! $on_delta ) { ob_end_clean(); } }
    $status = (int) curl_getinfo( $h, CURLINFO_HTTP_CODE );
    curl_close( $h );
    if ( false === $ok || $error || ! $complete || 200 !== $status ) {
        return new WP_Error( 'sm_generation_transport', 'Shared streaming failed or did not finish.',
            array( 'status' => 502 ) );
    }
    return syndamorph_shared_backend_result( $result );
}
