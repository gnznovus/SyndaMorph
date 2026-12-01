<?php
define('ABSPATH',__DIR__);
class WP_Error{
    public function __construct(public string $code,public string $message,public array $data=array()){}
    public function get_error_message(){return $this->message;}
}
function is_wp_error($v){return $v instanceof WP_Error;}
function syndamorph_native_json_text($v){return $v;}
function wp_json_encode($v){return json_encode($v);}
require __DIR__.'/../plugin/includes/production-meeting.php';
require __DIR__.'/../plugin/includes/production-preplanning.php';
require __DIR__.'/../plugin/includes/production-repair.php';
function check($v,$label){if(!$v)throw new RuntimeException($label);}
$request=array('action'=>'urgent_meeting','participants'=>array('designer'),'reason'=>'Known contrast conflict','question'=>'Find a supported CTA alternative');
$calls=array();$events=array();
$call=static function($role,$instruction,$ctx,$cap,$images,$task,$reserve,$artifacts)use(&$calls){
    $calls[]=array($role,$task,$reserve);
    if($task==='meeting_designer')return json_encode(array('action'=>'send','recipient'=>'developer','summary'=>'Use supported button color and background.'));
    if($task==='meeting_developer')return json_encode(array('action'=>'resolve','recipient'=>null,'summary'=>'Use supported fields and verify host paint.'));
    check($task==='developer'&&isset($ctx['meetingResolution']),'Original task resumed');
    return 'retained native response';
};
$result=syndamorph_production_meeting_followup(json_encode($request),'developer','developer','Original assignment',array('approved'=>'reference'),16384,array(),0.05,array(),$call,static function($type,$data)use(&$events){$events[]=$type;});
check($result==='retained native response'&&count($calls)===3,'Meeting consults only invited roles and resumes original task');
check($calls[0][2]===0.05&&$calls[2][2]===0.05,'Preserve original budget reserve');
check($events===array('meeting_open','meeting_message','meeting_message','meeting_close'),'Meeting lifecycle');
check(is_wp_error(syndamorph_production_meeting_run(array_replace($request,array('participants'=>array('developer'))),'developer','developer',array(),$call,null)),'Reject self invite');
check(is_wp_error(syndamorph_production_meeting_run(array_replace($request,array('participants'=>array('unknown'))),'developer','developer',array(),$call,null)),'Reject unknown invite');
check(is_wp_error(syndamorph_production_meeting_followup(json_encode($request),'developer','meeting_developer','Task',array(),0,array(),0,array(),$call,null)),'Reject nested meetings');
$attempts=0;
$result=syndamorph_production_meeting_run($request,'developer','developer',array(),static function()use(&$attempts){$attempts++;return '{"action":"approve","recipient":null,"summary":"Unauthorized production approval"}';},null);
check(is_wp_error($result)&&$attempts===1+syndamorph_production_setting('schema_retries'),'Meeting cannot approve production');
check(syndamorph_agent_scope('validator','meeting_validator')&&!syndamorph_agent_scope('designer','meeting_boss'),'Role-specific meeting permissions');
$base='Gold CTA. Preserve heading.';
$patch=syndamorph_text_surgery($base,array(array('find'=>'Gold CTA','replace'=>'Dark outlined CTA')));
check($patch['text']==='Dark outlined CTA. Preserve heading.'&&$base==='Gold CTA. Preserve heading.','Atomic scoped text surgery');
check(is_wp_error(syndamorph_text_surgery('duplicate duplicate',array(array('find'=>'duplicate','replace'=>'new')))),'Reject ambiguous patch');
$turn=0;
$result=syndamorph_preplanning_run('Hero',array(),array(375),static function($role,$instruction,$ctx)use(&$turn){
    $turn++;
    if($turn===1)return '{"action":"send","recipient":"developer","decision":"Propose","summary":"Gold CTA. Preserve heading.","constraints":["Keep native"]}';
    if($turn===2)return '{"action":"send","recipient":"designer","decision":"Revise","summary":"Need supported color.","constraints":[]}';
    if($turn===3)return json_encode(array('action'=>'send','recipient'=>'boss','decision'=>'Revised','proposalPatch'=>array('baseSha256'=>$ctx['editableProposal']['sha256'],'edits'=>array(array('find'=>'Gold CTA','replace'=>'Dark outlined CTA')))));
    return '{"action":"approve","recipient":null,"decision":"Agreed","summary":"Proceed","constraints":[]}';
},null);
check($result['discussion'][2]['response']['summary']==='Dark outlined CTA. Preserve heading.'&&$result['discussion'][2]['response']['constraints']===array('Keep native'),'Planning surgery retains unrelated content and constraints');
$context=array('issueFocus'=>array('alignment'),'editableNodes'=>array('hero'),'referenceMeasurements'=>array(array('width'=>375,'elements'=>array_fill(0,8,array('text'=>str_repeat('a',500))))));
$compact=syndamorph_repair_compact_context($context,1500);
check(strlen(json_encode($compact))<=1500&&$compact['issueFocus']===$context['issueFocus']&&$compact['editableNodes']===$context['editableNodes']&&count($compact['referenceMeasurements'])===1,'Compaction preserves assignment and viewport');
// Rebase checks the pinned authorized revision; it does not vote or rewrite decisions.
$sha=str_repeat('a',64);$specSha=str_repeat('b',64);
$rebaseRequest=array('action'=>'urgent_meeting','participants'=>array('designer','developer'),
    'reason'=>'Reference mismatch','question'=>'Compare the current pinned evidence.');
