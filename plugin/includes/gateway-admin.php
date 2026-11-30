<?php
/**
 * SyndaMorph Secure Gateway administration.
 *
 * WordPress administrator -> nonce-checked AJAX -> native registry by default.
 * The archived Node transport is used only in explicit legacy mode.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function syndamorph_gateway_admin_configured(): bool {
    return syndamorph_gateway_native_enabled()
        ? syndamorph_gateway_native_ready()
        : syndamorph_internal_configured( 'gateway' );
}

function syndamorph_gateway_render_tab(): void {
    if ( ! current_user_can( 'manage_options' ) ) { return; }
    $native = syndamorph_gateway_native_enabled();
    if ( $native ) {
        syndamorph_gateway_native_guard( static function() { return syndamorph_gateway_native_install(); } );
    }
    wp_enqueue_script(
        'syndamorph-gateway-admin',
        plugin_dir_url( dirname( __DIR__ ) . '/syndamorph.php' ) . ( $native ? 'assets/gateway-admin.js' : 'assets/gateway-admin-legacy.js' ),
        array(),
        (string) filemtime( dirname( __DIR__ ) . ( $native ? '/assets/gateway-admin.js' : '/assets/gateway-admin-legacy.js' ) ),
        true
    );
    $patterns = array();
    if ( $native ) {
        foreach ( get_posts( array( 'post_type' => 'wp_block', 'post_status' => 'publish', 'numberposts' => 200, 'orderby' => 'title', 'order' => 'ASC' ) ) as $pattern ) {
            $patterns[] = array( 'id' => $pattern->ID, 'name' => $pattern->post_title ?: '(Untitled pattern)' );
        }
    }
    wp_add_inline_script( 'syndamorph-gateway-admin', 'window.SyndaMorphGatewayAdmin=' . wp_json_encode( array(
        'ajaxUrl' => admin_url( 'admin-ajax.php' ),
        'nonce' => wp_create_nonce( 'syndamorph_gateway_admin' ),
        'configured' => syndamorph_gateway_admin_configured(),
        'native' => $native,
        'gatewayUrl' => untrailingslashit( home_url( '/' ) ),
        'patterns' => $patterns,
        'maxArtifactBytes' => min( wp_max_upload_size(), 25 * 1024 * 1024 ),
    ) ) . ';', 'before' );
    ?>
    <div class="wrap" id="syndamorph-gateway-admin">
        <div class="sm-dashboard">
            <aside class="sm-sidebar" aria-label="Operations navigation">
                <div class="sm-brand">
                    <span class="sm-brand-mark" aria-hidden="true">S</span>
                    <div><div class="sm-brand-name">SyndaMorph</div><div class="sm-brand-caption">Operations</div></div>
                </div>
                <div>
                    <p class="sm-nav-label">Workspace</p>
                    <?php syndamorph_operations_navigation( 'gateway' ); ?>
                </div>
                <div class="sm-sidebar-footer">
                    <strong>Secure Gateway · MVP</strong><br>
                    Client credentials authorize future downloads only. Installed patterns and archives remain independent.
                </div>
            </aside>
            <main class="sm-main">
                <div class="sm-topline">
                    <span class="sm-breadcrumb">Workspace / <strong>Client Access Manager</strong></span>
                    <span class="sm-environment">MVP · DEVELOPMENT</span>
                </div>
                <p class="sm-kicker">Secure distribution</p>
                <div class="sm-gateway-heading">
                    <div><h1 class="sm-page-title">Client Access Manager</h1>
                    <p class="sm-page-description">Manage customer-level API keys, private packages, and time-bound delivery leases.</p></div>
                    <?php if ( $native && syndamorph_gateway_admin_configured() ) : ?>
                        <button type="button" class="sm-gateway-button sm-gateway-button-primary" id="sm-gateway-new-client">+ New client</button>
                    <?php endif; ?>
                </div>
                <?php if ( $native && syndamorph_gateway_admin_configured() ) : ?>
                    <section class="sm-card sm-gateway-native-status sm-gateway-toolbar">
                        <strong class="sm-gateway-state is-active">● Native Gateway operational</strong>
                        <span class="sm-gateway-origin"><span class="screen-reader-text">Unpacker Gateway URL:</span> <?php echo esc_html( untrailingslashit( home_url( '/' ) ) ); ?></span>
                        <button type="button" class="sm-gateway-button sm-gateway-button-secondary" id="sm-gateway-copy-url" aria-label="Copy Gateway URL">Copy URL</button>
                        <button type="button" class="sm-gateway-button sm-gateway-button-secondary" id="sm-gateway-refresh" aria-label="Refresh Gateway activity">Refresh</button>
                    </section>
                <?php elseif ( $native ) : ?>
                    <div class="sm-gateway-alert" role="alert">The native Gateway registry could not be initialized. Check WordPress database permissions and reload this page.</div>
                <?php elseif ( ! syndamorph_gateway_admin_configured() ) : ?>
                    <div class="sm-gateway-alert" role="alert">Legacy Secure Gateway is not configured. The explicitly selected legacy mode requires its private endpoint and administrator token.</div>
                <?php endif; ?>
                <div class="sm-stats" id="syndamorph-gateway-stats" aria-label="Gateway summary">
                    <div class="sm-stat"><span class="sm-stat-label">Clients</span><strong class="sm-stat-value" data-stat="customers">—</strong></div>
                    <div class="sm-stat"><span class="sm-stat-label">Private packages</span><strong class="sm-stat-value" data-stat="packages">—</strong></div>
                    <div class="sm-stat"><span class="sm-stat-label">Active leases</span><strong class="sm-stat-value" data-stat="leases">—</strong></div>
                </div>
                <div id="syndamorph-gateway-status" class="sm-gateway-notices" role="status" aria-live="polite"></div>
                <div id="syndamorph-gateway-root" class="sm-gateway-workspace<?php echo $native ? ' is-native' : ''; ?>"></div>
            </main>
        </div>
    </div>
    <?php
}

add_action( 'wp_ajax_syndamorph_gateway_admin', 'syndamorph_gateway_admin_ajax' );
function syndamorph_gateway_admin_ajax(): void {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'error' => 'forbidden' ), 403 );
    }
    check_ajax_referer( 'syndamorph_gateway_admin', 'nonce' );
    nocache_headers();
    $operation = isset( $_POST['operation'] ) && is_string( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';
    $raw = isset( $_POST['payload'] ) && is_string( $_POST['payload'] ) ? wp_unslash( $_POST['payload'] ) : '{}';
    $body = json_decode( $raw, true );
    if ( ! is_array( $body ) || strlen( $raw ) > 8192 ) {
        wp_send_json_error( array( 'error' => 'invalid_request' ), 400 );
    }
    if ( syndamorph_gateway_native_enabled() ) {
        $result = syndamorph_gateway_native_admin( $operation, $body );
        if ( is_wp_error( $result ) ) {
            $data = $result->get_error_data();
            wp_send_json_error( array( 'error' => $result->get_error_code() ), (int) ( $data['status'] ?? 500 ) );
        }
        wp_send_json_success( $result );
        return;
    }
    if ( ! syndamorph_gateway_admin_configured() ) {
        wp_send_json_error( array( 'error' => 'gateway_not_configured' ), 503 );
    }
    $customer = isset( $body['customerId'] ) && is_string( $body['customerId'] ) && preg_match( '/^cus_[a-f0-9]{24}$/D', $body['customerId'] ) ? $body['customerId'] : '';
    $package = isset( $body['packageId'] ) && is_string( $body['packageId'] ) && preg_match( '/^pkg_[a-f0-9]{24}$/D', $body['packageId'] ) ? $body['packageId'] : '';
    $lease = isset( $body['leaseId'] ) && is_string( $body['leaseId'] ) && preg_match( '/^lease_[a-f0-9]{24}$/D', $body['leaseId'] ) ? $body['leaseId'] : '';
    $key = isset( $body['keyId'] ) && is_string( $body['keyId'] ) && preg_match( '/^key_[a-f0-9]{24}$/D', $body['keyId'] ) ? $body['keyId'] : '';
    $route = ''; $method = 'POST'; $payload = array();
    $timeout = 8;
    $headers = array( 'Content-Type' => 'application/json', 'Accept' => 'application/json' );
    $archive = null;

    switch ( $operation ) {
        case 'overview':
            $method = 'GET'; $route = '/admin/v1/overview'; break;
        case 'create_customer':
            $route = '/admin/v1/customers';
            $payload = array( 'name' => isset( $body['name'] ) && is_string( $body['name'] ) ? sanitize_text_field( $body['name'] ) : '' );
            break;
        case 'set_customer_status':
            if ( ! $customer ) { break; }
            $method = 'PATCH'; $route = "/admin/v1/customers/$customer/status";
            $payload = array( 'status' => $body['status'] ?? '' ); break;
        case 'issue_key':
            if ( $customer ) { $route = "/admin/v1/customers/$customer/keys"; } break;
        case 'revoke_key':
            if ( $customer && $key ) { $route = "/admin/v1/customers/$customer/keys/$key/revoke"; } break;
        case 'create_package':
            if ( ! $customer ) { break; }
            $route = "/admin/v1/customers/$customer/packages";
            $payload = array( 'name' => isset( $body['name'] ) && is_string( $body['name'] ) ? sanitize_text_field( $body['name'] ) : '' ); break;
        case 'publish_version':
            $version = $body['version'] ?? null;
            if ( ! $customer || ! $package || ! is_string( $version ) || strlen( $version ) > 32 ||
                ! preg_match( '/^(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)$/D', $version ) ) {
                wp_send_json_error( array( 'error' => 'invalid_version' ), 400 );
            }
            $file = $_FILES['artifact'] ?? null;
            $temp = $file['tmp_name'] ?? null;
            if ( ! is_array( $file ) || ! is_string( $temp ) ||
                UPLOAD_ERR_OK !== ( $file['error'] ?? null ) || ! is_uploaded_file( $temp ) ) {
                $too_large = in_array( $file['error'] ?? null, array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true );
                wp_send_json_error( array( 'error' => $too_large ? 'artifact_too_large' : 'missing_artifact' ), $too_large ? 413 : 400 );
            }
            $limit = min( wp_max_upload_size(), 25 * 1024 * 1024 );
            $size = filesize( $temp );
            if ( $size === false || $size === 0 || $size > $limit ) {
                wp_send_json_error( array( 'error' => $size > $limit ? 'artifact_too_large' : 'missing_artifact' ), $size > $limit ? 413 : 400 );
            }
            $archive = file_get_contents( $temp, false, null, 0, $limit + 1 );
            if ( ! is_string( $archive ) || strlen( $archive ) !== $size ) {
                wp_send_json_error( array( 'error' => 'artifact_read_failed' ), 500 );
            }
            $headers['Content-Type'] = 'application/zip';
            $headers['X-SyndaMorph-Artifact-SHA256'] = hash( 'sha256', $archive );
            $timeout = 45;
            $route = "/admin/v1/customers/$customer/packages/$package/versions/$version/artifact";
            break;
        case 'create_lease':
            if ( ! $customer || ! $package ) { break; }
            $route = "/admin/v1/customers/$customer/packages/$package/leases";
            $payload = array( 'expiresAt' => $body['expiresAt'] ?? null ); break;
        case 'update_lease':
            if ( ! $customer || ! $lease ) { break; }
            $method = 'PATCH'; $route = "/admin/v1/customers/$customer/leases/$lease";
            $payload = array( 'status' => $body['status'] ?? '', 'expiresAt' => $body['expiresAt'] ?? null ); break;
    }
    if ( '' === $route ) { wp_send_json_error( array( 'error' => 'invalid_operation' ), 400 ); }
    $response = syndamorph_internal_request( 'gateway', $method, $route, array(
        'timeout' => $timeout,
        'redirection' => 0,
        'sslverify' => true,
        'headers' => $headers,
        // Mutations use JSON objects, including the empty key issuance and revocation payloads.
        'body' => $archive ?? ( 'GET' === $method ? null : wp_json_encode( (object) $payload ) ),
        'limit_response_size' => 262144,
    ) );
    if ( is_wp_error( $response ) ) {
        wp_send_json_error( array( 'error' => 'gateway_unreachable' ), 502 );
    }
    $code = wp_remote_retrieve_response_code( $response );
    $result = json_decode( wp_remote_retrieve_body( $response ), true );
    if ( ! is_array( $result ) ) {
        wp_send_json_error( array( 'error' => 'invalid_gateway_response' ), 502 );
    }
    if ( $code < 200 || $code >= 300 ) {
        wp_send_json_error( array( 'error' => isset( $result['error'] ) && is_string( $result['error'] ) ? sanitize_key( $result['error'] ) : 'gateway_error' ), $code >= 400 && $code < 600 ? $code : 502 );
    }
    if ( $archive !== null && ( ( $result['sha256'] ?? null ) !== $headers['X-SyndaMorph-Artifact-SHA256'] ||
        ( $result['size'] ?? null ) !== strlen( $archive ) || ( $result['version'] ?? null ) !== $version ) ) {
        wp_send_json_error( array( 'error' => 'artifact_receipt_mismatch' ), 502 );
    }
    nocache_headers();
    wp_send_json_success( $result );
}
