<?php
/** Disposable WordPress phase runner for exact GEN-051 delivery replay. */
if(PHP_SAPI!=='cli')exit(1);
require '/var/www/html/wp-load.php';
require_once WP_PLUGIN_DIR.'/syndamorph/syndamorph.php';

function delivery_test($ok,string $message): void {
    if(!$ok)throw new RuntimeException($message);
}
function delivery_test_ok($result) {
    if(is_wp_error($result))throw new RuntimeException($result->get_error_code().': '.$result->get_error_message());
    return $result;
}
$fixture=json_decode(file_get_contents(getenv('SM_DELIVERY_FIXTURE')?:'/tmp/gen-000051-delivery.json'),true,64,JSON_THROW_ON_ERROR);
$phase=getenv('SM_DELIVERY_ACTION')?:'stage';
if($phase!=='stage'){
    $id=(int)getenv('SM_DELIVERY_JOB');
    $checkpoint=syndamorph_history_latest($id,'delivery_pending');
    $receipt=syndamorph_history_latest($id,'editor_validation');
    delivery_test($checkpoint&&$receipt&&$receipt['passed']&&$receipt['blockCount']===6,'A fresh, bound editor receipt must be archived first.');
    $reconciled=delivery_test_ok(syndamorph_delivery_reconcile_editor($checkpoint,$receipt));
    $binding=$reconciled['requirementLedger']['deliveryBinding'];
    if($phase==='model_fixture'){
        delivery_test(syndamorph_history_latest($id,'job_complete')===null&&
            syndamorph_history_latest($id,'delivery_dispatch')===null&&syndamorph_delivery_evidence_ready($reconciled,null),
            'The editor receipt authorized delivery by itself or left applicable GEN-051 evidence unresolved.');
        $emit=static fn($type,$data)=>syndamorph_history_append($id,$type,$data);
        // This owner response is a fixture for the crash-after-decision path.
        // No provider request is made and the original GEN is never updated.
        delivery_test_ok(syndamorph_delivery_boss_review($reconciled,
            static fn($owner,$prompt,$input)=>wp_json_encode(array(
                'artifactSha256'=>$input['binding']['artifactSha256'],'evidenceSha256'=>$input['binding']['evidenceSha256'],
                'decision'=>'approved','issues'=>array(),'summary'=>'Fixture Boss approves the reconciled native delivery.')),
            $emit,1024));
        exit;
    }
    global $wpdb;
    [$jobs,$events]=syndamorph_history_tables();
    $history=$wpdb->get_results($wpdb->prepare(
        "SELECT id,event_type FROM $events WHERE job_id=%d AND event_type IN ('delivery_pending','editor_validation','agent_decision','job_complete','delivery_dispatch') ORDER BY id",$id),ARRAY_A);
    delivery_test(array_column($history,'event_type')===array('delivery_pending','editor_validation','agent_decision','job_complete'),
        'Delivery writes were duplicated, out of order, or dispatched to a provider: '.wp_json_encode($history));
    $final=syndamorph_history_latest($id,'job_complete');
    delivery_test($final['status']==='completed'&&$final['artifact']['content']===$fixture['artifact']['content']&&
        $final['requirementLedger']['unresolved']===array()&&
        $final['quality']['deliveryDecision']['payload']['evidenceSha256']===$binding['evidenceSha256'],
        'Terminal delivery differs from the intact artifact or the owner decision.');
    echo "PASS: one terminal delivery after real editor verification and the exact bound Boss fixture\n";
    exit;
}

