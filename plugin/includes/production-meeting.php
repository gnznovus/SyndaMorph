<?php
/** On-demand advisory collaboration. Only the requesting stage may submit its artifact. */
if(!defined('ABSPATH'))exit;
require_once __DIR__.'/production-dispatcher.php';
require_once __DIR__.'/production-settings.php';
require_once __DIR__.'/production-evidence.php';
function syndamorph_production_meeting_contract(): string {
    return ' If a material red flag or unresolved technical/design conflict prevents confident progress, you may call an urgent meeting instead of submitting the stage response: {"action":"urgent_meeting","participants":["designer","developer"],"reason":"specific blocker and evidence","question":"what the team needs to resolve"}. Invite only relevant other roles (boss, designer, developer, validator); do not invite yourself. Known unsupported implementation choices and known accessibility defects are not ordinary deferred QA checks. Discuss viable alternatives before committing. Meetings provide advice only; original approval, compiler and QA gates remain mandatory. Do not call a meeting for routine work you can solve yourself.';
}
function syndamorph_production_meeting_run(array $request,string $owner,string $stage,array $context,callable $call,?callable $emit,float $reserve=0.0,array $artifacts=array()) {
    $roles=array('boss','designer','developer','validator');
    $participants=$request['participants']??null;
    if(!in_array($owner,$roles,true)||!is_array($participants)||!array_is_list($participants)||!$participants||
        count($participants)!==count(array_unique(array_filter($participants,'is_string')))||
        array_diff($participants,array_diff($roles,array($owner)))||
        !is_string($request['reason']??null)||trim($request['reason'])===''||
        !is_string($request['question']??null)||trim($request['question'])==='')
        return new WP_Error('sm_meeting_contract','Meeting needs distinct registered specialists, a concrete reason and a question.');
    $rebase=$context['authoritativeRebase']??null;
    if($rebase!==null){
        if(!is_array($rebase)||!preg_match('/^[a-f0-9]{64}$/D',$rebase['referenceSha256']??'')||
            !preg_match('/^[a-f0-9]{64}$/D',$rebase['specificationSha256']??'')||
            !is_array($rebase['specificationReceipt']??null)||
            ($rebase['specificationReceipt']['specificationSha256']??null)!==$rebase['specificationSha256']||
            (isset($rebase['specification'])&&hash('sha256',wp_json_encode($rebase['specification']))!==$rebase['specificationSha256']))
            return new WP_Error('sm_rebase_contract','A rebase requires the pinned design and specification receipts.');
        if($owner!=='boss'||$participants!==array('designer','developer'))
            return new WP_Error('sm_rebase_contract','A design rebase must consult both other production specialists.');
    }
    $routes=array();
    foreach(array_merge(array($owner),$participants) as $role){
        $actions=array('send');
        if($role===$owner)$actions[]='resolve';
        if($role==='boss'&&$rebase===null)$actions[]='escalate';
        $routes[$role]=array('task'=>'meeting_'.$role,'actions'=>$actions);
    }
    $opening=array('role'=>$owner,'task'=>$stage,'participants'=>$participants,'reason'=>$request['reason'],'question'=>$request['question']);
    $ordinal=1+(int)($GLOBALS['syndamorph_production_meeting_count']??0);
    $GLOBALS['syndamorph_production_meeting_count']=$ordinal;
    $opening['id']=hash('sha256',wp_json_encode(array($GLOBALS['syndamorph_active_job_id']??null,$ordinal,$opening,$rebase)));
    $opening['pinned']=array_intersect_key($rebase??$context['challengeBinding']??array(),array_flip(
        array('referenceSha256','specificationSha256','artifactSha256','artifactVersion','evidenceSha256')));
    if($emit)$emit('meeting_open',$opening);
    // Reuse factual stage context rather than sending screenshots or raw artifacts to every participant.
    $base=array('meeting'=>$opening,'stageContext'=>$context);
    $heard=array();$interruptedTurn=null;
    unset($base['stageContext']['meetingResolution'],$base['stageContext']['_meetingCount']);
    $execute=static function($role,$route,$incoming,$history)use($base,$routes,$call,$reserve,$artifacts,$emit,$rebase,$opening,&$heard,&$interruptedTurn){
        $recipients=array_values(array_diff(array_keys($routes),array($role)));
        $example=array('action'=>'send','recipient'=>$recipients[0],'summary'=>'specific observation');
        if($rebase!==null)$example['referenceSha256']=$rebase['referenceSha256'];
        $instruction='Urgent specialist meeting. Discuss the precise issue and evidence; propose actionable alternatives. Do not generate or mutate artifacts or approve production. Return only JSON shaped like '.wp_json_encode($example).'. Allowed actions: '.implode(', ',$route['actions']).'. Invited roles: '.implode(', ',array_keys($routes)).'. Send to another invited role. Only the original requester can resolve, after obtaining relevant input. Escalation is available only when authorized by allowed actions; rebase meetings cannot escalate. Terminal actions require recipient:null. For resolve, summarize the selected solution and required checks. No nested meetings.';
        $instruction.=' You are '.$role.' for this turn, not the original requester or previous sender. Valid recipients for your send action: '.implode(', ',$recipients).'. Never send to yourself. If you are answering a question, send your answer to the incoming sender, not to yourself. If resolve is allowed and you have the required specialist input, resolve with {"action":"resolve","recipient":null,"summary":"selected solution and checks"} instead of repeating the question.';
        if($rebase!==null)$instruction.=' REBASE PROTOCOL: All participants must inspect the same pinned authoritative specification, artifact receipt, browser checks, and prior decisions. Compare against actual recorded prior versions, not guessed memories. A current receipt match proves synchronization now, not that an earlier version was stale. State any contradiction and proposed correction. All three agents must contribute before resolution. Echo authoritativeRebase.referenceSha256 exactly in referenceSha256 for every message. Re-evaluate a rejection against these facts; do not claim approval, change the work order, or invent evidence. Use referenceAuthoredTags for static tag counts, not the rendered snapshot. When all three have contributed, the owner should resolve with the remaining uncertainties stated instead of repeating solved or unsupported requests.';
        $ctx=$base+array('incoming'=>$incoming,'discussion'=>$history,
            'remainingConversationTurns'=>syndamorph_production_setting('conversation_turns')-count($history),
            'currentSpeaker'=>$role,'validRecipients'=>$recipients,'rolesAlreadyHeard'=>array_keys($heard));
        $interruptedTurn=array('pendingRole'=>$role,'pendingTask'=>$route['task'],'incoming'=>$incoming,
            'discussion'=>$history,'remainingConversationTurns'=>$ctx['remainingConversationTurns']);
        for($attempt=0;;$attempt++){
            $raw=$call($role,$instruction,$ctx,0,array(),$route['task'],$reserve,$artifacts);
            if(is_wp_error($raw))return $raw;
            $a=json_decode(syndamorph_native_json_text($raw),true);
            $valid=is_array($a)&&is_string($a['action']??null)&&in_array($a['action'],$route['actions'],true)&&
                array_key_exists('recipient',$a)&&is_string($a['summary']??null)&&trim($a['summary'])!==''&&
                !array_diff(array_keys($a),$rebase===null?array('action','recipient','summary'):array('action','recipient','summary','referenceSha256'))&&
                ($rebase===null||(($a['referenceSha256']??null)===$rebase['referenceSha256']&&
                    ($a['action']!=='resolve'||count(array_unique(array_merge(array_keys($heard),array($role))))===3)))&&
                ($a['action']==='send'?(is_string($a['recipient'])&&isset($routes[$a['recipient']])&&$a['recipient']!==$role):$a['recipient']===null);
            if($valid)break;
            if($attempt>=syndamorph_production_setting('schema_retries'))return new WP_Error('sm_meeting_contract','Meeting message correction exhausted.');
            $diagnostic=is_array($a)&&($a['action']??null)==='send'&&($a['recipient']??null)===$role
                ?'You addressed this message to yourself ('.$role.'). Send your answer to another invited role: '.implode(', ',$recipients).'.'
                :'Use an authorized action, the matching recipient form, and a nonempty summary.';
            $ctx['messageCorrection']=array('diagnostic'=>$diagnostic,'rejectedResponse'=>$raw);
        }
        $heard[$role]=true;
        if($emit)$emit('meeting_message',array('role'=>$role,'meetingId'=>$opening['id'])+$a);
        return $a;
    };
    $result=syndamorph_dispatch_conversation(array('recipient'=>$participants[0],'sender'=>$owner,'message'=>$request['question']),$routes,$execute,null,
        syndamorph_production_setting('conversation_turns'),syndamorph_production_setting('identical_messages'));
    if(is_wp_error($result)){
        if($emit)$emit('meeting_close',array('role'=>$owner,'meetingId'=>$opening['id'],'status'=>'interrupted',
            'summary'=>$result->get_error_message(),'code'=>$result->get_error_code(),
            'toolCorrection'=>$result->get_error_data()['toolCorrection']??null,
            'evidence'=>syndamorph_evidence_tool_context($artifacts)['observations'],
            'participants'=>$participants,'pinned'=>$opening['pinned'])+($interruptedTurn??array()));
        return $result;
    }
    $resolved=$result['state']==='terminal'&&$result['response']['action']==='resolve';
    $receipt=array('role'=>$owner,'meetingId'=>$opening['id'],'status'=>$resolved?'resolved':'needs_review','summary'=>$result['response']['summary']??$result['reason']??'Meeting did not resolve.','discussion'=>$result['history']);
    if($rebase!==null){
        $receipt['rebase']=array('referenceSha256'=>$rebase['referenceSha256'],
            'specificationSha256'=>$rebase['specificationSha256'],
            'participants'=>array_keys($heard),
            'synchronized'=>$resolved&&count($heard)===3);
        if($emit)$emit('rebase_resolution',array('status'=>$receipt['status'])+$receipt['rebase']);
    }
    if($emit)$emit('meeting_close',$receipt);
    if(!$resolved)return new WP_Error('sm_agent_review_pending','Urgent meeting requires review.',array('stage'=>$stage,'resolution'=>array('stage'=>$stage,'reason'=>$receipt['summary'],'meeting'=>$receipt)));
    return $receipt;
}
/** Use the existing three-specialist meeting, then obtain a fresh owner decision. */
function syndamorph_production_design_rebase(array $input,array &$binding,array &$diagnostics,array &$seen,
    callable $call,?callable $emit): array|WP_Error {
    $specificationReceipt=$input['specificationReceipt'];
    $referenceHash=$binding['artifactSha256'];
    $key=hash('sha256',$referenceHash.$specificationReceipt['specificationSha256'].$binding['evidenceSha256']);
    if(isset($seen[$key]))return new WP_Error('sm_design_rebase_repeated','The same design evidence has already been synchronized.');
    $seen[$key]=true;
    $reviewContext=$input['reviewContext'];
    $authority=array('referenceSha256'=>$referenceHash,'specificationSha256'=>$specificationReceipt['specificationSha256'],
        'specificationReceipt'=>$specificationReceipt,'specification'=>$input['specification'],
        'evidenceSha256'=>$binding['evidenceSha256'],'evidenceIds'=>$binding['evidenceIds'],
        'priorDecision'=>$input['approval'],'priorPlan'=>$input['plan'],'dispute'=>array_diff_key($input['resolution']??array(),array('verificationHistory'=>true,'additionalEvidence'=>true)),
        'applicationChecks'=>$reviewContext['applicationChecks']??array(),
        'referenceAuthoredTags'=>$reviewContext['referenceAuthoredTags']??null,
        'requirementChecks'=>$input['requirements'],'responsive'=>$reviewContext['continuousResponsive'],
        'browserFacts'=>$reviewContext['browserFacts'],'diagnostics'=>array_values($diagnostics));
    $request=array('action'=>'urgent_meeting','participants'=>array('designer','developer'),
        'reason'=>'The current design decision needs synchronization against the exact authorized specification and evidence.',
        'question'=>'Identify supported defects, evidence gaps, stale receipts and contradictions. Reconsider any unsupported edit request.');
    if($emit)$emit('rebase_open',array_intersect_key($authority,
        array('referenceSha256'=>true,'specificationSha256'=>true,'evidenceSha256'=>true))+array('stage'=>'design_approval'));
    $artifacts=$input['artifacts']+array('recordEvidence'=>static function(array $result)use($referenceHash,&$diagnostics,&$binding): void{
        if(($result['receipt']['artifactSha256']??null)!==$referenceHash)return;
        $diagnostics[syndamorph_evidence_tool_id($result)]=$result;
        $binding=syndamorph_evidence_attach_tool($binding,$result);
    },'evidenceBinding'=>static function()use(&$binding): array {return $binding;});
    $rebase=syndamorph_production_meeting_run($request,'boss','design_approval',
        array('authoritativeRebase'=>$authority),$call,$emit,0.0,$artifacts);
    if(is_wp_error($rebase))return $rebase;
    $authority['evidenceSha256']=$binding['evidenceSha256'];
    $authority['evidenceIds']=$binding['evidenceIds'];
    $authority['diagnostics']=array_values($diagnostics);
    $seen[hash('sha256',$referenceHash.$specificationReceipt['specificationSha256'].$binding['evidenceSha256'])]=true;
    $reviewContext['evidenceIds']=$binding['evidenceIds'];
    unset($reviewContext['reconciledDiagnostics'],$reviewContext['verificationEvidence']);
    $ledger=$input['ledger'];
    $ledger['binding']=$binding;
    $ledger['requirements']=array_map(static fn($row)=>array_diff_key($row,array('history'=>true)),
        $ledger['requirements']??array());
    $fresh=$call('boss','Reassess the prior design decision after synchronization. Use the unchanged work order and exact current reference. Return the complete final design review JSON with decision (approved, changes_requested, or design_review_required), issues, acceptedCapabilityDeviations, requirementChecks and summary. Preserve every requirement and its owner. Do not infer a stale version merely from prior disagreement.'.syndamorph_design_review_phase_guidance().syndamorph_evidence_agent_guidance(),
        array_replace($reviewContext,array('authoritativeRebase'=>array_diff_key($authority,array('browserFacts'=>true)),
            'rebaseResolution'=>$rebase,'challengeBinding'=>$binding,'requirementLedger'=>$ledger)),
        $input['outputCap'],$input['images'],'final_approval',0.0,$artifacts);
    if(is_wp_error($fresh))return $fresh;
    $decision=json_decode(syndamorph_native_json_text($fresh),true);
    if(!is_array($decision)||!in_array($decision['decision']??null,
        array('approved','changes_requested','design_review_required'),true)||
        !is_array($decision['issues']??null)||!is_array($decision['requirementChecks']??null))
        return new WP_Error('sm_rebase_decision_contract','Rebase requires a new complete decision by the original design owner.');
    if($emit)$emit('rebase_reassessment',array('referenceSha256'=>$referenceHash,
        'evidenceSha256'=>$binding['evidenceSha256'],'previousDecision'=>$input['approval']['decision'],
        'newDecision'=>$decision['decision'],'meetingStatus'=>$rebase['status']));
    return $decision;
}

function syndamorph_production_meeting_followup(string $reply,string $role,string $stage,string $instruction,array $context,int $cap,array $images,float $reserve,array $artifacts,callable $call,?callable $emit){
    $a=json_decode(syndamorph_native_json_text($reply),true);
    if(!is_array($a)||($a['action']??null)!=='urgent_meeting')return null;
    if(str_starts_with($stage,'meeting_'))return new WP_Error('sm_meeting_nested','Nested meetings are not authorized.');
    $count=(int)($context['_meetingCount']??0);
    if($count>=syndamorph_production_setting('meeting_requests'))return new WP_Error('sm_agent_review_pending','Meeting request allowance exhausted.',array('stage'=>$stage,'resolution'=>array('stage'=>$stage,'reason'=>'meeting_request_limit')));
    $receipt=syndamorph_production_meeting_run($a,$role,$stage,$context,$call,$emit,$reserve,$artifacts);
    if(is_wp_error($receipt))return $receipt;
    $context['_meetingCount']=$count+1;
    $context['meetingResolution']=$receipt;
    return $call($role,$instruction.' Resume the original assignment using the meeting resolution. Existing approval and validation gates still apply.',$context,$cap,$images,$stage,$reserve,$artifacts);
}
