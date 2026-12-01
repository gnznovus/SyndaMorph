<?php
/** Bounded, opt-in planning. The orchestrator only validates and routes agent decisions. */
if(!defined('ABSPATH'))exit;
function syndamorph_preplanning_parse(string $text,array $decisions): array|WP_Error {
    $answer=json_decode(syndamorph_native_json_text($text),true);
    if(!is_array($answer)||!in_array($answer['decision']??null,$decisions,true)||
        !is_string($answer['summary']??null)||trim($answer['summary'])===''||strlen($answer['summary'])>1200||
        !is_array($answer['constraints']??null)||count($answer['constraints'])>8||
        array_diff(array_keys($answer),array('decision','summary','constraints')))
        return new WP_Error('sm_preplanning_contract','Planning response does not match the required contract.');
    foreach($answer['constraints'] as $item)if(!is_string($item)||trim($item)===''||strlen($item)>300)
        return new WP_Error('sm_preplanning_contract','Planning constraint is invalid.');
    if(!array_is_list($answer['constraints']))return new WP_Error('sm_preplanning_contract','Planning constraints must be a list.');
    return $answer;
}
function syndamorph_preplanning_run(string $brief,array $requirements,array $widths,callable $call,?callable $emit,array $evidence=array()) {
    $base=array('brief'=>$brief,'requirements'=>$requirements,'viewportWidths'=>$widths)+$evidence;
    $contract=' Return ONLY JSON {"decision":"...","summary":"concise human-readable decision","constraints":["specific constraint"]}. Summary max 1200 bytes; up to eight constraints, each max 300 bytes. No code, tools or artifact generation.';
    $designer=$call('designer','Propose a visual strategy before any artifact is produced. Identify responsive composition, native-friendly design and uncertainties. decision must be proposed.'.$contract,$base,2048,array(),'plan_design');
    if(is_wp_error($designer))return $designer;
    $design=syndamorph_preplanning_parse($designer,array('proposed'));
    if(is_wp_error($design))return $design;
    if($emit)$emit('planning_proposal',array('role'=>'designer')+$design);
    $developer=$call('developer','Review the proposed strategy against the native compiler contract. Identify infeasible features and suggest compatible alternatives. decision must be feasible or changes_required.'.$contract,$base+array('designerProposal'=>$design),2048,array(),'plan_feasibility');
    if(is_wp_error($developer))return $developer;
    $technical=syndamorph_preplanning_parse($developer,array('feasible','changes_required'));
    if(is_wp_error($technical))return $technical;
    if($emit)$emit('planning_proposal',array('role'=>'developer')+$technical);
    $boss=$call('boss','Evaluate both proposals against the immutable work order. Approve only if the proposed strategy and technical constraints are compatible and no material disagreement remains. Otherwise request human review. decision must be approved or needs_review.'.$contract,$base+array('designerProposal'=>$design,'developerProposal'=>$technical),2048,array(),'plan_agreement');
    if(is_wp_error($boss))return $boss;
    $decision=syndamorph_preplanning_parse($boss,array('approved','needs_review'));
    if(is_wp_error($decision))return $decision;
    if($emit)$emit('planning_agreement',$decision);
    if($technical['decision']==='changes_required'&&$decision['decision']==='approved')
        return new WP_Error('sm_preplanning_disagreement','Boss approval conflicts with Developer feasibility; production is blocked without rewriting either decision.');
    return $decision+array('designerProposal'=>$design,'developerProposal'=>$technical);
}