require_once ABSPATH.'wp-admin/includes/plugin.php';
delivery_test_ok(activate_plugin('syndamorph/syndamorph.php'));
$artifact=$fixture['artifact'];$plan=$fixture['plan'];$spec=$fixture['specification'];$reference=$fixture['referenceHtml'];
$archived=$fixture['archived'];$identity=$fixture['artifactIdentity'];$widths=$archived['renderer']['expectedWidths'];
$sha=hash('sha256',$artifact['content']);
delivery_test($sha===$identity['contentSha256']&&hash('sha256',$artifact['preview'])===$identity['previewSha256']&&
    hash('sha256',$reference)===$identity['referenceSha256']&&SyndaMorph_Job_Memory::fingerprint($plan)===$identity['planSha256']&&
    hash('sha256',wp_json_encode($spec))===$fixture['specificationReceipt']['specificationSha256'],'Archive identity mismatch.');
delivery_test($archived['stageStatus']['wordpressEditor']==='pending'&&count($archived['stageStatus']['blockerIds'])===5&&
    $archived['decision']['decision']==='needs_review'&&count($archived['editorEvents'])===2&&
    !array_filter($archived['observations'],static fn($observation)=>$observation['focusEvidencePresent']),
    'The archived failure and missing focus evidence were lost.');
foreach($archived['editorEvents'] as $later)
    delivery_test($later['id']>$archived['terminalEventId']&&$later['contentSha256']===$sha&&$later['passed']&&!$later['completionEligible'],
        'The original editor receipts no longer demonstrate the out-of-order gate.');

$ready=delivery_test_ok(syndamorph_inspection_ready($widths,SYNDAMORPH_NATIVE_INSPECTION_CAPABILITIES));
$legacyHealth=static function($pre,$args,$url)use($archived){
    if(!str_ends_with($url,'/healthz'))return $pre;
    $build=$archived['renderer']['build'];
    return array('response'=>array('code'=>200),'headers'=>array(
        'x-syndamorph-inspection-protocol'=>'2','x-syndamorph-renderer-build'=>$build),
        'body'=>wp_json_encode(array('service'=>'syndamorph-renderer','build'=>$build,
            'inspectionProtocol'=>2,'maxResponseBytes'=>SYNDAMORPH_INSPECTION_RESPONSE_BYTES,
            'maxScreenshotBytes'=>SYNDAMORPH_INSPECTION_SCREENSHOT_BYTES)));
};
add_filter('pre_http_request',$legacyHealth,10,3);
$missing=syndamorph_inspection_ready($widths,SYNDAMORPH_NATIVE_INSPECTION_CAPABILITIES);
remove_filter('pre_http_request',$legacyHealth,10);
delivery_test(is_wp_error($missing)&&$missing->get_error_code()==='sm_inspect_capability_unavailable',
    'A protocol-compatible renderer without Tab evidence passed native admission.');

$ref=delivery_test_ok(syndamorph_collab_inspect($reference,$widths,$referenceBuild,null,null,null,SYNDAMORPH_NATIVE_INSPECTION_CAPABILITIES));
$native=delivery_test_ok(syndamorph_collab_inspect($artifact['preview'],$widths,$nativeBuild,null,null,null,SYNDAMORPH_NATIVE_INSPECTION_CAPABILITIES));
delivery_test($nativeBuild===$ready['build']&&$referenceBuild===$ready['build']&&$nativeBuild!==$archived['renderer']['build'],
    'Replay did not verify the newer compatible renderer.');
$functional=syndamorph_delivery_functional_receipt($artifact,$native,$widths,$spec,
    syndamorph_native_verification_interactions($spec),$reference,array());
$alternate=$spec;
foreach($alternate['requirements'] as &$rule)$rule['id']='alternate-'.substr(hash('sha256',$rule['id']),0,12);
unset($rule);
$byOriginal=array_combine(array_column($spec['requirements'],'id'),$alternate['requirements']);
$alternateChecks=syndamorph_native_local_link_checks($alternate,$native);
$cta=$byOriginal['hero-cta']['id'];
$focus=$byOriginal['hero-focus']['id'];
delivery_test($alternateChecks[$cta]['status']==='verified'&&$alternateChecks[$focus]['status']==='verified',
    'The same control checks depend on the original requirement IDs.');
