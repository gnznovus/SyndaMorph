<?php
/** Exercise transformed requirement targets and typography against disposable WordPress. */
if(PHP_SAPI!=='cli')exit(1);
require '/var/www/html/wp-load.php';
require_once WP_PLUGIN_DIR.'/syndamorph/syndamorph.php';

function binding_test($condition,string $failure): void {
    if(!$condition)throw new RuntimeException($failure);
}
function binding_test_result($result) {
    if(is_wp_error($result))throw new RuntimeException($result->get_error_code().': '.$result->get_error_message());
    return $result;
}

if(getenv('SM_NATIVE_BINDING_ACTION')==='owner'){
    $id=(int)getenv('SM_NATIVE_BINDING_JOB');
    $pending=syndamorph_history_latest($id,'delivery_pending');
    $receipt=syndamorph_history_latest($id,'editor_validation');
    binding_test(($receipt['passed']??false)&&$receipt['blockCount']===7&&
        syndamorph_history_latest($id,'job_complete')===null,'A real editor receipt must precede the owner decision.');
    $final=binding_test_result(syndamorph_delivery_reconcile_editor($pending,$receipt));
    binding_test(syndamorph_delivery_evidence_ready($final,null),'Reconciled evidence is incomplete.');
    binding_test_result(syndamorph_delivery_boss_review($final,
        static fn($owner,$prompt,$input)=>wp_json_encode(array(
            'artifactSha256'=>$input['binding']['artifactSha256'],'evidenceSha256'=>$input['binding']['evidenceSha256'],
            'decision'=>'approved','issues'=>array(),'summary'=>'Controlled owner fixture approves the measured native artifact.')),
        static fn($type,$data)=>syndamorph_history_append($id,$type,$data),1024));
    exit;
}

require_once ABSPATH.'wp-admin/includes/plugin.php';
binding_test_result(activate_plugin('syndamorph/syndamorph.php'));
$fixture=json_decode(file_get_contents('/tmp/gen-000055-native-binding.json'),true,64,JSON_THROW_ON_ERROR);
$reference=$fixture['reference'];$plan=$fixture['plan'];$spec=$fixture['spec'];$original=$fixture['identity'];
$widths=array(1440,768,375);
$compile=static function(array $plan):array {
    $artifact=binding_test_result(syndamorph_compile_block_plan(wp_json_encode($plan)));
    $artifact['contentSha256']=hash('sha256',$artifact['content']);
    return $artifact;
};
$baseline=$compile($plan);
binding_test(hash('sha256',$reference)===$original['referenceSha256']&&
    SyndaMorph_Job_Memory::fingerprint($plan)===$original['planSha256']&&
    $baseline['contentSha256']===$original['contentSha256']&&
    $fixture['archived']['letterOnlyRejection']==='deterministic_regression'&&
    $fixture['archived']['ineligibleEditorReceipt']===false,'The archived artifacts or negative history changed.');
$inspect=static function(string $html)use($widths):array {
    return binding_test_result(syndamorph_collab_inspect($html,$widths,$build,null,null,null,SYNDAMORPH_NATIVE_INSPECTION_CAPABILITIES));
};
$ready=binding_test_result(syndamorph_inspection_ready($widths,SYNDAMORPH_NATIVE_INSPECTION_CAPABILITIES));
$ref=$inspect($reference);
$retained=$inspect($baseline['preview']);
$legacy=syndamorph_native_local_link_checks($spec,$retained);
binding_test($legacy['hero-cta-link']['status']==='failed'&&$legacy['hero-cta-focus']['status']==='verified',
    'The regression no longer demonstrates the selector applying to the wrong artifact.');

$paragraph=$plan['blocks'][0]['children'][1]['children'][1];
$repair=syndamorph_repair_measured($paragraph,$ref,$retained);
$patch=syndamorph_surgery_from_replacement($paragraph,$repair);
binding_test(array_column($patch['changes'],'path')===array('style.fontFamily','style.letterSpacing'),
    'Inherited family and tracking must be repaired together.');
