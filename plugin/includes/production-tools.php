<?php
require_once __DIR__.'/production-settings.php';
/** Explicit shared tool surface for the AI Production Team. Orchestrator owns calls. */
if(!defined('ABSPATH'))exit;
require_once __DIR__.'/production-touch.php';
require_once __DIR__.'/production-design-evidence.php';
require_once __DIR__.'/production-inspection-surgery.php';
require_once __DIR__.'/production-evidence.php';
require_once __DIR__.'/syndakit-agent-tools.php';
/** Runtime tool grants are per-role, not per-artifact. */
function syndamorph_production_tool_grants(string $role): array {
    $grants=array(
        'boss'=>array('playwright.inspect','artifact.source','playwright.compare','playwright.crop','playwright.touch'),
        'designer'=>array('playwright.inspect','artifact.source','playwright.compare','playwright.crop'),
        'developer'=>array('playwright.inspect','artifact.source','playwright.compare','playwright.crop','compiler.validate','compiler.patch'),
        'validator'=>array('playwright.inspect','artifact.source','playwright.compare','playwright.crop')
    )[$role]??array();
    if(in_array($role,array('boss','designer','developer'),true))$grants[]='syndakit.match';
    return $grants;
}
function syndamorph_production_tool(string $role,string $name,array $args) {
    if(!in_array($name,syndamorph_production_tool_grants($role),true))
        return new WP_Error('sm_tool_denied','Requested tool is not granted to this role.');
    switch($name){
        case 'playwright.inspect':
            $html=$args['html']??null;
            $viewports=$args['viewports']??array(1440,768,375);
            if(!is_string($html)||!is_array($viewports))return syndamorph_inspection_failure('request_invalid');
            $build=null;
            $capabilities=isset($GLOBALS['syndamorph_production_renderer_build'])
                ?SYNDAMORPH_NATIVE_INSPECTION_CAPABILITIES:array();
            $result=syndamorph_collab_inspect($html,$viewports,$build,null,null,null,$capabilities);
            if(!is_wp_error($result)&&$build!==null&&isset($GLOBALS['syndamorph_production_renderer_build'])&&
                $build!==$GLOBALS['syndamorph_production_renderer_build'])
                return syndamorph_inspection_failure('protocol_mismatch',array('rendererBuild'=>$build,'previousRendererBuild'=>$GLOBALS['syndamorph_production_renderer_build']));
            return $result;
        case 'playwright.compare':
            if(!is_array($args['reference']??null)||!is_array($args['native']??null))
                return new WP_Error('sm_tool_input','Comparison requires both evidence sets.');
            return syndamorph_collab_compare($args['reference'],$args['native']);
        case 'playwright.crop':
            if(!is_array($args['reference']??null)||!is_array($args['native']??null)||!is_array($args['texts']??null))
                return new WP_Error('sm_tool_input','Crop requires evidence and a text selector.');
            $primary=$args['primary']??null;
            if($primary!==null && (!is_int($primary) || !isset($args['reference'][$primary],$args['native'][$primary])))
                return new WP_Error('sm_tool_input','Crop viewport is not present in the evidence.');
            return syndamorph_collab_scoped_images($args['reference'],$args['native'],
                array_slice(array_filter($args['texts'],'is_string'),0,12),$primary);
        case 'compiler.validate':
            if(!is_array($args['plan']??null))return new WP_Error('sm_tool_input','Native plan missing.');
            return syndamorph_compile_block_plan(wp_json_encode($args['plan']));
        case 'compiler.patch':
            if(!is_array($args['plan']??null)||!is_array($args['patch']??null))
                return new WP_Error('sm_tool_input','Native plan and surgical patch required.');
            return syndamorph_surgery_apply($args['plan'],$args['patch']);
    }
    return new WP_Error('sm_tool_unknown','Unknown tool.');
}

/**
 * Global on-demand, read-only tool access. The orchestrator supplies artifacts;
 * agents cannot substitute URLs, markup, filesystem paths or write operations.
 */