$badControl=$native;
foreach($badControl[0]['snapshot']['elements'] as &$element){
    if(($element['href']??null)==='#rooms')$element['keyboardReachable']=false;
}
unset($element);
$badChecks=syndamorph_native_local_link_checks($alternate,$badControl);
delivery_test($badChecks[$cta]['status']==='failed'&&$badChecks[$focus]['status']==='failed',
    'An inaccessible local link passed.');
$oldNative=$native;
unset($oldNative[0]['snapshot']['keyboardFocus']);
delivery_test(syndamorph_native_local_link_checks($alternate,$oldNative)[$focus]['status']==='infrastructure_blocked',
    'Missing renderer evidence was treated as an artifact defect.');
$badArtifact=$artifact;
$badArtifact['content'].='<img src="https://fixture.invalid/extra.png">';
delivery_test(syndamorph_native_component_receipt($byOriginal['hero-self-contained'],
        array('artifact'=>$badArtifact,'referenceHtml'=>$reference))['status']==='failed',
    'A component with an external dependency passed.');
$globalStyle='<style>body { color: red; }</style><section class="component">Example</section>';
delivery_test(syndamorph_native_component_receipt($byOriginal['hero-self-contained'],
        array('artifact'=>$artifact,'referenceHtml'=>$globalStyle))['status']==='failed',
    'Global CSS was accepted as a scoped component style.');
$regionalStyle='<style>@media(max-width: 800px){.component > p { color: red; }}</style>'.
    '<section class="component"><p>Example</p></section>';
delivery_test(syndamorph_native_reference_style_scope($regionalStyle)===true,
    'A different root and a scoped responsive selector did not pass.');
$badArtifact['content']='<h1>Unowned page title</h1>'.$artifact['content'];
delivery_test(syndamorph_native_component_receipt($byOriginal['hero-host-scope'],array('artifact'=>$badArtifact))['status']==='failed',
    'Injected host markup passed.');
$responsive=syndamorph_native_responsive_receipt($artifact['preview'],$widths,$native,$nativeBuild,$sha);
$comparison=delivery_test_ok(syndamorph_collab_compare($ref,$native));
$binding=syndamorph_dialogue_evidence($archived['binding'],array($identity,$nativeBuild,$functional,$responsive,$comparison));
$ledger=syndamorph_dialogue_native_ledger($fixture['designLedger'],$spec,$binding,$native,$functional,array(),
    array('artifact'=>$artifact,'plan'=>$plan,'reference'=>$ref,'referenceHtml'=>$reference,
        'responsive'=>$responsive,'visualApproved'=>true));
delivery_test($functional['status']==='passed'&&$responsive['status']==='passed'&&
    $ledger['unresolved']===array('hero-native-structure')&&
    array_column($ledger['requirements'],'status','id')['hero-host-scope']==='host_owned',
    'The exact artifact did not clear its deterministic checks: '.wp_json_encode($ledger['unresolved']));
$pending=array('status'=>'verification_pending','outputType'=>'gutenberg','artifact'=>$artifact,'referenceHtml'=>$reference,
    'requirementLedger'=>$ledger,'sourceQuality'=>null,'deliveryVerification'=>array('version'=>1,'contentSha256'=>$sha,
        'artifactVersion'=>$binding['artifactVersion'],'evidenceSha256'=>$binding['evidenceSha256'],'rendererBuild'=>$nativeBuild),
    'designApproval'=>array('productionSpecification'=>$spec,'tabPanelSpecification'=>array()),
    'stageStatus'=>array_replace($archived['stageStatus'],array('functional'=>'passed','responsive'=>'passed','blockerIds'=>$ledger['unresolved'])),
    'quality'=>array('functionalChecks'=>$functional,'continuousResponsive'=>$responsive,'hostAccessibility'=>null,
        'viewportWidths'=>$widths,'pixelComparison'=>$comparison,'issues'=>array(),'independentObservations'=>array(),
        'validatorApproved'=>true,'browserInspected'=>true,'visionInspected'=>true,'bossApproved'=>false,'bestCandidate'=>$identity),
    'outputs'=>array('developer'=>wp_json_encode($plan)),'estimatedCostUsd'=>0.0);
