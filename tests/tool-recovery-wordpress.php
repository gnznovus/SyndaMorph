<?php
/** Exact archived GEN-054 bytes, disposable WordPress and Chromium, offline specialists. */
if(PHP_SAPI!=='cli')exit(1);
require '/var/www/html/wp-load.php';
require_once ABSPATH.'wp-admin/includes/plugin.php';
require_once WP_PLUGIN_DIR.'/syndamorph/syndamorph.php';

function gen54_assert($condition,string $message): void {
    if(!$condition)throw new RuntimeException($message);
}
function gen54_ok($result) {
    if(is_wp_error($result))throw new RuntimeException($result->get_error_code().': '.$result->get_error_message());
    return $result;
}
final class Gen54ReachedDeveloper extends RuntimeException {}

if(!is_plugin_active('syndamorph/syndamorph.php'))gen54_ok(activate_plugin('syndamorph/syndamorph.php'));
$fixture=json_decode(file_get_contents('/tmp/gen-000054-tool-recovery.json'),true,64,JSON_THROW_ON_ERROR);
$reference=$fixture['reference'];$sha=hash('sha256',$reference);$widths=array(1440,768,375);
gen54_assert($sha===$fixture['referenceSha256']&&$fixture['historicalError']==='sm_tool_input',
    'Retained archive or historical outcome changed.');
$renderer=gen54_ok(syndamorph_inspection_ready($widths,SYNDAMORPH_NATIVE_INSPECTION_CAPABILITIES));
$GLOBALS['syndamorph_production_renderer_build']=$renderer['build'];
$samples=gen54_ok(syndamorph_production_tool('boss','playwright.inspect',array('html'=>$reference,'viewports'=>$widths)));
$workOrder=json_decode($fixture['planning'],true,64,JSON_THROW_ON_ERROR);
$original=array_values(array_filter($workOrder['requirements'],static fn($r)=>
    ($r['check']['kind']??null)==='link'))[0];
$local=array('kind'=>'link','selector'=>'a','operator'=>'local-fragment');
gen54_assert(syndamorph_design_run_check($original['check'],$samples)['status']==='failed'&&
    syndamorph_design_run_check($local,$samples)['status']==='verified',
    'Exact legacy # has different semantics from an explicitly authorized fragment check.');
$invalidWork=syndamorph_production_specification($workOrder);
gen54_assert(is_wp_error($invalidWork)&&$invalidWork->get_error_data()['requirementId']===$original['id'],
    'The contradictory work order was authorized before owner correction.');
$sample=$samples[0];
$checkLink=static fn($check,$data)=>syndamorph_design_run_check($check,array($data))['status'];
foreach(array(
    array(array('kind'=>'link','selector'=>'a','operator'=>'exact','value'=>'#explore'),'verified'),
    array(array('kind'=>'link','selector'=>'a','operator'=>'exact','value'=>'#other'),'failed'),
    array(array('kind'=>'link','selector'=>'a','operator'=>'prefix','value'=>'#ex'),'verified'),
    array(array('kind'=>'element','selector'=>'a','operator'=>'count','value'=>1),'verified'),
    array(array('kind'=>'element','selector'=>'a','operator'=>'count','value'=>2),'failed'),
    array(array('kind'=>'text','selector'=>'a','operator'=>'exact','value'=>'Explore the hotel'),'verified'),
    array(array('kind'=>'text','selector'=>'a','operator'=>'exact','value'=>'Explore'),'failed'),
    array(array('kind'=>'link','selector'=>'a','operator'=>'regex','value'=>'#explore'),'uncertain'),
) as [$check,$expected])gen54_assert($checkLink($check,$sample)===$expected,'Unexpected semantic result '.wp_json_encode($check));
foreach(array('javascript:void(0)','//external.invalid/','https://external.invalid/','#') as $unsafe){
    $bad=$sample;
    foreach($bad['snapshot']['elements'] as &$element)if(($element['tag']??null)==='A')$element['href']=$unsafe;
    unset($element);
    gen54_assert($checkLink($local,$bad)==='failed','Unsafe or empty destination passed.');
}
$independent=array('id'=>'utility-navigation','target'=>'page','dimension'=>'functional','basis'=>'brief',
    'requirement'=>'A descriptive in-page support link.','acceptance'=>'A local fragment link with a visible label.','check'=>$local);
