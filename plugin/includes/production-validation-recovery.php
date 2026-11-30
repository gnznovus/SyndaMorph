<?php
/** Bound recovery for the first native Validator handoff. */
if (!defined('ABSPATH')) exit;

function syndamorph_validation_recoverable(?array $failure): bool {
    return ($failure['task']??null)==='validation'&&($failure['role']??null)==='validator'&&
        ($failure['code']??null)==='sm_generation_transport'&&
        (is_array($failure['transport']??null)||
            ($failure['message']??null)==='Shared streaming failed or did not finish.');
}

function syndamorph_validation_archive(array $events) {
    $approved=$implementation=$submission=$candidate=$checkpoint=$failure=null;
    foreach($events as $row){
        $data=is_string($row['payload']??null)?json_decode($row['payload'],true):null;
        if(!is_array($data))continue;
        switch($row['event_type']){
            case 'handoff':
                if(($data['type']??null)==='approved_design')$approved=$data;
                elseif(($data['type']??null)==='implementation_candidate')$implementation=$data;
                break;
            case 'design_candidate': $candidate=$data;break;
            case 'agent_message':
                if(($data['type']??null)==='submission'&&($data['stage']??null)==='implementation_qa'&&
                    ($data['sender']??null)==='developer'&&($data['receiver']??null)==='validator')$submission=$data;
                break;
            case 'validation_checkpoint': $checkpoint=$data;break;
            case 'job_error': $failure=$data;break;
        }
    }
    $binding=$submission['binding']??array();
    $ledger=$approved['requirementLedger']??null;
    $reference=$candidate['referenceHtml']??null;
    $referenceSha=$candidate['referenceSha256']??null;
    $sha=static fn($value)=>is_string($value)&&preg_match('/^[a-f0-9]{64}$/D',$value);
    if(!syndamorph_validation_recoverable($failure)||
        ($approved['agentPayload']['decision']??null)!=='approved'||($approved['agentPayload']['issues']??null)!==array()||
        !is_string($reference)||!$sha($referenceSha)||hash('sha256',$reference)!==$referenceSha||
        ($approved['referenceSha256']??null)!==$referenceSha||
        ($submission['payload']['referenceBinding']??null)!==($approved['binding']??null)||
        !is_array($ledger)||($ledger['binding']??null)!==($approved['binding']??null)||
        ($submission['payload']['unresolved']??null)!==($ledger['unresolved']??null)||
        !$sha($implementation['sourcePlanSha256']??null)||!$sha($implementation['compiledPlanSha256']??null)||
        !$sha($binding['artifactSha256']??null)||!$sha($binding['evidenceSha256']??null)||($binding['artifactVersion']??null)!==1)
        return new WP_Error('sm_resume_validation_binding','The approved Designer and compiled Validator handoff could not be verified.',
            array('status'=>409));
    $identity=array('referenceSha256'=>$referenceSha,'sourcePlanSha256'=>$implementation['sourcePlanSha256'],
        'compiledPlanSha256'=>$implementation['compiledPlanSha256'],'artifactSha256'=>$binding['artifactSha256']);
    if($checkpoint!==null){
        $retained=$checkpoint['retained']??array();
        if(($checkpoint['identity']??null)!==$identity||
            ($checkpoint['retainedSha256']??null)!==hash('sha256',wp_json_encode($retained))||
            ($retained['binding']??null)!==$binding||
            ($retained['ledger']??null)!==$ledger||!is_array($retained['reference']??null)||
            !is_array($retained['native']??null)||!is_array($retained['comparison']??null)||
            !is_array($retained['design']??null)||
            ($retained['design']['referenceSha256']??null)!==$referenceSha||
            ($retained['design']['requirementLedger']??null)!==$ledger)
            return new WP_Error('sm_resume_validation_binding','The saved Validator evidence differs from the archived handoff.',array('status'=>409));
    }
    return array('identity'=>$identity,'binding'=>$binding,'ledger'=>$ledger,'retained'=>$retained??null,'failure'=>$failure);
}

function syndamorph_validation_checkpoint(int $id) {
    global $wpdb;
    list(,$events)=syndamorph_history_tables();
    $rows=$wpdb->get_results($wpdb->prepare("SELECT event_type,payload FROM $events WHERE job_id=%d
        AND event_type IN ('handoff','design_candidate','agent_message','validation_checkpoint','job_error') ORDER BY id",$id),ARRAY_A);
    return syndamorph_validation_archive($rows??array());
}

/** A response lookup never authorizes a second provider call for an unresolved request. */
function syndamorph_validation_retry_plan(array $failure,array $receipt,bool $confirmed,bool $alreadyRetried) {
    $state=$receipt['state']??'unknown';
    $id=$failure['transport']['requestId']??null;
    if($state==='completed'){
        if(!is_array($receipt['result']??null))
            return new WP_Error('sm_validation_completed_unavailable','The backend recorded completion, but the response is unavailable. Review its usage before taking further action.',array('status'=>409));
        $result=syndamorph_shared_backend_result($receipt['result']);
        if(is_wp_error($result))return $result;
        return array('mode'=>'reconcile','requestId'=>$id,'result'=>$result);
    }
    if($state==='in_progress')
        return new WP_Error('sm_validation_in_progress','The shared request may still complete. Recheck the checkpoint later.',array('status'=>409));
    if($alreadyRetried)
        return new WP_Error('sm_validation_retry_limit','The single Validator retry for this checkpoint was already used.',array('status'=>409));
    $safe=$state==='not_dispatched'||($failure['transport']['state']??null)==='not_dispatched';
    if(!$safe&&!$confirmed)
        return new WP_Error('sm_validation_confirmation',
            'The original Validator request may have been billed. Confirm one new Validator attempt while keeping its original reservation.',array('status'=>409));
    return array('mode'=>'retry','previousRequestId'=>$id,'confirmedUnknown'=>!$safe);
}

function syndamorph_validation_recovery_account(array $account,?string $replaceId=null): array {
    $usage=array_fill_keys(array('inputTokens','outputTokens','cacheReadTokens','cacheWriteTokens'),0);
    $reserve=0.0;$metrics=array();
    foreach($account['metrics']??array() as $metric){
        if(!in_array($metric['status']??null,array('failed','interrupted'),true))continue;
        if($replaceId!==null&&($metric['requestId']??null)===$replaceId)continue;
        $metrics[]=$metric;
        foreach($usage as $key=>$_)$usage[$key]+=(int)($metric[$key]??0);
        if(!in_array($metric['metering']??'',array('provider_reported','not_dispatched'),true))
            $reserve+=max(0,(float)($metric['unmeteredReserveUsd']??0),
                (float)($metric['reservedCostUsd']??0)-(float)($metric['estimatedCostUsd']??0));
    }
    return array('completedCalls'=>0,'usage'=>$usage,'metrics'=>$metrics,'unmeteredReserveUsd'=>$reserve);
}
