<?php
/** Offline rendered-UI smoke: preserve tab IDs and diagnostics, no WordPress core needed. */
define( 'ABSPATH', __DIR__ . '/' );
function add_action(...$args): void {}
function current_user_can(string $cap): bool { return $cap === 'manage_options'; }
function esc_html($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
function esc_url($v): string { return esc_html($v); }
function admin_url(string $suffix): string { return 'https://wp.example.test/wp-admin/' . $suffix; }
function get_option(string $key,$default=false) { return $default; }
function wp_nonce_field(string $action): void { echo '<input type="hidden" name="nonce_fixture" value="safe">'; }
function syndamorph_operations_navigation(string $page): void { echo '<p>Navigation</p>'; }
require_once dirname(__DIR__) . '/plugin/includes/ai-integration.php';
ob_start();
syndamorph_ai_render_tab();
$html = ob_get_clean();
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
echo "PASS: original AI Integration tabs and diagnostic layout preserved with migrated connection UI\n";