$patched=binding_test_result(syndamorph_surgery_apply($plan,$patch))['plan'];
$originalStyle=$patched['blocks'][0]['children'][1]['children'][1]['style'];
unset($originalStyle['fontFamily'],$originalStyle['letterSpacing']);
$preserved=$patched;
$preserved['blocks'][0]['children'][1]['children'][1]['style']=$originalStyle;
binding_test($preserved===$plan,'The repair touched a previously retained change.');
$artifact=$compile($patched);
$native=$inspect($artifact['preview']);
$before=binding_test_result(syndamorph_collab_compare($ref,$retained));
$after=binding_test_result(syndamorph_collab_compare($ref,$native));
foreach($after as $i=>$comparison){
    $find=static fn(array $sample)=>array_values(array_filter($sample['snapshot']['elements'],
        static fn(array $element):bool=>$element['tag']==='P'))[0];
    $approved=$find($ref[$i]);$repaired=$find($native[$i]);
    binding_test($comparison['pixelDifferenceRatio']<$before[$i]['pixelDifferenceRatio']&&
        $approved['lineRects']===$repaired['lineRects']&&$approved['rect']===$repaired['rect'],
        'The repaired paint, paragraph rectangle or line rectangles do not improve at '.$comparison['width'].'.');
}
$score=static fn($samples,$candidate)=>syndamorph_issue_score(array_merge(
    syndamorph_collab_style_findings($ref,$samples,$candidate),
    syndamorph_visual_geometry_issues(syndamorph_visual_metrics($ref,$samples,$candidate))));
binding_test($score($retained,$plan)===4&&$score($native,$patched)===0,'Replayed defect score must converge from 4 to 0.');
$findings=syndamorph_collab_style_findings($ref,$retained,$plan,$beforeStyles);
$afterFindings=syndamorph_collab_style_findings($ref,$native,$patched,$afterStyles);
$verdict=syndamorph_visual_decision($findings,$afterFindings,syndamorph_visual_metrics($ref,$retained,$plan),
    syndamorph_visual_metrics($ref,$native,$patched),$before,$after,$findings,true,$beforeStyles,$afterStyles);
$assignment=array('focus'=>$findings,'node'=>$paragraph,'nodes'=>array($paragraph['id']),
    'group'=>array('typography|'.$paragraph['id']),'mode'=>'style');
$lesson=syndamorph_learning_operation($assignment,$patch,$verdict,'fixture-gen055');
$learned=syndamorph_learning_rows()[$lesson]??array();
binding_test($verdict['accepted']&&($learned['status']??null)==='verified'&&
    $learned['evidence']['pattern']['properties']===array('style.fontFamily','style.letterSpacing')&&
    !str_contains(wp_json_encode($learned),$paragraph['id'])&&!str_contains(wp_json_encode($learned),'system-serif'),
    'The verified lesson needs both generic properties and must omit the artifact values.');
syndamorph_learning_manage($lesson,'delete');
$inheritedWidth=$retained;
foreach($inheritedWidth[1]['snapshot']['elements'] as &$element)if(($element['node']??null)===$paragraph['id'])$element['rect'][2]-=8;
unset($element);
binding_test(syndamorph_repair_measured($paragraph,$ref,$inheritedWidth)===null,
    'Independent tracking correction should wait when content width also differs.');

$version=$original['version']+1;
$context=array('plan'=>$patched,'version'=>$version,'rendererBuild'=>$ready['build'],'reference'=>$ref);
$verify=static fn($current,$views)=>syndamorph_delivery_functional_receipt($current,$views,$widths,$spec,
    syndamorph_native_verification_interactions($spec),$reference,array(),array(),$context);
$functional=$verify($artifact,$native);
binding_test($functional['status']==='passed'&&
    $functional['nativeChecks']['hero-cta-link']['status']==='verified'&&
    $functional['nativeChecks']['hero-cta-focus']['status']==='verified','The bound native CTA must pass link and focus checks.');