$inaccessible=$sample;
foreach($inaccessible['snapshot']['elements'] as &$element)if($element['tag']==='A')$element['keyboardReachable']=false;
unset($element);
gen54_assert($checkLink($local,$inaccessible)==='failed'&&
    syndamorph_native_local_link_checks(array('requirements'=>array($independent)),array($sample))['utility-navigation']['status']==='verified'&&
    syndamorph_native_local_link_checks(array('requirements'=>array($independent)),array($inaccessible))['utility-navigation']['status']==='failed',
    'Design/native semantics disagreed on a host-owned fragment or inaccessible control.');

$GLOBALS['syndamorph_production_tool_cache']=array();
$GLOBALS['syndamorph_production_tool_count']=0;
$GLOBALS['syndamorph_production_artifact_versions']=array($sha=>1);
syndamorph_production_tool_seed($reference,$widths,$samples);
$artifacts=array('reference'=>$reference,'viewports'=>$widths);
$binding=syndamorph_dialogue_evidence(syndamorph_dialogue_binding($sha,1,array('literal-copy'),array()),array($sha));
$request=static fn($width,$channels,$mode='targeted')=>array('name'=>'playwright.inspect','target'=>'reference',
    'mode'=>$mode,'reason'=>'Verify a bounded artifact observation.', 'query'=>array('selector'=>'a','width'=>$width,'channels'=>$channels));
$source=array('name'=>'artifact.source','target'=>'reference','artifactSha256'=>$sha,'reason'=>'Find the exact source declaration.',
    'query'=>array('needle'=>'href="#explore"'));
$first=gen54_ok(syndamorph_production_tool_request('designer',$request(1440,array('geometry','dom')),$artifacts));
$same=gen54_ok(syndamorph_production_tool_request('boss',array_replace($request(1440,array('dom','geometry')),
    array('reason'=>'Check again with an equivalent diagnostic.')),$artifacts));
$second=gen54_ok(syndamorph_production_tool_request('validator',$request(375,array('keyboard')),$artifacts));
$sourceResult=gen54_ok(syndamorph_production_tool_request('developer',$source,$artifacts));
gen54_assert($first['receipt']['queryIdentity']===$same['receipt']['queryIdentity']&&
    $same['receipt']['observation']==='previously_available'&&count(syndamorph_evidence_tool_receipts($artifacts))===3&&
    $sourceResult['evidence']['lookup']['status']==='found'&&$second['receipt']['viewports']===array(375),
    'Equivalent wording or query order was counted as new evidence, or separate channels disappeared.');
$refreshed=gen54_ok(syndamorph_production_tool_request('boss',$request(1440,array('dom','geometry'),'fresh'),$artifacts));
gen54_assert($refreshed['receipt']['observation']==='refreshed'&&count(syndamorph_evidence_tool_receipts($artifacts))===3,
    'An unchanged fresh inspection should preserve identity and report refresh.');
$altered=$refreshed;
$altered['evidence']['viewports'][0]['elements'][0]['rect'][2]+=1;
$contradiction=syndamorph_evidence_record_tool($altered,null);
gen54_assert($contradiction['receipt']['observation']==='contradictory'&&
    $contradiction['receipt']['priorObservationId']===$refreshed['receipt']['observationId'],
    'Contradictory observation did not preserve the former receipt identity.');
$retrieve=array('name'=>'playwright.inspect','target'=>'reference','reason'=>'Retrieve the earlier retained observation.',
    'evidenceId'=>$first['receipt']['observationId']);
