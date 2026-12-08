<?php
/** Bound editor receipt and delivery decision for a retained native artifact. */
if (!defined('ABSPATH')) exit;

const SYNDAMORPH_DELIVERY_NATIVE_PROOF_REVISION=1;

function syndamorph_delivery_needs_native_proof_refresh(array $result): bool {
    if(($result['deliveryVerification']['nativeProofRevision']??0)>=SYNDAMORPH_DELIVERY_NATIVE_PROOF_REVISION)
        return false;
    foreach($result['requirementLedger']['requirements']??array() as $row){
        if(!in_array($row['id']??null,$result['requirementLedger']['unresolved']??array(),true))continue;
        $criterion=$row['requirement']??array();
        if(!is_array($criterion))continue;
        // Recollect only newly supported proof types, not arbitrary old
        // requirements. A failed fresh observation must stay failed.
        if(!empty(syndamorph_native_link_contract($criterion)['visible'])||
            syndamorph_native_local_fragment_receipt($criterion,array())!==null)
            return true;
    }
    return false;
}

function syndamorph_delivery_pending(array $result): bool {
    return ($result['outputType']??null)==='gutenberg'&&($result['status']??null)==='verification_pending'&&
        ($result['deliveryVerification']['version']??null)===1;
}

function syndamorph_delivery_functional_receipt(array $candidate,array $evidence,array $viewports,
    array $specification,array $interactions,string $reference,array $designTabs,array $source=array(),
    ?array $correspondence=null): array {
    if($correspondence!==null)
        $correspondence['identity']=syndamorph_correspondence_identity($reference,$candidate,$correspondence['plan'],
            $correspondence['version'],$correspondence['rendererBuild'],$correspondence['reference'],$evidence);
    $checks=syndamorph_native_local_link_checks($specification,$evidence,$correspondence);
    $byRequirement=array_column($specification['requirements'],null,'id');
    foreach($interactions as $interaction){
        $requirementId=$interaction['requirementId'];
        $check=$byRequirement[$requirementId]['check']??null;
        if($interaction['classification']==='native'&&$interaction['kind']==='link'&&($check['kind']??'')==='link')
            $checks[$interaction['id']]=$checks[$requirementId]??syndamorph_design_run_check($check,$evidence);
    }
    $checks=syndamorph_scroll_strip_verify($candidate,$viewports,$reference)+$checks;
    if(isset($source['scroll']))$checks+=syndamorph_scroll_strip_source_checks($specification,$source['scroll'],$candidate,
        $evidence,$source['region'],$source['sourceVerification']??array(),$checks);
    $disclosures=syndamorph_disclosures_verify($candidate,$viewports,$reference);
    if(isset($source['disclosure'])&&($candidate['disclosureGroups'][$source['disclosure']['id']]??null)!==$source['disclosure']['panels'])
        $disclosures[$source['disclosure']['id']]=array('status'=>'failed','reason'=>'recorded_disclosure_copy_not_preserved');
    return syndamorph_tabs_verify($candidate,$viewports,$interactions,$designTabs,$disclosures+$checks);
}

/**
 * Recollect only deterministic receipts for a pinned retained artifact. When
 * the renderer changes, the accepted visual baseline remains the comparison
 * boundary. A stronger discrepancy requires a fresh specialist assessment.
 */
