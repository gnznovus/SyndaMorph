<?php
require_once __DIR__.'/production-settings.php';
/** Private, administrator-only production history. No provider calls on reads. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__.'/production-editor-learning.php';
require_once __DIR__.'/production-learning.php';
require_once __DIR__.'/production-tabs.php';
require_once __DIR__.'/production-responsive.php';
require_once __DIR__.'/production-design-evidence.php';
require_once __DIR__.'/production-delivery.php';

function syndamorph_history_tables(): array {
    global $wpdb;
    return array( $wpdb->prefix . 'sm_jobs', $wpdb->prefix . 'sm_job_events' );
}

function syndamorph_history_install(): bool {
    global $wpdb;
    if ( '1' === get_option( 'syndamorph_history_schema' ) ) { return true; }
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    list( $jobs, $events ) = syndamorph_history_tables();
    $charset = $wpdb->get_charset_collate();
    dbDelta( "CREATE TABLE $jobs (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        category varchar(3) NOT NULL,
        sequence_no bigint unsigned NOT NULL,
        title varchar(200) NOT NULL,
        status varchar(24) NOT NULL,
        created_at datetime NOT NULL,
        updated_at datetime NOT NULL,
        context longtext NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY category_sequence (category,sequence_no),
        KEY updated_at (updated_at)
    ) $charset;" );
    dbDelta( "CREATE TABLE $events (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        job_id bigint unsigned NOT NULL,
        event_type varchar(32) NOT NULL,
        payload longtext NOT NULL,
        created_at datetime NOT NULL,
        PRIMARY KEY  (id),
        KEY job_event (job_id,id)
    ) $charset;" );
    if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $jobs ) ) ) !== $jobs ||
         $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $events ) ) ) !== $events ) { return false; }
    update_option( 'syndamorph_history_schema', '1', false );
    return true;
}

function syndamorph_history_label( string $category, int $sequence ): string {
    return $category . '-' . str_pad( (string) $sequence, 6, '0', STR_PAD_LEFT );
}

function syndamorph_history_create( string $category, string $title, array $context ) {
    global $wpdb;
    if ( ! in_array( $category, array( 'GEN', 'REF' ), true ) || ! syndamorph_history_install() ) {
        return new WP_Error( 'sm_history_unavailable', 'Job archive unavailable; no job was started.', array( 'status' => 503 ) );
    }
    list( $jobs ) = syndamorph_history_tables();
    if($category==='GEN')$context['productionPreferences']=syndamorph_production_preferences_pin();
    $encoded = wp_json_encode( $context, JSON_INVALID_UTF8_SUBSTITUTE );
    if ( ! is_string( $encoded ) || strlen( $encoded ) > 48000000 ) {
        return new WP_Error( 'sm_history_size', 'Reference exceeds the archive limit.', array( 'status' => 413 ) );
    }
    // The unique constraint arbitrates concurrent allocations; retry only the
    // local DB insert, never a provider request. No job IDs are deleted/reused.
    $title = mb_substr( sanitize_text_field( $title ), 0, 200 );
    $now = gmdate( 'Y-m-d H:i:s' );
    for ( $attempt = 0; $attempt < 8; $attempt++ ) {
        $seq = 1 + (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(MAX(sequence_no),0) FROM $jobs WHERE category=%s", $category ) );
        $old = $wpdb->suppress_errors( true );
        try {
            $ok = $wpdb->insert( $jobs, array(
                'category' => $category, 'sequence_no' => $seq, 'title' => $title ?: 'Untitled job',
                'status' => 'running', 'created_at' => $now, 'updated_at' => $now, 'context' => $encoded,
            ) );
        } finally { $wpdb->suppress_errors( $old ); }
        if ( $ok ) {
            return array( 'id' => (int) $wpdb->insert_id, 'jobId' => syndamorph_history_label( $category, $seq ), 'title' => $title ?: 'Untitled job' );
        }
    }
    return new WP_Error( 'sm_history_write', 'Could not reserve a job ID; no job was started.', array( 'status' => 503 ) );
}

function syndamorph_history_append( int $id, string $event, array $data ): int {
    global $wpdb;
    list( $jobs, $events ) = syndamorph_history_tables();
    $encoded = wp_json_encode( $data, JSON_INVALID_UTF8_SUBSTITUTE );
    if ( ! is_string( $encoded ) || strlen( $encoded ) > 48000000 ||
         ! $wpdb->insert( $events, array( 'job_id' => $id, 'event_type' => $event, 'payload' => $encoded, 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) ) ) {
        throw new RuntimeException( 'History event could not be recorded.' );
    }
    $event_id=(int)$wpdb->insert_id;
    $update = array( 'updated_at' => gmdate( 'Y-m-d H:i:s' ) );
    if ( 'job_complete' === $event ) { $update['status'] = 'generated' === ($data['status'] ?? '') ? 'completed' : (in_array(($data['status'] ?? ''),array('uncompleted','needs_review','failed','completed','stopped','aborted','paused'),true) ? $data['status'] : 'needs_review'); }
    if ( 'delivery_pending' === $event ) { $update['status'] = 'verification_pending'; }
    if ( 'job_error' === $event ) { $update['status'] = 'failed'; }
    if ( 'job_resumed' === $event ) { $update['status'] = 'running'; }
    if ( 'editor_validation' === $event && !empty($data['passed']) && !empty($data['completionEligible']) ) { $update['status'] = 'completed'; }
    if ( 'job_title' === $event ) { $update['title'] = mb_substr( sanitize_text_field( (string) ( $data['title'] ?? '' ) ), 0, 200 ); }
    if ( 'scope_manifest' === $event && in_array($data['status']??'',array('needs_review','uncompleted','completed'),true) )
        $update['status']=$data['status'];
    if ( false === $wpdb->update( $jobs, $update, array( 'id' => $id ) ) ) {
        throw new RuntimeException( 'History job metadata could not be updated.' );
    }
    return $event_id;
}

function syndamorph_history_latest(int $id,string $type): ?array {
    global $wpdb;
    list(,$events)=syndamorph_history_tables();
    $raw=$wpdb->get_var($wpdb->prepare("SELECT payload FROM $events WHERE job_id=%d AND event_type=%s ORDER BY id DESC LIMIT 1",$id,$type));
    $data=is_string($raw)?json_decode($raw,true):null;
    return is_array($data)?$data:null;
}

/** Reopen the existing job's diagnostic receipts without replaying a tool or model. */
function syndamorph_history_restore_tool_evidence(int $id): void {
    if($id<1)return;
    global $wpdb;
    list(,$events)=syndamorph_history_tables();
    $rows=$wpdb->get_results($wpdb->prepare(
        "SELECT event_type,payload FROM $events WHERE job_id=%d AND event_type IN ('tool_evidence','tool_invocation') ORDER BY id",$id),ARRAY_A);
    foreach($rows??array() as $row){
        $data=json_decode($row['payload'],true);
        if(!is_array($data))continue;
        $receipt=$row['event_type']==='tool_evidence'?($data['receipt']??array()):$data;
        $scope=$receipt['queryIdentity']??null;
        $observation=$receipt['observationId']??null;
        if(!is_string($scope)||!is_string($observation))continue;
        $store=&$GLOBALS['syndamorph_production_tool_cache']['diagnosticReceipts'];
        if($row['event_type']==='tool_evidence'&&isset($data['evidence'])&&
            syndamorph_evidence_tool_id($data)===$observation){
            $store['byScope'][$scope][$observation]=array('receipt'=>$receipt,'evidence'=>$data['evidence']);
        }
        if(($receipt['evidenceSource']??null)!=='retained'&&isset($store['byScope'][$scope][$observation]))
            $store['latest'][$scope]=$observation;
    }
}

/** Older archives may lack a typed ledger. Current jobs require a bound Boss delivery decision. */
function syndamorph_history_result_event(array $result): string {
    return syndamorph_delivery_pending($result)?'delivery_pending':'job_complete';
}

function syndamorph_history_delivery_ready(array $final,string $checksum): bool {
    if(!empty($final['quality']['reviewPending']))return false;
    if(isset($final['deliveryVerification'])&&
        (($final['quality']['deliveryDecision']['payload']['evidenceSha256']??null)!==
            ($final['deliveryVerification']['finalEvidenceSha256']??null)||
         ($final['deliveryVerification']['editor']['passed']??null)!==true||
         ($final['stageStatus']['wordpressEditor']??null)!=='passed'))return false;
    $ledger=$final['requirementLedger']??null;
    if($ledger===null)return true;
    $format=$ledger['format']??null;
    // Legacy criteria have no typed verifier. Retain their observations and honor the Boss decision.
    $checksReady=$format==='legacy'||($format==='structured'&&($ledger['unresolved']??null)===array());
    $decision=$final['quality']['deliveryDecision']??array();
    return $checksReady&&($ledger['deliveryArtifactSha256']??null)===$checksum&&
        ($decision['decision']??null)==='approved'&&($decision['payload']['artifactSha256']??null)===$checksum;
}

