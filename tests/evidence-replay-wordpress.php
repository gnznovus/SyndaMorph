<?php
/** Read-only exact archive fixture and offline model responses, real WordPress and Chromium. */
if(PHP_SAPI!=='cli')exit(1);
require '/var/www/html/wp-load.php';
require_once ABSPATH.'wp-admin/includes/plugin.php';
require_once WP_PLUGIN_DIR.'/syndamorph/syndamorph.php';

function evidence_replay_check($condition,string $message): void {
    if(!$condition)throw new RuntimeException($message);
}
function evidence_replay_ok($result) {
    if(is_wp_error($result))throw new RuntimeException($result->get_error_code().': '.$result->get_error_message());
    return $result;
}
final class EvidenceReplayReachedDeveloper extends RuntimeException {}

if(!is_plugin_active('syndamorph/syndamorph.php'))evidence_replay_ok(activate_plugin('syndamorph/syndamorph.php'));
$fixture=json_decode(file_get_contents('/tmp/gen-000053-evidence.json'),true,64,JSON_THROW_ON_ERROR);
$widths=array(1440,768,375);
$reference=$fixture['reference'];$sha=hash('sha256',$reference);
$selector='.hero-x__cta';$needle=$selector.':focus-visible {';
evidence_replay_check($sha===$fixture['referenceSha256']&&$fixture['archivedStatus']==='needs_review'&&
    $fixture['archivedTermination']==='design_dispute_review'&&$fixture['archivedDispute']['decision']==='escalated',
    'Exact reference identity or archived evidence-access failure changed.');
$renderer=evidence_replay_ok(syndamorph_inspection_ready($widths,SYNDAMORPH_NATIVE_INSPECTION_CAPABILITIES));
$GLOBALS['syndamorph_production_renderer_build']=$renderer['build'];
$identity=syndamorph_evidence_identity($sha,$renderer['build']);
$referenceViews=evidence_replay_ok(syndamorph_production_tool('boss','playwright.inspect',array('html'=>$reference,'viewports'=>$widths)));
$browserFacts=syndamorph_design_browser_facts($referenceViews,array('requirements'=>array()),$identity);
$proof=static function(array $views,string $artifact,string $build): bool {
    if(array_column($views,'width')!==array(1440,768,375))return false;
    foreach($views as $view){
        if($view['provenance']!==syndamorph_evidence_identity($artifact,$build)||
            $view['channels']['keyboard']['version']!==1||$view['channels']['keyboard']['status']!=='observed'||
            !array_filter($view['keyboardFocus'],static fn($row)=>$row['href']==='#rooms'&&
                $row['keyboardFocused']&&$row['focusVisible']&&$row['indicatorVisible']))return false;
    }
    return true;
};
evidence_replay_check($proof($browserFacts,$sha,$renderer['build']),'The normal review dropped the measured keyboard observation.');
$GLOBALS['syndamorph_production_tool_cache']=array();
$GLOBALS['syndamorph_production_tool_count']=0;
syndamorph_production_tool_seed($reference,$widths,$referenceViews);
$artifacts=array('reference'=>$reference,'viewports'=>$widths);
$keyboardRequest=array('name'=>'playwright.inspect','target'=>'reference','mode'=>'targeted',
    'query'=>array('selector'=>$selector,'channels'=>array('keyboard')),'artifactSha256'=>$sha,'rendererBuild'=>$renderer['build'],
    'reason'=>'Verify the measured Tab focus of the exact reference control.');
$sourceRequest=array('name'=>'artifact.source','target'=>'reference','artifactSha256'=>$sha,
    'query'=>array('needle'=>$needle),'reason'=>'Locate the exact disputed declaration in the approved source bytes.');
