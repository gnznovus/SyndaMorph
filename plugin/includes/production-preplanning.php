<?php
/** Bounded, opt-in planning. The orchestrator only validates and routes agent decisions. */
if(!defined('ABSPATH'))exit;
function syndamorph_preplanning_parse(string $text,array $decisions,string $role='',string $task=''): array|WP_Error {
    $fail=static fn(string $field,string $reason)=>new WP_Error('sm_preplanning_contract',
        'Planning response rejected: '.$field.' — '.$reason,
        array('stage'=>'planning','role'=>$role,'task'=>$task,'field'=>$field,'generationCompleted'=>true));
    $answer=json_decode(syndamorph_native_json_text($text),true);
    if(!is_array($answer)||array_is_list($answer))return $fail('response','Expected a JSON object.');
    if(!in_array($answer['decision']??null,$decisions,true))return $fail('decision','Expected exact literal: '.implode(' or ',$decisions).'. Put explanations in summary.');
    if(!is_string($answer['summary']??null)||trim($answer['summary'])===''||strlen($answer['summary'])>1200)return $fail('summary','Expected nonempty text up to 1200 bytes.');
    if(!is_array($answer['constraints']??null)||!array_is_list($answer['constraints'])||count($answer['constraints'])>8)return $fail('constraints','Expected a list of up to eight strings.');
    foreach($answer['constraints'] as $i=>$item)if(!is_string($item)||trim($item)===''||strlen($item)>300)return $fail('constraints['.$i.']','Expected nonempty text up to 300 bytes.');
    if(array_diff(array_keys($answer),array('decision','summary','constraints')))return $fail('response','Unexpected fields.');
    return $answer;
}
function syndamorph_preplanning_contract(array $decisions): string {
    return ' Return ONLY a JSON object, e.g. {"decision":"'.$decisions[0].'","summary":"Human-readable proposal or explanation.","constraints":["Specific constraint."]}. The decision field is an enum: copy exactly one of '.implode(', ',$decisions).'. Never put a sentence in decision. Put all explanations in summary. Summary max 1200 bytes; up to eight constraints, each max 300 bytes. No code, tools or artifact generation.';
}
function syndamorph_preplanning_run(string $brief,array $requirements,array $widths,callable $call,?callable $emit,array $evidence=array()) {
    $base=array('brief'=>$brief,'requirements'=>$requirements,'viewportWidths'=>$widths)+$evidence;
    $designer=$call('designer','Propose a visual strategy before any artifact is produced. Identify responsive composition, native-friendly design and uncertainties. decision must be proposed.'.syndamorph_preplanning_contract(array('proposed')),$base,2048,array(),'plan_design');
    if(is_wp_error($designer))return $designer;
    $design=syndamorph_preplanning_parse($designer,array('proposed'),'designer','plan_design');
    if(is_wp_error($design))return $design;
    if($emit)$emit('planning_proposal',array('role'=>'designer')+$design);
    $developer=$call('developer','Review the proposed strategy against the native compiler contract. Identify infeasible features and suggest compatible alternatives. decision must be feasible or changes_required.'.syndamorph_preplanning_contract(array('feasible','changes_required')),$base+array('designerProposal'=>$design),2048,array(),'plan_feasibility');
    if(is_wp_error($developer))return $developer;
    $technical=syndamorph_preplanning_parse($developer,array('feasible','changes_required'),'developer','plan_feasibility');
    if(is_wp_error($technical))return $technical;
    if($emit)$emit('planning_proposal',array('role'=>'developer')+$technical);
    $boss=$call('boss','Evaluate both proposals against the immutable work order. Approve only if the proposed strategy and technical constraints are compatible and no material disagreement remains. Otherwise request human review. decision must be approved or needs_review.'.syndamorph_preplanning_contract(array('approved','needs_review')),$base+array('designerProposal'=>$design,'developerProposal'=>$technical),2048,array(),'plan_agreement');
    if(is_wp_error($boss))return $boss;
    $decision=syndamorph_preplanning_parse($boss,array('approved','needs_review'),'boss','plan_agreement');
    if(is_wp_error($decision))return $decision;
    if($emit)$emit('planning_agreement',$decision);
    if($technical['decision']==='changes_required'&&$decision['decision']==='approved')
        return new WP_Error('sm_preplanning_disagreement','Boss approval conflicts with Developer feasibility; production is blocked without rewriting either decision.');
    return $decision+array('designerProposal'=>$design,'developerProposal'=>$technical);
}
