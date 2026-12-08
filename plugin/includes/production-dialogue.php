<?php
require_once __DIR__.'/production-settings.php';
require_once __DIR__.'/production-native-acceptance.php';
/** Artifact-bound communication for existing Production Team stages. */
if (!defined('ABSPATH')) exit;

function syndamorph_dialogue_binding(string $hash,int $version,array $evidence,array $requirementIds): array {
    $ids=array_values(array_unique(array_filter($evidence,'is_string')));
    sort($ids);
    return array('artifactSha256'=>$hash,'artifactVersion'=>$version,
        'evidenceIds'=>$ids,'requirementIds'=>array_values($requirementIds));
}

function syndamorph_dialogue_message(string $type,string $sender,string $receiver,string $stage,array $binding,
    array $payload,?callable $emit=null): array {
    $message=array('type'=>$type,'sender'=>$sender,'receiver'=>$receiver,
        'jobId'=>(int)($GLOBALS['syndamorph_active_job_id']??0),'stage'=>$stage,'binding'=>$binding,'payload'=>$payload);
    $message['id']=hash('sha256',wp_json_encode($message));
    if($emit)$emit('agent_message',$message);
    return $message;
}

/** The transport verifies citations. Boss interprets their meaning. */
function syndamorph_dialogue_challenge(array $answer,array $binding) {
    $legacy=($answer['action']??null)==='no_change';
    $reason=$answer['reason']??null;
    $evidence=$legacy?array_slice($binding['evidenceIds'],0,syndamorph_production_setting('dispute_evidence_ids')):($answer['evidenceIds']??null);
    $requirements=$legacy?array():($answer['requirementIds']??array());
    if(!is_string($reason)||trim($reason)===''||strlen($reason)>syndamorph_production_setting('dialogue_reason_bytes')||
        !$evidence||!is_array($evidence)||!array_is_list($evidence)||count($evidence)>syndamorph_production_setting('dispute_evidence_ids')||
        !is_array($requirements)||!array_is_list($requirements)||count($requirements)>syndamorph_production_setting('dispute_requirement_ids')||
        (!$legacy && (($answer['artifactSha256']??null)!==$binding['artifactSha256']||
            ($answer['artifactVersion']??null)!==$binding['artifactVersion']||
            ($answer['evidenceSha256']??null)!==$binding['evidenceSha256'])))
        return new WP_Error('sm_challenge_binding','Challenge lacks the active artifact, evidence version or a valid reason.');
    foreach(array_merge($evidence,$requirements) as $id)
        if(!is_string($id))return new WP_Error('sm_challenge_binding','Challenge citations must be IDs from the active handoff.');
    if(array_diff($evidence,$binding['evidenceIds'])||array_diff($requirements,$binding['requirementIds']))
        return new WP_Error('sm_challenge_binding','Challenge cited evidence or requirements outside the active handoff.');
    return array('reason'=>$reason,'evidenceIds'=>array_values(array_unique($evidence)),
        'requirementIds'=>array_values(array_unique($requirements)),'transportBoundLegacy'=>$legacy);
}

/** A syntactically bad Boss reply must never become an approval or end a job without correction. */
function syndamorph_dialogue_parse_resolution(string $raw,string $challengeId): array|WP_Error {
    $result=json_decode(syndamorph_native_json_text($raw),true);
    if(!is_array($result)||array_is_list($result))
        return new WP_Error('sm_dispute_contract','Dispute response must be a JSON object.');
    if(($result['challengeId']??null)!==$challengeId)
        return new WP_Error('sm_dispute_contract','Dispute response challengeId must exactly match the active challenge.');
    if(!in_array($result['decision']??null,array('upheld','revised','verification_required','escalated'),true))
        return new WP_Error('sm_dispute_contract','Decision must be upheld, revised, verification_required, or escalated.');
    if(!is_string($result['reason']??null)||trim($result['reason'])==='')
        return new WP_Error('sm_dispute_contract','Dispute reason must be nonempty text.');
    $cap=syndamorph_production_setting('dialogue_reason_bytes');
    if(strlen($result['reason'])>$cap)
        return new WP_Error('sm_dispute_contract','Dispute reason exceeds configured '.(string)$cap.' UTF-8 bytes; shorten it without changing the decision or evidence.');
    return $result;
}

function syndamorph_dialogue_challenge_contract(): string {
    return ' If evidence contradicts the prior decision and prevents you from doing your task, you may return a challenge JSON object with action "challenge", artifactSha256, artifactVersion, evidenceSha256, evidenceIds, requirementIds and reason. Copy all three identity fields from the live challengeBinding, not the previous artifact or a sample. Cite only IDs from challengeBinding. If you can already report the measured issue in your assigned verdict, complete the verdict instead of challenging. Do not submit edits with a challenge.';
}

