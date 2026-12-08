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
$routing=array();
$result=syndamorph_production_meeting_run($request,'developer','developer',array(),
    static function($role,$instruction,$ctx)use(&$routing){
        $routing[]=$role;
        if($role==='designer'){
            check($ctx['currentSpeaker']==='designer'&&$ctx['validRecipients']===array('developer')&&
                str_contains($instruction,'You are designer'),'Explicit role and valid recipient on the meeting turn');
            if(count($routing)===1)return '{"action":"send","recipient":"designer","summary":"Mistaken self-address"}';
            check(str_contains($ctx['messageCorrection']['diagnostic']??'','yourself (designer)'),
                'Self-address failure identifies the mistake before retry');
            return '{"action":"send","recipient":"developer","summary":"Supported CTA proposal"}';
        }
        check($role==='developer'&&$ctx['rolesAlreadyHeard']===array('designer'),'Original requester receives specialist input');
        return '{"action":"resolve","recipient":null,"summary":"Use supported CTA proposal"}';
    },null);
check(!is_wp_error($result)&&$result['status']==='resolved'&&$routing===array('designer','designer','developer'),
    'Invalid self-address is rejected, corrected and delivered to the original requester');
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
// GEN-000071: protect the mobile signal even if desktop improves and a repair
// packet accumulates long prior descriptions and duplicate compiled notes.
$focus=array(array('id'=>'geometry-e4e0270f0cf7','component'=>'hero','detail'=>'Cross-viewport alignment'));
$scope=array('authorizedNodes'=>array('hero','hero-content'),'baseline'=>array('version'=>1,'contentSha256'=>str_repeat('a',64)));
$deltas=array('alignment|hero'=>array(1440=>array('before'=>82.35,'after'=>1.15),
    768=>array('before'=>67.35,'after'=>1.15),375=>array('before'=>59,'after'=>89)));
$attempt=array('round'=>4,'outcome'=>'visual_regression','reason'=>str_repeat('Duplicate message ',1000),
    'introducedIssues'=>array('geometry-e4e0270f0cf7'),'geometryDeltas'=>$deltas);
$large=array('issueFocus'=>$focus,'repairScope'=>$scope,'previousAttempts'=>array_fill(0,4,$attempt),
    'compiledLayout'=>array('hero'=>str_repeat('Duplicate compiled layout ',1200)));
$packed=syndamorph_repair_compact_context($large,24000);
$recent=end($packed['previousAttempts']);
check(strlen(json_encode($packed))<24000&&$packed['issueFocus']===$focus&&$packed['repairScope']===$scope&&
    $recent['geometryDeltas']===$deltas&&$packed['previousAttemptsCoverage']['fullAttemptsArchived'],
    'Repair compaction retains authority and exact mobile regressions inside the configured cap.');

// A large scoped Validator packet must retain widths, changed geometry, copy and authority.
$raw=static fn($width)=>array('width'=>$width,'elements'=>array_fill(0,8,array('rect'=>array(10,20,300,40),
    'lines'=>2,'styles'=>array('fontFamily'=>str_repeat('Installed local font name, ',30),'maxWidth'=>'48rem'))));
$measurements=array_map($raw,array(1440,768,375));
$before=array('alignment'=>array('views'=>array(375=>array('error'=>46,'tolerance'=>12))),
    'height'=>array('views'=>array(375=>array('error'=>9,'tolerance'=>12))));
$after=$before;$after['alignment']['views'][375]['error']=3;
$packet=array('previousGeometry'=>$before,'candidateGeometry'=>$after,'referenceMeasurements'=>$measurements,
    'measurements'=>$measurements,'computedTextPairs'=>array(array('width'=>375,'pairs'=>array(array('component'=>'title','nativeMatchesReference'=>true)))),
    'challengeBinding'=>$scope,'previousIssues'=>$focus,'copyComparison'=>array('unchanged'=>true),
    'compilerChecks'=>array('valid'=>true),'pixelComparison'=>array(array('width'=>375,'pixelDifferenceRatio'=>0.002)));
$small=syndamorph_revision_compact_context($packet,24000);
check(strlen(json_encode($packet))>24000&&strlen(json_encode($small))<24000&&
    $small['previousGeometry']===$before&&$small['candidateGeometry']['alignment']===$after['alignment']&&
    $small['candidateGeometry']['height']===array('sameAsPrevious'=>true)&&
    array_column($small['measurements'],'width')===array(1440,768,375)&&
    $small['measurements'][2]['elements'][0]['styles']===array('maxWidth'=>'48rem')&&
    $small['measurements'][2]['elements'][0]['lines']===2,
    'Revision compaction keeps the full measured geometry, wrapping and viewport coverage without style duplication.');
foreach(array('challengeBinding','previousIssues','copyComparison','compilerChecks','pixelComparison','computedTextPairs') as $key)
    check($small[$key]===$packet[$key],'Revision compaction must keep authoritative '.$key);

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
check(!syndamorph_repair_requires_deviation(array('structure','style'),'hybrid'),
    'GEN-000076: a wrap plus style changes covers the mixed QA handoff');
check(!syndamorph_repair_requires_deviation(array('hybrid','structure','style'),'hybrid'),
    'A hybrid repair also covers a combined handoff');
foreach(array('style','structure') as $partial){
    check(syndamorph_repair_requires_deviation(array('structure','style'),$partial),
        'A partial repair still needs an explicit explanation');
    check(syndamorph_repair_requires_deviation(array('hybrid'),$partial),
        'A hybrid request is not covered by one operation class');
    check(!syndamorph_repair_requires_deviation(array($partial),$partial),
        'An exact match needs no deviation');
}
check(syndamorph_repair_requires_deviation(array('unknown'),'hybrid'),
    'Unknown modes are not covered by hybrid');
echo "PASS: urgent meetings, permissions, proposal surgery and repair context extraction.\n";
