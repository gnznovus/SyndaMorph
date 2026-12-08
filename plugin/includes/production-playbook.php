<?php
/** Generic, versioned guidance. Job-specific values belong to the pinned work order. */
if (!defined('ABSPATH')) exit;

function syndamorph_production_playbook(string $scope): string {
    $entries=array(
        'global'=>array(
            'skills'=>'Turn mandatory intent into testable requirements: stable ID, decision owner, check stage, observable pass condition, and required evidence. Call out unknowns before production.',
            'techniques'=>'Use requirement IDs in handoffs, proposed changes and reviews. Preserve the approved work order, cite current artifact/evidence, and distinguish observed facts from assumptions.',
            'rules'=>'Do not change an approved requirement without a decision from its owner. Unsupported or missing evidence is unverified, never pass. Follow the response schema and existing permissions and gates.',
        ),
        'boss'=>array(
            'skills'=>'Separate brief/source obligations from preferences and host responsibilities. Identify who owns each decision and where the evidence will exist.',
            'techniques'=>'Write short observable acceptance criteria. When obligations conflict, show alternatives with their tradeoffs and record the authorized decision.',
            'rules'=>'Do not silently drop an obligation or equate a hold with approval. Use only supported check contracts; do not invent selectors, capabilities or proof. Target the semantic section that owns the element or behavior in both reference and native output. When copy and actions may be sibling groups, target their owning section for a section-wide requirement, not a copy-only group. Keep explicitly scoped requirements narrow; do not widen them to obtain a pass.',
        ),
        'designer'=>array(
            'skills'=>'Translate design intent into observable outcomes and explicit alternatives, and identify which decisions need reference, native, or human review.',
            'techniques'=>'Hand off stable requirement IDs, pass conditions, relevant observations and approved alternatives. If an implementation limitation changes intent, explain the alternatives to the decision owner.',
            'rules'=>'Do not treat a preference as mandatory or claim native behavior from reference-only evidence.',
        ),
        'reference'=>array(
            'skills'=>'Create a reference that makes approved intent inspectable.',
            'techniques'=>'Use stable observed targets and preserve the output-only artifact contract. Keep the reference independent from final implementation claims.',
            'rules'=>'Do not use reference evidence to assert native or editor behavior.',
        ),
        'developer'=>array(
            'skills'=>'Translate approved requirements into supported implementation fields and identify affected requirements before editing.',
            'techniques'=>'Compare the smallest proposed change to the pinned handoff, including constraints already satisfied. Preserve unrelated behavior. Before submitting a native plan, check that each required element belongs to its approved section. Do not reuse a logical section ID for an implementation group that contains only part of that section. If the specified scope cannot be honored, ask the decision owner rather than moving proof to another group. When no compliant repair exists, use the supported blocker response and cite the conflict.',
            'rules'=>'Do not substitute a disallowed value or change approved scope. A visual improvement is not permission to violate another requirement.',
        ),
        'validator'=>array(
            'skills'=>'Verify the current artifact against the approved pass condition using independent evidence.',
            'techniques'=>'Report supported outcomes per affected requirement using the task response schema. Separate reference, native, and editor evidence; cite the current version and identify missing coverage.',
            'rules'=>'Do not accept model explanations, stale evidence, or a visual match as proof of a different requirement.',
        ),
    );
    if(!isset($entries[$scope]))return '';
    $lines=array('Production playbook v1 - '.$scope);
    foreach($entries[$scope] as $kind=>$guidance)$lines[]=ucfirst($kind).': '.$guidance;
    return implode("\n",$lines);
}

/** The validator and model guidance share this authored field/type registry. */
function syndamorph_native_guard_fields(): array {
    return array('style.fontFamily'=>array('group','heading','paragraph','button'),'href'=>array('button'),
        'text'=>array('heading','paragraph','button'),'style.textTransform'=>array('heading','paragraph','button'),
        'style.textWrap'=>array('paragraph'));
}

function syndamorph_native_guard_type_diagnostic($guard): array {
    $field=is_array($guard)?($guard['field']??null):null;
    $allowedTypes=is_string($field)?(syndamorph_native_guard_fields()[$field]??array()):array();
    $types=is_array($guard)?($guard['blockTypes']??null):null;
    $unsupported=is_array($types)?array_values(array_filter($types,static fn($type)=>!in_array($type,$allowedTypes,true))):array();
    return array('validBlockTypesForSubmittedField'=>$allowedTypes,'unsupportedBlockTypes'=>$unsupported);
}