foreach($functional['nativeChecks']['hero-cta-link']['evidence'] as $view){
    $match=$view['binding'];
    binding_test($match['referenceSelector']==='.hero-cta'&&$match['nativePlanNode']==='hero-cta'&&
        in_array('wp-block-button__link',$match['nativeElement']['classes'],true)&&$view['href']==='#explore',
        'Evidence did not identify the actual transformed CTA.');
}
$inaccessible=$artifact;
$inaccessible['preview']=str_replace('<a class="wp-block-button__link','<a tabindex="-1" class="wp-block-button__link',$inaccessible['preview']);
$checks=$verify($inaccessible,$inspect($inaccessible['preview']))['nativeChecks'];
binding_test($checks['hero-cta-focus']['status']==='failed','Real Chromium accepted a Tab-inaccessible CTA.');

$anchor=static fn($href,$class,$node)=>array('tag'=>'A','visible'=>true,'classes'=>array($class),'node'=>$node,
    'id'=>'','normalizedText'=>'More','href'=>$href,'keyboardReachable'=>true);
$source=array('elements'=>array($anchor('/docs/intro','guide',null),$anchor('/support','support',null)));
$compiled=array('elements'=>array($anchor('/support','compiled-link','help'),$anchor('/docs/intro','compiled-link','read')));
$generic=array('blocks'=>array(array('id'=>'nav','type'=>'group','children'=>array(
    array('id'=>'help','type'=>'button','href'=>'/support'),array('id'=>'read','type'=>'button','href'=>'/docs/intro')))));
$mapped=syndamorph_correspondence_control($source,$compiled,$generic,'.guide','nav',array('A'));
binding_test($mapped['nativePlanNode']==='read'&&$mapped['nativeIndex']===1,'Equal link labels confused distinct destinations.');
$ambiguous=$source;$ambiguous['elements'][]=$source['elements'][0];
$duplicate=$compiled;$duplicate['elements'][]=$compiled['elements'][1];
foreach(array(array($ambiguous,$compiled,'.guide'),array($source,$duplicate,'.guide'),array($source,$compiled,'.missing')) as [$left,$right,$selector])
    binding_test(syndamorph_correspondence_control($left,$right,$generic,$selector,'nav',array('A'))['status']==='unresolved',
        'Missing or ambiguous correspondence was accepted.');
$material=array('requirements'=>array(array('id'=>'guide','target'=>'nav','dimension'=>'functional',
    'check'=>array('kind'=>'link','operator'=>'exact','selector'=>'.guide','value'=>'/docs/intro'))));
$context2=array('plan'=>$generic,'identity'=>array(),'reference'=>array(array('width'=>768,'snapshot'=>$source)));
$sample=array(array('width'=>768,'snapshot'=>$compiled));
binding_test(syndamorph_native_local_link_checks($material,$sample,$context2)['guide']['status']==='verified',
    'The mapped exact link failed.');
$material['requirements'][0]['check']['value']='/support';
binding_test(syndamorph_native_local_link_checks($material,$sample,$context2)['guide']['status']==='failed',
    'The exact requirement was satisfied by a different same-label control.');
$material['requirements'][0]['target']='read';
$material['requirements'][0]['check']['operator']='local-fragment';
$source['elements'][0]['href']='#earlier';
$generic['blocks'][0]['children'][1]['href']='#now';
$sample[0]['snapshot']['elements'][1]['href']='#now';
$context2['plan']=$generic;
$context2['reference'][0]['snapshot']=$source;
binding_test(syndamorph_native_local_link_checks($material,$sample,$context2)['guide']['status']==='uncertain',
    'Repeated labels may not resolve a changed destination.');
$context2['reference'][0]['snapshot']['elements'][1]['normalizedText']='Help';
binding_test(syndamorph_native_local_link_checks($material,$sample,$context2)['guide']['status']==='verified',
    'A uniquely bound local-fragment requirement incorrectly demanded the original placeholder.');