function syndamorph_delivery_recollect(array $final,array $retained,array $renderer,?array $source): array|WP_Error {
    $pinned=$retained['candidate']['identity']??array();
    $sha=$final['deliveryVerification']['contentSha256'];
    $artifact=$final['artifact'];
    $reference=$final['referenceHtml'];
    if(($pinned['contentSha256']??null)!==$sha||($pinned['version']??null)!==$final['deliveryVerification']['artifactVersion']||
        ($pinned['referenceSha256']??null)!==hash('sha256',$reference)||
        ($pinned['previewSha256']??null)!==hash('sha256',$artifact['preview']))
        return new WP_Error('sm_delivery_stale','The retained reference or native artifact changed before reinspection.',array('status'=>409));
    $widths=$final['quality']['viewportWidths'];
    $newBuild=$renderer['build'];
    $ref=syndamorph_collab_inspect($reference,$widths,$refBuild,null,null,null,SYNDAMORPH_NATIVE_INSPECTION_CAPABILITIES);
    if(is_wp_error($ref))return $ref;
    $native=syndamorph_collab_inspect($artifact['preview'],$widths,$nativeBuild,null,null,null,SYNDAMORPH_NATIVE_INSPECTION_CAPABILITIES);
    if(is_wp_error($native))return $native;
    if($refBuild!==$newBuild||$nativeBuild!==$newBuild)
        return syndamorph_inspection_failure('protocol_mismatch',array(
            'rendererBuild'=>$nativeBuild,'previousRendererBuild'=>$newBuild,'expectedWidths'=>$widths));
    $comparison=syndamorph_collab_compare($ref,$native);
    if(is_wp_error($comparison))return $comparison;
    $old=array_column($final['quality']['pixelComparison']??array(),null,'width');
    foreach($comparison as $row){
        $previous=$old[$row['width']]['pixelDifferenceRatio']??null;
        if(!is_numeric($previous)||!is_numeric($row['pixelDifferenceRatio']??null)||$row['pixelDifferenceRatio']>$previous)
            return new WP_Error('sm_delivery_visual_recheck','Fresh visual evidence differs from the accepted baseline. Reassess the retained artifact.',array('status'=>409));
    }
    $spec=$final['designApproval']['productionSpecification'];
    $sourceProof=array();
    if(isset($source['scopeRegion'])){
        require_once __DIR__.'/production-scope-source.php';
        $region=$source['scopeRegion'];
        $assessment=syndamorph_source_review($region,$artifact['preview'],$source['layoutAuthorization']??null);
        if(empty($assessment['passed'])){
            $final['sourceQuality']['issues']=array(syndamorph_source_issue($assessment,$retained['candidate']['plan']['blocks'][0]['id']));
            $final['stageStatus']['sourceFidelity']='blocked';
        }
        $sourceProof=array('region'=>$region,'sourceVerification'=>$assessment,
            'scroll'=>syndamorph_source_scroll_profile($region),
            'disclosure'=>isset($source['referenceArchive'])?syndamorph_source_disclosure_profile($region):null);
    }elseif($source!==null){
        $assessment=syndamorph_production_source_assess($source,$native);
        if(!empty($assessment['issues'])){
            $final['sourceQuality']['issues']=$assessment['issues'];
            $final['stageStatus']['sourceFidelity']='blocked';
        }
    }
    $functional=syndamorph_delivery_functional_receipt($artifact,$native,$widths,$spec,
        syndamorph_native_verification_interactions($spec),$reference,$final['designApproval']['tabPanelSpecification'],$sourceProof,
        array('plan'=>$retained['candidate']['plan'],'version'=>$pinned['version'],'rendererBuild'=>$newBuild,'reference'=>$ref));
    $responsive=syndamorph_native_responsive_receipt($artifact['preview'],$widths,$native,$newBuild,$sha);
    $hostRequirements=syndamorph_design_host_checks($spec);
    $host=$hostRequirements?syndamorph_design_host_accessibility($artifact['preview'],$hostRequirements,
        syndamorph_design_wordpress_page_context(),$widths)+array('artifactSha256'=>$sha):null;
    $recovered=hash('sha256',wp_json_encode(array('build'=>$newBuild,'reference'=>$ref,'native'=>$native,
        'comparison'=>$comparison,'functional'=>$functional,'responsive'=>$responsive,'host'=>$host)));
    $binding=$final['requirementLedger']['deliveryBinding'];
    $final['requirementLedger']=syndamorph_dialogue_native_ledger($final['requirementLedger'],$spec,$binding,$native,$functional,
        $host??array(),array('artifact'=>$artifact,'reference'=>$ref,'plan'=>$retained['candidate']['plan'],
            'referenceHtml'=>$reference,'responsive'=>$responsive,'rendererBuild'=>$newBuild,'visualApproved'=>true));
    $final['deliveryVerification']['rendererBuild']=$newBuild;
    $final['deliveryVerification']['nativeProofRevision']=SYNDAMORPH_DELIVERY_NATIVE_PROOF_REVISION;
    $final['deliveryVerification']['recollectedEvidenceSha256']=$recovered;
    $final['quality']['functionalChecks']=$functional;
    $final['quality']['continuousResponsive']=$responsive;
    $final['quality']['hostAccessibility']=$host;
    $final['quality']['pixelComparison']=$comparison;
    $final['stageStatus']['functional']=$functional['status'];
    $final['stageStatus']['responsive']=$responsive['status'];
    $final['stageStatus']['hostAccessibility']=$host['status']??'not_applicable';
    return $final;
}

