<?php
define('ABSPATH',__DIR__);
class WP_Error{public function __construct(public string $code,public string $message){}}
function is_wp_error($v){return $v instanceof WP_Error;}
require __DIR__.'/../plugin/includes/production-settings.php';
function check($v,$label){if(!$v)throw new RuntimeException($label);}
check(syndamorph_production_token_preference('designer','plan_design',128000)===16384,'Planning default');
check(syndamorph_production_token_preference('designer','plan_design',4096)===4096,'Provider ceiling');
syndamorph_production_preferences_pin(array('output_tokens'=>8000,'agent_designer_tokens'=>12000,'task_plan_design_tokens'=>16000));
check(syndamorph_production_token_preference('designer','plan_design',128000)===16000,'Task overrides agent');
check(syndamorph_production_token_preference('designer','designer',128000)===12000,'Agent overrides global');
check(syndamorph_production_token_preference('boss','boss',128000)===8000,'Global fallback');
check(is_wp_error(syndamorph_production_settings_normalize(array('pixel_view_bps'=>151),true)),'Regression ceiling immutable');
check(is_wp_error(syndamorph_production_settings_normalize(array('working_percent'=>100),true)),'Reserve mandatory');
check(is_wp_error(syndamorph_production_settings_normalize(array('task_plan_design_tokens'=>1),true)),'Invalid token override');
check(is_wp_error(syndamorph_production_settings_normalize(array('score_high'=>1),true)),'Severity ordering');
echo "PASS: settings defaults, inheritance, provider ceiling and validation.\n";