foreach(array('boss','designer','developer','validator') as $role){
    $catalog=syndamorph_production_tool_catalog($role,$artifacts);
    evidence_replay_check(isset($catalog['playwright.inspect']['channels']['keyboard'],$catalog['artifact.source']),
        $role.' could not discover the read-only evidence tools.');
    $tool=evidence_replay_ok(syndamorph_production_tool_request($role,$keyboardRequest,$artifacts));
    evidence_replay_check($tool['receipt']['cache']==='hit'&&$proof($tool['evidence']['viewports'],$sha,$renderer['build']),
        $role.' received a different or inaccessible keyboard receipt.');
    $source=evidence_replay_ok(syndamorph_production_tool_request($role,$sourceRequest,$artifacts))['evidence'];
    evidence_replay_check($source['type']==='artifact_source'&&$source['provenance']['artifactSha256']===$sha&&
        $source['sourceBytes']===strlen($reference)&&$source['lookup']['status']==='found'&&$source['lookup']['complete']&&
        $source['lookup']['firstByte']===strpos($reference,$needle)&&str_contains($source['excerpt'],'outline: 3px solid')&&
        $source['excerpt']===substr($reference,$source['startByte'],$source['endByteExclusive']-$source['startByte']),
        'The excerpt did not refer to the exact authored bytes.');
}
$badQueries=array(
    array(array_replace($keyboardRequest,array('artifactSha256'=>str_repeat('0',64))),'sm_tool_stale_evidence'),
    array(array_replace($keyboardRequest,array('rendererBuild'=>str_repeat('0',64))),'sm_tool_stale_evidence'),
    array(array_replace($keyboardRequest,array('query'=>array('channels'=>array('network')))),'sm_tool_input'),
    array(array_replace($keyboardRequest,array('query'=>array('selector'=>$selector,'styles'=>array('outlineColor')))),'sm_tool_input'),
    array(array_replace($sourceRequest,array('target'=>'native')),'sm_tool_denied'),
    array(array_replace($sourceRequest,array('target'=>'file')),'sm_tool_denied'),
    array(array_replace($sourceRequest,array('path'=>'unowned.txt')),'sm_tool_input'),
);
foreach($badQueries as [$request,$code]){
    $result=syndamorph_production_tool_request('boss',$request,$artifacts);
    evidence_replay_check(is_wp_error($result)&&$result->get_error_code()===$code,'Invalid or stale tool request admitted: '.$code);
}
$unknown=syndamorph_production_tool_request('unregistered',$sourceRequest,$artifacts);
evidence_replay_check(is_wp_error($unknown)&&$unknown->get_error_code()==='sm_tool_denied','An unregistered role received an excerpt.');
$absent=evidence_replay_ok(syndamorph_production_tool_request('boss',
    array_replace($sourceRequest,array('query'=>array('needle'=>'This exact source declaration is absent.'))),$artifacts))['evidence'];
evidence_replay_check($absent['lookup']['status']==='not_found'&&$absent['lookup']['complete'],
    'The source lookup confused a bounded excerpt with a complete literal search.');
$behavior=array('profile-tabs'=>array('status'=>'passed','viewports'=>array(
    array('width'=>375,'passed'=>true,'checks'=>array(array('component'=>'profile-tabs','click'=>true,'keyboard'=>true,
        'focusVisible'=>true,'contentMatches'=>true,'copy'=>array('raw fixture')))))));
$projection=syndamorph_production_tool_evidence($referenceViews,'',array('channels'=>array('interaction')),
    $identity,$behavior)['viewports'];
evidence_replay_check($projection[0]['channels']['interaction']['status']==='unavailable'&&
    $projection[2]['channels']['interaction']['status']==='observed'&&
    $projection[2]['interaction'][0]['checks'][0]['keyboard']===true&&
    !isset($projection[2]['interaction'][0]['checks'][0]['copy']),
    'Registered behavior must preserve measured outcomes and exclude unprojected payloads.');
$compact=syndamorph_evidence_compact_view($browserFacts[0],0);
evidence_replay_check($compact['channels']['dom']['status']==='partial'&&
    $compact['channels']['dom']['coverage']['truncated']&&$compact['keyboardFocus']===$browserFacts[0]['keyboardFocus']&&
    $compact['provenance']===$identity,'Context compaction lost the primary observation or hid omissions.');
$GLOBALS['syndamorph_production_tool_count']=syndamorph_production_setting('job_tool_calls');
$over=syndamorph_production_tool_request('boss',array_replace($sourceRequest,array('query'=>array('offset'=>40,'length'=>20))),$artifacts);
evidence_replay_check(is_wp_error($over)&&$over->get_error_code()==='sm_tool_budget','A source excerpt exceeded the shared diagnostic allowance.');