function syndamorph_delivery_reconcile_editor(array $final,array $receipt): array|WP_Error {
    $checkpoint=$final['deliveryVerification']??array();
    $original=$final['requirementLedger']['deliveryBinding']??array();
    $sha=$checkpoint['contentSha256']??null;
    $content=$final['artifact']['content']??null;
    if(!syndamorph_delivery_pending($final)||!is_string($content)||$sha!==hash('sha256',$content)||
        ($original['artifactSha256']??null)!==$sha||($checkpoint['artifactVersion']??null)!==($original['artifactVersion']??null)||
        ($checkpoint['evidenceSha256']??null)!==($original['evidenceSha256']??null)||
        ($receipt['contentSha256']??null)!==$sha||($receipt['checkpointEvidenceSha256']??null)!==$checkpoint['evidenceSha256'])
        return new WP_Error('sm_delivery_stale','The editor receipt does not match the saved delivery checkpoint.',array('status'=>409));
    $binding=syndamorph_dialogue_evidence($original,array('independentEvidenceSha256'=>$original['evidenceSha256'],
        'recollectedEvidenceSha256'=>$checkpoint['recollectedEvidenceSha256']??null,'editor'=>$receipt));
    $specification=$final['designApproval']['productionSpecification'];
    $functional=$final['quality']['functionalChecks']??array();
    $host=$final['quality']['hostAccessibility']??array();
    $plan=json_decode($final['outputs']['developer']??'',true);
    $final['requirementLedger']=syndamorph_dialogue_native_ledger($final['requirementLedger'],$specification,$binding,
        array(),$functional,$host,array('artifact'=>$final['artifact'],'plan'=>$plan,'referenceHtml'=>$final['referenceHtml'],
            'editor'=>$receipt));
    $final['quality']['nativeEditorVerified']=($receipt['passed']??null)===true;
    $final['deliveryVerification']['editor']=$receipt;
    $final['deliveryVerification']['finalEvidenceSha256']=$binding['evidenceSha256'];
    $final['stageStatus']['wordpressEditor']=($receipt['passed']??null)===true?'passed':
        (($receipt['failureKind']??null)==='serialization'?'failed':'pending');
    $final['stageStatus']['blockerIds']=array_values(array_unique(array_merge(
        array_column($final['quality']['issues']??array(),'id'),array_column($final['sourceQuality']['issues']??array(),'id'),
        array_column($functional['blockers']??array(),'id'),$final['requirementLedger']['unresolved'])));
    return $final;
}

/** Recognize only pending subjective criteria tied to the current approved design. */
function syndamorph_delivery_boss_visual_requirements(array $final): array {
    $ledger=$final['requirementLedger']??array();
    $design=$ledger['binding']??array();
    $reference=$final['referenceHtml']??null;
    if(($final['stageStatus']['design']??null)!=='approved'||!is_string($reference)||
        ($design['artifactSha256']??null)!==hash('sha256',$reference))return array();
    $requirements=array_column($ledger['requirements']??array(),null,'id');
    $eligible=array();
    foreach($ledger['unresolved']??array() as $id){
        $row=$requirements[$id]??array();
        $criterion=$row['requirement']??array();
        $last=$row['history'][array_key_last($row['history']??array())]??array();
        if(($row['owner']??null)!=='boss'||($row['status']??null)!=='uncertain'||
            ($criterion['dimension']??null)!=='visual'||($criterion['id']??null)!==$id||
            !empty($criterion['check'])||!is_string($criterion['acceptance']??null)||
            !str_ends_with($criterion['acceptance'],'exact appearance needs design acceptance.')||
            ($last['stage']??null)!=='design_approval'||($last['status']??null)!=='uncertain'||
            ($last['owner']??null)!=='boss'||($last['artifactSha256']??null)!==$design['artifactSha256']||
            ($last['artifactVersion']??null)!==($design['artifactVersion']??null)||
            ($last['evidenceSha256']??null)!==($design['evidenceSha256']??null))continue;
        $eligible[]=$id;
    }
    return $eligible;
}

