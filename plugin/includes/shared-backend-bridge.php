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
    array $images, string $cache_prefix, ?string $request_id = null ) {
    if ( 'anthropic' !== $provider ) {
        return new WP_Error( 'sm_provider_unsupported', 'Shared backend provider unsupported.' );
    }
    $payload = array( 'provider' => $provider, 'model' => $model, 'system' => $system,
        'input' => $input, 'maxTokens' => $max_tokens, 'stream' => $stream,
        'images' => $images, 'cachePrefix' => $cache_prefix );
    if ( $stream ) { return syndamorph_shared_backend_stream( $payload, $on_delta, $request_id ); }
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

function syndamorph_shared_request_id( $id ): bool {
    return is_string( $id ) && preg_match( '/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $id ) === 1;
}

/** Read back the outcome of the exact authenticated request. Never initiate generation here. */
function syndamorph_shared_backend_reconcile( string $id ): array {
    if ( ! syndamorph_shared_request_id( $id ) ) { return array( 'state' => 'unknown' ); }
    $config = syndamorph_shared_backend_config();
    if ( is_wp_error( $config ) ) { return array( 'state' => 'unknown' ); }
    $response = wp_remote_request( $config['origin'] . '/api/capabilities/ai/requests/' . $id, array(
        'method' => 'GET', 'timeout' => 10, 'redirection' => 0, 'sslverify' => true,
        'limit_response_size' => 740000, 'headers' => array( 'X-Consumer-Key' => $config['key'],
            'Accept' => 'application/json' ),
    ) );
    if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
        return array( 'state' => 'unknown' );
    }
    $reply = json_decode( wp_remote_retrieve_body( $response ), true );
    if ( ( $reply['requestId'] ?? null ) !== $id ||
        ! in_array( $reply['state'] ?? null, array( 'not_dispatched', 'in_progress', 'interrupted', 'completed' ), true ) ) {
        return array( 'state' => 'unknown' );
    }
    return array_intersect_key( $reply, array( 'state' => true, 'result' => true, 'accounting' => true ) );
}

function syndamorph_shared_stream_diagnostic( string $id, int $status, int $errno, int $sent,
    int $received, string $frame_error, string $backend_error ): array {
    $preflight = array( 'capability_forbidden', 'generation_busy', 'json_required', 'too_large',
        'invalid_json', 'invalid_request_identity', 'invalid_inference_request', 'invalid_generation_request',
        'model_not_enabled', 'job_budget_exceeded', 'consumer_quota_exceeded', 'quota_lock_unavailable',
        'quota_storage_unavailable', 'invalid_quota_reservation', 'paid_ai_disabled', 'provider_not_configured',
        'model_pricing_unavailable', 'config_unavailable' );
    $not_sent = $status === 0 && $sent === 0 && in_array( $errno, array( 5, 6, 7 ), true );
    $state = $not_sent || ( $status >= 400 && in_array( $backend_error, $preflight, true ) )
        ? 'not_dispatched' : ( $received > 0 ? 'partial' : 'unknown' );
    $known = array_merge( $preflight, array( 'request_already_claimed', 'request_already_reserved',
        'request_claim_unavailable', 'provider_rate_limited', 'provider_timeout', 'provider_transport_failed',
        'provider_invalid_request', 'provider_authentication_failed', 'provider_billing_required',
        'provider_permission_denied', 'provider_model_not_found', 'provider_unavailable',
        'provider_request_failed', 'provider_response_invalid', 'provider_incomplete', 'usage_logging_unavailable' ) );
    $provider_error = in_array( $backend_error, $known, true ) ? $backend_error : '';
    $reason = $provider_error ?: ( $frame_error ?: ( $errno ? 'connection_interrupted' :
        ( $status !== 200 ? 'unexpected_http_status' : 'missing_final' ) ) );
    return array( 'requestId' => $id, 'state' => $state, 'reason' => $reason,
        'httpStatus' => $status, 'curlErrno' => $errno, 'responseDeltaBytes' => $received );
}

function syndamorph_shared_backend_stream( array $payload, ?callable $on_delta = null, ?string $request_id = null ) {
    $id = $request_id ?? wp_generate_uuid4();
    if ( ! syndamorph_shared_request_id( $id ) ) {
        return new WP_Error( 'sm_stream_unavailable', 'Invalid shared streaming request identity.' );
    }
    if ( ! function_exists( 'curl_init' ) ) {
        return new WP_Error( 'sm_stream_unavailable', 'PHP cURL is required for shared streaming.' );
    }
    $config = syndamorph_shared_backend_config();
    if ( is_wp_error( $config ) ) { return $config; }
    $h = curl_init( $config['origin'] . '/api/capabilities/ai/generate-stream' );
    if ( false === $h ) { return new WP_Error( 'sm_generation_transport', 'Cannot initialize streaming.',
        array( 'transport' => array( 'requestId' => $id, 'state' => 'not_dispatched', 'reason' => 'curl_initialize' ) ) ); }
    $pending = ''; $bytes = 0; $deltaBytes = 0; $frameError = ''; $backendError = ''; $observed = array(); $result = null; $status = 0;
    $process = static function ( string $frame ) use ( &$result, &$frameError, &$backendError, &$deltaBytes, &$observed, $on_delta ): void {
        $lines = preg_split( '/\r?\n/', $frame ); $data = array();
        foreach ( $lines as $line ) {
            if ( str_starts_with( $line, 'data:' ) ) { $data[] = ltrim( substr( $line, 5 ), ' ' ); }
        }
        if ( ! $data ) { return; }
        $event = json_decode( implode( "\n", $data ), true );
        if ( ! is_array( $event ) ) { $frameError = 'invalid_event_json'; return; }
        if ( 'delta' === ( $event['type'] ?? '' ) && is_string( $event['text'] ?? null ) && $result === null ) {
            $deltaBytes += strlen( $event['text'] );
            if ( $deltaBytes > 120000 ) { $frameError = 'text_limit'; return; }
            if ( $on_delta ) { $on_delta( $event['text'] ); }
        } elseif ( 'final' === ( $event['type'] ?? '' ) && $result === null && is_array( $event['result'] ?? null ) ) {
            $result = $event['result'];
        } elseif ( 'error' === ( $event['type'] ?? '' ) && $result === null ) {
            $backendError = is_string( $event['error'] ?? null ) ? $event['error'] : '';
            $observed = is_array( $event['usage'] ?? null ) ? $event['usage'] : array();
            $frameError = 'backend_stream_error';
        } else { $frameError = 'unexpected_stream_event'; }
    };
    $writer = static function ( $curl, string $chunk ) use ( &$pending, &$bytes, &$status, &$frameError, $process ): int {
        $length = strlen( $chunk ); $bytes += $length;
        if ( $bytes > 1000000 ) { $frameError = 'response_limit'; return 0; }
        $pending .= $chunk;
        if ( $status >= 400 ) {
            if ( strlen( $pending ) > 8192 ) { $frameError = 'http_error_body_limit'; return 0; }
            return $length;
        }
        while ( preg_match( '/\r?\n\r?\n/', $pending, $match, PREG_OFFSET_CAPTURE ) ) {
            $pos = $match[0][1];
            $width = strlen( $match[0][0] );
            if ( $pos > 740000 ) { $frameError = 'frame_limit'; return 0; }
            $frame = substr( $pending, 0, $pos );
            $pending = substr( $pending, $pos + $width );
            $process( $frame );
            if ( $frameError ) { return 0; }
        }
        if ( strlen( $pending ) > 740000 ) { $frameError = 'frame_limit'; return 0; }
        return $length;
    };
    $ready = curl_setopt_array( $h, array(
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => wp_json_encode( $payload ),
        CURLOPT_HTTPHEADER => array( 'X-Consumer-Key: ' . $config['key'], 'X-Request-Id: ' . $id,
            'X-SyndaMorph-Reconcile: 1', 'Content-Type: application/json', 'Accept: text/event-stream' ),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_WRITEFUNCTION => $writer,
        CURLOPT_HEADERFUNCTION => static function ( $curl, string $line ) use ( &$status ): int {
            if ( preg_match( '~^HTTP/\S+ (\d{3})~', $line, $match ) ) { $status = (int) $match[1]; }
            return strlen( $line );
        },
        CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 250,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
    ) );
    if ( ! $ready ) { curl_close( $h ); return new WP_Error( 'sm_stream_unavailable', 'Cannot configure stream.' ); }
    try {
        curl_exec( $h );
        $status = (int) curl_getinfo( $h, CURLINFO_HTTP_CODE );
        $errno = curl_errno( $h );
        $sent = (int) curl_getinfo( $h, CURLINFO_REQUEST_SIZE );
    } finally { curl_close( $h ); }
    if ( 200 === $status && $result !== null && $frameError === '' ) {
        // The complete application frame is authoritative even if TCP closes badly after it.
        return syndamorph_shared_backend_result( $result );
    }
    if ( $status >= 400 ) {
        $reply = json_decode( $pending, true );
        $backendError = is_string( $reply['error'] ?? null ) ? $reply['error'] : '';
        $observed = is_array( $reply['usage'] ?? null ) ? $reply['usage'] : array();
    }
    $diagnostic = syndamorph_shared_stream_diagnostic( $id, $status, $errno, $sent, $deltaBytes, $frameError, $backendError );
    return new WP_Error( 'sm_generation_transport', 'Shared streaming failed or did not finish.',
        array( 'status' => 502, 'transport' => $diagnostic ) +
        syndamorph_shared_observed_usage( $observed ) );
}

function syndamorph_shared_observed_usage( array $observed ): array {
    $usage = array();
    foreach ( array( 'inputTokens', 'outputTokens', 'cacheReadTokens', 'cacheWriteTokens' ) as $key ) {
        $value = $observed[$key] ?? null;
        if ( is_int( $value ) && $value >= 0 ) { $usage[$key] = $value; }
    }
    return $usage ? array( 'usage' => $usage, 'metering' => 'partial' ) : array();
}