function syndamorph_production_tool_catalog(string $role,array $artifacts=array()): array {
    $inspectionFields=syndamorph_inspection_surgery_allowed_fields();
    $channels=array_diff_key(syndamorph_evidence_channels(),array('source'=>true));
    $sourceTargets=array_keys(array_filter(array_intersect_key($artifacts,array('reference'=>true,'native'=>true)),'is_string'));
    if(is_array($artifacts['plan']??null))$sourceTargets[]='plan';
    $catalog=array(
        'playwright.inspect'=>array('purpose'=>'Inspect the indicated rendered artifact at the required viewports.',
            'readOnly'=>true,'targets'=>isset($artifacts['native'])?array('reference','native'):array('reference'),
            'evidenceId'=>'Optional exact stored observation ID for this target.','channels'=>array_map(static fn($channel)=>array_intersect_key($channel,array('type'=>true,'version'=>true)),$channels),
            'arguments'=>array('mode'=>array('auto','fresh','targeted'),'query'=>array(
                'selector'=>'simple DOM selector','node'=>'exact native plan component ID (not a DOM id)','width'=>$artifacts['viewports']??array(),
                'channels'=>array_keys($channels),'attributes'=>$inspectionFields['attributes'],
                'styles'=>$inspectionFields['styles'],'resolveAccessibleName'=>'boolean')),
            'input'=>'mode: auto (default), fresh (bypass cache), targeted (selector or node required). query: channels (list of listed channels), selector (simple tag, class, ID or tag.class/tag#id), node (exact native plan component ID, only when observed in native measurements), width (pinned viewport), attributes: '.implode(', ',$inspectionFields['attributes']).'; styles: '.implode(', ',$inspectionFields['styles']).'; resolveAccessibleName (DOM label references only). For actual Tab navigation or focus use channels: [keyboard]. Optional artifactSha256, artifactVersion and rendererBuild bind your request. Partial evidence is not a proof of absence.'),
        'playwright.compare'=>array('purpose'=>'Compare reference and native screenshots and metrics.','readOnly'=>true,'targets'=>array('reference','native')),
        'playwright.crop'=>array('purpose'=>'Extract targeted screenshot evidence.','readOnly'=>true,'targets'=>array('reference','native')),
        'compiler.validate'=>array('purpose'=>'Validate native Gutenberg plan.','readOnly'=>true,'targets'=>array('plan')),
        'compiler.patch'=>array('purpose'=>'Apply a validated native-block patch.','readOnly'=>false,'targets'=>array('plan')),
    );
    if($sourceTargets)$catalog['artifact.source']=array('purpose'=>'Look up literal bytes in a server-owned artifact.',
        'readOnly'=>true,'targets'=>$sourceTargets,'channel'=>'source','evidenceId'=>'Optional retained source observation ID.',
        'arguments'=>array('query'=>array('needle'=>'literal UTF-8 text','offset'=>'integer byte offset','length'=>'bounded positive byte length')),
        'input'=>'Optional artifactSha256 and artifactVersion. query: needle (exact literal), offset (byte offset), length (byte limit). An excerpt proves source text only. To verify behavior also inspect the applicable browser channel.');
    if(is_string($artifacts['sourceArchive']['runtimeSha256']??null)){
        $catalog['playwright.touch']=array('purpose'=>'Use a verified source snapshot identity to investigate local UI with external requests blocked.',
            'readOnly'=>true,'targets'=>array('source'),'widths'=>array(1440,768,375),
            'actions'=>array('click','hover','scroll','scroll-x','drag','resize'),
            'arguments'=>array('width'=>array(1440,768,375),'actions'=>'List of up to five actions using type and the documented target or gesture fields.'),
            'input'=>'Provide width and actions. Use an empty list to inventory controls. Click, hover, drag and scroll-x use a returned target ID. Use scroll-x only when permitsScrollX is true. Drag and scroll-x add dx, scroll adds dy, and resize adds width.');
    }
    if(!empty($artifacts['syndaKitRegistry']))$catalog['syndakit.match']=array(
        'purpose'=>'Check whether the admin-registered SyndaKit room-card adapter fits all required component interactions. Prefer it only when the result is prefer-adapter; this does not prove design fidelity or authorize insertion.',
        'readOnly'=>true,'targets'=>array('destination'),
        'example'=>array('name'=>'syndakit.match','target'=>'destination','reason'=>'Check all required room-card behavior.','required'=>array('dynamic-room-cards','responsive-card-carousel')),
        'requiredValues'=>array('dynamic-room-cards','responsive-card-carousel','linked-room-gallery','room-details','other'),
        'input'=>'Copy the complete example and put required at the toolRequest root, not in reason. Include all observed requirements. Use other when unsupported or uncertain. A saved Gutenberg fallback and normal QA remain mandatory.');
    // Only advertise executable on-demand adapters. Other shared tools are
    // still invoked directly by the orchestrator during their owning phases.
    return array_intersect_key($catalog,array_flip(array('playwright.inspect','artifact.source','compiler.validate','playwright.touch','syndakit.match')),
        array_flip(syndamorph_production_tool_grants($role)));
}
function syndamorph_production_tool_evidence(array $samples,string $reason='',array $query=array(),array $identity=array(),array $interaction=array()): array {
    return array('reason'=>$reason,'source'=>'playwright.computed',
        'viewports'=>syndamorph_evidence_project($samples,$identity+syndamorph_evidence_identity(),
            array('profile'=>'tool','query'=>$query,'interaction'=>$interaction)));
}
/**
 * Per-job cache-first invocation. Shared across roles by artifact+tool identity,
 * with bounded calls and audit receipts. No model can supply executable HTML.
 */
