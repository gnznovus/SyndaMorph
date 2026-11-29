<?php
/**
 * Playground-only shared backend connection screen.
 * No Anthropic credentials reside in WordPress; only a scoped consumer key.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function syndamorph_shared_backend_admin_url( string $notice = '' ): string {
    $url = admin_url( 'admin.php?page=syndamorph&tab=ai' );
    return $notice !== '' ? add_query_arg( 'shared_notice', $notice, $url ) : $url;
}

add_action( 'admin_post_syndamorph_shared_backend_save', static function (): void {
    if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Forbidden', '', array( 'response' => 403 ) ); }
    check_admin_referer( 'syndamorph_shared_backend_save' );
    $action = sanitize_key( (string) ( $_POST['shared_action'] ?? 'save' ) );
    if ( 'disconnect' === $action ) {
        update_option( 'syndamorph_shared_backend_enabled', '0', false );
        delete_option( 'syndamorph_shared_backend_key' );
        wp_safe_redirect( syndamorph_shared_backend_admin_url( 'disconnected' ) );
        exit;
    }
    if ( 'save' !== $action ) { wp_die( 'Invalid action', '', array( 'response' => 400 ) ); }
    // POC host is pinned to avoid authenticated admins turning this into an SSRF/credential exfiltration endpoint.
    $origin = 'https://poc.syndacast.com';
    $key = isset( $_POST['consumer_key'] ) && is_string( $_POST['consumer_key'] ) ?
        trim( wp_unslash( $_POST['consumer_key'] ) ) : '';
    if ( '' !== $key ) {
        if ( ! preg_match( '/^[A-Za-z0-9_-]{24,256}$/D', $key ) ) {
            wp_safe_redirect( syndamorph_shared_backend_admin_url( 'invalid_key' ) );
            exit;
        }
        $encrypted = syndamorph_ai_encrypt( $key );
        if ( ! is_string( $encrypted ) ) {
            wp_safe_redirect( syndamorph_shared_backend_admin_url( 'crypto_failed' ) );
            exit;
        }
        update_option( 'syndamorph_shared_backend_key', $encrypted, false );
    } elseif ( ! defined( 'SYNDAMORPH_SHARED_BACKEND_CONSUMER_KEY' ) &&
        ! is_string( get_option( 'syndamorph_shared_backend_key', false ) ) ) {
        wp_safe_redirect( syndamorph_shared_backend_admin_url( 'missing_key' ) );
        exit;
    }
    update_option( 'syndamorph_shared_backend_url', $origin, false );
    update_option( 'syndamorph_shared_backend_enabled', '1', false );
    wp_safe_redirect( syndamorph_shared_backend_admin_url( 'saved' ) );
    exit;
} );


/** Read-only diagnostics for the existing AI Integration tabs. Never expose consumer secrets. */
add_action( 'rest_api_init', static function (): void {
    $permission = static function (): bool { return current_user_can( 'manage_options' ); };
    register_rest_route( 'syndamorph/v1', '/shared-backend/status', array(
        'methods' => 'GET', 'permission_callback' => $permission,
        'callback' => static function () {
            $config = syndamorph_shared_backend_config();
            if ( is_wp_error( $config ) ) { return $config; }
            $settings = syndamorph_shared_backend_settings();
            if ( is_wp_error( $settings ) ) { return $settings; }
            // Reuse original Protocol v2 health validator, not a simplified
            // Chromium probe. A failed renderer check must remain visible.
            $inspection = syndamorph_inspection_ready( array( 1440, 768, 375 ) );
            $renderer = is_wp_error( $inspection ) ?
                array_merge( array( 'ok' => false ), array_intersect_key(
                    syndamorph_inspection_diagnostic( $inspection ),
                    array_flip( array( 'code', 'httpStatus', 'rendererCode', 'backendError', 'gatewayMarker', 'responseType', 'rendererProtocol', 'attempts' ) )
                ) ) :
                array( 'ok' => true, 'protocol' => (int) $inspection['protocol'],
                    'build' => (string) $inspection['build'] );
            return rest_ensure_response( array(
                'renderer' => $renderer,
                'ok' => true, 'backend' => 'https://poc.syndacast.com',
                'consumer' => 'configured', 'provider' => $settings['provider'],
                'selectedModel' => $settings['model'],
                'maxJobBudgetUsd' => $settings['maxJobUsd'],
                'pricing' => array( 'input' => $settings['inputPrice'],
                    'output' => $settings['outputPrice'] ),
                'providerCredential' => 'backend_managed', 'paidInferenceExecuted' => false,
            ) );
        },
    ) );
    register_rest_route( 'syndamorph/v1', '/shared-backend/catalog', array(
        'methods' => 'GET', 'permission_callback' => $permission,
        'callback' => static function () {
            return syndamorph_shared_backend_catalog( 'anthropic' );
        },
    ) );
    register_rest_route( 'syndamorph/v1', '/shared-backend/usage', array(
        'methods' => 'GET', 'permission_callback' => $permission,
        'callback' => static function () {
            $data = syndamorph_shared_backend_request( 'GET', '/api/capabilities/ai/usage' );
            if ( is_wp_error( $data ) ) { return $data; }
            return rest_ensure_response( array(
                'events' => max( 0, (int) ( $data['events'] ?? 0 ) ),
                'estimatedCostUsd' => max( 0, (float) ( $data['estimatedCostUsd'] ?? 0 ) ),
                'limitations' => sanitize_text_field( (string) ( $data['limitations'] ?? '' ) ),
            ) );
        },
    ) );
} );

