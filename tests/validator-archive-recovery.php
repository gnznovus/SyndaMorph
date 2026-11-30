<?php
/** Replay the actual GEN-000005 compiled prefix against the offline WordPress audit harness. */
if(PHP_SAPI!=='cli')exit(1);

function validator_audit_resume(array $fixture,array $calls,array $recovery,float $budget,string $scenario): array {
    $tasks=array();$events=array();
    $intercept=static function($pre,array $args,string $url)use(&$tasks,$scenario){
        if($url!=='https://api.anthropic.com/v1/messages')return $pre;
        $request=json_decode($args['body'],true);
        preg_match('/Task: ([a-z_]+)\\./',$request['system'][1]['text']??'',$match);
        $task=$match[1]??'';
        $tasks[]=$task;
        $context=json_decode($request['messages'][0]['content'][0]['text'],true);
        if($task==='validation'){
            $binding=$context['challengeBinding']??array();
            if($scenario==='challenge'&&count($tasks)===1){
                $answer=array('action'=>'challenge','artifactSha256'=>$binding['artifactSha256'],
                    'artifactVersion'=>$binding['artifactVersion'],'evidenceSha256'=>$binding['evidenceSha256'],
                    'evidenceIds'=>array('literal-copy'),'requirementIds'=>array(),
                    'reason'=>'The frozen copy needs a decision before visual recommendations.');
            }else $answer=array('decision'=>'approved','issues'=>array());
        }elseif($task==='dispute_resolution'&&$scenario==='challenge'){
            $answer=array('challengeId'=>$context['challenge']['id'],'decision'=>'upheld',
                'reason'=>'Use the bound literal copy and frozen reference.');
        }else throw new RuntimeException('Unexpected offline model task: '.$task);
        return array('response'=>array('code'=>200),'headers'=>array(),'body'=>wp_json_encode(array(
            'model'=>'claude-haiku-5-5','stop_reason'=>'end_turn','content'=>array(array('type'=>'text','text'=>wp_json_encode($answer))),
            'usage'=>array('input_tokens'=>5,'output_tokens'=>3),
        )));
    };
    $emit=static function(string $type,array $data)use(&$events):void{
        $events[]=array($type,$data);
        if($type==='agent_decision'&&$data['stage']==='implementation_qa')
            throw new LogicException('fixture_observed_validator_decision');
    };
    $GLOBALS['syndamorph_resume_calls']=$calls;
    $GLOBALS['syndamorph_resume_index']=0;
    add_filter('pre_http_request',$intercept,1,3);
    try{
        try{$result=syndamorph_collab_run($fixture['brief'],false,$emit,false,null,$budget,null,$recovery);}
        catch(LogicException $e){
            if($e->getMessage()!=='fixture_observed_validator_decision')throw $e;
            $result='validation_observed';
        }
        return array('result'=>$result,'tasks'=>$tasks,'events'=>$events);
    }finally{
        remove_filter('pre_http_request',$intercept,1);
        unset($GLOBALS['syndamorph_resume_calls'],$GLOBALS['syndamorph_resume_index'],$GLOBALS['syndamorph_resume_suppress']);
    }
}