function syndamorph_history_editor_block_count(string $content): ?int {
    $actual=0;
    $verify=static function(array $nodes)use(&$verify,&$actual):bool{
        foreach($nodes as $node){
            $name=$node['blockName']??null;
            if(!is_string($name)||(!str_starts_with($name,'core/')&&$name!=='syndamorph/tabs'))return false;
            if(!WP_Block_Type_Registry::get_instance()->is_registered($name)||
                ($name==='syndamorph/tabs'&&syndamorph_tabs_decode($node['attrs']['panelData']??null)===null))return false;
            if(++$actual>200||!$verify($node['innerBlocks']??array()))return false;
        }
        return true;
    };
    $nodes=parse_blocks($content);
    return is_array($nodes)&&$verify($nodes)&&$actual>0?$actual:null;
}

/** Replay only a completed response from the latest delivery dispatch. */
function syndamorph_history_delivery_call(int $id): ?array {
    global $wpdb;
    list(,$events)=syndamorph_history_tables();
    $dispatch=(int)$wpdb->get_var($wpdb->prepare(
        "SELECT MAX(id) FROM $events WHERE job_id=%d AND event_type='delivery_dispatch'",$id));
    if(!$dispatch)return null;
    $rows=$wpdb->get_results($wpdb->prepare(
        "SELECT event_type,payload FROM $events WHERE job_id=%d AND id>%d
         AND event_type IN ('agent_start','agent_delta','agent_complete','agent_failure','agent_reconciled') ORDER BY id",
        $id,$dispatch),ARRAY_A);
    $calls=is_array($rows)?syndamorph_job_resume_call_records($rows):null;
    if(!is_array($calls)||count($calls)!==1)return null;
    $call=$calls[0];
    return ($call['role']??null)==='boss'&&($call['task']??null)==='delivery_decision'&&
        trim($call['text']??'')!==''?$call:null;
}