function syndamorph_production_tool_request(string $role,array $request,array $artifacts,
    ?callable $on_event=null) {
    $name=$request['name']??null;
    $reason=$request['reason']??null;
    $target=$request['target']??null;
    // A diagnostic question may be detailed (GEN-000017 used 473 bytes).
    // Validate a generous hard ceiling, then cap archived/prompt-visible text.
    if(!is_string($name)||$name==='')return syndamorph_tool_input_error('name','Use a registered tool name.');
    if(!is_string($target)||$target==='')return syndamorph_tool_input_error('target','Use a server-owned target for the requested tool.');
    if(!is_string($reason)||strlen(trim($reason))<8||strlen($reason)>syndamorph_production_setting('tool_reason_bytes'))
        return syndamorph_tool_input_error('reason',
            'Supply a diagnostic reason (8-'.syndamorph_production_setting('tool_reason_bytes').' bytes).');
    $reason=mb_strcut(trim($reason),0,syndamorph_production_setting('tool_record_reason_bytes'),'UTF-8');
    $catalog=syndamorph_production_tool_catalog($role,$artifacts);
    if(!isset($catalog[$name])||!($catalog[$name]['readOnly']??false)||
        !in_array($target,$catalog[$name]['targets'],true))
        return new WP_Error('sm_tool_denied','Requested tool or target is unavailable to this agent.');
    if($name==='syndakit.match'){
        if(!array_key_exists('required',$request)&&isset($request['arguments'])&&is_array($request['arguments'])&&
            array_keys($request['arguments'])===array('required')){
            $request['required']=$request['arguments']['required'];
            unset($request['arguments']);
        }
        $requirements=$request['required']??null;
        $valid=array('dynamic-room-cards','responsive-card-carousel','linked-room-gallery','room-details','other');
        if(array_diff(array_keys($request),array('name','reason','target','required'))||!is_array($requirements)||
            !array_is_list($requirements)||count($requirements)<1||count($requirements)>count($valid)||
            array_filter($requirements,static fn($item)=>!is_string($item)||!in_array($item,$valid,true))||
            count(array_unique($requirements))!==count($requirements))
            return syndamorph_tool_input_error('required','Put required at the toolRequest root, e.g. "required":["dynamic-room-cards","responsive-card-carousel"]. Include all observed requirements.');
        $snapshot=$artifacts['syndaKitRegistry'];
        $result=syndamorph_syndakit_agent_match($snapshot,$requirements);
        $receipt=array('tool'=>$name,'role'=>$role,'target'=>$target,'reason'=>$reason,
            'registrySha256'=>hash('sha256',wp_json_encode($snapshot)),'recommendation'=>$result['recommendation']);
        if($on_event)$on_event('tool_invocation',$receipt);
        return array('receipt'=>$receipt,'evidence'=>$result);
    }
    if($name==='playwright.touch'){
        $unknown=array_values(array_diff(array_keys($request),array('name','target','reason','artifactSha256','width','actions')));
        if($unknown)return syndamorph_tool_input_error((string)$unknown[0],'Unsupported source interaction argument.');
        $source=$artifacts['sourceArchive'];
        if(array_key_exists('artifactSha256',$request)&&$request['artifactSha256']!==$source['id'])
            return new WP_Error('sm_tool_stale_evidence','The requested source archive is no longer active.');
        return syndamorph_production_touch($request,$source,$on_event);
    }
    $sourceRequest=$name==='artifact.source';
    $allowed=array('name','target','reason','artifactSha256','artifactVersion','evidenceId');
    if($sourceRequest)$allowed[]='query';
    if($name==='playwright.inspect')array_push($allowed,'query','mode','rendererBuild');
    $unknown=array_values(array_diff(array_keys($request),$allowed));
    if($unknown)return syndamorph_tool_input_error((string)$unknown[0],'Unsupported tool request argument.');
    $plan=$name==='compiler.validate'||($sourceRequest&&$target==='plan')?($artifacts['plan']??null):null;
    $html=$name==='playwright.inspect'||($sourceRequest&&$target!=='plan')?($artifacts[$target]??null):null;
    $viewports=$artifacts['viewports']??null;
    $query=array();$mode='auto';$requestedWidths=$viewports;
    if($name==='playwright.inspect'){
        $diagnostic=syndamorph_inspection_surgery_query($request,(array)$viewports);
        if(is_wp_error($diagnostic))return $diagnostic;
        $query=$diagnostic['query'];$mode=$diagnostic['mode'];$requestedWidths=$diagnostic['widths'];
    }elseif($sourceRequest){
        $query=$request['query']??array();
        if(!is_array($query))return syndamorph_tool_input_error('query','Source inspection requires a bounded query object.');
    }
    if($name==='playwright.inspect'&&(!is_string($html)||
        !is_array($viewports)||!$viewports))
        return new WP_Error('sm_tool_input','Server-owned inspection HTML and viewports are required.');
    if($name==='compiler.validate'&&($target!=='plan'||!is_array($plan)))
        return new WP_Error('sm_tool_input','Server-owned native plan is required.');
    $bytes=$html??wp_json_encode($plan);
    $fingerprint=hash('sha256',$bytes);
    $rendererBuild=$name==='playwright.inspect'?($GLOBALS['syndamorph_production_renderer_build']??null):null;
    $artifactVersion=$GLOBALS['syndamorph_production_artifact_versions'][$fingerprint]??null;
    if((array_key_exists('artifactSha256',$request)&&$request['artifactSha256']!==$fingerprint)||
        (array_key_exists('artifactVersion',$request)&&(!is_int($artifactVersion)||$request['artifactVersion']!==$artifactVersion))||
        (array_key_exists('rendererBuild',$request)&&(!is_string($rendererBuild)||$request['rendererBuild']!==$rendererBuild)))
        return new WP_Error('sm_tool_stale_evidence','The requested artifact or renderer is no longer active.');
    if($sourceRequest){
        $sourceQuery=syndamorph_evidence_source_query($bytes,$query);
        if(is_wp_error($sourceQuery))return $sourceQuery;
    }
    if(array_key_exists('evidenceId',$request)){
        if(!is_string($request['evidenceId'])||!preg_match('/^tool-evidence-[a-f0-9]{64}$/D',$request['evidenceId'])||
            isset($request['query'])||isset($request['mode']))
            return syndamorph_tool_input_error('evidenceId','Use an exact observation ID without query or mode.');
        foreach(syndamorph_evidence_tool_receipts($artifacts) as $retained){
            $previous=$retained['receipt'];
            if($previous['observationId']!==$request['evidenceId']||$previous['tool']!==$name||$previous['target']!==$target)continue;
            $retained['receipt']=array_replace($previous,array('role'=>$role,'cache'=>'hit',
                'observation'=>'previously_available','evidenceSource'=>'retained'));
            if($on_event)$on_event('tool_invocation',$retained['receipt']);
            return $retained;
        }
        return new WP_Error('sm_tool_stale_evidence','The requested observation is unavailable for the current authorized artifact.');
    }
    $key=$name==='playwright.inspect'?syndamorph_inspection_surgery_key($html,$viewports):
        hash('sha256',$name."\0".$fingerprint."\0".wp_json_encode($query));
    if(!isset($GLOBALS['syndamorph_production_tool_cache']))
        $GLOBALS['syndamorph_production_tool_cache']=array();
    $cache=&$GLOBALS['syndamorph_production_tool_cache'];
    $fullKey=$key;
    if($name==='playwright.inspect'){
        // Full cached snapshots can satisfy narrower projections. Fresh scans of a
        // subset never overwrite the full-view evidence.
        $subsetKey=syndamorph_inspection_surgery_key($html,$requestedWidths);
        if($mode==='fresh'||isset($cache[$subsetKey])||!isset($cache[$fullKey])||
            !syndamorph_inspection_surgery_compatible($cache[$fullKey],$query))$key=$subsetKey;
    }
    $hit=isset($cache[$key])&&$mode!=='fresh'&&
        ($name!=='playwright.inspect'||syndamorph_inspection_surgery_compatible($cache[$key],$query));
    if(!$hit&&$mode!=='fresh'&&($sourceRequest||$name==='playwright.inspect')){
        $scope=syndamorph_evidence_query_scope(array('tool'=>$name,'target'=>$target,'artifactSha256'=>$fingerprint,
            'artifactVersion'=>$artifactVersion,'rendererBuild'=>$rendererBuild,'query'=>$query,
            'viewports'=>$name==='playwright.inspect'?$requestedWidths:array()));
        $retainedStore=$cache['diagnosticReceipts']??array();
        $retained=$retainedStore['byScope'][$scope][$retainedStore['latest'][$scope]??'']??null;
        if($retained&&($retained['receipt']['availability']??null)==='observed'){
            $retained['receipt']=array_replace($retained['receipt'],array('role'=>$role,'cache'=>'hit',
                'observation'=>'previously_available','evidenceSource'=>'retained'));
            if($on_event)$on_event('tool_invocation',$retained['receipt']);
            return $retained;
        }
    }
    if(!$hit){
        $count=(int)($GLOBALS['syndamorph_production_tool_count']??0);
        if($count>=syndamorph_production_setting('job_tool_calls'))return new WP_Error('sm_tool_budget','Job diagnostic tool-call ceiling reached.');
        $GLOBALS['syndamorph_production_tool_count']=$count+1;
        if($on_event)$on_event('tool_activity_start',array('role'=>$role,'tool'=>$name));
        $result=match($name){
            'playwright.inspect'=>syndamorph_production_tool($role,$name,array('html'=>$html,'viewports'=>$requestedWidths)),
            'artifact.source'=>syndamorph_evidence_source($bytes,$query),
            default=>syndamorph_production_tool($role,$name,array('plan'=>$plan)),
        };
        if($on_event)$on_event('tool_activity_end',array('role'=>$role,'tool'=>$name,'success'=>!is_wp_error($result)));
        if($name!=='compiler.validate'&&is_wp_error($result))return $result;
        $cache[$key]=$name==='compiler.validate'?
            (is_wp_error($result)?array('valid'=>false,'code'=>$result->get_error_code(),
                'message'=>mb_substr($result->get_error_message(),0,300)):
                array('valid'=>true,'checks'=>$result['checks']??array(),
                    'blockCount'=>$result['blockCount']??null)): $result;
    }
    $interaction=$artifacts['interactionEvidence'][$target]??array();
    $interactionMeasured=false;
    if($name==='playwright.inspect'&&in_array('interaction',$query['channels']??array(),true)&&is_callable($interaction)){
        if($hit){
            $count=(int)($GLOBALS['syndamorph_production_tool_count']??0);
            if($count>=syndamorph_production_setting('job_tool_calls'))
                return new WP_Error('sm_tool_budget','Job diagnostic tool-call ceiling reached.');
            $GLOBALS['syndamorph_production_tool_count']=$count+1;
        }
        $interaction=$interaction();
        $interactionMeasured=true;
    }
    if(!is_array($interaction))$interaction=array();
    $receipt=array('role'=>$role,'tool'=>$name,'target'=>$target,
        'artifactSha256'=>$fingerprint,'artifactVersion'=>$artifactVersion,
        'cache'=>$hit?'hit':'miss',
        'reason'=>mb_strcut($reason,0,260,'UTF-8'),
        'viewports'=>$name==='playwright.inspect'?$requestedWidths:array(),'query'=>$query,
        'mode'=>$mode,'rendererBuild'=>$rendererBuild,
        'evidenceSource'=>$sourceRequest?'stored_source':($hit&&!$interactionMeasured?'cached':'measured'));
    $result=array('receipt'=>$receipt,'evidence'=>$name==='playwright.inspect'?
        syndamorph_production_tool_evidence($cache[$key],$reason,$query,
            syndamorph_evidence_identity($fingerprint,$rendererBuild),$interaction):
        $cache[$key]);
    if($name==='playwright.inspect'||$sourceRequest){
        $result=syndamorph_evidence_record_tool($result,$on_event);
        if(is_callable($artifacts['recordEvidence']??null))$artifacts['recordEvidence']($result);
    }
    if($on_event)$on_event('tool_invocation',$result['receipt']);
    return $result;
}