$retained=array('candidate'=>array('identity'=>$identity,'plan'=>$plan));
$pending['deliveryVerification']['rendererBuild']=$archived['renderer']['build'];
$wrongBuild=syndamorph_delivery_recollect($pending,$retained,array('build'=>str_repeat('0',64)),null);
delivery_test(is_wp_error($wrongBuild)&&$wrongBuild->get_error_code()==='sm_inspect_protocol_mismatch',
    'Reinspection accepted evidence from a renderer other than the negotiated build.');
$pending=delivery_test_ok(syndamorph_delivery_recollect($pending,$retained,$ready,null));
delivery_test($pending['artifact']['content']===$artifact['content']&&
    $pending['deliveryVerification']['rendererBuild']===$nativeBuild&&
    !empty($pending['deliveryVerification']['recollectedEvidenceSha256']),
    'Build recovery failed to recollect evidence for the original bytes.');
$job=delivery_test_ok(syndamorph_history_create('GEN','Offline retained delivery replay',array(
    'outputType'=>'gutenberg','brief'=>'Validate the archive without model calls.','settings'=>array('offlineFixture'=>true))));
syndamorph_history_append($job['id'],syndamorph_history_result_event($pending),$pending);
$blocked=$pending;
$additional=array('id'=>'unsupported-delivery-criterion','target'=>'hero','dimension'=>'implementation','basis'=>'brief',
    'requirement'=>'Preserve a required authored interaction outside the registered capability set.',
    'acceptance'=>'The agreed external state transition is independently verified.');
$blockedSpec=$spec;
$blockedSpec['requirements'][]=$additional;
$blocked['designApproval']['productionSpecification']=$blockedSpec;
$blockedBinding=syndamorph_dialogue_evidence(syndamorph_dialogue_binding($sha,$identity['version'],
    array('native-browser','native-functional'),array_column($blockedSpec['requirements'],'id')),array($identity,$responsive));
$initialLedger=$fixture['designLedger'];
$initialLedger['requirements'][]=array('id'=>$additional['id'],'status'=>'uncertain','owner'=>'boss',
    'requirement'=>$additional,'history'=>array());
$blocked['requirementLedger']=syndamorph_dialogue_native_ledger($initialLedger,
    $blockedSpec,$blockedBinding,$native,$functional,array(),array('artifact'=>$artifact,'plan'=>$plan,
        'reference'=>$ref,'referenceHtml'=>$reference,'responsive'=>$responsive,'visualApproved'=>true));
$blocked['deliveryVerification']['evidenceSha256']=$blockedBinding['evidenceSha256'];
$blockedJob=delivery_test_ok(syndamorph_history_create('GEN','Offline genuine unresolved criterion',array('settings'=>array('offlineFixture'=>true))));
syndamorph_history_append($blockedJob['id'],'delivery_pending',$blocked);
$cancelledJob=delivery_test_ok(syndamorph_history_create('GEN','Offline cancelled delivery',array('settings'=>array('offlineFixture'=>true))));
syndamorph_history_append($cancelledJob['id'],'delivery_pending',$pending);
echo 'DELIVERY_TEST '.wp_json_encode(array('id'=>$job['id'],'evidenceSha256'=>$binding['evidenceSha256'],
    'rendererBuild'=>$nativeBuild,'blockedId'=>$blockedJob['id'],'blockedEvidence'=>$blockedBinding['evidenceSha256'],
    'cancelledId'=>$cancelledJob['id'],'freshComparison'=>array_column($comparison,'pixelDifferenceRatio'))).PHP_EOL;
