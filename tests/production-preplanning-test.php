<?php
define('ABSPATH',__DIR__);
class WP_Error {public function __construct(public string $code,public string $message,public array $data=array()){}}
function is_wp_error($v){return $v instanceof WP_Error;}
function syndamorph_native_json_text($v){return $v;}
require __DIR__.'/../plugin/includes/production-preplanning.php';
function check($v,$label){if(!$v)throw new RuntimeException($label);}
foreach(array('feasible','changes_required') as $feasibility){
    $calls=array();$events=array();
    $reply=static function($role,$instruction,$context,$cap,$images,$stage)use(&$calls,$feasibility){
        $calls[]=$stage;
        $decision=match($stage){'plan_design'=>'proposed','plan_feasibility'=>$feasibility,'plan_agreement'=>'approved'};
        return json_encode(array('decision'=>$decision,'summary'=>'Recorded plan','constraints'=>array('Native blocks')));
    };
    $result=syndamorph_preplanning_run('Test brief',array(),array(1440,375),$reply,static function($type,$data)use(&$events){$events[]=$type;});
    check($calls===array('plan_design','plan_feasibility','plan_agreement'),'Bounded role sequence');
    check($events===array('planning_proposal','planning_proposal','planning_agreement'),'Recorded decisions');
    check($feasibility==='feasible'?($result['decision']==='approved'):is_wp_error($result),'Feasibility gate');
}
check(is_wp_error(syndamorph_preplanning_parse('{"decision":"approved","summary":"x","constraints":[1]}',array('approved'))),'Reject invalid constraint');
echo "PASS: bounded collaborative planning and immutable feasibility gate.\n";

$bad=syndamorph_preplanning_parse(json_encode(array('decision'=>'Propose a single self-contained hero section: one outer group with fluid padding.','summary'=>'A centered single-column hero.','constraints'=>array('Native groups'))),array('proposed'),'designer','plan_design');
check(is_wp_error($bad)&&$bad->data['field']==='decision'&&$bad->data['generationCompleted'],'GEN-000031 decision prose regression');
check(str_contains(syndamorph_preplanning_contract(array('proposed')),'"decision":"proposed"'),'Literal example');
echo "PASS: explicit enum and field diagnostics.\n";