function validator_paused_archive_route(array $fixture,array $failure): void {
    if(!function_exists('rest_do_request'))return;
    global $wpdb;
    $operator=get_users(array('role'=>'administrator','number'=>1,'fields'=>'ID'));
    boss_audit_assert(count($operator)===1,'The offline WordPress archive audit needs its test administrator.');
    $currentUser=get_current_user_id();
    wp_set_current_user((int)$operator[0]);
    $settings=syndamorph_models_settings()+array('pricingSource'=>'shared-backend-reference');
    $record=boss_audit_ok(syndamorph_history_create('GEN','Offline Validator pause fixture',array(
        'brief'=>$fixture['brief'],'outputType'=>'gutenberg','settings'=>$settings,
    )));
    $id=$record['id'];
    $local='https://127.0.0.1:1';
    $envelope=boss_audit_ok(syndamorph_internal_request('renderer','GET','/healthz',array('timeout'=>5)));
    $enabled=static fn()=> '1';
    $loopback=static fn()=> $local;
    $fakeKey=static fn()=>syndamorph_ai_encrypt('offline-validator-transport-fixture-key');
    $intercept=static function($pre,array $args,string $url)use($local,$envelope,$settings){
        if($url===$local.'/api/capabilities/renderer/healthz')return $envelope;
        if($url===$local.'/api/capabilities/ai/settings')return array(
            'response'=>array('code'=>200),'body'=>wp_json_encode(array(
                'provider'=>'anthropic','selectedModel'=>$settings['model'],'configured'=>true,'enabled'=>true,
                'maxJobBudgetUsd'=>$settings['maxJobUsd'],
                'pricing'=>array('input'=>$settings['inputPrice'],'output'=>$settings['outputPrice']),
            )),
        );
        return new WP_Error('sm_offline_only','The pause fixture permits read-only renderer and model settings.');
    };
    add_filter('pre_option_syndamorph_shared_backend_enabled',$enabled);
    add_filter('pre_option_syndamorph_shared_backend_url',$loopback);
    add_filter('pre_option_syndamorph_shared_backend_key',$fakeKey);
    add_filter('pre_http_request',$intercept,1,3);
    try{
        $config=boss_audit_ok(syndamorph_shared_backend_config());
        boss_audit_assert($config['origin']===$local,'The pause regression requires a local-only shared backend.');
        $ready=boss_audit_ok(syndamorph_inspection_ready(boss_audit_ok(syndamorph_collab_viewports($fixture['brief']))));
        syndamorph_history_append($id,'renderer_ready',array('build'=>$ready['build']));
        foreach($fixture['events'] as $event){
            if(in_array($event['type'],array('job_error','renderer_ready'),true))continue;
            syndamorph_history_append($id,$event['type'],$event['data']);
        }
        update_option('syndamorph_job_control_'.$id,'pause',false);
        $GLOBALS['syndamorph_active_job_id']=$id;
        try{
            $transport=new WP_Error($failure['code'],$failure['message'],array(
                'stage'=>'generation','role'=>'validator','task'=>'validation',
            ));
            $control=syndamorph_team_pending_control($transport,$id);
            boss_audit_assert($control->get_error_code()==='sm_team_pause'&&
                syndamorph_validation_recoverable(syndamorph_history_latest($id,'job_error')),
                'Pausing during Validator failure discarded the recoverable transport evidence.');
        }finally{unset($GLOBALS['syndamorph_active_job_id']);}
        $pause=syndamorph_job_control_payload($id,'gutenberg','paused','Paused in the fixture.');
        boss_audit_assert($pause['estimatedCostUsd']===0.009666&&abs($pause['unmeteredReserveUsd']-0.067015)<0.0000001,
            'Pause conflated earlier estimated spend and the still-unmetered Validator reservation.');
        update_option('syndamorph_job_resume_signature_'.$id,syndamorph_job_resume_signature(),false);
        syndamorph_history_append($id,'job_complete',$pause);
        $request=new WP_REST_Request('POST','/syndamorph/v1/history/'.$id.'/resume');
        $request->set_header('Content-Type','application/json');
        $request->set_body('{"confirmUnknown":false}');
        $awaitingResponse=true;
        register_shutdown_function(static function()use(&$awaitingResponse):void{
            if($awaitingResponse){file_put_contents('php://stderr',"Paused Validator bypassed the confirmation response.\n");exit(1);}
        });
        try{$response=rest_do_request($request);}finally{$awaitingResponse=false;}
        boss_audit_assert($response->get_status()===409&&$response->get_data()['code']==='sm_validation_confirmation'&&
            syndamorph_history_latest($id,'validation_retry')===null,
            'Paused Validator did not require explicit confirmation on the actual resume route: '.wp_json_encode($response->get_data()));
    }finally{
        remove_filter('pre_option_syndamorph_shared_backend_enabled',$enabled);
        remove_filter('pre_option_syndamorph_shared_backend_url',$loopback);
        remove_filter('pre_option_syndamorph_shared_backend_key',$fakeKey);
        remove_filter('pre_http_request',$intercept,1);
        delete_option('syndamorph_job_control_'.$id);
        delete_option('syndamorph_job_resume_signature_'.$id);
        list($jobs,$events)=syndamorph_history_tables();
        $wpdb->delete($events,array('job_id'=>$id));
        $wpdb->delete($jobs,array('id'=>$id));
        wp_set_current_user($currentUser);
    }
    echo "PASS: paused Validator REST resume preserved the transport guard and separate reservation\n";
}