/** Preserve both views inside the existing four-image review ceiling. */
function syndamorph_delivery_visual_pair(string $reference,string $native): string|WP_Error {
    $invalid=static fn()=>new WP_Error('sm_delivery_visual_evidence','The paired screenshot could not be prepared.');
    if(!function_exists('imagecreatefromstring'))return $invalid();
    $sizes=array(@getimagesizefromstring($reference),@getimagesizefromstring($native));
    foreach($sizes as $size)
        if(!is_array($size)||$size[0]<1||$size[0]>1920||$size[1]<1||$size[1]>1200)return $invalid();
    $scale=min(1.0,720/max($sizes[0][0],$sizes[1][0]));
    $left=max(1,(int)round($sizes[0][0]*$scale));$right=max(1,(int)round($sizes[1][0]*$scale));
    $heights=array_map(static fn($size)=>max(1,(int)round($size[1]*$scale)),$sizes);
    $pair=imagecreatetruecolor($left+$right+12,max($heights));
    if(!$pair)return $invalid();
    imagefill($pair,0,0,imagecolorallocate($pair,170,170,170));
    foreach(array($reference,$native) as $i=>$bytes){
        $source=@imagecreatefromstring($bytes);
        if(!$source||!imagecopyresampled($pair,$source,$i===0?0:$left+12,0,0,0,
            $i===0?$left:$right,$heights[$i],$sizes[$i][0],$sizes[$i][1]))return $invalid();
    }
    ob_start();$ok=imagejpeg($pair,null,88);$jpeg=ob_get_clean();
    if(!$ok||!is_string($jpeg)||strlen($jpeg)>450000)return $invalid();
    return base64_encode($jpeg);
}

function syndamorph_delivery_boss_visual_evidence(array $final): array|WP_Error {
    $quality=$final['quality'];
    $widths=$quality['viewportWidths']??array();
    $build=$final['deliveryVerification']['rendererBuild']??null;
    if(!is_array($widths)||!$widths||count($widths)>4||
        !is_string($build)||count(array_unique($widths))!==count($widths))
        return new WP_Error('sm_delivery_visual_evidence','The visual review viewport evidence is unavailable.');
    $images=array();$order=array();$panels=array();
    foreach(array('reference'=>$final['referenceHtml'],'native'=>$final['artifact']['preview']) as $side=>$html){
        $archive=array_column($quality['evidence'][$side]??array(),null,'width');
        $missing=array_values(array_filter($widths,static fn($w)=>empty($archive[$w]['screenshot'])));
        $recovered=array();
        if($missing){
            $samples=syndamorph_collab_inspect($html,$missing,$observedBuild,null,null,null,SYNDAMORPH_NATIVE_INSPECTION_CAPABILITIES);
            if(is_wp_error($samples))return $samples;
            if($observedBuild!==$build)return new WP_Error('sm_delivery_visual_evidence','The renderer changed during visual review.');
            $recovered=array_column($samples,null,'width');
        }
        foreach($widths as $width){
            $sample=$archive[$width]??array();
            $base64=!empty($sample['screenshot'])?$sample['screenshot']:($recovered[$width]['screenshot']??null);
            $bytes=is_string($base64)?base64_decode($base64,true):false;
            if(!is_string($bytes)||strlen($bytes)<3||strlen($bytes)>300000||
                !str_starts_with($bytes,"\xff\xd8\xff")||
                hash('sha256',$bytes)!==($sample['screenshotSha256']??null))
                return new WP_Error('sm_delivery_visual_evidence','A visual review image does not match the retained render.');
            $panels[$width][$side]=$bytes;
        }
    }
    foreach($widths as $width){
        $pair=syndamorph_delivery_visual_pair($panels[$width]['reference'],$panels[$width]['native']);
        if(is_wp_error($pair))return $pair;
        $order[]=$width.'-reference-left-native-right';
        $images[]=array('media_type'=>'image/jpeg','data'=>$pair);
    }
    return array('images'=>$images,'order'=>$order);
}