/** One review per unchanged evidence/prior decision. A new artifact or evidence can reopen the discussion. */
function syndamorph_dialogue_resolve(array $answer,array $binding,string $sender,string $stage,array $prior,
    array $evidence,array $artifacts,callable $call,?callable $emit,array &$seen) {
    $challenge=syndamorph_dialogue_challenge($answer,$binding);
    if(is_wp_error($challenge))return $challenge;
    // Within a stage, only a different artifact or new evidence permits another challenge.
    $key=hash('sha256',wp_json_encode(array($sender,$stage,$binding['artifactSha256'],$binding['evidenceSha256'])));
    $message=syndamorph_dialogue_message('challenge',$sender,'boss',$stage,$binding,
        $challenge+array('priorDecision'=>$prior),$emit);
    if(isset($seen[$key])) {
        return array('decision'=>'escalated','reason'=>'repeated_unchanged_challenge','challengeId'=>$message['id']);
    }
    $seen[$key]=true;
    $instruction='Revalidate the specialist challenge against the exact bound evidence and previous decision. Return only JSON with challengeId, decision (upheld, revised, verification_required, or escalated), and reason. For a revised design decision optionally supply review with decision (approved or changes_requested), issues, and requirementChecks. For verification_required include an authorized read-only toolRequest. For other disputes give concrete instructions for the original recipient in reason. Never fabricate evidence or modify the artifact. For exact authored text use artifact.source; for keyboard outcomes request channels: [keyboard]. For an attribute dispute use targeted playwright.inspect with query.selector, query.attributes and query.resolveAccessibleName; use fresh mode if evidence is stale. If the evidence remains inconclusive, you may call an urgent meeting with the relevant specialist instead of repeating the same request or escalating. Meetings are advisory; issue the original stage decision afterward.';
    $modelEvidence=$evidence;
    if(isset($modelEvidence['requirementLedger']['requirements']))
        $modelEvidence['requirementLedger']['requirements']=array_map(
            static fn($row)=>array_diff_key($row,array('history'=>true)),
            $modelEvidence['requirementLedger']['requirements']);
    $context=array('challenge'=>$message,'evidence'=>$modelEvidence,'priorDecision'=>$prior);
    $toolCorrections=0;
    for($step=0;$step<syndamorph_production_setting('dispute_steps');$step++){
        $context['availableTools']=syndamorph_production_tool_catalog('boss',$artifacts);
        $context['verificationRemaining']=syndamorph_production_setting('dispute_steps')-$step-1;
        $result=null;
        for($retry=0;$retry<=syndamorph_production_setting('schema_retries');$retry++){
            $answer=$call('boss',$instruction.syndamorph_evidence_agent_guidance().' If verificationRemaining is zero, decide using existing evidence or call an urgent meeting; do not request another inspection in this dispute. The reason may contain up to '.syndamorph_production_setting('dialogue_reason_bytes').' UTF-8 bytes.',$context,0,array(),'dispute_resolution',0.0,$artifacts);
            if(is_wp_error($answer))return $answer;
            $parsed=syndamorph_dialogue_parse_resolution($answer,$message['id']);
            if(!is_wp_error($parsed)){$result=$parsed;break;}
            if($retry>=syndamorph_production_setting('schema_retries'))return $parsed;
            if($emit)$emit('message_correction',array('role'=>'boss','task'=>'dispute_resolution',
                'attempt'=>$retry+1,'message'=>$parsed->get_error_message()));
            $context['messageCorrection']=array('diagnostic'=>$parsed->get_error_message());
        }
        syndamorph_dialogue_message('dispute_resolution','boss',$sender,$stage,
            $context['verificationBinding']??$binding,$result,$emit);
        if($result['decision']!=='verification_required')return $result+
            array_intersect_key($context,array_flip(array('additionalEvidence','verificationBinding','verificationHistory')));
        if($step+1>=syndamorph_production_setting('dispute_steps'))break;
        syndamorph_dialogue_message('verification_request','boss','orchestrator',$stage,$binding,
            array('challengeId'=>$message['id'],'toolRequest'=>$result['toolRequest']??null),$emit);
        $attempt=syndamorph_production_tool_step('boss','dispute_resolution',$result['toolRequest']??null,$artifacts,
            $context['verificationBinding']??$binding,$toolCorrections,$emit);
        if(is_array($attempt)&&isset($attempt['correction'])){
            $context['toolRequestCorrection']=$attempt['correction'];
            $step--;
            continue;
        }
        unset($context['toolRequestCorrection']);
        $verified=is_wp_error($attempt)?$attempt:$attempt['result'];
        if(is_wp_error($verified)){
            if(!str_starts_with($verified->get_error_code(),'sm_inspect_'))return $verified;
            $diagnostic=syndamorph_inspection_diagnostic($verified);
            $saved=isset($verified->get_error_data()['referenceCheckpoint'])?$verified:
                syndamorph_inspection_checkpoint($verified,$artifacts[$result['toolRequest']['target']],$artifacts['viewports']);
            $receipt=array('challengeId'=>$message['id'],'status'=>'verification_interrupted','inspection'=>$diagnostic)+
                array_intersect_key((array)$saved->get_error_data(),array('referenceCheckpoint'=>true));
            syndamorph_dialogue_message('submission','orchestrator','boss',$stage,$binding,$receipt,$emit);
            return array('decision'=>'interrupted','reason'=>'verification_interrupted','stage'=>$stage)+$receipt;
        }
        $id=syndamorph_evidence_tool_id($verified);
        if(isset($context['verificationHistory'][$id]))return array('decision'=>'escalated',
            'reason'=>'repeated_unchanged_verification','challengeId'=>$message['id'])+
            array_intersect_key($context,array_flip(array('additionalEvidence','verificationBinding','verificationHistory')));
        $context['additionalEvidence']=$verified;
        $context['verificationHistory'][$id]=$verified;
        $context['verificationBinding']=syndamorph_evidence_attach_tool($context['verificationBinding']??$binding,$verified);
        syndamorph_dialogue_message('submission','orchestrator','boss',$stage,$context['verificationBinding'],
            array('challengeId'=>$message['id'],'result'=>$verified,'evidenceId'=>$id),$emit);
    }
    syndamorph_dialogue_message('escalation','orchestrator','boss',$stage,$binding,
        array('challengeId'=>$message['id'],'reason'=>'verification_repeated'),$emit);
    return array('decision'=>'escalated','reason'=>'verification_repeated','challengeId'=>$message['id'])+
        array_intersect_key($context,array_flip(array('additionalEvidence','verificationBinding','verificationHistory')));
}