/** Only registered, directly authored native fields are executable here. */
function syndamorph_native_guard_contract($guard): ?array {
    $fields=syndamorph_native_guard_fields();
    if(!is_array($guard)||array_diff(array_keys($guard),array('blockTypes','nodeId','field','allowed')))return null;
    $selected=$guard['blockTypes']??null;
    $field=$guard['field']??null;
    $allowed=$guard['allowed']??null;
    $nodeId=$guard['nodeId']??null;
    if(!is_string($field)||!isset($fields[$field])||!is_array($selected)||!array_is_list($selected)||!$selected||count($selected)>count($fields[$field])||!is_array($allowed)||!array_is_list($allowed)||!$allowed||count($allowed)>16||
        ($nodeId!==null&&(!is_string($nodeId)||!preg_match('/^[a-z][a-z0-9-]{0,47}$/D',$nodeId))))return null;
    foreach($selected as $type)if(!in_array($type,$fields[$field],true))return null;
    if(count(array_unique($selected))!==count($selected))return null;
    foreach($allowed as $value)if($value!==null&&(!is_string($value)||$value===''||strlen($value)>240))return null;
    if(in_array(null,$allowed,true)&&!str_starts_with($field,'style.'))return null;
    if($field==='style.fontFamily'&&in_array('button',$selected,true)&&in_array('system-serif',$allowed,true))
        return null;
    if(strlen(json_encode($allowed,JSON_INVALID_UTF8_SUBSTITUTE))>1200)return null;
    return array('blockTypes'=>$selected,'nodeId'=>$nodeId,'field'=>$field,'allowed'=>$allowed);
}

/** Recognize an explicit preset-only restriction without choosing values for the owner. */
function syndamorph_native_guard_required_field(array $requirement): ?string {
    if(!in_array($requirement['dimension']??null,array('implementation','visual'),true))return null;
    $text=($requirement['requirement']??'').' '.($requirement['acceptance']??'');
    if(preg_match('/\bfont famil(?:y|ies)\b/i',$text)&&preg_match('/\binherit(?:ed|ance|s)?\b/i',$text)&&
        preg_match('/\binstalled\s+(?:font\s+)?presets?\b|\binstalledFontPresets\b/i',$text)&&
        preg_match('/\b(?:unless|only|must|(?:is|are)\s+inherited\s+or)\b/i',$text))return 'style.fontFamily';
    return null;
}

/** Compare an authored, compiled-plan value, not computed browser behavior. */
function syndamorph_native_guard_findings(array $specification,array $plan): array {
    $checks=array();
    foreach($specification['requirements']??array() as $row){
        if(!isset($row['nativeGuard']))continue;
        $guard=syndamorph_native_guard_contract($row['nativeGuard']);
        if($guard===null)continue; // New specifications reject malformed checks during normalization.
        $checks[$row['id']]=array('guard'=>$guard,'seen'=>0,'findings'=>array());
    }
    $walk=static function(array $nodes) use(&$walk,&$checks): void {
        foreach($nodes as $node){
            foreach($checks as $id=>&$check){
                $guard=$check['guard'];
                if(!in_array($node['type']??null,$guard['blockTypes'],true)||
                    ($guard['nodeId']!==null&&($node['id']??null)!==$guard['nodeId']))continue;
                $check['seen']++;
                $field=$guard['field'];
                $value=str_starts_with($field,'style.')?($node['style'][substr($field,6)]??null):($node[$field]??null);
                if(!in_array($value,$guard['allowed'],true))
                    $check['findings'][]=array('id'=>$id,'nodeId'=>$node['id']??null,'field'=>$field,'status'=>'mismatch',
                        'value'=>$value,'allowed'=>$guard['allowed']);
            }
            unset($check);
            if(!empty($node['children']))$walk($node['children']);
        }
    };
    $walk($plan['blocks']??array());
    $findings=array();
    foreach($checks as $id=>$check){
        if(!$check['seen'])$findings[]=array('id'=>$id,'field'=>$check['guard']['field'],'status'=>'unverified_target');
        foreach($check['findings'] as $finding)$findings[]=$finding;
    }
    return $findings;
}

/** Compact, ordered handoff; do not send full visual evidence/history back to the repair agent. */
function syndamorph_production_repair_requirements(array $specification,array $ledger): array {
    $rows=array_column($ledger['requirements']??array(),null,'id');
    $handoff=array();
    foreach($specification['requirements']??array() as $requirement){
        $id=$requirement['id'];$row=$rows[$id]??array();
        $handoff[]=array_intersect_key($requirement,array_flip(array('id','target','dimension','requirement','acceptance','nativeGuard')))+
            array('reviewOwner'=>$row['owner']??null,'status'=>$row['status']??'uncertain','checkStages'=>$row['dependencies']??array());
    }
    return $handoff;
}
