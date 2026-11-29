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
            return rest_ensure_response( array(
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

function syndamorph_shared_backend_render_admin(): void {
    if ( ! current_user_can( 'manage_options' ) ) { return; }
    $active = syndamorph_shared_backend_enabled();
    $config = $active ? syndamorph_shared_backend_config() : null;
    $configured = $active && ! is_wp_error( $config );
    $settings = $configured ? syndamorph_shared_backend_settings() : null;
    $connected = is_array( $settings );
    $notice = isset( $_GET['shared_notice'] ) ?
        sanitize_key( (string) wp_unslash( $_GET['shared_notice'] ) ) : '';
    $messages = array(
        'saved' => 'Connection saved. Read-only backend verification is displayed below.',
        'disconnected' => 'Shared backend disconnected. The original provider mode is restored.',
        'invalid_key' => 'Consumer key format is invalid; no changes were applied.',
        'missing_key' => 'Enter the scoped consumer key before connecting.',
        'crypto_failed' => 'Credential encryption unavailable. Configuration was not enabled.',
    );
    ?>
    <div class="wrap" id="syndamorph-ai-integration">
      <div class="sm-dashboard">
        <aside class="sm-sidebar" aria-label="Operations navigation">
          <div class="sm-brand"><span class="sm-brand-mark" aria-hidden="true">S</span>
            <div><div class="sm-brand-name">SyndaMorph</div><div class="sm-brand-caption">Operations</div></div></div>
          <div><p class="sm-nav-label">Workspace</p><?php syndamorph_operations_navigation( 'ai' ); ?></div>
          <div class="sm-sidebar-footer">Shared Backend · Playground<br>Provider credentials stay on Plesk. WordPress uses a scoped consumer key.</div>
        </aside>
        <main class="sm-main">
          <div class="sm-topline"><span class="sm-breadcrumb">Workspace / <strong>AI Integration</strong></span>
            <span class="sm-environment">MVP · PLAYGROUND</span></div>
          <p class="sm-kicker">Integration setup</p><h1 class="sm-page-title">Shared AI Backend</h1>
          <p class="sm-page-description">Connect WordPress to the existing SyndaMorph backend. AI providers, models, prices and budgets are managed centrally on Plesk.</p>
          <?php if ( isset( $messages[$notice] ) ) : ?>
            <div class="notice notice-info inline"><p><?php echo esc_html( $messages[$notice] ); ?></p></div>
          <?php endif; ?>
          <div class="sm-stats">
            <div class="sm-stat"><span class="sm-stat-label">Transport</span><span class="sm-stat-value sm-stat-small">Shared backend</span></div>
            <div class="sm-stat"><span class="sm-stat-label">Consumer credential</span><span class="sm-stat-value sm-stat-small"><?php echo $configured ? 'Stored securely' : 'Not connected'; ?></span></div>
            <div class="sm-stat"><span class="sm-stat-label">Backend verification</span><span class="sm-stat-value sm-stat-small"><?php echo $connected ? 'Connected' : 'Not verified'; ?></span></div>
          </div>
          <div class="sm-workspace" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:20px">
            <section class="sm-card"><div class="sm-card-header"><h2 class="sm-card-title">01 · Backend Connection</h2>
              <p class="sm-card-caption">One-time setup. No wp-config.php editing required.</p></div>
              <div class="sm-card-body">
                <form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" autocomplete="off">
                  <input type="hidden" name="action" value="syndamorph_shared_backend_save">
                  <input type="hidden" name="shared_action" value="save">
                  <?php wp_nonce_field( 'syndamorph_shared_backend_save' ); ?>
                  <div class="sm-field"><label class="sm-field-label">Backend URL</label>
                    <input class="sm-control" type="text" value="https://poc.syndacast.com" readonly>
                    <p class="sm-hint">Pinned to our validated Plesk backend for this POC.</p></div>
                  <div class="sm-field"><label class="sm-field-label" for="sm-shared-consumer-key">Consumer API key</label>
                    <input class="sm-control" id="sm-shared-consumer-key" type="password" name="consumer_key"
                      value="" placeholder="<?php echo $configured ? 'Leave blank to keep existing key' : 'Paste scoped consumer key'; ?>"
                      autocomplete="new-password" spellcheck="false" data-lpignore="true" data-1p-ignore="true">
                    <p class="sm-hint">Stored encrypted in WordPress. Only the Plesk backend receives this credential.</p></div>
                  <button class="sm-primary" type="submit">Save &amp; Connect</button>
                </form>
                <?php if ( $active ) : ?>
                <form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" style="margin-top:12px">
                  <input type="hidden" name="action" value="syndamorph_shared_backend_save">
                  <input type="hidden" name="shared_action" value="disconnect">
                  <?php wp_nonce_field( 'syndamorph_shared_backend_save' ); ?>
                  <button class="button" type="submit">Disconnect</button>
                </form>
                <?php endif; ?>
              </div>
            </section>
            <section class="sm-card"><div class="sm-card-header"><h2 class="sm-card-title">02 · Backend Model &amp; Budget</h2>
              <p class="sm-card-caption">Read-only values owned by the shared backend.</p></div><div class="sm-card-body">
              <?php if ( $connected ) : ?>
                <p><strong>Status:</strong> <span style="color:#167d46">Connected · credential accepted</span></p>
                <p><strong>Provider:</strong> <?php echo esc_html( $settings['provider'] ); ?></p>
                <p><strong>Selected model:</strong> <?php echo esc_html( $settings['model'] ); ?></p>
                <p><strong>Input rate:</strong> $<?php echo esc_html( (string) $settings['inputPrice'] ); ?> / 1M tokens</p>
                <p><strong>Output rate:</strong> $<?php echo esc_html( (string) $settings['outputPrice'] ); ?> / 1M tokens</p>
                <p><strong>Per-job budget:</strong> $<?php echo esc_html( (string) $settings['maxJobUsd'] ); ?></p>
                <p class="sm-hint">Change models, pricing or provider credentials in the Plesk backend console.</p>
              <?php elseif ( $active ) : ?>
                <p><strong>Status:</strong> Connection verification failed.</p>
                <?php if ( is_wp_error( $settings ) ) : ?>
                  <p class="sm-hint"><?php echo esc_html( $settings->get_error_message() ); ?></p>
                <?php else : ?>
                  <p class="sm-hint">Check consumer key and backend reachability. No paid AI request was sent.</p>
                <?php endif; ?>
              <?php else : ?>
                <p>Connect a consumer key to load the provider, selected model, published rates and authorized budget.</p>
              <?php endif; ?>
              <p><a class="button" href="<?php echo esc_url( syndamorph_shared_backend_admin_url() ); ?>">Refresh verification</a></p>
              </div></section>
          </div>
        </main>
      </div>
    </div>
    <?php
}
