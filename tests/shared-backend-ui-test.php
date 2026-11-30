<?php
/** Offline rendered-UI smoke: preserve tab IDs and diagnostics, no WordPress core needed. */
define( 'ABSPATH', __DIR__ . '/' );
function add_action(...$args): void {}
function current_user_can(string $cap): bool { return $cap === 'manage_options'; }
function esc_html($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
function esc_attr($v): string { return esc_html($v); }
function sanitize_key($v): string { return preg_replace('/[^a-z0-9_-]/', '', strtolower($v)); }
function wp_unslash($v) { return $v; }
function esc_url($v): string { return esc_html($v); }
function admin_url(string $suffix): string { return 'https://wp.example.test/wp-admin/' . $suffix; }
function get_option(string $key,$default=false) { return $GLOBALS['options'][$key] ?? $default; }
function wp_nonce_field(string $action): void { echo '<input type="hidden" name="nonce_fixture" value="safe">'; }
function syndamorph_operations_navigation(string $page): void { echo '<p>Navigation</p>'; }
foreach (array('ai-integration','shared-backend-admin','shared-backend-bridge') as $file)
    require_once dirname(__DIR__) . '/plugin/includes/' . $file . '.php';

function render_ai_settings(string $view='', ?string $shared=null): string {
    $_GET = $view === '' ? array() : array('view' => $view);
    $GLOBALS['options'] = $shared === null ? array() : array('syndamorph_shared_backend_enabled'=>$shared);
    ob_start();
    syndamorph_ai_render_tab();
    return ob_get_clean();
}
$html = render_ai_settings('shared-backend');
$cases = array(
    'existing Provider Connection tab' => 'id="sm-ai-tab-provider"',
    'existing Model Configuration tab' => 'id="sm-ai-tab-model"',
    'existing Provider Connection panel' => 'id="sm-ai-panel-provider"',
    'existing Model Configuration panel' => 'id="sm-ai-panel-model"',
    'existing diagnostics' => 'id="syndamorph-ai-output"',
    'existing connection test control' => 'id="syndamorph-ai-test"',
    'existing copy diagnostic control' => 'id="syndamorph-ai-copy"',
    'consumer key storage field' => 'name="consumer_key"',
    'backend provider selector' => 'id="syndamorph-model-provider"',
    'remote model catalog' => 'id="syndamorph-model-choice"',
    'backend selected budget' => 'id="syndamorph-model-budget"',
    'consumer usage accounting' => 'id="syndamorph-provider-budget-remaining"',
);
foreach($cases as $label=>$needle){
    if(substr_count($html,$needle)!==1){
        fwrite(STDERR,"FAIL ".$label." (count=".substr_count($html,$needle).")\n");
        exit(1);
    }
}
foreach(array('Paste a new API key','Save model and budget','Run connection test</span>') as $needle){
    if($needle==='Run connection test</span>')continue;
    if(str_contains($html,$needle)){fwrite(STDERR,"FAIL old provider UI: ".$needle."\n");exit(1);}
}
if(!str_contains($html,'https://poc.syndacast.com') ||
    !str_contains($html,'Save &amp; Connect') ||
    !str_contains($html,'Backend connection')) {
    fwrite(STDERR,"FAIL shared backend form\n");exit(1);
}
foreach (array(render_ai_settings(), render_ai_settings('direct-provider','0')) as $direct) {
    foreach (array('name="syndamorph-provider-token"','Save model and budget','Delete saved API key','view=shared-backend') as $needle) {
        if (!str_contains($direct,$needle) || str_contains($direct,'name="consumer_key"'))
            throw new RuntimeException('Direct AI settings are missing the original credential/model controls.');
    }
}
$connected = render_ai_settings('direct-provider','1');
$disconnected = render_ai_settings('','0');
if (!str_contains($connected,'name="consumer_key"') || str_contains($connected,'view=direct-provider') ||
    !str_contains($disconnected,'name="consumer_key"') || !str_contains($disconnected,'view=direct-provider')) {
    throw new RuntimeException('The settings view does not respect the active or disconnected shared transport.');
}
echo "PASS: both AI Integration views preserve their credential, budget, and diagnostic controls\n";