$sha=$artifact['contentSha256'];
$responsive=syndamorph_native_responsive_receipt($artifact['preview'],$widths,$native,$ready['build'],$sha);
$host=syndamorph_design_host_accessibility($artifact['preview'],syndamorph_design_host_checks($spec),
    syndamorph_design_wordpress_page_context(),$widths)+array('artifactSha256'=>$sha);
binding_test($responsive['status']==='passed'&&count($responsive['widths'])===8&&$host['status']==='passed',
    'Responsive or host heading evidence is incomplete.');
$bind=syndamorph_dialogue_evidence(syndamorph_dialogue_binding($sha,$version,
    array('native-browser','native-functional','native-host'),array_column($spec['requirements'],'id')),
    array($functional,$host,$responsive));
$acceptance=array('artifact'=>$artifact,'plan'=>$patched,'reference'=>$ref,'referenceHtml'=>$reference,
    'responsive'=>$responsive,'rendererBuild'=>$ready['build'],'visualApproved'=>true);
$ledger=syndamorph_dialogue_native_ledger($fixture['ledger'],$spec,$bind,$native,$functional,$host,$acceptance);
binding_test($ledger['unresolved']===array(),'The current ledger has unresolved criteria: '.wp_json_encode($ledger['unresolved']));
foreach(array('contentSha256','previewSha256','referenceSha256','planSha256','artifactVersion','rendererBuild',
    'observationSha256') as $field){
    $stale=$functional;
    $stale['nativeChecks']['hero-cta-link']['binding']['artifact'][$field]=null;
    $rejected=syndamorph_dialogue_native_ledger($fixture['ledger'],$spec,$bind,$native,$stale,$host,$acceptance);
    binding_test(in_array('hero-cta-link',$rejected['unresolved'],true),'A stale '.$field.' remained verified.');
}

$pending=array('status'=>'verification_pending','outputType'=>'gutenberg','artifact'=>$artifact,'referenceHtml'=>$reference,
    'requirementLedger'=>$ledger,'sourceQuality'=>null,'deliveryVerification'=>array('version'=>1,'contentSha256'=>$sha,
        'artifactVersion'=>$version,'evidenceSha256'=>$bind['evidenceSha256'],'rendererBuild'=>$ready['build']),
    'designApproval'=>array('productionSpecification'=>$spec,'tabPanelSpecification'=>array()),
    'stageStatus'=>array('design'=>'passed','compilation'=>'passed','sourceFidelity'=>'not_applicable','browserQa'=>'passed',
        'wordpressEditor'=>'pending','functional'=>'passed','responsive'=>'passed','hostAccessibility'=>'passed','blockerIds'=>array()),
    'quality'=>array('functionalChecks'=>$functional,'continuousResponsive'=>$responsive,'hostAccessibility'=>$host,
        'viewportWidths'=>$widths,'pixelComparison'=>$after,'issues'=>array(),'independentObservations'=>array(),
        'validatorApproved'=>true,'browserInspected'=>true,'visionInspected'=>true,'bossApproved'=>false),
    'outputs'=>array('developer'=>wp_json_encode($patched)),'estimatedCostUsd'=>0.0);
$job=binding_test_result(syndamorph_history_create('GEN','Offline native binding replay',
    array('outputType'=>'gutenberg','brief'=>'Keep the approved reference and verify its native artifact.',
        'settings'=>array('offlineFixture'=>true))));
syndamorph_history_append($job['id'],'delivery_pending',$pending);
echo 'NATIVE_BINDING_TEST '.wp_json_encode(array('id'=>$job['id'],'content'=>$artifact['content'],'sha'=>$sha,
    'previewSha256'=>hash('sha256',$artifact['preview']),'evidenceSha256'=>$bind['evidenceSha256'],
    'before'=>array_column($before,'pixelDifferenceRatio'),'after'=>array_column($after,'pixelDifferenceRatio'))).PHP_EOL;