function syndamorph_delivery_evidence_ready(array $final,?array $source): bool {
    $sha=$final['artifact']['contentSha256']??null;
    $binding=$final['requirementLedger']['deliveryBinding']??array();
    $editor=$final['deliveryVerification']['editor']??array();
    $sourceQuality=$final['sourceQuality']??array();
    return is_string($sha)&&($binding['artifactSha256']??null)===$sha&&
        ($final['deliveryVerification']['finalEvidenceSha256']??null)===($binding['evidenceSha256']??null)&&
        ($editor['contentSha256']??null)===$sha&&($editor['passed']??null)===true&&
        ($final['stageStatus']['wordpressEditor']??null)==='passed'&&
        ($final['quality']['validatorApproved']??null)===true&&empty($final['quality']['issues'])&&
        !empty($final['quality']['visionInspected'])&&!empty($final['quality']['browserInspected'])&&
        (($final['requirementLedger']['format']??null)==='legacy'||
            (is_array($final['requirementLedger']['unresolved']??null)&&
                !array_diff($final['requirementLedger']['unresolved'],syndamorph_delivery_boss_visual_requirements($final))))&&
        syndamorph_functional_acceptance($final,$sha)&&syndamorph_design_host_acceptance($final,$sha)&&
        syndamorph_native_responsive_acceptance($final,$sha)&&
        ($source===null||(($sourceQuality['artifactSha256']??null)===$sha&&($sourceQuality['issues']??null)===array()&&
            ($sourceQuality['identity']??null)===syndamorph_production_source_identity($source)))&&
        (!isset($final['sourceAcceptance'])||(($final['sourceAcceptance']['artifactSha256']??null)===$sha&&
            ($final['sourceAcceptance']['passed']??null)===true));
}

function syndamorph_delivery_owner_visual_receipts(array $final,array $answer): array|WP_Error {
    $required=syndamorph_delivery_boss_visual_requirements($final);
    if(!$required||($answer['decision']??null)!=='approved')return array();
    $provided=$answer['visualChecks']??null;
    if(!is_array($provided)||!array_is_list($provided)||count($provided)!==count($required))
        return new WP_Error('sm_delivery_visual_decision','Boss approval must explicitly decide each assigned visual requirement.');
    $receipts=array();
    foreach($provided as $row){
        if(!is_array($row)||!in_array($row['id']??null,$required,true)||isset($receipts[$row['id']])||
            ($row['status']??null)!=='verified'||!is_string($row['reason']??null)||trim($row['reason'])===''||strlen($row['reason'])>1200)
            return new WP_Error('sm_delivery_visual_decision','Boss approval contains an invalid visual requirement decision.');
        $receipts[$row['id']]=array('status'=>'verified','reason'=>trim($row['reason']));
    }
    return $receipts;
}

function syndamorph_delivery_boss_review(array $final,callable $call,?callable $emit,int $outputCap): array|WP_Error {
    $binding=$final['requirementLedger']['deliveryBinding'];
    $preview=$final['artifact']['preview']??null;
    $plan=json_decode($final['outputs']['developer']??'',true);
    $artifacts=array('reference'=>$final['referenceHtml']??null,'native'=>$preview,
        'plan'=>$plan,'viewports'=>$final['quality']['viewportWidths']??array());
    if(is_string($preview))
        $GLOBALS['syndamorph_production_artifact_versions'][hash('sha256',$preview)]=$binding['artifactVersion'];
    if(is_string($artifacts['reference']))
        $GLOBALS['syndamorph_production_artifact_versions'][hash('sha256',$artifacts['reference'])]=
            $final['requirementLedger']['binding']['artifactVersion']??null;
    if(is_array($plan))$GLOBALS['syndamorph_production_artifact_versions'][hash('sha256',wp_json_encode($plan))]=$binding['artifactVersion'];
    $visual=syndamorph_delivery_boss_visual_requirements($final);
    $images=array('images'=>array(),'order'=>array());
    $instruction='Decide delivery for the exact retained artifact and its reconciled receipts. Return only JSON with artifactSha256, evidenceSha256, decision (approved, changes_requested, or needs_review), issues and summary. Echo both checksums from binding. The registered WordPress editor receipt is supplied as evidence. Keep any genuine blocker explicit.';
    if($visual){
        $images=syndamorph_delivery_boss_visual_evidence($final);
        if(is_wp_error($images))return $images;
        $instruction.=' You own the remaining subjective visual criteria. Judge the paired reference/native images at every listed viewport; do not infer design approval from pixel scores alone. To approve, include visualChecks with exactly one {id,status:"verified",reason} per pendingVisualRequirementIds, explaining the observed visual evidence. If not satisfied, request changes or needs_review and state the issue.';
    }
    $answer=$call('boss',$instruction,
        array('binding'=>$binding,'editor'=>$final['deliveryVerification']['editor'],
            'validatorAssessment'=>array('decision'=>'approved','issues'=>$final['quality']['issues']),
            'independentObservations'=>$final['quality']['independentObservations']??array(),
            'pixelComparison'=>$final['quality']['pixelComparison'],
            'requirements'=>array_map(static fn($row)=>array_intersect_key($row,array_flip(
                array('id','owner','status','requirement','reason','evidence'))),$final['requirementLedger']['requirements']),
            'functional'=>$final['stageStatus']['functional'],'responsive'=>$final['stageStatus']['responsive'],
            'sourceFidelity'=>$final['stageStatus']['sourceFidelity'],
            'pendingVisualRequirementIds'=>$visual,'imageOrder'=>$images['order']),$outputCap,$images['images'],'delivery_decision',0.0,$artifacts);
    if(is_wp_error($answer))return $answer;
    $reply=json_decode(syndamorph_native_json_text($answer),true);
    if(($reply['artifactSha256']??null)!==$binding['artifactSha256']||
        ($reply['evidenceSha256']??null)!==$binding['evidenceSha256']||!is_array($reply['issues']??null)||
        !in_array($reply['decision']??null,array('approved','changes_requested','needs_review'),true)||
        ($reply['decision']==='approved'&&$reply['issues']))
        return new WP_Error('sm_delivery_decision_contract','Boss delivery decision did not bind to the current verified evidence.');
    $visualReceipts=syndamorph_delivery_owner_visual_receipts($final,$reply);
    if(is_wp_error($visualReceipts))return $visualReceipts;
    $decision=syndamorph_authority_decision('boss','delivery_decision',$reply,
        array('approved','changes_requested','needs_review'),$emit);
    if(is_wp_error($decision))return $decision;
    $messageType=match($decision['decision']){
        'approved'=>'approval','changes_requested'=>'changes_requested',default=>'escalation',
    };
    syndamorph_dialogue_message($messageType,'boss','developer','delivery_decision',$binding,
        array('decision'=>$reply,'unresolved'=>$final['requirementLedger']['unresolved']),$emit);
    return syndamorph_delivery_apply_boss_decision($final,$decision);
}