/** Seed the global diagnostic cache from an inspection already required by QA. */
function syndamorph_production_tool_seed(string $html,array $viewports,array $samples): void {
    $key=syndamorph_inspection_surgery_key($html,$viewports);
    if(!isset($GLOBALS['syndamorph_production_tool_cache']))
        $GLOBALS['syndamorph_production_tool_cache']=array();
    $GLOBALS['syndamorph_production_tool_cache'][$key]=$samples;
}

/** Return the original, validated renderer evidence for an identical artifact. */
function syndamorph_production_tool_cached_inspection(string $html,array $viewports): ?array {
    $key=syndamorph_inspection_surgery_key($html,$viewports);
    return $GLOBALS['syndamorph_production_tool_cache'][$key]??null;
}

/**
 * Common correction boundary. Only schema errors are returned to the same
 * agent. Authorization, stale identity, runtime failures and controls propagate.
 */
function syndamorph_production_tool_step(string $role,string $stage,$request,array $artifacts,array $binding,
    int &$corrections,?callable $emit=null) {
    if(function_exists('syndamorph_job_control_gate')&&is_wp_error($control=syndamorph_job_control_gate()))return $control;
    $result=is_array($request)&&!array_is_list($request)?
        syndamorph_production_tool_request($role,$request,$artifacts,$emit):
        syndamorph_tool_input_error('toolRequest','Supply a nested toolRequest object.');
    if(!is_wp_error($result))return array('result'=>$result);
    $code=$result->get_error_code();
    if(!in_array($code,array('sm_tool_input','sm_tool_request_contract','sm_touch_input'),true)){
        if(is_array($request)&&($request['name']??null)==='playwright.inspect'&&str_starts_with($code,'sm_inspect_')&&
            is_string($artifacts[$request['target']]??null)&&is_array($artifacts['viewports']??null)){
            $marked=syndamorph_inspection_with_stage($result,$stage,$role,0);
            return syndamorph_inspection_checkpoint($marked,$artifacts[$request['target']],$artifacts['viewports']);
        }
        return $result;
    }
    $catalog=syndamorph_production_tool_catalog($role,$artifacts);
    $name=is_array($request)&&is_string($request['name']??null)?$request['name']:null;
    $limit=syndamorph_production_setting('schema_retries');
    $target=is_array($request)&&is_string($request['target']??null)?$request['target']:null;
    if(!$binding&&$target!==null&&is_string($artifacts[$target]??null)){
        $sha=hash('sha256',$artifacts[$target]);
        $binding=syndamorph_evidence_identity($sha,$GLOBALS['syndamorph_production_renderer_build']??null)+
            array('artifactVersion'=>$GLOBALS['syndamorph_production_artifact_versions'][$sha]??null);
    }
    $diagnostic=array('role'=>$role,'task'=>$stage,'code'=>$code,'message'=>$result->get_error_message(),
        'field'=>$result->get_error_data()['field']??'toolRequest','rejectedRequest'=>$request,
        'schema'=>$name!==null&&isset($catalog[$name])?array($name=>$catalog[$name]):$catalog,
        'binding'=>$binding,'remainingCorrections'=>max(0,$limit-$corrections));
    if($corrections>=$limit){
        if($emit)$emit('tool_request_interrupted',$diagnostic);
        return new WP_Error('sm_tool_schema_exhausted','Tool request corrections exhausted. The original assignment remains interrupted.',
            array('stage'=>'tool_execution','role'=>$role,'task'=>$stage,'toolCorrection'=>$diagnostic));
    }
    $corrections++;
    $diagnostic['remainingCorrections']=$limit-$corrections;
    if($emit)$emit('message_correction',$diagnostic+array('attempt'=>$corrections));
    return array('correction'=>$diagnostic);
}

