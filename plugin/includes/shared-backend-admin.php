<?php
/**
 * Playground-only shared backend connection screen.
 * No Anthropic credentials reside in WordPress; only a scoped consumer key.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function syndamorph_shared_backend_admin_url( string $notice = '' ): string {
    $url = admin_url( 'admin.php?page=syndamorph&tab=ai&view=shared-backend' );
    return $notice !== '' ? add_query_arg( 'shared_notice', $notice, $url ) : $url;
}

function syndamorph_shared_backend_render_settings(): void {
    ?>
    <div class="sm-topline">
        <span class="sm-breadcrumb">Workspace / <strong>AI Integration</strong></span>
        <span class="sm-environment">MVP · DEVELOPMENT</span>
    </div>
    <p class="sm-kicker">Integration setup</p>
    <h1 class="sm-page-title">Connect to your AI backend</h1>
    <p class="sm-page-description">
        Connect with a scoped consumer key and verify the backend's model, budget, and renderer.
    </p>
    <?php if ( ! syndamorph_shared_backend_enabled() ) : ?>
        <p><a href="<?php echo esc_url( admin_url( 'admin.php?page=syndamorph&tab=ai&view=direct-provider' ) ); ?>">Configure direct provider credentials</a></p>
    <?php endif; ?>
    <div class="sm-stats" aria-label="Backend summary">
        <div class="sm-stat"><span class="sm-stat-label">Architecture</span><span class="sm-stat-value sm-stat-small">Shared Backend</span></div>
        <div class="sm-stat"><span class="sm-stat-label">Connection</span><span class="sm-stat-value sm-stat-small" id="syndamorph-ai-configured">Checking…</span></div>
        <div class="sm-stat"><span class="sm-stat-label">Last connection test</span><span class="sm-stat-value sm-stat-small" id="syndamorph-ai-last-test">Not tested</span></div>
    </div>
    <nav class="sm-ai-settings-tabs" role="tablist" aria-label="AI Integration settings">
        <button type="button" role="tab" id="sm-ai-tab-provider" aria-controls="sm-ai-panel-provider" aria-selected="true" tabindex="0" data-panel="provider">
            <span class="sm-ai-tab-step">01</span><strong>Provider Connection</strong>
        </button>
        <button type="button" role="tab" id="sm-ai-tab-model" aria-controls="sm-ai-panel-model" aria-selected="false" tabindex="-1" data-panel="model">
            <span class="sm-ai-tab-step">02</span><strong>Model Configuration</strong>
        </button>
    </nav>
    <section id="sm-ai-panel-provider" class="sm-ai-settings-panel" role="tabpanel" aria-labelledby="sm-ai-tab-provider">
      <div class="sm-workspace">
        <section class="sm-card" aria-labelledby="sm-connection-title">
          <div class="sm-card-header">
            <h2 class="sm-card-title" id="sm-connection-title">Backend connection</h2>
            <p class="sm-card-caption">Connect this WordPress site to SyndaMorph's shared Plesk backend.</p>
          </div>
          <div class="sm-card-body">
            <?php $saved_key = is_string( get_option( 'syndamorph_shared_backend_key', false ) );
            $preset_key = defined( 'SYNDAMORPH_SHARED_BACKEND_CONSUMER_KEY' ); ?>
            <form id="syndamorph-shared-connection-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" autocomplete="off">
              <input type="hidden" name="action" value="syndamorph_shared_backend_save">
              <input type="hidden" name="shared_action" value="save">
              <?php wp_nonce_field( 'syndamorph_shared_backend_save' ); ?>
              <div class="sm-field">
                <label class="sm-field-label" for="syndamorph-backend-url">Backend URL</label>
                <input class="sm-control" id="syndamorph-backend-url" type="url" value="https://poc.syndacast.com" readonly>
                <p class="sm-hint">Pinned to the validated shared POC backend.</p>
              </div>
              <div class="sm-field">
                <label class="sm-field-label" for="syndamorph-ai-key">Consumer API key</label>
                <div class="sm-key-row">
                  <input class="sm-control sm-masked-key" id="syndamorph-ai-key" type="password" name="consumer_key"
                    placeholder="<?php echo $saved_key || $preset_key ? 'Leave blank to retain the existing key' : 'Paste the syndamorph_wp consumer key'; ?>"
                    autocomplete="new-password" spellcheck="false" data-lpignore="true" data-1p-ignore="true">
                  <button type="button" class="sm-icon-button" id="syndamorph-ai-toggle-key" aria-label="Show consumer key" aria-pressed="false">
                    <span class="dashicons dashicons-visibility" aria-hidden="true"></span>
                  </button>
                </div>
                <p class="sm-hint">Encrypted in WordPress. Never enter an Anthropic key here.</p>
                <div class="sm-saved-key"><div class="sm-key-status" id="syndamorph-ai-preview" role="status">
                  <?php echo $preset_key ? 'Configured in wp-config (takes precedence)' :
                    ( $saved_key ? 'Encrypted consumer credential saved' : 'No saved consumer credential' ); ?>
                </div></div>
              </div>
              <button class="sm-primary" type="submit">Save &amp; Connect</button>
            </form>
          </div>
          <div class="sm-card-actions">
            <span class="sm-privacy"><span class="dashicons dashicons-lock" aria-hidden="true"></span> Keys never appear in diagnostics</span>
            <button type="button" class="sm-primary" id="syndamorph-ai-test"><span class="dashicons dashicons-controls-play" aria-hidden="true"></span>
              <span id="syndamorph-ai-test-label">Run connection test</span></button>
          </div>
        </section>
        <section class="sm-card" aria-labelledby="sm-output-title">
          <div class="sm-card-header sm-console-header"><div>
            <h2 class="sm-card-title" id="sm-output-title">Connection diagnostics</h2>
            <p class="sm-card-caption">Read-only backend checks · sanitized</p>
          </div><span class="sm-status-pill" id="syndamorph-ai-state" data-state="idle">Idle</span></div>
          <div class="sm-card-body">
            <div class="sm-console-toolbar"><span class="sm-console-dots" aria-hidden="true"><i></i><i></i><i></i></span>
              <span>test-output.json</span><button type="button" class="sm-console-copy" id="syndamorph-ai-copy">Copy log</button></div>
            <pre class="sm-console" id="syndamorph-ai-output" role="status" aria-live="polite">[ready] Save your consumer key, then run connection test.
[secure] Diagnostics contain no credentials.
[cost] Read-only test. No inference or token spending.</pre>
            <div class="sm-console-note"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
              <span>Connection verifies consumer authentication, provider settings and backend reachability. Production rendering and paid AI remain separate tests.</span>
            </div>
          </div>
        </section>
      </div>
    </section>
                    <section id="sm-ai-panel-model" class="sm-ai-settings-panel" role="tabpanel" aria-labelledby="sm-ai-tab-model" hidden>
      <details class="sm-card sm-config-card">
        <summary class="sm-card-header"><div><h2 class="sm-card-title">AI model configuration</h2>
          <p class="sm-card-caption">Models, pricing and per-job limits are now managed by the shared backend. WordPress displays the authoritative values read-only.</p></div><span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span></summary>
        <div class="sm-card-body" style="display:grid;gap:18px">
          <div class="sm-model-layout">
            <div class="sm-model-left">
              <div class="sm-field"><label class="sm-field-label" for="syndamorph-model-provider">AI provider</label>
                <select class="sm-control" id="syndamorph-model-provider" disabled><option value="">Connect backend first</option></select>
                <p class="sm-hint" id="syndamorph-model-provider-status">Available providers are controlled by the backend. Multi-provider selection will be supported when available.</p>
              </div>
              <div class="sm-field"><label class="sm-field-label" for="syndamorph-model-choice">Available models</label>
                <select class="sm-control" id="syndamorph-model-choice" disabled><option>Connect backend first</option></select>
                <p class="sm-hint" id="syndamorph-model-status">No local provider API key required. Model selection is controlled on Plesk.</p></div>
              <div class="sm-model-controls"><button class="sm-outline-button" type="button" id="syndamorph-model-refresh">Refresh backend models</button>
                <div class="sm-field sm-model-budget"><label class="sm-field-label" for="syndamorph-model-budget">Max job budget (USD)</label>
                  <input class="sm-control" id="syndamorph-model-budget" type="text" value="—" readonly></div></div>
              <p class="sm-hint" id="syndamorph-model-pricing">Selected model rates: —</p>
            </div>
            <div class="sm-model-summary"><div class="sm-stat"><span class="sm-stat-label">Illustrative POC estimate</span>
              <strong class="sm-stat-value" id="syndamorph-model-cost">—</strong>
              <span class="sm-hint">6K input + 4K output tokens; excludes caching and tier adjustments</span></div></div>
          </div>
          <div class="sm-provider-budget-panel"><div class="sm-provider-budget-header"><div>
            <h3>Consumer usage</h3><p class="sm-hint">Recorded backend estimated spend for this WordPress consumer; not Anthropic's billing balance.</p>
            </div><button type="button" class="sm-outline-button" id="syndamorph-provider-budget-refresh">Refresh usage</button></div>
            <div class="sm-provider-budget-metrics">
              <div class="sm-stat"><span class="sm-stat-label">Recorded inference events</span><strong class="sm-stat-value" id="syndamorph-provider-budget-limit">—</strong></div>
              <div class="sm-stat"><span class="sm-stat-label">Estimated consumer spend</span><strong class="sm-stat-value" id="syndamorph-provider-budget-remaining">—</strong></div>
            </div><p class="sm-hint" id="syndamorph-provider-budget-note">A monthly quota reservation is enforced separately by the backend.</p>
          </div>
          <p class="sm-hint">To change model, per-job budget or provider credentials, use the shared backend's operations console. WordPress cannot override these values.</p>
        </div>
      </details>
    <?php syndamorph_production_settings_render(); ?>
    </section>
    <?php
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