function syndamorph_delivery_apply_boss_decision(array $final,array $decision): array|WP_Error {
    $binding=$final['requirementLedger']['deliveryBinding'];
    if(($decision['owner']??null)!=='boss'||($decision['stage']??null)!=='delivery_decision'||
        ($decision['payload']['artifactSha256']??null)!==$binding['artifactSha256']||
        ($decision['payload']['evidenceSha256']??null)!==$binding['evidenceSha256']||
        !in_array($decision['decision']??null,array('approved','changes_requested','needs_review'),true))
        return new WP_Error('sm_delivery_decision_contract','A retained Boss decision did not match the current evidence.');
    $payload=array_replace($decision['payload'],array('decision'=>$decision['decision']));
    $receipts=syndamorph_delivery_owner_visual_receipts($final,$payload);
    if(is_wp_error($receipts))return $receipts;
    if($receipts){
        foreach($final['requirementLedger']['requirements'] as &$row){
            if(!isset($receipts[$row['id']]))continue;
            $row['status']='verified';
            unset($row['reason']);
            $row['evidence']=array('id'=>'boss-visual-delivery','measurement'=>$receipts[$row['id']]);
            $row['history'][]=array('stage'=>'delivery_decision','artifactSha256'=>$binding['artifactSha256'],
                'artifactVersion'=>$binding['artifactVersion'],'evidenceSha256'=>$binding['evidenceSha256'],
                'owner'=>'boss','status'=>'verified','evidence'=>$row['evidence']);
        }
        unset($row);
        $final['requirementLedger']=syndamorph_dialogue_ledger_summary($final['requirementLedger']);
        $final['stageStatus']['blockerIds']=array_values(array_diff($final['stageStatus']['blockerIds']??array(),array_keys($receipts)));
    }
    $approved=$decision['decision']==='approved';
    if($approved&&($final['requirementLedger']['format']??null)!=='legacy'&&
        ($final['requirementLedger']['unresolved']??null)!==array())
        return new WP_Error('sm_delivery_evidence','Boss approval cannot resolve outstanding machine or unassigned requirements.');
    $final['status']=$approved?'completed':'needs_review';
    $final['quality']['deliveryDecision']=$decision;
    $final['quality']['bossApproved']=$approved;
    $final['quality']['reviewPending']=!$approved;
    $final['quality']['terminationReason']=$approved?'quality_resolved':'delivery_review_pending';
    $final['quality']['escalation']=$approved?null:$decision;
    return $final;
}
