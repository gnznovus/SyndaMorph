<?php
define('ABSPATH',__DIR__);
class WP_Error {public function __construct(public string $code,public string $message,public array $data=array()){}}
function is_wp_error($v){return $v instanceof WP_Error;}
function syndamorph_native_json_text($v){return $v;}
require __DIR__.'/../plugin/includes/production-preplanning.php';
function check($v,$label){if(!$v)throw new RuntimeException($label);}
function simulate(array $script,int &$count){
    $count=0;$events=array();
    return syndamorph_preplanning_run('Premium hotel hero',array(),array(1440,768,375),
        static function($role,$instruction,$context,$cap,$images,$stage)use($script,&$count){
            check($cap===16384&&$images===array(),'Bounded execution');
            $step=$script[$count++]??null;check($step!==null&&$step[0]===$role,'Agent-selected route');
            check(count($context['discussion'])===$count-1,'Shared conversation');
            return json_encode(array('action'=>$step[1],'recipient'=>$step[2],'decision'=>$step[3],'summary'=>$step[4],'constraints'=>array('Native blocks')));
        },static function($type,$data)use(&$events){$events[]=$type;});
}
$count=0;
$result=simulate(array(
    array('designer','send','developer','proposed','Use clamp gap and semantic section'),
    array('developer','send','designer','changes_required','Use simple gap and root group; clarify reference semantics'),
    array('designer','send','developer','revised','Accept simple gap and native group; reference section remains separate'),
    array('developer','send','boss','discuss','Revised proposal feasible; QA pending'),
    array('boss','approve',null,'Technical agreement reached','Agreed native-compatible plan')
),$count);
check($count===5&&$result['action']==='approve'&&$result['decision']==='Technical agreement reached','GEN-000032 reconciliation scenario');
$result=simulate(array(array('designer','send','boss','proposed','Ask Boss to clarify'),
    array('boss','send','developer','discuss','Check constraints'),
    array('developer','send','designer','changes_required','Need revision'),
    array('designer','send','boss','challenge','Essential source unavailable'),
    array('boss','escalate',null,'Requires client clarification','Human input required')),$count);
check($result['action']==='escalate'&&$count===5,'Dynamic route and agent-owned escalation');
$result=simulate(array(array('designer','approve',null,'approved','Unauthorized approval')),$count);
check(is_wp_error($result),'Unauthorized specialist approval rejected');
$result=simulate(array(array('designer','send','unknown','proposed','Invalid recipient')),$count);
check(is_wp_error($result),'Unknown recipient rejected');
$loop=array(array('designer','send','developer','proposed','Same plan'),array('developer','send','designer','changes_required','Same objection'),array('designer','send','developer','proposed','Same plan'));
$result=simulate($loop,$count);
check($count===3&&$result['executionLimit']==='repeated_identical_message','Repeated message safety limit');
$routes=array('a'=>array('actions'=>array('send')),'b'=>array('actions'=>array('send')));
$result=syndamorph_dispatch_conversation(array('recipient'=>'a'),$routes,static fn($r,$route,$next,$h)=>array('action'=>'send','recipient'=>$r==='a'?'b':'a','summary'=>'turn '.count($h)),null,3);
check($result['state']==='execution_limit'&&count($result['history'])===3,'Generic dispatcher turn limit');
$error=new WP_Error('sm_team_budget','Budget exhausted');
$result=syndamorph_dispatch_conversation(array('recipient'=>'a'),$routes,static fn()=>$error);
check($result===$error,'Execution guard errors propagated unchanged');
echo "PASS: agent-directed routing, reconciliation, authority and execution safeguards.\n";
check(is_wp_error(syndamorph_preplanning_parse('{"decision":"approved","summary":"x","constraints":[1]}',array('approved'))),'Reject invalid constraint');
echo "PASS: bounded collaborative planning and immutable feasibility gate.\n";

$bad=syndamorph_preplanning_parse(json_encode(array('decision'=>'Propose a single self-contained hero section: one outer group with fluid padding.','summary'=>'A centered single-column hero.','constraints'=>array('Native groups'))),array('proposed'),'designer','plan_design');
check(is_wp_error($bad)&&$bad->data['field']==='decision'&&$bad->data['generationCompleted'],'GEN-000031 decision prose regression');
check(str_contains(syndamorph_preplanning_contract(array('proposed')),'"decision":"proposed"'),'Literal example');
echo "PASS: explicit enum and field diagnostics.\n";

$result=simulate(array(array('designer','send','boss','approved','Not an authorization'),array('boss','escalate',null,'approved','Still requires human input')),$count);
check($result['action']==='escalate','Descriptive intent cannot authorize production');
$result=simulate(array(array('designer','send','boss','','Missing intent')),$count);
check(is_wp_error($result),'Empty intent rejected');