$prior=gen54_ok(syndamorph_production_tool_request('boss',$retrieve,$artifacts));
gen54_assert(!$prior['receipt']['currentForQuery']&&$prior['evidence']===$first['evidence']&&
    count(syndamorph_evidence_tool_receipts($artifacts))===4&&
    syndamorph_evidence_tool_receipts(array('reference'=>$reference.' ','viewports'=>$widths))===array(),
    'Fresh evidence replaced a prior observation or survived an incompatible artifact.');
$project=syndamorph_evidence_compact_context(array('diagnosticEvidence'=>syndamorph_evidence_tool_context($artifacts)),1300);
gen54_assert($project['diagnosticEvidence']['coverage']['truncated']&&
    count($project['diagnosticEvidence']['observations'])===4&&count(syndamorph_evidence_tool_receipts($artifacts))===4,
    'Prompt compaction removed authoritative evidence or hid omissions.');

$savedJob=gen54_ok(syndamorph_history_create('GEN','Offline evidence persistence fixture',array()));
$persist=static fn($type,$data)=>syndamorph_history_append($savedJob['id'],$type,$data);
$checkpointCache=$GLOBALS['syndamorph_production_tool_cache'];
$GLOBALS['syndamorph_production_tool_cache']=array();
syndamorph_production_tool_seed($reference,$widths,$samples);
$stored=gen54_ok(syndamorph_production_tool_request('boss',$request(1440,array('dom','geometry')),$artifacts,$persist));
gen54_ok(syndamorph_production_tool_request('boss',$source,$artifacts,$persist));
$GLOBALS['syndamorph_production_tool_cache']=array();
syndamorph_history_restore_tool_evidence($savedJob['id']);
$cold=gen54_ok(syndamorph_production_tool_request('designer',$request(1440,array('dom','geometry')),$artifacts));
gen54_assert(count(syndamorph_evidence_tool_receipts($artifacts))===2&&
    $cold['receipt']['evidenceSource']==='retained'&&$cold['evidence']===$stored['evidence']&&
    gen54_ok(syndamorph_production_tool_request('designer',$retrieve,$artifacts))['evidence']===$stored['evidence'],
    'A new request cannot retrieve the exact earlier measured and source receipts from History.');
$GLOBALS['syndamorph_production_tool_cache']=$checkpointCache;
$expectedCount=$GLOBALS['syndamorph_production_tool_count'];
$bad=$fixture['malformed'];
$events=array();
$emit=static function($type,$data)use(&$events){$events[]=array('type'=>$type,'data'=>$data);};
foreach(array('designer','developer','final_approval','design_correction','dispute_resolution','meeting_boss',
    'validation','revision_validation','repair','delivery_decision') as $task){
    $role=match($task){'designer','design_correction'=>'designer','developer','repair'=>'developer',
        'validation','revision_validation'=>'validator',default=>'boss'};
    $retry=0;
    $correction=gen54_ok(syndamorph_production_tool_step($role,$task,$bad,$artifacts,$binding,$retry,$emit))['correction'];
    gen54_assert($retry===1&&$correction['rejectedRequest']===$bad&&$correction['field']==='query.mode'&&
        $correction['binding']===$binding&&isset($correction['schema']['playwright.inspect']['arguments']['mode'])&&
        count(syndamorph_evidence_tool_receipts($artifacts))===4&&$GLOBALS['syndamorph_production_tool_count']===$expectedCount,
        'A malformed request executed a tool, erased receipts or lost correction details.');
    $fixed=gen54_ok(syndamorph_production_tool_step($role,$task,$request(375,array('keyboard')),
        $artifacts,$binding,$retry,$emit));
    gen54_assert($fixed['result']['receipt']['cache']==='hit','The corrected request missed compatible authoritative evidence.');
}
foreach(array(
    array(array_replace($bad,array('mode'=>'invalid')),'sm_tool_input','mode'),
    array(array_replace($bad,array('query'=>array('channels'=>array('unknown')))),'sm_tool_input','query.channels'),
    array(array_replace($bad,array('query'=>array('styles'=>array('unsupported')))),'sm_tool_input','query.styles'),
    array(array_replace($bad,array('target'=>'native')),'sm_tool_denied',null),
    array(array_replace($bad,array('name'=>'compiler.patch')),'sm_tool_denied',null),
    array(array_replace($request(1440,array('dom')),array('artifactSha256'=>str_repeat('a',64))),'sm_tool_stale_evidence',null),
    array(array_replace($request(1440,array('dom')),array('artifactVersion'=>2)),'sm_tool_stale_evidence',null),
) as [$invalid,$code,$field]){
    $error=syndamorph_production_tool_request('boss',$invalid,$artifacts);
    gen54_assert(is_wp_error($error)&&$error->get_error_code()===$code&&
        ($field===null||($error->get_error_data()['field']??null)===$field),'Invalid request passed its appropriate guard.');
}
$retry=syndamorph_production_setting('schema_retries');
$exhausted=syndamorph_production_tool_step('boss','meeting_boss',$bad,$artifacts,$binding,$retry,$emit);
gen54_assert(is_wp_error($exhausted)&&$exhausted->get_error_code()==='sm_tool_schema_exhausted'&&
    end($events)['type']==='tool_request_interrupted','Exhausted schema corrections fabricated a meeting result.');
