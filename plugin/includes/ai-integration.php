<?php
/**
 * Internal MVP provider connectivity test. Credentials never enter REST responses.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function syndamorph_ai_mock_enabled(): bool {
    return defined( 'WP_DEBUG' ) && WP_DEBUG && '1' === getenv( 'SYNDAMORPH_MOCK_AI_ENABLED' );
}

function syndamorph_ai_providers(): array {
    $providers = array( 'anthropic' => 'Anthropic (Claude)', 'openai' => 'OpenAI', 'google' => 'Google (Gemini)' );
    if ( syndamorph_ai_mock_enabled() ) {
        $providers['mock'] = 'Mock Provider (Local Test)';
    }
    return $providers;
}

function syndamorph_ai_mock_test( string $key ): array {
    $outcomes = array(
        'sm_mock_success_2026' => array( 200, 'Mock connection succeeded.' ),
        'sm_mock_reject_2026' => array( 401, 'Mock credential rejected.' ),
        'sm_mock_unavailable_2026' => array( 0, 'Mock provider unavailable.' ),
    );
    $outcome = $outcomes[ $key ] ?? array( 401, 'Mock credential rejected.' );
    return array(
        'provider' => 'mock',
        'ok' => 200 === $outcome[0],
        'http_status' => $outcome[0],
        'latency_ms' => 0,
        'result' => $outcome[1],
        'key' => syndamorph_ai_key_status( 'mock' ),
        'diagnostics' => array(
            'transport' => 'Local in-process mock (no external request)',
            'response_body_exposed' => false,
            'simulated' => true,
        ),
    );
}

function syndamorph_ai_key_material(): string {
    return hash( 'sha256', wp_salt( 'auth' ) . wp_salt( 'secure_auth' ), true );
}

function syndamorph_ai_encrypt( string $key ) {
    if ( ! function_exists( 'openssl_encrypt' ) ) { return false; }
    $iv = random_bytes( 12 );
    $tag = '';
    $encrypted = openssl_encrypt( $key, 'aes-256-gcm', syndamorph_ai_key_material(), OPENSSL_RAW_DATA, $iv, $tag );
    return false === $encrypted ? false : base64_encode( $iv . $tag . $encrypted );
}

function syndamorph_ai_decrypt( string $stored ): string {
    if ( ! function_exists( 'openssl_decrypt' ) ) { return ''; }
    $raw = base64_decode( $stored, true );
    if ( false === $raw || strlen( $raw ) < 29 ) { return ''; }
    $value = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', syndamorph_ai_key_material(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
    return false === $value ? '' : $value;
}

function syndamorph_ai_saved_key( string $provider ): string {
    $stored = get_option( 'syndamorph_ai_key_' . $provider, '' );
    return is_string( $stored ) ? syndamorph_ai_decrypt( $stored ) : '';
}

function syndamorph_ai_key_status( string $provider ): array {
    $key = syndamorph_ai_saved_key( $provider );
    return array( 'configured' => '' !== $key, 'preview' => '' !== $key ? substr( $key, 0, 4 ) . '••••••••' : '' );
}

function syndamorph_ai_render_tab(): void {
    if ( ! current_user_can( 'manage_options' ) ) { return; }
    ?>
    <div class="wrap" id="syndamorph-ai-integration">
        <div class="sm-dashboard">
            <aside class="sm-sidebar" aria-label="Operations navigation">
                <div class="sm-brand">
                    <span class="sm-brand-mark" aria-hidden="true">S</span>
                    <div><div class="sm-brand-name">SyndaMorph</div><div class="sm-brand-caption">Operations</div></div>
                </div>
                <div>
                    <p class="sm-nav-label">Workspace</p>
                    <?php syndamorph_operations_navigation( 'ai' ); ?>
                </div>
                <div class="sm-sidebar-footer">
                    <strong>Internal MVP</strong><br>
                    Only a scoped consumer credential is stored in WordPress. AI provider secrets remain on Plesk.
                </div>
            </aside>
            <main class="sm-main">
                <div class="sm-topline">
                    <span class="sm-breadcrumb">Workspace / <strong>AI Integration</strong></span>
                    <span class="sm-environment">MVP · DEVELOPMENT</span>
                </div>
                <p class="sm-kicker">Integration setup</p>
                <h1 class="sm-page-title">Connect to your AI backend</h1>
                <p class="sm-page-description">
                    Configure provider credentials and verify connectivity. A successful connection check
                    does not yet enable the autonomous production pipeline.
                </p>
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
                  <section class="sm-card">
                    <div class="sm-card-header"><h2 class="sm-card-title">AI model configuration</h2>
                      <p class="sm-card-caption">Models, pricing and per-job limits are now managed by the shared backend. WordPress displays the authoritative values read-only.</p></div>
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
                  </section>
                </section>
            </main>
        </div>
    </div>
    <?php
}

add_action( 'rest_api_init', static function (): void {
    $permission = static function (): bool { return current_user_can( 'manage_options' ); };
    register_rest_route( 'syndamorph/v1', '/ai/providers', array(
        'methods' => 'GET',
        'permission_callback' => $permission,
        'callback' => static function () {
            $statuses = array();
            foreach ( syndamorph_ai_providers() as $id => $label ) { $statuses[ $id ] = syndamorph_ai_key_status( $id ); }
            return rest_ensure_response( $statuses );
        },
    ) );
    register_rest_route( 'syndamorph/v1', '/ai/keys/(?P<provider>[a-z]+)', array(
        'methods' => 'DELETE',
        'permission_callback' => $permission,
        'callback' => static function ( WP_REST_Request $request ) {
            $provider = (string) $request->get_param( 'provider' );
            if ( ! array_key_exists( $provider, syndamorph_ai_providers() ) ) {
                return new WP_Error( 'syndamorph_ai_provider', 'Unsupported provider.', array( 'status' => 400 ) );
            }
            // Remove the actual encrypted option, not merely the UI representation.
            delete_option( 'syndamorph_ai_key_' . $provider );
            delete_transient( 'syndamorph_ai_models_' . $provider );
            delete_option( 'syndamorph_ai_catalog_last_' . $provider );
            return rest_ensure_response( array(
                'provider' => $provider,
                'key' => syndamorph_ai_key_status( $provider ),
                'deleted' => ! get_option( 'syndamorph_ai_key_' . $provider, false ),
            ) );
        },
    ) );
    register_rest_route( 'syndamorph/v1', '/ai/test', array(
        'methods' => 'POST',
        'permission_callback' => $permission,
        'callback' => static function ( WP_REST_Request $request ) {
            $provider = (string) $request->get_param( 'provider' );
            if ( ! array_key_exists( $provider, syndamorph_ai_providers() ) ) {
                return new WP_Error( 'syndamorph_ai_provider', 'Unsupported provider.', array( 'status' => 400 ) );
            }
            $new_key = $request->get_param( 'key' );
            if ( null !== $new_key && ! is_string( $new_key ) ) {
                return new WP_Error( 'syndamorph_ai_key', 'API key must be text.', array( 'status' => 400 ) );
            }
            if ( is_string( $new_key ) && '' !== $new_key ) {
                if ( strlen( $new_key ) > 4096 || preg_match( '/[\x00-\x1f\x7f]/', $new_key ) ) {
                    return new WP_Error( 'syndamorph_ai_key', 'Invalid key format.', array( 'status' => 400 ) );
                }
                $encrypted = syndamorph_ai_encrypt( $new_key );
                if ( false === $encrypted ) {
                    return new WP_Error( 'syndamorph_ai_storage', 'Credential encryption unavailable.', array( 'status' => 503 ) );
                }
                update_option( 'syndamorph_ai_key_' . $provider, $encrypted, false );
                delete_transient( 'syndamorph_ai_models_' . $provider );
                delete_option( 'syndamorph_ai_catalog_last_' . $provider );
            }
            $key = syndamorph_ai_saved_key( $provider );
            if ( '' === $key ) {
                return new WP_Error( 'syndamorph_ai_missing', 'No saved key for this provider.', array( 'status' => 400 ) );
            }
            if ( 'mock' === $provider ) {
                // Use the decrypted saved key; only the provider operation is simulated.
                return rest_ensure_response( syndamorph_ai_mock_test( $key ) );
            }
            $started = microtime( true );
            $request_args = array( 'timeout' => 20, 'redirection' => 0, 'headers' => array(), 'body' => '' );
            if ( 'anthropic' === $provider ) {
                $url = 'https://api.anthropic.com/v1/models';
                $request_args['method'] = 'GET';
                $request_args['headers'] = array( 'x-api-key' => $key, 'anthropic-version' => '2023-06-01' );
                unset( $request_args['body'] );
            } elseif ( 'openai' === $provider ) {
                $url = 'https://api.openai.com/v1/models';
                $request_args['method'] = 'GET';
                $request_args['headers'] = array( 'Authorization' => 'Bearer ' . $key );
                unset( $request_args['body'] );
            } else {
                $url = 'https://generativelanguage.googleapis.com/v1beta/models';
                $request_args['method'] = 'GET';
                $request_args['headers'] = array( 'x-goog-api-key' => $key );
                unset( $request_args['body'] );
            }
            $response = wp_remote_request( $url, $request_args );
            $elapsed = (int) round( ( microtime( true ) - $started ) * 1000 );
            $status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
            $success = ! is_wp_error( $response ) && $status >= 200 && $status < 300;
            // Intentionally omit headers, request payloads and upstream response bodies.
            return rest_ensure_response( array(
                'provider' => $provider,
                'ok' => $success,
                'http_status' => $status,
                'latency_ms' => $elapsed,
                'result' => $success ? 'Provider connection succeeded.' : ( 0 === $status ? 'Provider unavailable or connection failed.' : 'Provider rejected the test request or returned an error.' ),
                'key' => syndamorph_ai_key_status( $provider ),
                'diagnostics' => array( 'transport' => 'WordPress server-side HTTP', 'response_body_exposed' => false ),
            ) );
        },
    ) );
} );

add_action( 'admin_enqueue_scripts', static function ( string $hook ): void {
    if ( 'toplevel_page_syndamorph' !== $hook || ! current_user_can( 'manage_options' ) ||
         ! isset( $_GET['tab'] ) || 'ai' !== sanitize_key( wp_unslash( $_GET['tab'] ) ) ) { return; }
    wp_enqueue_style( 'syndamorph-operations', plugin_dir_url( __DIR__ ) . 'assets/operations-dashboard.css', array(), (string) filemtime( plugin_dir_path( __DIR__ ) . 'assets/operations-dashboard.css' ) );
    wp_enqueue_script( 'syndamorph-ai-tab', plugin_dir_url( __DIR__ ) . 'assets/shared-backend-integration.js', array(), (string) filemtime( plugin_dir_path( __DIR__ ) . 'assets/ai-integration.js' ), true );
    wp_add_inline_script( 'syndamorph-ai-tab', 'window.SyndaMorphAI=' . wp_json_encode( array(
        'nonce' => wp_create_nonce( 'wp_rest' ),
        'statusUrl' => rest_url( 'syndamorph/v1/shared-backend/status' ),
        'testUrl' => rest_url( 'syndamorph/v1/shared-backend/status' ),
        'deleteBaseUrl' => rest_url( 'syndamorph/v1/ai/keys/' ),
        'modelsUrl' => rest_url( 'syndamorph/v1/shared-backend/catalog' ),
        'modelSettingsUrl' => rest_url( 'syndamorph/v1/ai/models/settings' ),
        'providerBudgetUrl' => rest_url( 'syndamorph/v1/shared-backend/usage' ),
    ) ) . ';', 'before' );
} );