function syndamorph_dialogue_interruption(array $resolution): ?WP_Error {
    if(($resolution['reason']??null)!=='verification_interrupted'||empty($resolution['inspection']['code']))return null;
    return new WP_Error($resolution['inspection']['code'],'Dispute verification could not complete. The exact artifact was retained.',
        ($resolution['inspection']??array())+array_intersect_key($resolution,
            array('referenceCheckpoint'=>true,'stage'=>true,'challengeId'=>true)));
}

function syndamorph_dialogue_evidence(array $binding,array $evidence): array {
    $binding['evidenceSha256']=hash('sha256',wp_json_encode($evidence));
    return $binding;
}

function syndamorph_dialogue_ledger(array $specification,array $results,array $binding,array $previous=array()): array {
    $findings=array_column($results['checks']??array(),null,'id');
    $old=array_column($previous['requirements']??array(),null,'id');
    $rows=array();
    foreach($specification['requirements'] as $requirement) {
        $id=$requirement['id'];
        $row=($findings[$id]??array())+array('id'=>$id,'owner'=>'boss','status'=>'uncertain','evidence'=>array());
        $row['requirement']=$requirement;
        $row['dependencies']=$row['owner']==='implementation_qa'?
            array('compiled_native','implementation_qa'):array('reference_browser');
        $row['history']=$old[$id]['history']??array();
        $entries=$row['history'];
        $observation=array('stage'=>'design_approval','artifactSha256'=>$binding['artifactSha256'],
            'artifactVersion'=>$binding['artifactVersion'],'evidenceSha256'=>$binding['evidenceSha256'],
            'owner'=>$row['owner'],'status'=>$row['status'],'evidence'=>$row['evidence']);
        if(end($entries)!==$observation)$row['history'][]=$observation;
        $rows[]=$row;
    }
    return syndamorph_dialogue_ledger_summary(array('format'=>$specification['format'],'binding'=>$binding,'requirements'=>$rows));
}

function syndamorph_dialogue_ledger_summary(array $ledger): array {
    $ledger['unresolved']=array_column(array_filter($ledger['requirements'],
        static fn($row)=>!in_array($row['status'],array('verified','host_owned','not_applicable'),true)),'id');
    return $ledger;
}