$controlJob=gen54_ok(syndamorph_history_create('GEN','Offline control fixture',array()));
$GLOBALS['syndamorph_active_job_id']=$controlJob['id'];
update_option('syndamorph_job_control_'.$controlJob['id'],'abort');
$retry=0;$cancelled=syndamorph_production_tool_step('boss','meeting_boss',$bad,$artifacts,$binding,$retry,$emit);
unset($GLOBALS['syndamorph_active_job_id']);
gen54_assert(is_wp_error($cancelled)&&$cancelled->get_error_code()==='sm_team_abort'&&$retry===0,
    'Cancellation was handled as a tool schema error.');
$failure=static fn($pre,$args,$url)=>str_ends_with($url,'/inspect')
    ?new WP_Error('http_request_failed','Fixture cannot reach Chromium.'):$pre;
add_filter('pre_http_request',$failure,10,3);
$infra=syndamorph_production_tool_step('boss','meeting_boss',$request(768,array('dom'),'fresh'),
    $artifacts,$binding,$retry,$emit);
remove_filter('pre_http_request',$failure,10);
gen54_assert(is_wp_error($infra)&&str_starts_with($infra->get_error_code(),'sm_inspect_')&&
    !empty($infra->get_error_data()['referenceCheckpoint'])&&$retry===0,
    'Renderer interruption did not preserve the existing resumable reference or used schema correction.');
$GLOBALS['syndamorph_production_tool_count']=syndamorph_production_setting('job_tool_calls');
$budget=syndamorph_production_tool_step('boss','repair',$request(768,array('dom'),'fresh'),$artifacts,$binding,$retry,$emit);
gen54_assert(is_wp_error($budget)&&$budget->get_error_code()==='sm_tool_budget'&&$retry===0,
    'Exhausted tool budget was handled as a schema error.');