/**
 * Resolve a model-requested diagnostic without handing the model raw tool
 * arguments. One fresh follow-up response per tool request, depth-limited.
 * Saved tool-request responses can be replayed deterministically on Resume.
 */
function syndamorph_production_tool_followup(string $reply,string $role,string $stage,
    string $instruction,array $context,int $cap,array $images,float $reserve,
    array $viewports,?callable $on_event,callable $call,array $artifacts=array()) {
    $parsed=json_decode(syndamorph_native_json_text($reply),true);
    if(!is_array($parsed)||($parsed['action']??'')!=='tool_request')return null;
    $depth=(int)($context['_toolDepth']??0);
    if($depth>=syndamorph_production_setting('tool_followups'))return new WP_Error('sm_tool_loop',
        'Agent reached the diagnostic follow-up limit without completing the original assignment.',
        array('stage'=>'tool_execution','role'=>$role,'task'=>$stage));
    $request=$parsed['toolRequest']??null;
    $reference=is_string($context['reference']??null)?$context['reference']:($GLOBALS['syndamorph_current_reference']??null);
    $artifacts+=array('reference'=>$reference,'viewports'=>$viewports,'plan'=>$context['plan']??null);
    $binding=$context['challengeBinding']??$context['verificationBinding']??$context['binding']??
        $context['stageContext']['authoritativeRebase']??$context['authoritativeRebase']??array();
    $corrections=(int)($context['_toolCorrections']??0);
    $step=syndamorph_production_tool_step($role,$stage,$request,$artifacts,$binding,$corrections,$on_event);
    if(is_wp_error($step))return $step;
    $context['_toolCorrections']=$corrections;
    if(isset($step['correction'])){
        $context['toolRequestCorrection']=$step['correction'];
        return $call($role,$instruction.' Correct your own rejected tool request using the supplied schema, or finish the original assignment using already available evidence.',
            $context,$cap,$images,$stage,$reserve,$artifacts);
    }
    $toolResult=$step['result'];
    unset($context['toolRequestCorrection']);
    $context['_toolDepth']=$depth+1;
    if(is_callable($artifacts['evidenceBinding']??null)&&isset($context['challengeBinding'])){
        $context['challengeBinding']=$artifacts['evidenceBinding']();
        $context['evidenceIds']=$context['challengeBinding']['evidenceIds'];
        if(isset($context['authoritativeRebase'])){
            $context['authoritativeRebase']['evidenceSha256']=$context['challengeBinding']['evidenceSha256'];
            $context['authoritativeRebase']['evidenceIds']=$context['challengeBinding']['evidenceIds'];
        }
    }
    if(($request['name']??'')==='playwright.inspect' && in_array($stage,array('repair','revision_validation'),true)) {
        $native=($request['target']??'')==='native';
        // Replace the matching excerpts with the receipt for the same artifact.
        unset($context[$native?($stage==='repair'?'nativeMeasurements':'measurements'):'referenceMeasurements']);
        $toolResult['evidence']['viewports']=array_map(
            static fn($viewport)=>syndamorph_evidence_compact_view($viewport,12),$toolResult['evidence']['viewports']);
    }
    $context['toolEvidence']=$toolResult;
    $context['diagnosticEvidence']=syndamorph_evidence_tool_context($artifacts);
    $context['toolFollowup']='Use the attached evidence according to its channel and coverage to complete the original task. Do not request the same tool repeatedly.';
    return $call($role,$instruction,$context,$cap,$images,$stage,$reserve,$artifacts);
}