$rebaseContext=array('authoritativeRebase'=>array('referenceSha256'=>$sha,
    'specificationSha256'=>$specSha,'specificationReceipt'=>array('specificationSha256'=>$specSha)));
$rebaseEvents=array();$rebaseCalls=array();
$rebaseCall=static function($role,$instruction,$ctx)use(&$rebaseCalls,$sha){
    $rebaseCalls[]=$role;
    check(($ctx['stageContext']['authoritativeRebase']['referenceSha256']??null)===$sha,
        'Every meeting participant receives the same pinned reference');
    if($role==='designer')return json_encode(array('action'=>'send','recipient'=>'developer',
        'summary'=>'The accepted layout is left aligned.','referenceSha256'=>$sha));
    if($role==='developer')return json_encode(array('action'=>'send','recipient'=>'boss',
        'summary'=>'The CTA stays inside each viewport.','referenceSha256'=>$sha));
    return json_encode(array('action'=>'resolve','recipient'=>null,
        'summary'=>'Reassess the rejection against the pinned evidence.','referenceSha256'=>$sha));
};
$rebased=syndamorph_production_meeting_run($rebaseRequest,'boss','design_approval',$rebaseContext,
    $rebaseCall,static function($event)use(&$rebaseEvents){$rebaseEvents[]=$event;});
check(!is_wp_error($rebased)&&$rebased['status']==='resolved'&&
    $rebased['rebase']['synchronized']===true&&$rebased['rebase']['participants']===array('designer','developer','boss'),
    'Three specialists synchronize before the original owner reassesses');
check(count($rebaseCalls)===3&&in_array('rebase_resolution',$rebaseEvents,true),'Rebase uses existing meeting flow and emits a receipt');
$staleEcho=syndamorph_production_meeting_run($rebaseRequest,'boss','design_approval',$rebaseContext,
    static fn()=>json_encode(array('action'=>'send','recipient'=>'developer',
        'summary'=>'I used another reference.','referenceSha256'=>str_repeat('c',64))),null);
check(is_wp_error($staleEcho)&&$staleEcho->code==='sm_meeting_contract',
    'Mismatched reported reference cannot silently count as synchronized');
$invalidSource=syndamorph_production_meeting_run($rebaseRequest,'boss','design_approval',
    array('authoritativeRebase'=>array('referenceSha256'=>$sha,'specificationSha256'=>$specSha,
        'specificationReceipt'=>array('specificationSha256'=>str_repeat('d',64)))),
    static fn()=>throw new RuntimeException('Invalid receipt must be rejected before any call.'),null);
check(is_wp_error($invalidSource)&&$invalidSource->code==='sm_rebase_contract',
    'Stale authoritative receipt rejected before meeting');
$premature=0;
$recovered=syndamorph_production_meeting_run($rebaseRequest,'boss','design_approval',$rebaseContext,
    static function($role,$instruction,$ctx)use(&$premature,$sha){
        if($role==='designer')return json_encode(array('action'=>'send','recipient'=>'boss',
            'summary'=>'My current reference is pinned.','referenceSha256'=>$sha));
        if($role==='boss'){
            $premature++;
            $hasDeveloper=(bool)array_filter($ctx['discussion'],static fn($entry)=>$entry['sender']==='developer');
            return json_encode(array('action'=>$premature===1||$hasDeveloper?'resolve':'send',
                'recipient'=>$premature===1||$hasDeveloper?null:'developer',
                'summary'=>$hasDeveloper?'All three synchronized.':'Consult all specialists.',
                'referenceSha256'=>$sha));
        }
        return json_encode(array('action'=>'send','recipient'=>'boss',
            'summary'=>'Developer confirms current reference.','referenceSha256'=>$sha));
    },null);
check(!is_wp_error($recovered)&&$recovered['rebase']['synchronized']===true&&$premature===3,
    'Premature resolution must be corrected and both specialists consulted');
echo "PASS: urgent meetings, permissions, proposal surgery and repair context extraction.\n";