$generic='<section><style>.action:focus { outline: none !important; box-shadow: none !important }</style>'.
    '<h2>Account options</h2><button class="action">Edit profile</button>'.
    '<button class="unreachable" tabindex="-1">Download preferences</button></section>';
$negative=evidence_replay_ok(syndamorph_production_tool('boss','playwright.inspect',array('html'=>$generic,'viewports'=>$widths)));
foreach(array('.action','.unreachable') as $target)
    evidence_replay_check(syndamorph_design_run_check(array('kind'=>'keyboard-focus','selector'=>$target),$negative)['status']==='failed',
        $target.' falsely passed the genuine keyboard check.');
$partial=$referenceViews;
unset($partial[0]['snapshot']['keyboardFocus']);
$projection=syndamorph_production_tool_evidence($partial,'',array('channels'=>array('keyboard')),$identity);
evidence_replay_check($projection['viewports'][0]['channels']['keyboard']['status']==='unavailable'&&
    syndamorph_design_run_check(array('kind'=>'keyboard-focus','selector'=>$selector),$partial)['status']==='uncertain',
    'A missing capability became a negative artifact claim.');
$truncated=$referenceViews[0];
$truncated['snapshot']['elementCount']+=100;
$projection=syndamorph_production_tool_evidence(array($truncated),'',array('selector'=>$selector,
    'channels'=>array('dom','keyboard')),$identity)['viewports'][0];
evidence_replay_check($projection['channels']['dom']['status']==='partial'&&
    $projection['channels']['keyboard']['status']==='partial'&&!$projection['channels']['keyboard']['coverage']['complete'],
    'Incomplete DOM linkage was presented as complete keyboard coverage.');