function validator_archive_recovery(string $directory): void {
    $fixture=json_decode(file_get_contents($directory.'/gen-000005-validator-recovery.json'),true,64,JSON_THROW_ON_ERROR);
    boss_audit_assert($fixture['sourceSha256']==='06d76e58bba73312e83cfc84fabc935cdc52d8ee6339a7824827d240bf487751',
        'The Validator regression must use the supplied GEN-000005 archive.');
    $rows=array_map(static fn($event)=>array('event_type'=>$event['type'],'payload'=>wp_json_encode($event['data'])),
        $fixture['events']);
    $checkpoint=boss_audit_ok(syndamorph_validation_archive($rows));
    $calls=boss_audit_ok(syndamorph_job_resume_call_records($rows));
    $failure=$checkpoint['failure'];
    validator_paused_archive_route($fixture,$failure);
    boss_audit_assert(array_column($calls,'task')===array('boss','designer','final_approval','developer')&&
        $failure['estimatedCostUsd']===0.009666&&$failure['unmeteredReserveUsd']===0.067015&&
        $failure['completedCalls']===4&&$failure['attemptedCalls']===5&&!$failure['meteringComplete'],
        'The archive lost its completed calls, observed usage or separate reservation.');
    $unconfirmed=syndamorph_validation_retry_plan($failure,array('state'=>'unknown'),false,false);
    boss_audit_assert(is_wp_error($unconfirmed)&&$unconfirmed->get_error_code()==='sm_validation_confirmation',
        'An untraceable request became automatically eligible for another paid attempt.');
    $confirmed=boss_audit_ok(syndamorph_validation_retry_plan($failure,array('state'=>'unknown'),true,false));
    $safe=boss_audit_ok(syndamorph_validation_retry_plan($failure,array('state'=>'not_dispatched'),false,false));
    boss_audit_assert($confirmed['confirmedUnknown']&&$safe['mode']==='retry'&&!$safe['confirmedUnknown']&&
        is_wp_error(syndamorph_validation_retry_plan($failure,array('state'=>'unknown'),true,true))&&
        is_wp_error(syndamorph_validation_retry_plan($failure,array('state'=>'in_progress'),true,false))&&
        is_wp_error(syndamorph_validation_retry_plan($failure,array('state'=>'completed'),true,false)),
        'The retry policy ignores a pending request, previous attempt, or completed receipt.');
    $history=syndamorph_history_account_records(array_values(array_filter($rows,
        static fn($event)=>in_array($event['event_type'],array('agent_start','agent_complete','agent_failure'),true))),true);
    $metrics=$history['metrics'];
    boss_audit_assert($history['estimatedCostUsd']===0.009666&&$history['attemptedCalls']===5&&
        $history['completedCalls']===4&&!$history['meteringComplete'],'History failed to reproduce the archive accounting.');
    $account=syndamorph_validation_recovery_account($history);
    boss_audit_assert(abs($account['unmeteredReserveUsd']-0.067015)<0.0000001&&
        count($account['metrics'])===1&&array_sum($account['usage'])===0,'The prior reservation was charged as actual Validator usage.');

    $recovery=array('validatorRecovery'=>$checkpoint+$confirmed,'account'=>$account);
    $first=validator_audit_resume($fixture,$calls,$recovery,1,'normal');
    $error=is_wp_error($first['result'])?$first['result']->get_error_code():$first['result'];
    boss_audit_assert($error==='validation_observed'&&$first['tasks']===array('validation'),
        'GEN-000005 must resume at Validator with its exact original prefix: '.wp_json_encode(array($error,$first['tasks'])));
    $find=static fn($result,$type)=>array_values(array_filter($result['events'],static fn($event)=>$event[0]===$type));
    $saved=$find($first,'validation_checkpoint')[0][1];
    boss_audit_assert($saved['identity']===$checkpoint['identity']&&
        $saved['retained']['ledger']===$checkpoint['ledger']&&count($find($first,'compiler_auto_repair'))===5,
        'The retry changed the archived reference, compilation, or required evidence.');
    $stale=$recovery;
    $stale['validatorRecovery']['identity']['artifactSha256']=str_repeat('0',64);
    $rejected=validator_audit_resume($fixture,$calls,$stale,1,'stale');
    boss_audit_assert(is_wp_error($rejected['result'])&&$rejected['result']->get_error_code()==='sm_resume_validation_binding'&&
        !$rejected['tasks'],'A mismatched native artifact reached the provider.');
    $budget=validator_audit_resume($fixture,$calls,$recovery,0.02,'budget');
    boss_audit_assert(is_wp_error($budget['result'])&&$budget['result']->get_error_code()==='sm_resume_validation_budget'&&
        !$budget['tasks']&&!$find($budget,'validation_retry'),'The original unmetered reservation did not protect retry admission.');
    $challenged=validator_audit_resume($fixture,$calls,$recovery,1,'challenge');
    boss_audit_assert($challenged['result']==='validation_observed'&&
        $challenged['tasks']===array('validation','dispute_resolution','validation')&&
        count(array_filter($find($challenged,'agent_message'),static fn($event)=>$event[1]['type']==='dispute_resolution'))===1,
        'The resumed Validator could not route its bound challenge through Boss.');

    $requestId='cef01201-c129-4ecf-9ec2-b7f6b5c59b21';
    $restored=$checkpoint;
    $restored['retained']=$saved['retained'];
    $restored['binding']=$saved['retained']['binding'];
    $restored['mode']='reconcile';
    $restored['requestId']=$requestId;
    $restored['attemptMetric']=$metrics[4];
    $restored['result']=array('text'=>'{"decision":"approved","issues":[]}',
        'model'=>'claude-haiku-5-5','usage'=>array('inputTokens'=>5,'outputTokens'=>3),'metering'=>'provider_reported');
    $rerun=validator_audit_resume($fixture,$calls,array('validatorRecovery'=>$restored),1,'reconcile');
    $reconciled=$find($rerun,'agent_reconciled');
    boss_audit_assert($rerun['result']==='validation_observed'&&!$rerun['tasks']&&count($reconciled)===1&&
        $reconciled[0][1]['requestId']===$requestId&&!$find($rerun,'validation_retry'),
        'Acknowledgment loss reissued a Validator call instead of using its recovered response.');
    $accounting=array();
    foreach($rows as $row){
        if(!in_array($row['event_type'],array('agent_start','agent_complete','agent_failure'),true))continue;
        if($row['event_type']==='agent_failure'){
            $payload=json_decode($row['payload'],true);
            $payload['requestId']=$requestId;
            $row['payload']=wp_json_encode($payload);
        }
        $accounting[]=$row;
    }
    $accounting[]=array('event_type'=>'agent_reconciled','payload'=>wp_json_encode($reconciled[0][1]));
    $recount=syndamorph_history_account_records($accounting);
    boss_audit_assert($recount['attemptedCalls']===5&&$recount['completedCalls']===5&&
        $recount['estimatedCostUsd']===0.009668&&$recount['unmeteredReserveUsd']===0.0&&$recount['meteringComplete'],
        'Reconciliation double-counted an attempt or kept the now-settled reservation.');
    echo "PASS: archived GEN-000005 exact Validator recovery, stale artifact, budget, dispute, and lost acknowledgment\n";
}
validator_archive_recovery($fixtureDirectory);