function syndamorph_dialogue_native_ledger(array $ledger,array $specification,array $binding,
    array $samples,array $functional,array $host,array $acceptanceContext=array()): array {
    $acceptanceContext['approvedSections']=$specification['sections']??array();
    $nativeChecks=$functional['nativeChecks']??array();
    $functionalProof=array_fill_keys($functional['verifiedRequirements']??array(),true);
    foreach($specification['interactions']??array() as $interaction){
        $proof=$nativeChecks[$interaction['id']]??null;
        if($proof!==null)$nativeChecks[$interaction['requirementId']]=$proof;
    }
    $referenceSamples=$acceptanceContext['reference']??null;
    $observationSha=is_array($referenceSamples)&&$samples?
        syndamorph_correspondence_observation_sha($referenceSamples,$samples):null;
    foreach($ledger['requirements'] as &$row){
        $id=$row['id'];
        $check=$row['requirement']['check']??null;
        $measurement=$host['checks'][$id]??$nativeChecks[$id]??null;
        $evidenceId=isset($host['checks'][$id])?'native-host':'native-functional';
        $receipt=$measurement['binding']??null;
        if(is_array($receipt)){
            $identity=$receipt['artifact']??array();
            $artifact=$acceptanceContext['artifact']??array();
            $preview=$artifact['preview']??null;
            $source=$acceptanceContext['referenceHtml']??null;
            $plan=$acceptanceContext['plan']??null;
            if(($receipt['requirementId']??null)!==$id||($receipt['selector']??null)!==($check['selector']??null)||
                ($identity['contentSha256']??null)!==$binding['artifactSha256']||
                ($identity['artifactVersion']??null)!==$binding['artifactVersion']||
                (isset($acceptanceContext['rendererBuild'])&&($identity['rendererBuild']??null)!==$acceptanceContext['rendererBuild'])||
                ($observationSha!==null&&($identity['observationSha256']??null)!==$observationSha)||
                (is_string($preview)&&($identity['previewSha256']??null)!==hash('sha256',$preview))||
                (is_string($source)&&($identity['referenceSha256']??null)!==hash('sha256',$source))||
                (is_array($plan)&&($identity['planSha256']??null)!==SyndaMorph_Job_Memory::fingerprint($plan))){
                $measurement=array('status'=>'pending','reason'=>'stale_native_control_binding');
                $evidenceId='invalidated-native-receipt';
            }
        }
        if($measurement===null&&isset($functionalProof[$id]))
            $measurement=array('status'=>'verified','viewports'=>array_column($functional['viewports'],'width'));
        // Explicit application-authored checks take precedence over inferred
        // standard acceptance receipts; never overwrite their browser verdict.
        if($measurement===null&&$samples&&$check!==null&&!in_array($check['kind'],array('host-heading','host-contrast'),true)){
            $measurement=syndamorph_design_run_check($check,$samples);
            $evidenceId='native-browser';
        }
        if($measurement===null&&is_string($acceptanceContext['referenceHtml']??null)){
            $measurement=syndamorph_reference_token_receipt($row['requirement'],$acceptanceContext['referenceHtml'],
                $ledger['binding']??array());
            if($measurement!==null)$evidenceId='approved-reference-tokens';
        }
        if($measurement===null&&$acceptanceContext){
            $measurement=syndamorph_native_component_receipt($row['requirement'],$acceptanceContext);
            if($measurement===null&&$samples)
                $measurement=syndamorph_native_acceptance_receipt($row['requirement'],$samples,$acceptanceContext);
            if($measurement!==null)$evidenceId='native-acceptance';
        }
        $last=$row['history'][array_key_last($row['history'])]??array();
        if($measurement===null&&($last['stage']??null)==='implementation_qa'&&
            (($last['artifactSha256']??null)!==$binding['artifactSha256']||
             ($last['artifactVersion']??null)!==$binding['artifactVersion'])){
            $measurement=array('status'=>'pending','reason'=>'artifact_changed_recollection_required');
            $evidenceId='invalidated-native-receipt';
        }
        if($measurement===null)continue;
        $status=$measurement['status']??'uncertain';
        $row['status']=in_array($status,array('verified','failed','pending','uncertain','host_owned','not_applicable',
            'infrastructure_blocked'),true)?$status:'uncertain';
        $row['owner']=$row['status']==='host_owned'?'host':'implementation_qa';
        $row['dependencies']=$measurement['dependencies']??array('compiled_native',$evidenceId);
        if(isset($measurement['reason'])&&!in_array($row['status'],array('verified','not_applicable'),true))
            $row['reason']=$measurement['reason'];
        elseif(in_array($row['status'],array('verified','not_applicable'),true))unset($row['reason']);
        $row['evidence']=array('id'=>$evidenceId,'measurement'=>$measurement);
        $observation=array('stage'=>'implementation_qa','artifactSha256'=>$binding['artifactSha256'],
            'artifactVersion'=>$binding['artifactVersion'],'evidenceSha256'=>$binding['evidenceSha256'],
            'owner'=>$row['owner'],'status'=>$row['status'],'evidence'=>$row['evidence']);
        if($last!==$observation)$row['history'][]=$observation;
    }
    unset($row);
    $ledger['deliveryArtifactSha256']=$binding['artifactSha256'];
    $ledger['deliveryBinding']=$binding;
    return syndamorph_dialogue_ledger_summary($ledger);
}