$model='claude-evidence-fixture';
$key='offline-evidence-test';
$settings=array('provider'=>'anthropic','model'=>$model,'inputPrice'=>0.1,'outputPrice'=>0.5,'maxJobUsd'=>0.15);
add_filter('pre_option_syndamorph_ai_key_anthropic',static fn()=>syndamorph_ai_encrypt($key));
add_filter('pre_option_syndamorph_ai_model_settings',static fn()=>$settings);
add_filter('pre_transient_syndamorph_ai_models_anthropic',static fn()=>array('models'=>array(array('id'=>$model,'display_name'=>$model))));
$phase='archive';$calls=array();$events=array();$approvedBinding=null;$disputeTurns=0;$lastSourceId=null;
$approval=$fixture['archivedApproval'];
add_filter('pre_http_request',static function($pre,$args,$url)use($model,$key,$fixture,$reference,$settings,$sha,$proof,$renderer,
    $sourceRequest,$keyboardRequest,$generic,$approval,&$phase,&$calls,&$disputeTurns,&$approvedBinding,&$lastSourceId){
    if(!str_starts_with($url,'https://api.anthropic.com/'))return $pre;
    evidence_replay_check(($args['headers']['x-api-key']??'')===$key,'The offline transport received a different credential.');
    if(str_contains($url,'/models?'))$response=array('data'=>array(array('id'=>$model,'display_name'=>$model)),'has_more'=>false);
    else {
        $request=json_decode($args['body'],true,64,JSON_THROW_ON_ERROR);
        preg_match('/Task: ([a-z_]+)\\./',$request['system'][1]['text'],$task);
        $task=$task[1]??'';
        $context=json_decode($request['messages'][0]['content'][0]['text'],true,64,JSON_THROW_ON_ERROR);
        $calls[]=$task;
        if($task==='developer'){
            evidence_replay_check($phase==='archive'&&$context['reference']===$reference&&
                $context['challengeBinding']===$approvedBinding&&
                $proof($context['browserEvidence'],$sha,$renderer['build']),
                'The specialist handoff lost the exact reference, bound dispute or observed behavior.');
            throw new EvidenceReplayReachedDeveloper();
        }
        if($task==='boss'){
            $text=$phase==='archive'?$fixture['planning']:wp_json_encode(array('version'=>1,'title'=>'Account options',
                'sections'=>array(array('id'=>'settings','label'=>'Settings','parent'=>null)),
                'requirements'=>array(array('id'=>'edit-action-focus','target'=>'settings','dimension'=>'accessibility',
                    'basis'=>'brief','requirement'=>'The Edit profile action has visible focus after Tab.',
                    'acceptance'=>'The button shows a focus indicator during keyboard navigation.',
                    'check'=>array('kind'=>'keyboard-focus','selector'=>'.action')))));
        }elseif($task==='designer'){
            $text=$phase==='archive'?$reference:$generic;
        }elseif($task==='final_approval'){
            if($phase==='defect'){
                evidence_replay_check(($context['applicationChecks'][0]['status']??null)==='failed',
                    'A genuine focus defect was hidden from the owner.');
                $text='{"decision":"approved","issues":[],"requirementChecks":[]}';
            }elseif(!isset($context['rebaseResolution'])){
                evidence_replay_check($proof($context['browserFacts'],$sha,$renderer['build'])&&
                    isset($context['availableTools']['artifact.source'],$context['availableTools']['playwright.inspect']['channels']['keyboard']),
                    'The Boss normal stage could not discover or read the same authoritative evidence.');
                // Reintroduce the archived unsupported change request intentionally.
                $text=wp_json_encode($approval);
            }else{
                $approvedBinding=$context['challengeBinding'];
                evidence_replay_check($context['rebaseResolution']['rebase']['synchronized']&&
                    $context['authoritativeRebase']['referenceSha256']===$sha&&
                    $context['authoritativeRebase']['specificationSha256']===$fixture['specificationReceipt']['specificationSha256']&&
                    in_array($lastSourceId,$approvedBinding['evidenceIds'],true),
                    'Fresh owner review did not receive the same pinned reference, work order and new evidence.');
                $replacement=$approval;
                $replacement['decision']='approved';$replacement['issues']=array();
                $replacement['summary']='Controlled owner response withdraws the unsupported edit after synchronization.';
                foreach($replacement['requirementChecks'] as &$row)if($row['id']==='cta-target'){
                    $row['status']='verified';
                    $row['evidence']=array('view-1440-keyboard','view-768-keyboard','view-375-keyboard');
                }
                unset($row);
                $text=wp_json_encode($replacement);
            }
        }elseif($task==='design_correction'){
            if(isset($context['failedChecks'])){
                // Pre-review self-validation is not a response to a Boss decision.
                // Decline the new optional edit to replay the original reference unchanged.
                $expectedReference=$phase==='defect'?$generic:$reference;
                evidence_replay_check($context['failedChecks']&&$context['reference']===$expectedReference&&
                    $context['referenceSha256']===hash('sha256',$expectedReference)&&!isset($context['challengeBinding']),
                    'Designer self-validation did not receive the pinned candidate and measured findings.');
                if($phase==='defect')
                    evidence_replay_check((array_column($context['failedChecks'],'status','id')['edit-action-focus']??null)==='failed',
                        'The independent focus defect did not reach Designer self-validation.');
                $text='{"blocked":true,"reason":"This replay retains the original reference for independent review."}';
            }else{
                evidence_replay_check($phase==='archive'&&is_array($context['challengeBinding']??null),
                    'The archived dispute requires a Boss-directed correction with a bound challenge.');
                $challenge=array('action'=>'challenge')+$fixture['archivedChallenge']+$context['challengeBinding'];
                $text=wp_json_encode($challenge);
            }
        }elseif($task==='dispute_resolution'){
            $disputeTurns++;
            $id=$context['challenge']['id'];
            if($disputeTurns===1){
                evidence_replay_check(isset($context['availableTools']['artifact.source']),'Dispute owner could not inspect the pinned source.');
                $text=wp_json_encode(array('challengeId'=>$id,'decision'=>'verification_required',
                    'reason'=>'Retrieve the exact declaration before resolving the dispute.','toolRequest'=>$sourceRequest));
            }else{
                $lastSourceId=syndamorph_evidence_tool_id($context['additionalEvidence']);
                evidence_replay_check($context['additionalEvidence']['evidence']['lookup']['status']==='found'&&
                    in_array($lastSourceId,$context['verificationBinding']['evidenceIds'],true),
                    'Dispute context lost the exact source or its new binding.');
                $text=wp_json_encode(array('challengeId'=>$id,'decision'=>'escalated',
                    'reason'=>'Request a synchronized design decision because the archived rejection contradicts the current evidence.'));
            }
        }elseif(str_starts_with($task,'meeting_')){
            $pin=$context['stageContext']['authoritativeRebase'];
            if($phase==='archive'){
                evidence_replay_check($pin['referenceSha256']===$sha&&in_array($lastSourceId,$pin['evidenceIds'],true),
                    'A meeting participant received stale or incomplete evidence.');
                if($task==='meeting_designer'&&!isset($context['toolEvidence'])){
                    $text=wp_json_encode(array('action'=>'tool_request','toolRequest'=>$keyboardRequest));
                    return array('headers'=>array(),'response'=>array('code'=>200),'body'=>wp_json_encode(array(
                        'model'=>$model,'stop_reason'=>'end_turn','content'=>array(array('type'=>'text','text'=>$text)),
                        'usage'=>array('input_tokens'=>100,'output_tokens'=>250))));
                }
                if($task==='meeting_designer')evidence_replay_check($proof($context['toolEvidence']['evidence']['viewports'],$sha,$renderer['build']),
                    'Meeting diagnostics did not return real keyboard observations.');
            }
            $recipient=match($task){'meeting_designer'=>'developer','meeting_developer'=>'boss',default=>null};
            $text=wp_json_encode(array('action'=>$recipient===null?'resolve':'send','recipient'=>$recipient,
                'summary'=>'The decision should use the synchronized source and browser receipts.','referenceSha256'=>$pin['referenceSha256']));
        }else throw new RuntimeException('Unexpected offline provider stage '.$task);
        $response=array('model'=>$model,'stop_reason'=>'end_turn','content'=>array(array('type'=>'text','text'=>$text)),
            'usage'=>array('input_tokens'=>100,'output_tokens'=>250));
    }
    return array('headers'=>array(),'response'=>array('code'=>200),'body'=>wp_json_encode($response));
},10,3);
$emit=static function($type,$data)use(&$events){$events[]=array('type'=>$type,'data'=>$data);};
try {
    $unexpected=syndamorph_collab_run($fixture['brief'],false,$emit,false);
    throw new RuntimeException('Expected a fresh authorized Developer handoff: '.(is_wp_error($unexpected)?
        $unexpected->get_error_code().' '.$unexpected->get_error_message():($unexpected['quality']['terminationReason']??$unexpected['status'])));
} catch(EvidenceReplayReachedDeveloper $done) {
    $types=array_column($events,'type');
    $firstEvent=static fn($name)=>$events[array_search($name,$types,true)]['data'];
    evidence_replay_check(count(array_filter($types,static fn($type)=>$type==='rebase_open'))===1&&
        !in_array('design_surgery',$types,true)&&
        $firstEvent('design_candidate')['referenceHtml']===$reference&&
        $firstEvent('rebase_reassessment')['newDecision']==='approved'&&
        $firstEvent('rebase_reassessment')['evidenceSha256']===$approvedBinding['evidenceSha256'],
        'The replay regenerated the reference, missed the existing rebase or changed the evidence after owner reassessment.');
}
$phase='defect';$events=array();$calls=array();
$result=evidence_replay_ok(syndamorph_collab_run('Show account options with visible keyboard focus on the Edit profile action.',
    false,$emit,false));
evidence_replay_check($result['status']==='needs_review'&&$result['referenceHtml']===$generic&&
    $result['requirementLedger']['unresolved']===array('edit-action-focus')&&
    $result['quality']['terminationReason']==='design_rebase_unresolved'&&!in_array('developer',$calls,true)&&
    count(array_filter(array_column($events,'type'),static fn($type)=>$type==='rebase_open'))===1,
    'An objectively failed design was approved, rewritten, or sent into an unbounded rebase.');
echo "PASS: exact archived GEN-053 reference, three-width Chromium evidence, source lookup, bounded dispute rebase, and independent defect rejection. Paid calls 0.\n";