/** Allow one bounded recovery from a documented local pre-provider image-count rejection. */
function syndamorph_history_delivery_image_preflight_rejected(int $id,string $binding): bool {
    global $wpdb;
    list(,$events)=syndamorph_history_tables();
    if(syndamorph_history_latest($id,'delivery_preflight_retry'))return false;
    $dispatch=(int)$wpdb->get_var($wpdb->prepare(
        "SELECT MAX(id) FROM $events WHERE job_id=%d AND event_type='delivery_dispatch'",$id));
    if(!$dispatch)return false;
    $rows=$wpdb->get_results($wpdb->prepare(
        "SELECT event_type,payload FROM $events WHERE job_id=%d AND id>=%d
         AND event_type IN ('delivery_dispatch','agent_start','agent_delta','agent_complete','agent_failure','agent_reconciled','delivery_blocked')
         ORDER BY id LIMIT 6",$id,$dispatch),ARRAY_A);
    if(array_column($rows??array(),'event_type')!==array('delivery_dispatch','agent_start','agent_failure','delivery_blocked'))
        return false;
    [$sent,$start,$failure,$blocked]=array_map(static fn($row)=>json_decode($row['payload'],true),$rows);
    if(!is_array($sent)||!is_array($start)||!is_array($failure)||!is_array($blocked))return false;
    $metric=$failure['metric']??array();
    // This exact error is emitted by the local provider adapter before HTTP.
    // A provider request ID, any streamed token or any ambiguous error blocks retry.
    return ($sent['evidenceSha256']??null)===$binding&&array_key_exists('requestId',$sent)&&$sent['requestId']===null&&
        !isset($start['requestId'])&&($start['role']??null)==='boss'&&($start['task']??null)==='delivery_decision'&&
        ($failure['role']??null)==='boss'&&($failure['task']??null)==='delivery_decision'&&
        ($metric['inputTokens']??null)===0&&($metric['outputTokens']??null)===0&&
        array_key_exists('responseBytes',$metric)&&$metric['responseBytes']===null&&
        ($blocked['code']??null)==='sm_vision_limit'&&($blocked['message']??null)==='Too many inspection screenshots.'&&
        ($blocked['evidenceSha256']??null)===$binding;
}

/** An editor submission advances only the same retained artifact and evidence. */
function syndamorph_history_submit_delivery_editor(int $id,string $checksum,string $evidence,bool $passed,int $count,string $kind) {
    global $wpdb;
    [$jobs,$events]=syndamorph_history_tables();
    $lock='sm_delivery_'.substr(hash('sha256',$jobs.':'.$id),0,32);
    if((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))!=='1')
        return new WP_Error('sm_delivery_busy','Delivery verification for this job is already in progress.',array('status'=>409));
    try{
        $row=$wpdb->get_row($wpdb->prepare("SELECT category,status,context FROM $jobs WHERE id=%d",$id),ARRAY_A);
        $pending=$wpdb->get_row($wpdb->prepare(
            "SELECT id,payload FROM $events WHERE job_id=%d AND event_type='delivery_pending' ORDER BY id DESC LIMIT 1",$id),ARRAY_A);
        $terminal=$wpdb->get_row($wpdb->prepare(
            "SELECT id,payload FROM $events WHERE job_id=%d AND event_type IN ('job_complete','job_error') ORDER BY id DESC LIMIT 1",$id),ARRAY_A);
        $final=json_decode($pending['payload']??'',true);
        if(!$row||$row['category']!=='GEN'||!is_array($final)||!syndamorph_delivery_pending($final)||
            ($final['deliveryVerification']['evidenceSha256']??null)!==$evidence||
            ($final['artifact']['contentSha256']??null)!==$checksum||
            !hash_equals($checksum,hash('sha256',$final['artifact']['content']??'')))
            return new WP_Error('sm_delivery_stale','This editor submission does not match the current delivery checkpoint.',array('status'=>409));
        if((int)($terminal['id']??0)>(int)$pending['id']){
            $done=json_decode($terminal['payload'],true);
            if(($done['artifact']['contentSha256']??null)===$checksum&&
                ($done['deliveryVerification']['evidenceSha256']??null)===$evidence)
                return rest_ensure_response(array('status'=>$row['status'],'recorded'=>true,'result'=>$done));
            return new WP_Error('sm_delivery_state','Delivery is closed for this checkpoint.',array('status'=>409));
        }
        if($row['status']!=='verification_pending'&&$row['status']!=='running')
            return new WP_Error('sm_delivery_state','The job can no longer continue from this delivery checkpoint.',array('status'=>409));
        $cancelled=static function()use($id,$final):?WP_REST_Response{
            $action=syndamorph_job_control_requested($id);
            if(!in_array($action,array('stop','abort'),true))return null;
            $result=array_replace($final,array('status'=>$action==='stop'?'stopped':'aborted','controlAction'=>$action));
            syndamorph_history_append($id,'job_complete',$result);
            return rest_ensure_response(array('status'=>$result['status'],'recorded'=>true,'result'=>$result));
        };
        if($cancelledResult=$cancelled())return $cancelledResult;
        if($passed&&syndamorph_history_editor_block_count($final['artifact']['content'])!==$count)
            return new WP_Error('sm_native_validation','The registered native block count differs from the editor receipt.',array('status'=>422));
        $receipt=array('passed'=>$passed,'contentSha256'=>$checksum,'checkpointEvidenceSha256'=>$evidence,
            'blockCount'=>$passed?$count:null,'failureKind'=>$passed?null:$kind);
        $last=syndamorph_history_latest($id,'editor_validation');
        if(($last['checkpointEvidenceSha256']??null)===$evidence&&($last['passed']??null)===true&&!$passed)
            $receipt=$last; // A late failure cannot revoke an already verified identical serialization.
        $context=json_decode($row['context'],true);
        $source=$context['sourceEvidence']??null;
        $recovered=syndamorph_history_latest($id,'delivery_evidence_recovered');
        if(($recovered['checkpointEvidenceSha256']??null)===$evidence)$final=$recovered['result'];
        $recollected=false;
        if($receipt['passed']){
            $ready=syndamorph_inspection_ready($final['quality']['viewportWidths'],SYNDAMORPH_NATIVE_INSPECTION_CAPABILITIES);
            if(is_wp_error($ready)){
                if($last!==$receipt)syndamorph_history_append($id,'editor_validation',$receipt);
                return $ready;
            }
            $needsProof=$ready['build']!==$final['deliveryVerification']['rendererBuild']||
                syndamorph_delivery_needs_native_proof_refresh($final)||
                in_array('pending',array_intersect_key($final['stageStatus'],array('functional'=>1,'responsive'=>1,'hostAccessibility'=>1)),true);
            if($needsProof){
                $retained=syndamorph_history_best_candidate($id);
                if(is_wp_error($retained))return $retained;
                if(!$retained)return new WP_Error('sm_delivery_stale','The retained native proof checkpoint is missing.',array('status'=>409));
                $fresh=syndamorph_delivery_recollect($final,$retained,$ready,$source);
                if(is_wp_error($fresh)){
                    if($last!==$receipt)syndamorph_history_append($id,'editor_validation',$receipt);
                    return $fresh;
                }
                $final=$fresh;
                syndamorph_history_append($id,'delivery_evidence_recovered',array('checkpointEvidenceSha256'=>$evidence,'result'=>$final));
                $recollected=true;
            }
        }
        $updated=syndamorph_delivery_reconcile_editor($final,$receipt);
        if(is_wp_error($updated))return $updated;
        if($last!==$receipt)syndamorph_history_append($id,'editor_validation',$receipt);
        if($last!==$receipt||$recollected||syndamorph_history_latest($id,'requirement_ledger')!==$updated['requirementLedger'])
            syndamorph_history_append($id,'requirement_ledger',$updated['requirementLedger']);
        if(!syndamorph_delivery_evidence_ready($updated,$source)){
            return rest_ensure_response(array('status'=>'verification_pending','recorded'=>true,'result'=>$updated));
        }
        if($cancelledResult=$cancelled())return $cancelledResult;
        // A persisted owner decision is reusable only for the identical
        // requirement and editor evidence. Retrying an HTTP response is free.
        $known=syndamorph_history_latest($id,'agent_decision');
        $result=is_array($known)?syndamorph_delivery_apply_boss_decision($updated,$known):null;
        $binding=$updated['deliveryVerification']['finalEvidenceSha256'];
        $previous=syndamorph_history_latest($id,'delivery_dispatch');
        $retryImagePreflight=false;
        if(!is_array($result)&&$previous){
            $retryImagePreflight=syndamorph_history_delivery_image_preflight_rejected($id,$binding);
            $saved=syndamorph_history_delivery_call($id);
            if(!$saved&&!$retryImagePreflight)
                return new WP_Error('sm_delivery_dispatch_unresolved','An earlier Boss delivery request may have been dispatched. Resolve that request before retrying.',array('status'=>409));
            if($saved&&($previous['evidenceSha256']??null)===$binding){
                $result=syndamorph_delivery_boss_review($updated,static fn()=>$saved['text'],
                    static fn($type,$data)=>syndamorph_history_append($id,$type,$data),0);
                if(is_wp_error($result))return $result;
            }
        }
        if(is_array($result)){
            $account=syndamorph_history_account($id,true);
            foreach(array('usage','estimatedCostUsd','unmeteredReserveUsd') as $field)$result[$field]=$account[$field];
            $result['agentMetrics']=$account['metrics'];
            syndamorph_history_append($id,'job_complete',$result);
            return rest_ensure_response(array('status'=>$result['status'],'recorded'=>true,'result'=>$result));
        }
        if(get_transient('syndamorph_ai_real_job_lock'))
            return new WP_Error('sm_team_busy','Another production job is running.',array('status'=>429));
        if(wp_json_encode($context['settings']??array())!==wp_json_encode(syndamorph_models_settings()))
            return new WP_Error('sm_delivery_settings','Restore the model and budget settings saved with this job before continuing.',array('status'=>409));
        $account=syndamorph_history_account($id,true);
        if(!$account['costBounded'])
            return new WP_Error('sm_delivery_budget','Previous attempts cannot be safely bounded.',array('status'=>409));
        $limit=$context['scope']['budgetUsd']??null;
        if(!empty($context['scope']['id'])){
            $manifest=syndamorph_history_latest((int)$context['scope']['id'],'scope_manifest');
            if(!$manifest)return new WP_Error('sm_delivery_budget','The parent scope budget is unavailable.',array('status'=>409));
            $manifest=syndamorph_scope_status($manifest);
            if(!$manifest['costBounded'])return new WP_Error('sm_delivery_budget','The parent scope has unbounded attempts.',array('status'=>409));
            $outside=max(0,$manifest['spentUsd']+$manifest['unmeteredReserveUsd']-$account['estimatedCostUsd']-$account['unmeteredReserveUsd']);
            $limit=min((float)$limit,max(0,(float)$manifest['budgetUsd']-$outside));
        }
        $preferences=$GLOBALS['syndamorph_production_preferences']??null;
        syndamorph_production_preferences_pin($context['productionPreferences']??null);
        set_transient('syndamorph_ai_real_job_lock',1,syndamorph_production_setting('job_seconds'));
        $GLOBALS['syndamorph_active_job_id']=$id;
        $emit=static function(string $type,array $data)use($id,$binding,$retryImagePreflight):void{
            if($retryImagePreflight&&$type==='agent_start'&&($data['task']??null)==='delivery_decision')
                syndamorph_history_append($id,'delivery_preflight_retry',array('evidenceSha256'=>$binding,'reason'=>'local_image_count_rejection'));
            if($type==='agent_start'&&($data['task']??null)==='delivery_decision')
                syndamorph_history_append($id,'delivery_dispatch',array('evidenceSha256'=>$binding,'requestId'=>$data['requestId']??null));
            syndamorph_history_append($id,$type,$data);
        };
        try{
            $result=syndamorph_collab_run($context['brief'],true,$emit,false,$source,$limit,null,
                array('account'=>array('usage'=>$account['usage'],'completedCalls'=>$account['completedCalls'],
                    'unmeteredReserveUsd'=>$account['unmeteredReserveUsd'],'metrics'=>$account['metrics']),
                    'deliveryVerification'=>$updated));
            if($cancelledResult=$cancelled())return $cancelledResult;
            if(is_wp_error($result)){
                syndamorph_history_append($id,'delivery_blocked',array('code'=>$result->get_error_code(),'message'=>$result->get_error_message(),
                    'evidenceSha256'=>$binding));
                return $result;
            }
            syndamorph_history_append($id,'job_complete',$result);
            return rest_ensure_response(array('status'=>$result['status'],'recorded'=>true,'result'=>$result));
        } finally {
            unset($GLOBALS['syndamorph_active_job_id']);
            if($preferences===null)unset($GLOBALS['syndamorph_production_preferences']);
            else $GLOBALS['syndamorph_production_preferences']=$preferences;
            delete_transient('syndamorph_ai_real_job_lock');
        }
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
    }
}

/** Reinspection supplies supplemental evidence for the exact archived artifact and preview. */
function syndamorph_history_responsive_result(int $id,array $final): array {
    $checksum=$final['artifact']['contentSha256']??null;
    if(is_string($checksum)&&is_string($final['artifact']['content']??null)&&
        hash_equals($checksum,hash('sha256',$final['artifact']['content']))&&
        !syndamorph_design_host_acceptance($final,$checksum)){
        $receipt=syndamorph_history_latest($id,'native_host_recheck');
        if($receipt){
            $candidate=$final;
            $candidate['quality']['hostAccessibility']=$receipt;
            if(syndamorph_design_host_acceptance($candidate,$checksum)){
                if(($candidate['requirementLedger']['deliveryArtifactSha256']??null)===$checksum){
                    $binding=syndamorph_dialogue_evidence($candidate['requirementLedger']['deliveryBinding'],array($receipt));
                    $candidate['requirementLedger']=syndamorph_dialogue_native_ledger($candidate['requirementLedger'],
                        array(),$binding,array(),array(),$receipt);
                }
                $final=$candidate;
            }
        }
    }
    $original=$final['quality']['continuousResponsive']??null;
    if(($original['status']??null)!=='pending')return $final;
    $receipt=syndamorph_history_latest($id,'native_responsive_recheck');
    if(!$receipt||($receipt['artifactSha256']??null)!==($final['artifact']['contentSha256']??null)||
        ($receipt['previewSha256']??null)!==hash('sha256',$final['artifact']['preview']??''))
        return $final;
    $final['quality']['continuousResponsive']=$receipt;
    $final['stageStatus']['responsive']=$receipt['status'];
    if(($final['quality']['terminationReason']??null)==='native_responsive_pending'){
        if($receipt['status']!=='passed')
            $final['quality']['terminationReason']='native_responsive_'.$receipt['status'];
        elseif(!empty($final['sourceQuality']['issues']))
            $final['quality']['terminationReason']='source_fidelity_pending';
        elseif(!syndamorph_functional_acceptance($final,$receipt['artifactSha256']))
            $final['quality']['terminationReason']='functional_validation_'.($final['quality']['functionalChecks']['status']??'pending');
        elseif(!syndamorph_design_host_acceptance($final,$receipt['artifactSha256']))
            $final['quality']['terminationReason']='native_host_accessibility_pending';
        else{
            $final['quality']['terminationReason']='quality_resolved';
            $final['status']='needs_review';
        }
    }
    return $final;
}

function syndamorph_history_recheck_native_host(int $id) {
    global $wpdb;
    list($jobs)=syndamorph_history_tables();
    $category=$wpdb->get_var($wpdb->prepare("SELECT category FROM $jobs WHERE id=%d",$id));
    $final=$category==='GEN'?syndamorph_history_latest($id,'job_complete'):null;
    $artifact=$final['artifact']??array();
    $sha=$artifact['contentSha256']??null;$preview=$artifact['preview']??null;
    $checks=syndamorph_design_host_checks($final['designApproval']['productionSpecification']??array());
    $widths=$final['quality']['viewportWidths']??array();
    if(!is_string($sha)||!is_string($preview)||!is_string($artifact['content']??null)||
        !hash_equals($sha,hash('sha256',$artifact['content']))||!$checks||!$widths)
        return new WP_Error('sm_host_checkpoint','This job has no exact native host requirements to recheck.',array('status'=>409));
    $context=syndamorph_design_wordpress_page_context();
    $effective=syndamorph_history_responsive_result($id,$final);
    if(syndamorph_design_host_acceptance($effective,$sha))
        return array('inspected'=>true,'hostAccessibility'=>$effective['quality']['hostAccessibility'],'aiCalls'=>0);
    $receipt=syndamorph_design_host_accessibility($preview,$checks,$context,$widths)+array('artifactSha256'=>$sha);
    $current=syndamorph_history_latest($id,'job_complete');
    if(($current['artifact']['contentSha256']??null)!==$sha||($current['artifact']['preview']??null)!==$preview||
        syndamorph_design_host_checks($current['designApproval']['productionSpecification']??array())!==$checks||
        ($current['quality']['viewportWidths']??null)!==$widths||syndamorph_design_wordpress_page_context()!==$context)
        return new WP_Error('sm_host_checkpoint','The archived artifact or WordPress Page context changed during reinspection.',array('status'=>409));
    $candidate=$current;
    $candidate['quality']['hostAccessibility']=$receipt;
    $passed=syndamorph_design_host_acceptance($candidate,$sha);
    syndamorph_history_append($id,$passed?'native_host_recheck':'native_host_attempt',$receipt);
    return array('inspected'=>$receipt['status']!=='pending','hostAccessibility'=>$receipt,'aiCalls'=>0);
}

function syndamorph_history_touch_receipt(int $id,string $key): ?array {
    global $wpdb;
    list(,$events)=syndamorph_history_tables();
    $rows=$wpdb->get_col($wpdb->prepare(
        "SELECT payload FROM $events WHERE job_id=%d AND event_type='touch_inspection' ORDER BY id DESC LIMIT 6",$id));
    foreach($rows??array() as $raw){
        $data=json_decode($raw,true);
        if(is_array($data)&&($data['key']??null)===$key&&is_array($data['result']??null))return $data;
    }
    return null;
}

/**
 * Durable cooperative job control. Read directly from the DB so a long-running
 * PHP request cannot use a stale options cache after another request updates it.
 */
function syndamorph_job_control_requested(int $id): string {
    if($id<1)return '';
    global $wpdb;
    $key='syndamorph_job_control_'.$id;
    $state=$wpdb->get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s LIMIT 1",$key));
    return is_string($state)&&in_array($state,array('pause','stop','abort'),true)?$state:'';
}
/**
 * Replay a paused job using archived completed model outputs. Reconstruction
 * never calls a provider for an already completed operation.
 */
function syndamorph_job_resume_signature(): string {
    $files=array('production-collaboration.php','ai-team-real.php','production-settings.php','production-dispatcher.php','production-preplanning.php','production-meeting.php','production-text-surgery.php',
        'production-block-plan.php','production-surgery.php','production-repair.php',
        'production-tools.php','production-evidence.php','production-inspection-surgery.php','production-visual-qa.php','production-job-memory.php','production-learning.php',
        'production-source.php','production-validation-recovery.php','shared-backend-bridge.php','production-standards.php','production-specification.php','production-reference.php',
        'production-touch.php','production-responsive.php','production-design-evidence.php','production-dialogue.php','production-scroll-strip.php','production-fonts.php');
    $digest='';
    foreach($files as $file)$digest.=hash_file('sha256',__DIR__.'/'.$file);
    return hash('sha256',$digest);
}
function syndamorph_history_account(int $id,bool $includeMetrics=false): array {
    global $wpdb;
    list(,$events)=syndamorph_history_tables();
    $rows=$wpdb->get_results($wpdb->prepare("SELECT event_type,payload FROM $events WHERE job_id=%d AND event_type IN ('agent_start','agent_complete','agent_failure','agent_reconciled') ORDER BY id",$id),ARRAY_A);
    return syndamorph_history_account_records(is_array($rows)?$rows:null,$includeMetrics);
}

function syndamorph_history_account_records(?array $rows,bool $includeMetrics=false): array {
    $reconciled=array();
    foreach($rows??array() as $row){
        if($row['event_type']!=='agent_reconciled')continue;
        $event=json_decode($row['payload'],true);
        if(is_string($event['requestId']??null)&&is_array($event['metric']??null))
            $reconciled[$event['requestId']]=$event['metric'];
    }
    $total=0.0;$reserve=0.0;$metrics=array();$pending=null;
    $completed=0;$attempted=0;
    $usage=array_fill_keys(array('inputTokens','outputTokens','cacheReadTokens','cacheWriteTokens'),0);
    $bounded=$known=is_array($rows);
    $account=static function(array $metric)use(&$total,&$reserve,&$metrics,&$usage,&$known,&$bounded,$includeMetrics):void {
        $total+=(float)($metric['estimatedCostUsd']??0);
        if($includeMetrics)$metrics[]=$metric;
        foreach($usage as $key=>$_)$usage[$key]+=(int)($metric[$key]??0);
        $reported=in_array($metric['metering']??'',array('provider_reported','not_dispatched'),true);
        $known=$known&&$reported;
        $estimate=$metric['estimatedCostUsd']??null;$allowance=$metric['reservedCostUsd']??null;
        $bounded=$bounded&&is_numeric($estimate)&&$estimate>=0&&($reported||(is_numeric($allowance)&&$allowance>0));
        if(!$reported&&is_numeric($allowance)&&is_numeric($estimate))
            $reserve+=max(0,(float)($metric['unmeteredReserveUsd']??0),$allowance-$estimate);
    };
    foreach($rows??array() as $row) {
        $data=json_decode($row['payload'],true);
        if($row['event_type']==='agent_reconciled')continue;
        if($row['event_type']==='agent_start'){
            if($pending!==null)$account($pending);
            $pending=array('role'=>$data['role']??null,'task'=>$data['task']??null,'status'=>'interrupted',
                'estimatedCostUsd'=>0.0,'reservedCostUsd'=>$data['reservedCostUsd']??null,'metering'=>'unavailable');
            $attempted++;
            continue;
        }
        if($pending===null)$attempted++;
        $pending=null;
        $metric=$data['metric']??array();
        $requestId=$data['requestId']??'';
        if($row['event_type']==='agent_failure'&&isset($reconciled[$requestId])){
            $metric=$reconciled[$requestId];
            unset($reconciled[$requestId]);
            $completed++;
        }elseif($row['event_type']==='agent_complete')$completed++;
        $account($metric);
    }
    if($pending!==null)$account($pending);
    return array('estimatedCostUsd'=>round($total,6),'meteringComplete'=>$known,'usage'=>$usage,'completedCalls'=>$completed,
        'attemptedCalls'=>$attempted,'unmeteredReserveUsd'=>$reserve,'costBounded'=>$bounded)+
        ($includeMetrics?array('metrics'=>$metrics):array());
}

function syndamorph_job_resume_calls(int $id) {
    global $wpdb;
    list($jobs,$events)=syndamorph_history_tables();
    $rows=$wpdb->get_results($wpdb->prepare(
        "SELECT event_type,payload FROM $events WHERE job_id=%d AND event_type IN ('agent_start','agent_delta','agent_complete','agent_failure','agent_reconciled') ORDER BY id ASC",$id),ARRAY_A);
    if(!is_array($rows))return new WP_Error('sm_resume_archive','Could not read archived model calls.');
    return syndamorph_job_resume_call_records($rows);
}

function syndamorph_job_resume_call_records(array $rows) {
    $calls=array();$current=null;
    foreach($rows as $row){
        $data=json_decode($row['payload'],true);
        if(!is_array($data))continue;
        if($row['event_type']==='agent_reconciled'&&is_string($data['text']??null)&&strlen($data['text'])<=120000){
            $calls[]=array_intersect_key($data,array_flip(array('role','task','text','metric')));
            continue;
        }
        if($row['event_type']==='agent_failure'&&($data['role']??null)===($current['role']??null)&&
            ($data['task']??null)===($current['task']??null)){$current=null;continue;}
        if($row['event_type']==='agent_start')$current=array('role'=>$data['role']??'',
            'task'=>$data['task']??'','text'=>'');
        elseif($row['event_type']==='agent_delta' && is_array($current) &&
            ($data['role']??'')===$current['role']&&($data['task']??'')===$current['task']){
            $current['text'].=(string)($data['text']??'');
            if(strlen($current['text'])>120000)return new WP_Error('sm_resume_size','Archived response exceeds the safe replay limit.');
        }elseif($row['event_type']==='agent_complete'&&is_array($current)&&
            ($data['role']??'')===$current['role']&&($data['task']??'')===$current['task']){
            $current['metric']=$data['metric']??array();
            $calls[]=$current;$current=null;
        }
    }
    if($current!==null)return new WP_Error('sm_resume_incomplete','Previous model call did not finish; automatic continuation is unsafe.');
    return $calls;
}
function syndamorph_job_resume_take(string $role,string $task){
    if(!isset($GLOBALS['syndamorph_resume_calls']))return null;
    $calls=$GLOBALS['syndamorph_resume_calls'];
    $index=(int)($GLOBALS['syndamorph_resume_index']??0);
    if($index>=count($calls)){
        unset($GLOBALS['syndamorph_resume_suppress']);
        return null;
    }
    $saved=$calls[$index];
    $legacyQa=$saved['role']==='boss'&&$role==='validator'&&in_array($task,array('validation','revision_validation'),true);
    if((!$legacyQa&&$saved['role']!==$role)||$saved['task']!==$task)
        return new WP_Error('sm_resume_diverged','Replay call sequence differs from the paused checkpoint; no paid call was retried.',
            array('expectedRole'=>$saved['role'],'expectedTask'=>$saved['task'],'actualRole'=>$role,'actualTask'=>$task));
    $GLOBALS['syndamorph_resume_index']=$index+1;
    // Keep historical events suppressed until the NEXT uncached operation;
    // work between this reply and the next call has already been recorded.
    return $saved;
}

/** Read the most recent durable, private candidate. Older jobs may have only a working plan. */
function syndamorph_history_best_candidate(int $id) {
    global $wpdb;
    list($_,$events)=syndamorph_history_tables();
    $raw=$wpdb->get_var($wpdb->prepare(
        "SELECT payload FROM $events WHERE job_id=%d AND event_type='candidate_baseline' ORDER BY id DESC LIMIT 1",$id));
    if($raw===null)return null;
    $record=json_decode((string)$raw,true);
    $candidate=$record['candidate']??null;
    $identity=$candidate['identity']??null;
    if(!is_string($record['referenceHtml']??null)||!is_array($identity)||
        !is_int($identity['version']??null)||!is_int($identity['round']??null)||
        !is_array($candidate['plan']??null)||!is_string($candidate['artifact']['content']??null)||
        !is_string($candidate['artifact']['preview']??null)||!is_array($candidate['styles']??null)||
        !is_bool($candidate['bossApproved']??null)||!is_array($candidate['bossFindings']??null)||
        !is_array($candidate['issues']??null)||!is_array($candidate['metrics']??null)||
        !is_array($candidate['evidence']??null)||!is_array($candidate['comparison']??null)||
        !is_int($candidate['score']??null)||
        syndamorph_surgery_baseline_identity($candidate,hash('sha256',$record['referenceHtml']),
            $identity['version'],$identity['round'])!==$identity)
        return new WP_Error('sm_resume_baseline','The retained candidate could not be verified against its recorded identity.');
    return $record;
}

/** Persist the last valid native artifact with operator termination, not only its transient ID. */
function syndamorph_job_control_payload(int $id,string $format,string $status,string $message): array {
    $settings=syndamorph_models_settings();
    $account=syndamorph_history_account($id,true);
    $outputs=array();$artifact=null;
    if($format==='html'){
        $calls=syndamorph_job_resume_calls($id);
        if(is_array($calls))foreach($calls as $call){
            if($call['role']==='developer'&&$call['task']==='developer')$outputs['developer']=$call['text'];
        }
    }
    $referenceHtml=null;$quality=null;
    if($format==='gutenberg'){
        $savedBest=syndamorph_history_best_candidate($id);
        if(is_array($savedBest)){
            $candidate=$savedBest['candidate'];
            $artifact=$candidate['artifact'];
            $artifact['contentSha256']=$candidate['identity']['contentSha256'];
            $outputs['developer']=wp_json_encode($candidate['plan']);
            $referenceHtml=$savedBest['referenceHtml'];
            $quality=array('bestCandidate'=>$candidate['identity'],'score'=>$candidate['score'],
                'issues'=>$candidate['issues'],'pixelComparison'=>$candidate['comparison'],
                'evidence'=>array('native'=>$candidate['evidence']));
        }elseif(is_wp_error($savedBest)){
            $quality=array('terminationReason'=>$savedBest->get_error_code());
        }else{
            global $wpdb;
            list($_,$events)=syndamorph_history_tables();
            $raw=$wpdb->get_var($wpdb->prepare(
                "SELECT payload FROM $events WHERE job_id=%d AND event_type='working_plan' ORDER BY id DESC LIMIT 1",$id));
            $recorded=is_string($raw)?json_decode($raw,true):null;
            $workingId=$recorded['id']??'';
            $saved=is_string($workingId)?syndamorph_surgery_load($workingId):null;
            if(is_array($saved)&&is_array($saved['plan']??null)){
                $compiled=syndamorph_compile_block_plan(wp_json_encode($saved['plan']));
                if(!is_wp_error($compiled)){
                    $artifact=$compiled;$outputs['developer']=wp_json_encode($saved['plan']);
                }
            }
        }
    }
    return array('status'=>$status,'controlAction'=>$status,'message'=>$message,
        'outputType'=>$format,'model'=>(string)($settings['model']??''),
        'artifact'=>$artifact,'referenceHtml'=>$referenceHtml,'outputs'=>$outputs,'checks'=>$artifact['checks']??array(),
        'quality'=>$quality,
        'stageStatus'=>array('browserQa'=>'pending','wordpressEditor'=>'pending'),
        'usage'=>$account['usage'],'agentMetrics'=>$account['metrics'],
        'estimatedCostUsd'=>$account['estimatedCostUsd'],'unmeteredReserveUsd'=>$account['unmeteredReserveUsd'],
        'meteringComplete'=>$account['meteringComplete'],'completedCalls'=>$account['completedCalls'],
        'attemptedCalls'=>$account['attemptedCalls'],'elapsedMs'=>0,'published'=>false,
        'resumeAvailable'=>$status==='paused');
}
function syndamorph_job_control_gate() {
    $id=(int)($GLOBALS['syndamorph_active_job_id']??0);
    $action=syndamorph_job_control_requested($id);
    return $action!==''?new WP_Error('sm_team_'.$action,
        $action==='pause'?'Production paused at a safe operation boundary.':($action==='stop'?'Production stopped at a safe operation boundary.':
            'Production aborted at a safe operation boundary.'),
        array('controlAction'=>$action,'stage'=>'operator_control','jobId'=>$id)):null;
}

function syndamorph_history_summary( array $row ): array {
    $status = $row['status'];
    if ( 'running' === $status && strtotime( $row['updated_at'] . ' UTC' ) < time() - 1500 ) { $status = 'interrupted'; }
    return array(
        'id' => (int) $row['id'], 'jobId' => syndamorph_history_label( $row['category'], (int) $row['sequence_no'] ),
        'category' => $row['category'], 'title' => $row['title'], 'status' => $status,
        'createdAt' => $row['created_at'] . 'Z', 'updatedAt' => $row['updated_at'] . 'Z',
    );
}

add_action( 'rest_api_init', static function (): void {
    $permission = static function (): bool { return current_user_can( 'manage_options' ); };
    register_rest_route( 'syndamorph/v1', '/history', array(
        'methods' => 'GET', 'permission_callback' => $permission,
        'callback' => static function ( WP_REST_Request $request ) {
            global $wpdb;
            if ( ! syndamorph_history_install() ) { return new WP_Error( 'sm_history_unavailable', 'Archive unavailable.', array( 'status' => 503 ) ); }
            list( $jobs ) = syndamorph_history_tables();
            $page = max( 1, min( 100000, (int) $request->get_param( 'page' ) ) );
            $type = (string) $request->get_param( 'category' );
            $query = mb_substr( (string) $request->get_param( 'q' ), 0, 200 );
            $sorts = array( 'newest' => 'id DESC', 'oldest' => 'id ASC', 'title' => 'title ASC,id DESC', 'id' => 'category ASC,sequence_no ASC', 'status' => 'status ASC,id DESC' );
            $order = $sorts[ (string) $request->get_param( 'sort' ) ] ?? $sorts['newest'];
            $where = '1=1';
            if ( in_array( $type, array( 'GEN', 'REF' ), true ) ) { $where .= $wpdb->prepare( ' AND category=%s', $type ); }
            if ( '' !== $query ) {
                $like = '%' . $wpdb->esc_like( $query ) . '%';
                $where .= $wpdb->prepare( " AND (title LIKE %s OR CONCAT(category,'-',LPAD(sequence_no,6,'0')) LIKE %s)", $like, $like );
            }
            $total = $wpdb->get_var( "SELECT COUNT(*) FROM $jobs WHERE $where" );
            if ( null === $total ) { return new WP_Error( 'sm_history_read', 'Could not count history.', array( 'status' => 503 ) ); }
            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT id,category,sequence_no,title,status,created_at,updated_at FROM $jobs WHERE $where ORDER BY $order LIMIT 51 OFFSET %d", ( $page - 1 ) * 50 ), ARRAY_A );
            if ( ! is_array( $rows ) ) { return new WP_Error( 'sm_history_read', 'Could not read history.', array( 'status' => 503 ) ); }
            return rest_ensure_response( array(
                'jobs' => array_map( 'syndamorph_history_summary', array_slice( $rows, 0, 50 ) ),
                'more' => count( $rows ) > 50,
                'total' => (int) $total,
                'perPage' => 50,
                'totalPages' => max( 1, (int) ceil( (int) $total / 50 ) ),
            ) );
        },
    ) );
    register_rest_route('syndamorph/v1','/history/(?P<id>[0-9]+)/control',array(
        'methods'=>'POST','permission_callback'=>$permission,
        'callback'=>static function(WP_REST_Request $request){
            global $wpdb;
            $id=(int)$request['id'];$action=(string)$request->get_param('action');
            if(!in_array($action,array('pause','stop','abort'),true))
                return new WP_Error('sm_control_unsupported','Unsupported production control action.',array('status'=>400));
            list($jobs)=syndamorph_history_tables();
            $row=$wpdb->get_row($wpdb->prepare("SELECT id,status,category FROM $jobs WHERE id=%d",$id),ARRAY_A);
            if(!$row||$row['category']!=='GEN')
                return new WP_Error('sm_control_unknown','Unknown production job.',array('status'=>404));
            $staged=$row['status']==='verification_pending'&&in_array($action,array('stop','abort'),true);
            if($row['status']!=='running'&&!$staged)
                return new WP_Error('sm_control_terminal','This job cannot accept the requested production control.',array('status'=>409));
            $existing=syndamorph_job_control_requested($id);
            if($existing!=='')return rest_ensure_response(array('action'=>$existing,'state'=>'requested','id'=>$id));
            update_option('syndamorph_job_control_'.$id,$action,false);
            syndamorph_history_append($id,'control_requested',array('action'=>$action,'state'=>'requested'));
            return rest_ensure_response(array('action'=>$action,'state'=>'requested','id'=>$id));
        }
    ));
    register_rest_route('syndamorph/v1','/history/(?P<id>[0-9]+)/reinspect-reference',array(
        'methods'=>'POST','permission_callback'=>$permission,
        'callback'=>static function(WP_REST_Request $request){
            if($request->get_param('check')==='native-host')
                return syndamorph_history_recheck_native_host((int)$request['id']);
            global $wpdb;
            list($jobs,$events)=syndamorph_history_tables();
            $id=(int)$request['id'];
            $raw=$wpdb->get_var($wpdb->prepare(
                "SELECT e.payload FROM $events e INNER JOIN $jobs j ON j.id=e.job_id
                 WHERE j.id=%d AND j.category='GEN' AND j.status IN ('failed','uncompleted','needs_review')
                   AND e.event_type IN ('job_error','job_complete') ORDER BY e.id DESC LIMIT 1",$id));
            $failure=is_string($raw)?json_decode($raw,true):null;
            if(($failure['quality']['continuousResponsive']['status']??null)==='pending'){
                $effective=syndamorph_history_responsive_result($id,$failure);
                if($effective['quality']['continuousResponsive']['status']!=='pending')
                    return rest_ensure_response(array('inspected'=>true,'responsive'=>$effective['quality']['continuousResponsive'],
                        'status'=>$effective['status'],'aiCalls'=>0));
                $result=syndamorph_native_responsive_recheck($failure);
                if(is_wp_error($result))return $result;
                $current=syndamorph_history_latest($id,'job_complete');
                if(($current['artifact']['contentSha256']??null)!==$result['artifactSha256']||
                    hash('sha256',$current['artifact']['preview']??'')!==$result['previewSha256']||
                    ($current['quality']['continuousResponsive']['status']??null)!=='pending')
                    return new WP_Error('sm_responsive_checkpoint','The archived candidate changed during reinspection.',array('status'=>409));
                syndamorph_history_append($id,$result['status']==='pending'?'native_responsive_attempt':'native_responsive_recheck',$result);
                $effective=syndamorph_history_responsive_result($id,$current);
                return rest_ensure_response(array('inspected'=>$result['status']!=='pending','responsive'=>$result,
                    'status'=>$effective['status'],'aiCalls'=>0));
            }
            $checkpoint=$failure['referenceCheckpoint']??null;
            if(!is_string($checkpoint))
                return new WP_Error('sm_inspect_checkpoint_missing','This job has no saved inspection reference.',array('status'=>404));
            require_once __DIR__.'/production-inspection.php';
            $result=syndamorph_inspection_recheck($checkpoint);
            return is_wp_error($result)?$result:rest_ensure_response($result);
        }
    ));
    register_rest_route('syndamorph/v1','/learning',array(
        'methods'=>'GET','permission_callback'=>$permission,
        'callback'=>static function(){return rest_ensure_response(syndamorph_learning_snapshot());}
    ));
    register_rest_route('syndamorph/v1','/learning/(?P<id>[a-f0-9]{64})',array(
        'methods'=>'POST','permission_callback'=>$permission,
        'callback'=>static function(WP_REST_Request $request){
            $action=(string)$request->get_param('operation');
            if(!in_array($action,array('disable','enable','delete'),true)||!syndamorph_learning_manage((string)$request['id'],$action))
                return new WP_Error('sm_learning_manage','Unknown lesson or operation.',array('status'=>400));
            return rest_ensure_response(syndamorph_learning_snapshot());
        }
    ));
    register_rest_route('syndamorph/v1','/learning/bootstrap',array(
        'methods'=>'POST','permission_callback'=>$permission,
        'callback'=>static function(){
            global $wpdb;
            list($jobs,$events)=syndamorph_history_tables();
            // Read bounded compiler receipts. A later visual or editor failure
            // cannot revoke a completed compiler verification.
            $rows=$wpdb->get_results("SELECT e.job_id,e.payload FROM $events e INNER JOIN $jobs j ON j.id=e.job_id WHERE j.category='GEN' AND e.event_type='schema_repair' ORDER BY e.id DESC LIMIT 1200",ARRAY_A);
            if(!is_array($rows))return new WP_Error('sm_learning_archive','Archive unavailable.',array('status'=>503));
            $grouped=array();
            foreach(array_reverse($rows) as $row){
                $id=(int)$row['job_id'];
                $grouped[$id][]=array('type'=>'schema_repair','data'=>json_decode($row['payload'],true));
            }
            $learned=0;
            foreach($grouped as $job=>$eventsForJob)$learned+=syndamorph_learning_bootstrap($eventsForJob,(string)$job);
            return rest_ensure_response(array('scannedJobs'=>count($grouped),'verifiedLessons'=>$learned,'snapshot'=>syndamorph_learning_snapshot()));
        }
    ));
    // Source Import is currently deterministic. Preserve its input separately
    // from AI events; no provider is contacted by these endpoints.
    register_rest_route( 'syndamorph/v1', '/history/reference', array(
        'methods' => 'POST', 'permission_callback' => $permission,
        'callback' => static function ( WP_REST_Request $request ) {
            $context = $request->get_param( 'reference' );
            if ( is_string( $context ) ) { $context = json_decode( $context, true ); }
            if ( ! is_array( $context ) || ! in_array( $context['kind'] ?? '', array( 'url', 'html', 'package' ), true ) ) {
                return new WP_Error( 'sm_history_reference', 'Invalid reference.', array( 'status' => 400 ) );
            }
            $files = $request->get_file_params();
            // Multipart requests contain the original ZIP and JSON metadata.
            if ( 'package' === $context['kind'] ) {
                $file = $files['package'] ?? null;
                if ( ! is_array( $file ) || UPLOAD_ERR_OK !== $file['error'] || $file['size'] > 32 * 1024 * 1024 ||
                    ! is_uploaded_file( $file['tmp_name'] ) ) {
                    return new WP_Error( 'sm_history_reference', 'Original ZIP is required for archive.', array( 'status' => 400 ) );
                }
                $bytes = file_get_contents( $file['tmp_name'] );
                if ( false === $bytes ) { return new WP_Error( 'sm_history_reference', 'Cannot read ZIP.', array( 'status' => 400 ) ); }
                $context['package'] = array( 'filename' => sanitize_file_name( $file['name'] ), 'sha256' => hash( 'sha256', $bytes ), 'base64' => base64_encode( $bytes ) );
            }
            return syndamorph_history_create( 'REF', (string) $request->get_param( 'title' ), array( 'workflow' => 'source-import', 'reference' => $context ) );
        },
    ) );
    register_rest_route( 'syndamorph/v1', '/history/(?P<id>[0-9]+)/reference-event', array(
        'methods' => 'POST', 'permission_callback' => $permission,
        'callback' => static function ( WP_REST_Request $request ) {
            global $wpdb;
            list( $jobs ) = syndamorph_history_tables();
            $id = (int) $request['id'];
            $type = (string) $request->get_param( 'type' );
            $data = $request->get_param( 'data' );
            if ( ! in_array( $type, array( 'reference_page', 'job_complete', 'job_error', 'reference_saved' ), true ) || ! is_array( $data ) ||
                'REF' !== $wpdb->get_var( $wpdb->prepare( "SELECT category FROM $jobs WHERE id=%d AND context NOT LIKE %s", $id, '%"workflow":"source-scope-v1"%' ) ) ) {
                return new WP_Error( 'sm_history_reference', 'Invalid reference event.', array( 'status' => 400 ) );
            }
            try { syndamorph_history_append( $id, $type, $data ); }
            catch ( Throwable $error ) { return new WP_Error( 'sm_history_write', 'Could not record reference event.', array( 'status' => 503 ) ); }
            return rest_ensure_response( array( 'recorded' => true ) );
        },
    ) );
    // Recompile only the archived best plan. Keep original evidence immutable.
    register_rest_route('syndamorph/v1','/history/(?P<id>[0-9]+)/recompile-native',array(
        'methods'=>'POST','permission_callback'=>$permission,
        'callback'=>static function(WP_REST_Request $request){
            global $wpdb;
            list($jobs,$events)=syndamorph_history_tables();
            $id=(int)$request['id'];
            $job=$wpdb->get_row($wpdb->prepare("SELECT category,status,context FROM $jobs WHERE id=%d",$id),ARRAY_A);
            if(!$job||$job['category']!=='GEN'||!in_array($job['status'],array('needs_review','uncompleted'),true))
                return new WP_Error('sm_recompile_status','Job is not eligible for recovery.',array('status'=>409));
            $raw=$wpdb->get_var($wpdb->prepare("SELECT payload FROM $events WHERE job_id=%d AND event_type='job_complete' ORDER BY id DESC LIMIT 1",$id));
            $final=is_string($raw)?json_decode($raw,true):null;
            $old=$final['artifact']['content']??null;
            $plan=$final['outputs']['developer']??null;
            $checksum=(string)$request->get_param('contentSha256');
            if(($final['outputType']??'')!=='gutenberg'||!is_string($old)||!is_string($plan)||!hash_equals(hash('sha256',$old),$checksum))
                return new WP_Error('sm_recompile_plan','Archived native plan missing or artifact changed. Reopen History.',array('status'=>409));
            require_once __DIR__.'/production-block-plan.php';
            $artifact=syndamorph_compile_block_plan($plan);
            if(is_wp_error($artifact))return $artifact;
            $artifact['contentSha256']=hash('sha256',$artifact['content']);
            if(hash_equals($checksum,$artifact['contentSha256']) && $artifact['preview']===$final['artifact']['preview'])
                return rest_ensure_response(array('artifact'=>$artifact,'changed'=>false));
            // Old QA remains historical evidence. Recovery requires fresh browser
            // inspection before completion, and never silently promotes a job.
            require_once __DIR__.'/production-collaboration.php';
            $reference=$final['referenceHtml']??null;
            if(!is_string($reference))return new WP_Error('sm_recompile_reference','Archived reference unavailable.',array('status'=>409));
            $context=json_decode($job['context']??'',true);
            $viewports=syndamorph_collab_viewports($context['brief']??'');
            if(is_wp_error($viewports))return $viewports;
            $ref=syndamorph_collab_inspect($reference,$viewports);
            $native=syndamorph_collab_inspect($artifact['preview'],$viewports);
            if(is_wp_error($ref)||is_wp_error($native)) {
                $error=is_wp_error($ref)?$ref:$native;
                return new WP_Error($error->get_error_code(),$error->get_error_message(),
                    array('status'=>503,'inspection'=>syndamorph_inspection_diagnostic($error)));
            }
            $comparison=syndamorph_collab_compare($ref,$native);
            if(is_wp_error($comparison))return $comparison;
            $decoded=json_decode(syndamorph_native_json_text($plan),true);
            $issues=array_merge(syndamorph_collab_block_issues($artifact),syndamorph_collab_evidence($ref,$native),
                syndamorph_collab_style_findings($ref,$native,$decoded),
                syndamorph_visual_geometry_issues(syndamorph_visual_metrics($ref,$native,$decoded)));
            // Keep outstanding original model issues; a deterministic recompile
            // cannot assert that a previous visual judgment has been resolved.
            foreach($final['quality']['issues']??array() as $issue)if(($issue['source']??'')==='model')$issues[]=$issue;
            $issues=syndamorph_issue_merge($issues);
            $final['artifact']=$artifact;
            $final['checks']=$artifact['checks'];
            $final['quality']['issues']=$issues;
            $final['quality']['score']=syndamorph_issue_score($issues);
            $final['quality']['scoringVersion']=2;
            $final['quality']['viewportWidths']=$viewports;
            $final['quality']['pixelComparison']=$comparison;
            $final['quality']['evidence']=array('reference'=>$ref,'native'=>$native);
            $final['quality']['nativeEditorVerified']=false;
            // Fresh model-based visual approval is not implied by a recompile.
            $final['quality']['visionInspected']=false;
            $final['quality']['browserInspected']=true;
            $final['quality']['terminationReason']='recompiled_requires_visual_review';
            $final['status']='needs_review';
            try{
                syndamorph_history_append($id,'native_recompiled',array('previousSha256'=>$checksum,'contentSha256'=>$artifact['contentSha256'],'aiCalls'=>0));
                syndamorph_history_append($id,'job_complete',$final);
            }catch(Throwable $error){return new WP_Error('sm_history_write','Could not archive recovered artifact.',array('status'=>503));}
            return rest_ensure_response(array('artifact'=>$artifact,'changed'=>true,'issues'=>$issues));
        },
    ));
    register_rest_route( 'syndamorph/v1', '/history/(?P<id>[0-9]+)/validate-native', array(
        'methods' => 'POST', 'permission_callback' => $permission,
        'callback' => static function ( WP_REST_Request $request ) {
            global $wpdb;
            list($jobs,$events)=syndamorph_history_tables();
            $id=(int)$request['id'];
            $checksum=(string)$request->get_param('contentSha256');
            $count=(int)$request->get_param('blockCount');
            $deliveryEvidence=$request->get_param('deliveryEvidenceSha256');
            if(is_string($deliveryEvidence)&&preg_match('/^[a-f0-9]{64}$/D',$deliveryEvidence)){
                $valid=$request->get_param('valid');
                $kind=(string)$request->get_param('failureKind');
                if(!is_bool($valid)||!preg_match('/^[a-f0-9]{64}$/D',$checksum)||($valid&&($count<1||$count>200)))
                    return new WP_Error('sm_native_validation','Invalid native delivery receipt.',array('status'=>400));
                if(!in_array($kind,array('registry','parser','serialization','unknown'),true))$kind='unknown';
                return syndamorph_history_submit_delivery_editor($id,$checksum,$deliveryEvidence,$valid,$count,$kind);
            }
            $job=$wpdb->get_row($wpdb->prepare("SELECT category,status FROM $jobs WHERE id=%d",$id),ARRAY_A);
            $final=syndamorph_history_latest($id,'job_complete');
            if($deliveryEvidence!==null||($job['status']??null)==='verification_pending'||isset($final['deliveryVerification']))
                return new WP_Error('sm_delivery_stale','The current delivery checkpoint requires a valid evidence checksum.',array('status'=>409));
            if(false===$request->get_param('valid')){
                if(!$job||$job['category']!=='GEN'||!is_string($final['artifact']['content']??null)||!hash_equals(hash('sha256',$final['artifact']['content']),$checksum))
                    return new WP_Error('sm_native_validation','Invalid archived artifact.',array('status'=>409));
                $kind=(string)$request->get_param('failureKind');
                if(!in_array($kind,array('registry','parser','serialization','unknown'),true))$kind='unknown';
                $block=(string)$request->get_param('blockName');
                if(!preg_match('~^core/[a-z-]+$~D',$block)&&$block!=='syndamorph/tabs')$block='';
                try{syndamorph_history_append($id,'editor_validation',array('passed'=>false,'contentSha256'=>$checksum,'failureKind'=>$kind,'blockName'=>$block,'verifiedLesson'=>false));syndamorph_editor_learning_observe($id,$checksum,$kind,$block);}
                catch(Throwable $error){return new WP_Error('sm_history_write','Could not record editor failure.',array('status'=>503));}
                return rest_ensure_response(array('status'=>$job['status'],'recorded'=>true));
            }
            if(!preg_match('/^[a-f0-9]{64}$/D',$checksum) || $count<1 || $count>200 || true!==$request->get_param('valid'))
                return new WP_Error('sm_native_validation','Invalid native editor verification.',array('status'=>400));
            if(!$job || $job['category']!=='GEN' || !in_array($job['status'],array('needs_review','completed','uncompleted'),true))
                return new WP_Error('sm_native_validation','Job is not eligible for completed status.',array('status'=>409));
            if(!is_array($final) || ($final['outputType']??'')!=='gutenberg' ||
                !is_string($final['artifact']['content']??null) ||
                !hash_equals(hash('sha256',$final['artifact']['content']),$checksum))
                return new WP_Error('sm_native_validation','Artifact or quality evidence is not eligible for completion.',array('status'=>409));
            $final=syndamorph_history_responsive_result($id,$final);
            $parsed=parse_blocks($final['artifact']['content']);
            $actual=0;
            $verify=static function(array $nodes) use (&$verify,&$actual): bool {
                foreach($nodes as $node) {
                    $name=$node['blockName']??null;
                    if(!is_string($name)||(!str_starts_with($name,'core/')&&$name!=='syndamorph/tabs'))return false;
                    if($name==='syndamorph/tabs'&&(!WP_Block_Type_Registry::get_instance()->is_registered($name)||
                        syndamorph_tabs_decode($node['attrs']['panelData']??null)===null))return false;
                    $actual++;
                    if($actual>200 || !$verify($node['innerBlocks']??array()))return false;
                }
                return true;
            };
            if(!is_array($parsed) || !$verify($parsed) || $actual!==$count)
                return new WP_Error('sm_native_validation','Native block structure differs from the registered editor result.',array('status'=>422));
            $context=json_decode((string)$wpdb->get_var($wpdb->prepare("SELECT context FROM $jobs WHERE id=%d",$id)),true);
            $source=$context['sourceEvidence']??null;
            $sourceQa=$final['sourceQuality']??null;
            $sourceEligible=$source===null || (is_array($sourceQa)&&isset($sourceQa['issues'])&&!$sourceQa['issues'] &&
                ($sourceQa['artifactSha256']??null)===$checksum &&
                ($sourceQa['identity']??null)===syndamorph_production_source_identity($source));
            $eligible=$sourceEligible && syndamorph_history_delivery_ready($final,$checksum) &&
                syndamorph_functional_acceptance($final,$checksum) &&
                syndamorph_design_host_acceptance($final,$checksum) &&
                syndamorph_native_responsive_acceptance($final,$checksum) &&
                empty($final['quality']['issues']) && !empty($final['quality']['visionInspected']) && !empty($final['quality']['browserInspected']);
            if(isset($final['sourceAcceptance']))$eligible=$eligible&& !empty($final['sourceAcceptance']['passed']) &&
                !empty($final['quality']['bossApproved'])&&hash_equals((string)($final['sourceAcceptance']['artifactSha256']??''),$checksum);
            $status=$eligible?'completed':$job['status'];
            $recoveryRaw=$wpdb->get_var($wpdb->prepare("SELECT payload FROM $events WHERE job_id=%d AND event_type='native_recompiled' ORDER BY id DESC LIMIT 1",$id));
            $recovery=is_string($recoveryRaw)?json_decode($recoveryRaw,true):null;
            try {
                syndamorph_history_append($id,'editor_validation',array('passed'=>true,'contentSha256'=>$checksum,'blockCount'=>$count,'completionEligible'=>$eligible));
                if(($recovery['contentSha256']??'')===$checksum && is_string($recovery['previousSha256']??null))
                    syndamorph_editor_learning_confirm($id,$recovery['previousSha256'],$checksum);
            }
            catch(Throwable $error){return new WP_Error('sm_history_write','Editor verification could not be archived.',array('status'=>503));}
            return rest_ensure_response(array('status'=>$status,'recorded'=>true));
        },
    ) );
    register_rest_route( 'syndamorph/v1', '/history/(?P<id>[0-9]+)/export-receipt', array(
        'methods' => 'POST', 'permission_callback' => $permission,
        'callback' => static function ( WP_REST_Request $request ) {
            global $wpdb;
            list( $jobs ) = syndamorph_history_tables();
            $url_params = $request->get_url_params();
            $id = (int) $url_params['id'];
            $mode = (string) $request->get_param( 'mode' );
            // Route ID identifies the job; use the JSON body for the saved object.
            $json = $request->get_json_params();
            $post_id = (int) ( $json['id'] ?? 0 );
            $post = get_post( $post_id );
            $job = $wpdb->get_row( $wpdb->prepare( "SELECT category,status FROM $jobs WHERE id=%d", $id ), ARRAY_A );
            if ( ! $job || 'GEN' !== $job['category'] || ! in_array( $job['status'], array( 'completed', 'needs_review', 'uncompleted' ), true ) ||
                ! in_array( $mode, array( 'draft', 'pattern' ), true ) || ! $post || ! current_user_can( 'edit_post', $post_id ) ||
                ( 'draft' === $mode && ( 'page' !== $post->post_type || 'draft' !== $post->post_status ) ) ||
                ( 'pattern' === $mode && ( 'wp_block' !== $post->post_type || 'unsynced' !== get_post_meta( $post_id, 'wp_pattern_sync_status', true ) ) ) ) {
                return new WP_Error( 'sm_history_export', 'Invalid job export receipt.', array( 'status' => 400 ) );
            }
            try { syndamorph_history_append( $id, 'export_receipt', array( 'mode' => $mode, 'id' => $post_id ) ); }
            catch ( Throwable $error ) { return new WP_Error( 'sm_history_write', 'Could not record export receipt.', array( 'status' => 503 ) ); }
            return rest_ensure_response( array( 'recorded' => true ) );
        },
    ) );
    register_rest_route( 'syndamorph/v1', '/history/(?P<id>[0-9]+)', array(
        'methods' => 'GET', 'permission_callback' => $permission,
        'callback' => static function ( WP_REST_Request $request ) {
            global $wpdb;
            list( $jobs, $events ) = syndamorph_history_tables();
            $id = (int) $request['id'];
            $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $jobs WHERE id=%d", $id ), ARRAY_A );
            if ( ! $row ) { return new WP_Error( 'sm_history_missing', 'Job not found.', array( 'status' => 404 ) ); }
            $records = $wpdb->get_results( $wpdb->prepare( "SELECT event_type,payload,created_at FROM $events WHERE job_id=%d AND event_type NOT IN ('candidate_baseline','validation_checkpoint','scope_source','scope_page_source','delivery_evidence_recovered') ORDER BY id ASC", $id ), ARRAY_A );
            if ( ! is_array( $records ) ) { return new WP_Error( 'sm_history_read', 'Could not read job events.', array( 'status' => 503 ) ); }
            return rest_ensure_response( array_merge( syndamorph_history_summary( $row ), array(
                'context' => json_decode( $row['context'], true ),
                'events' => array_map( static fn( $e ) => array( 'type' => $e['event_type'], 'data' => json_decode( $e['payload'], true ), 'at' => $e['created_at'] . 'Z' ), $records ),
            ) ) );
        },
    ) );
} );