$model='claude-tool-fixture';$key='fixture-tool-only';
$settings=array('provider'=>'anthropic','model'=>$model,'inputPrice'=>0.1,'outputPrice'=>0.5,'maxJobUsd'=>0.20);
add_filter('pre_option_syndamorph_ai_key_anthropic',static fn()=>syndamorph_ai_encrypt($key));
add_filter('pre_option_syndamorph_ai_model_settings',static fn()=>$settings);
add_filter('pre_transient_syndamorph_ai_models_anthropic',static fn()=>array('models'=>array(array('id'=>$model,'display_name'=>$model))));
$events=array();$review=0;$meetingId=null;$corrections=0;$finalEvidence=null;
add_filter('pre_http_request',static function($pre,$args,$url)use($model,$key,$fixture,$sha,$reference,$workOrder,$original,$local,$request,$source,
    &$review,&$meetingId,&$corrections,&$finalEvidence){
    if(!str_starts_with($url,'https://api.anthropic.com/'))return $pre;
    gen54_assert(($args['headers']['x-api-key']??null)===$key,'Unexpected provider credential in offline replay.');
    if(str_contains($url,'/models?'))$result=array('data'=>array(array('id'=>$model,'display_name'=>$model)),'has_more'=>false);
    else {
        $body=json_decode($args['body'],true,64,JSON_THROW_ON_ERROR);
        preg_match('/Task: ([a-z_]+)\\./',$body['system'][1]['text'],$match);
        $task=$match[1];$ctx=json_decode($body['messages'][0]['content'][0]['text'],true,64,JSON_THROW_ON_ERROR);
        $send=static fn($recipient,$summary)=>array('action'=>$recipient===null?'resolve':'send','recipient'=>$recipient,
            'summary'=>$summary,'referenceSha256'=>$sha);
        $tool=static fn($query)=>array('action'=>'tool_request','toolRequest'=>$query);
        if($task==='boss'){
            $field=$ctx['correction']['field'];
            if($corrections===0){
                gen54_assert($ctx['workOrder']===$workOrder&&
                    $ctx['correction']['workOrderSha256']===hash('sha256',$fixture['planning'])&&
                    $field['field']==='requirement check'&&$field['requirementId']==='hero-cta'&&
                    $original['id']==='hero-cta'&&isset($ctx['verificationContract']['link']),
                    'Boss did not receive the archived hero-cta check diagnostic.');
                $reply=array('workOrderSha256'=>$ctx['correction']['workOrderSha256'],'requirementId'=>'hero-cta','check'=>$local);
            }else{
                $revised=$workOrder;
                foreach($revised['requirements'] as &$requirement){
                    if($requirement['id']==='hero-cta')$requirement['check']=$local;
                }
                unset($requirement);
                gen54_assert($corrections===1&&$ctx['workOrder']===$revised&&
                    $ctx['correction']['workOrderSha256']===hash('sha256',wp_json_encode($revised))&&
                    $field['field']==='nativeGuard'&&$field['requirementId']==='hero-font',
                    'Boss did not receive the hero-font nativeGuard diagnostic for the link-corrected work order.');
                $allowed=array(null);
                if(in_array('manrope',array_column($ctx['nativeFontChoices'],'slug'),true))$allowed[]='manrope';
                $reply=array('workOrderSha256'=>$ctx['correction']['workOrderSha256'],'requirementId'=>'hero-font',
                    'nativeGuard'=>array('blockTypes'=>array('group','heading','paragraph','button'),
                        'field'=>'style.fontFamily','allowed'=>$allowed));
            }
            $corrections++;
        }elseif($task==='final_approval'){
            gen54_assert($corrections===2&&$ctx['referenceSha256']===$sha&&
                array_column($ctx['applicationChecks'],'status','id')[$original['id']]==='verified',
                'The new accountable work order still rejects the retained local fragment.');
            if(!isset($ctx['rebaseResolution'])){
                $reply=$fixture['reviews'][$review++];
            }else{
                gen54_assert($ctx['rebaseResolution']['meetingId']===$meetingId&&$ctx['rebaseResolution']['rebase']['synchronized'],
                    'Owner reassessment did not preserve the original synchronized meeting.');
                $observations=$ctx['diagnosticEvidence']['observations'];
                $seenWidths=array_unique(array_merge(...array_column($observations,'viewports')));
                gen54_assert(!array_diff(array(1440,768,375),$seenWidths)&&
                    in_array('artifact.source',array_column($observations,'tool'),true)&&
                    count(array_filter($observations,static fn($entry)=>in_array('keyboard',$entry['query']['channels']??array(),true)))>0,
                    'Final review dropped a viewport, source receipt or keyboard evidence.');
                $finalEvidence=$ctx['challengeBinding']['evidenceSha256'];
                $reply=array('decision'=>'approved','issues'=>array(),'requirementChecks'=>array(),
                    'summary'=>'Controlled owner accepts the exact reference after reconciling its observed local fragment.');
            }
        }elseif($task==='design_correction'&&isset($ctx['failedChecks'])){
            // This fixture tests meeting/tool recovery, not pre-review reference edits.
            gen54_assert($ctx['failedChecks']&&$ctx['reference']===$reference&&
                $ctx['referenceSha256']===$sha&&!isset($ctx['challengeBinding']),
                'The pre-review check did not retain the exact reference.');
            $reply=array('blocked'=>true,'reason'=>'Retain the archived reference for the tool recovery replay.');
        }elseif($task==='meeting_designer'){
            $meetingId=$ctx['meeting']['id'];
            $reply=$fixture['meetingDesigner'];
        }elseif($task==='meeting_boss'){
            gen54_assert($ctx['meeting']['id']===$meetingId&&($ctx['discussion'][0]['sender']??null)==='designer',
                'Meeting restarted or lost the original Designer contribution.');
            if(count($ctx['discussion'])>=3)$reply=$send(null,'Preserve the verified reference and seek a fresh owner decision.');
            elseif(isset($ctx['toolRequestCorrection'])){
                $feedback=$ctx['toolRequestCorrection'];
                gen54_assert($feedback['field']==='query.mode'&&$feedback['rejectedRequest']===$fixture['malformed']&&
                    $feedback['binding']['referenceSha256']===$sha&&$ctx['remainingConversationTurns']===syndamorph_production_setting('conversation_turns')-1,
                    'The same participant did not receive precise correction in the interrupted turn.');
                $corrected=$fixture['malformed'];
                unset($corrected['query']['mode']);
                $reply=$tool($corrected);
            }elseif(($ctx['toolEvidence']['receipt']['tool']??null)==='playwright.inspect')$reply=$tool($source);
            elseif(($ctx['toolEvidence']['receipt']['tool']??null)==='artifact.source')
                $reply=$send('developer','The corrected request confirms the exact local fragment and source declaration.');
            else $reply=$tool($fixture['malformed']);
        }elseif($task==='meeting_developer'){
            gen54_assert($ctx['meeting']['id']===$meetingId&&count($ctx['discussion'])===2,
                'Developer did not receive the retained two participant contributions.');
            $reply=isset($ctx['toolEvidence'])?$send('boss','The additional 768px keyboard evidence supports the existing reference.'):
                $tool($request(768,array('keyboard')));
        }elseif($task==='developer'){
            gen54_assert($ctx['reference']===$reference&&$ctx['challengeBinding']['evidenceSha256']===$finalEvidence&&
                $ctx['design']['bossApproval']['decision']==='approved',
                'Developer handoff was stale or silently changed the reference/decision.');
            throw new Gen54ReachedDeveloper();
        }else throw new RuntimeException('Unexpected model task '.$task);
        $result=array('model'=>$model,'stop_reason'=>'end_turn','content'=>array(array('type'=>'text','text'=>wp_json_encode($reply))),
            'usage'=>array('input_tokens'=>100,'output_tokens'=>250));
    }
    return array('headers'=>array(),'response'=>array('code'=>200),'body'=>wp_json_encode($result));
},10,3);
try {
    $result=syndamorph_collab_run($fixture['brief'],false,$emit,false,null,null,null,
        array('planningText'=>$fixture['planning'],'referenceHtml'=>$reference));
    throw new RuntimeException('Replay did not reach Developer: '.(is_wp_error($result)?
        $result->get_error_code().' '.$result->get_error_message():($result['quality']['terminationReason']??$result['status'])));
} catch(Gen54ReachedDeveloper $done){
    $all=array_column($events,'type');
    gen54_assert(count(array_filter($all,static fn($event)=>$event==='meeting_open'))===1&&
        count(array_filter($all,static fn($event)=>$event==='meeting_close'))===1&&
        in_array('specification_check_corrected',$all,true)&&!in_array('design_surgery',$all,true),
        'The replay restarted the meeting, lost the authorized correction, or edited the valid source.');
}
echo "PASS: exact GEN-054 reference, owner-authorized semantic correction, original meeting recovery, bounded tools and cumulative evidence. Paid calls 0.\n";
