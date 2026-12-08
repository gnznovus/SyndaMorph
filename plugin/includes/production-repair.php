<?php
require_once __DIR__.'/production-evidence.php';
require_once __DIR__.'/production-settings.php';
/** Native production scope, capability and repair policy. No provider calls here. */
if (!defined('ABSPATH')) exit;
function syndamorph_agent_scope(string $role,string $task): bool {
    if($task==='meeting_'.$role&&in_array($role,array('boss','designer','developer','validator'),true))return true;
    return in_array($task,array(
        'boss'=>array('boss','plan_agreement','final_approval','scope_resolution','dispute_resolution','delivery_decision'),
        'validator'=>array('validation','revision_validation'),
        'designer'=>array('designer','plan_design','design_correction'),
        'developer'=>array('reference','developer','plan_feasibility','schema_repair','repair')
    )[$role]??array(),true);
}
function syndamorph_repair_route(array $issues): string {
    // Native fidelity defects never authorize a creative redesign. Explicit scope
    // or design changes require a new reference, not a patch to native alone.
    return 'developer';
}
function syndamorph_repair_prioritize(array $issues): array {
    $severity=array('high'=>3,'medium'=>2,'low'=>1);
    usort($issues,static function(array $a,array $b)use($severity):int {
        $class=static fn(array $issue):array=>array(
            (int)($issue['critical']??false),
            $severity[$issue['severity']??'medium']??2,
            count($issue['components']??array()),
            count($issue['views']??array()),
        );
        return $class($b)<=>$class($a);
    });
    return $issues;
}

function syndamorph_repair_blocker_type(string $reason,array $issues,array $attempts=array()): string {
    if(in_array($reason,array('browser_blocked','visual_compare_blocked','visual_crop_blocked','validator_blocked'),true))return 'missing_evidence';
    foreach($issues as $issue)if(($issue['blockerType']??'')==='capability')return 'capability';
    foreach(array_reverse($attempts) as $attempt) {
        if(in_array($attempt['validation']??null,array('capability','design_constraint','missing_evidence'),true))
            return $attempt['validation'];
    }
    if($reason==='content_review_required')return 'content';
    if($reason==='repair_scope_unsupported')return 'scope';
    return $reason==='design_review_required'?'design_constraint':'implementation';
}

/** Hybrid supplies both edit classes; it is not a deviation from either. */
function syndamorph_repair_requires_deviation(array $requested,string $operationMode): bool {
    $covered=match($operationMode){
        'hybrid'=>array('hybrid','style','structure'),
        'style','structure'=>array($operationMode),
        default=>array(),
    };
    return (bool)array_diff($requested,$covered);
}

/** Keep the Boss findings intact, including instructions that accompany a measured finding. */
function syndamorph_repair_handoff(array $findings,array $assignment,array $plan): array {
    $instructions=array();$requested=array();
    foreach($findings as $finding) {
        if(!is_array($finding))continue;
        $issue=syndamorph_issue_model($finding,$plan);
        if(!$issue || ($issue['category']??'')==='content')continue;
        if(!in_array(syndamorph_issue_key($issue),$assignment['group'],true) &&
            !in_array($issue['component'],$assignment['nodes'],true))continue;
        $instructions[]=$finding;
        // Explicit null is the same as omitted: report evidence without a strategy.
        if(isset($finding['repairStrategy'])) {
            $mode=$finding['repairStrategy'];
            if(!in_array($mode,array('style','structure','hybrid'),true))
                return array('instructions'=>$instructions,'unsupported'=>true,'requested'=>array());
            $requested[$mode]=true;
        }
    }
    return array('instructions'=>$instructions,'requested'=>array_keys($requested),
        'unsupported'=>!$assignment['wrapParents'] && (isset($requested['structure'])||isset($requested['hybrid'])));
}

/**
 * Return the smallest existing non-root group containing two dependent findings.
 * Never broaden a leaf repair to the page root just to include unrelated siblings.
 */
function syndamorph_repair_component_owner(array $blocks,string $first,string $second): ?string {
    $paths=array();
    $walk=static function(array $nodes,array $trail)use(&$walk,&$paths):void {
        foreach($nodes as $node) {
            if(!is_array($node)||!is_string($node['id']??null))continue;
            $path=array_merge($trail,array($node['id']));
            $paths[$node['id']]=$path;
            $walk($node['children']??array(),$path);
        }
    };
    $walk($blocks,array());
    if(!isset($paths[$first],$paths[$second]))return null;
    $common=array_values(array_intersect($paths[$first],$paths[$second]));
    for($i=count($common)-1;$i>=0;$i--) {
        $id=$common[$i];
        $node=syndamorph_collab_find($blocks,$id);
        if($node!==null && in_array($node['type']??'',array('group','column','buttons'),true) &&
            (count($paths[$id])>1 || $id===$first || $id===$second))return $id;
    }
    return null;
}
function syndamorph_repair_assignment(array $plan,array $issues,SyndaMorph_Job_Memory $memory,bool $useLearning=true,array $metrics=array(),?array &$deferredScopes=null): ?array {
    $editable=array_values(array_filter(syndamorph_repair_prioritize($issues),
        static fn($issue)=>($issue['category']??'')!=='content' &&
            syndamorph_collab_find($plan['blocks'],$issue['component'])!==null));
    $deferredScopes=array();
    $fingerprint=SyndaMorph_Job_Memory::fingerprint($plan);
    $fingerprints=syndamorph_collab_fingerprints($plan);
    foreach($editable as $lead) {
        $owner=$lead['component'];
        $dependentCategories=array('typography','spacing','height','wrapping','alignment');
        $componentScope=false;
        // When QA reports coupled typography/geometry defects, repair their
        // nearest shared component atomically instead of bouncing between leaves.
        if(in_array($lead['category']??'',$dependentCategories,true)) {
            foreach($editable as $issue) {
                if($issue===$lead||!in_array($issue['category']??'',$dependentCategories,true))continue;
                $shared=syndamorph_repair_component_owner($plan['blocks'],$owner,$issue['component']);
                if($shared!==null && $shared!==$plan['blocks'][0]['id']) {
                    $owner=$shared;$componentScope=true;
                    break;
                }
            }
        }
        // A rejected measured candidate can reveal coupled geometry defects
        // absent from the retained issue list. Reuse that evidence to expand
        // the NEXT repair, without committing any regressed candidate output.
        if(!$componentScope && in_array($lead['category']??'',$dependentCategories,true)) {
            $feedback=$memory->feedback($lead['component'],array(),3);
            foreach($feedback as $prior) {
                if(($prior['outcome']??'')!=='visual_regression' ||
                    (empty($prior['geometryDeltas'])&&empty($prior['introducedIssues'])))continue;
                $shared=syndamorph_repair_component_owner($plan['blocks'],$owner,$owner);
                if($shared!==null && $shared!==$plan['blocks'][0]['id'] && $shared!==$owner) {
                    $owner=$shared;$componentScope=true;
                    break;
                }
            }
        }
        $node=syndamorph_collab_find($plan['blocks'],$owner);
        $focus=array();
        $nodes=array($owner);
        $layoutCategories=array('spacing','alignment','height','wrapping');
        $layout=$componentScope || in_array($lead['category']??'', $layoutCategories,true) ||
            in_array($lead['repairStrategy']??'',array('structure','hybrid'),true) ||
            preg_match('/spacing|layout|align|position|wrap/i',$lead['id']??'');
        $descendants=array_column(syndamorph_surgery_context($node,121),'id');
        foreach($editable as $issue) {
            $related=$issue['component']===$owner ||
                ($layout && in_array($issue['component'],$descendants,true) &&
                    in_array($issue['category']??'',array_merge($layoutCategories,array('typography')),true));
            if(!$related)continue;
            $focus[]=$issue;
            $nodes[]=$issue['component'];
            array_push($nodes,...array_intersect($issue['components']??array(),$descendants));
            if(count($focus)>=syndamorph_production_setting('focus_components'))break;
        }
        $wrapParents=array();
        $nodes=array_values(array_unique($nodes));
        if($layout) {
            // Bound the edit scope while exposing eligible containers and their
            // direct children. Intermediate groups on the path to a finding
            // are valid wrap parents, even when they have just one child.
            foreach(array_reverse(syndamorph_surgery_context($node,121)) as $entry) {
                if(!in_array($entry['type'],array('group','column','buttons'),true))continue;
                $container=syndamorph_collab_find($plan['blocks'],$entry['id']);
                $children=array_column($container['children']??array(),'id');
                if($entry['id']!==$owner && !array_intersect($children,$nodes) &&
                    !in_array($entry['id'],$nodes,true))continue;
                $expanded=array_values(array_unique(array_merge($nodes,array($entry['id']),$children)));
                if(count($expanded)>syndamorph_production_setting('repair_nodes'))continue;
                $nodes=$expanded;
                if(in_array($entry['type'],array('group','column'),true) && count($children)>=1 && count($children)<=12)$wrapParents[]=$entry['id'];
            }
        }
        $group=array_map('syndamorph_issue_key',$focus);
        $scopeFingerprint=SyndaMorph_Job_Memory::fingerprint(array(
            'lead'=>$group[0],'owner'=>$owner,'nodes'=>array_intersect_key($fingerprints,array_flip($nodes)),
            'measurements'=>$metrics[$group[0]]['views']??array(),
        ));
        if($memory->scopeDeferred($fingerprint,$scopeFingerprint)) {
            $deferredScopes[]=array('component'=>$owner,'issue'=>$lead['id'],'scopeSha256'=>$scopeFingerprint);
            continue;
        }
        $attempts=$memory->operationsOn($scopeFingerprint,$group);
        $used=array_column($attempts,'strategy');
        $usedModes=array_column($attempts,'operationMode');
        $strategy='style';
        $priorityNodes=array_slice($nodes,0,syndamorph_production_setting('repair_nodes'));
        $wrapParents=array_values(array_filter($wrapParents,static fn($parent)=>in_array($parent,$priorityNodes,true)));
        if($useLearning && !$used && $wrapParents &&
            syndamorph_learning_match_operation(array('focus'=>$focus,'node'=>$node,'nodes'=>array_values(array_unique($nodes)),'mode'=>'structure'))) {
            $strategy='structure';
        }
        if(in_array($strategy,$usedModes,true) || (!$usedModes && in_array($strategy,$used,true))) {
            $failures=array_column($attempts,'validation');
            if((in_array('patch_contract',$failures,true)||in_array('compiler',$failures,true)) &&
                !in_array('contract_correction',$used,true)) {
                $strategy='contract_correction';
            }elseif($wrapParents && !in_array('structure',$used,true) &&
                !array_intersect(array('structure','hybrid'),$usedModes)) {
                $strategy='structure';
            }
        }
        return array('id'=>$owner,'node'=>$node,'focus'=>$focus,'group'=>$group,'strategy'=>$strategy,
            'granularity'=>$componentScope?'component':'element',
            'mode'=>$wrapParents?($strategy==='structure'?'structure':'adaptive'):'style',
            'nodes'=>array_slice($nodes,0,syndamorph_production_setting('repair_nodes')),
            'wrapParents'=>$wrapParents,'baselineFingerprint'=>$fingerprint,'strategyFingerprint'=>$scopeFingerprint);
    }
    return null;
}
function syndamorph_issue_score(array $issues): int {
    $weights=array();
    foreach($issues as $issue) {
        $key=$issue['scoreGroup']??$issue['group']??count($weights);
        $weight=array('high'=>syndamorph_production_setting('score_high'),'medium'=>syndamorph_production_setting('score_medium'),'low'=>syndamorph_production_setting('score_low'))[$issue['severity']??'medium']??4;
        $weights[$key]=max($weights[$key]??0,$weight);
    }
    return array_sum($weights);
}
function syndamorph_issue_key(array $issue): string {
    return $issue['group']??(($issue['component']??'').'|'.($issue['id']??''));
}
function syndamorph_issue_merge(array $issues): array {
    $out=array();
    foreach($issues as $issue) {
        if(!is_array($issue)||!is_string($issue['detail']??null))continue;
        if(isset($issue['status']) && $issue['status']!=='open')continue;
        $key=syndamorph_issue_key($issue);
        if(!isset($out[$key])) {
            $out[$key]=$issue;
            continue;
        }
        if(isset($out[$key]['measurement']) && ($issue['source']??'')==='model')continue;
        if(isset($issue['measurement']) || syndamorph_issue_score(array($issue))>syndamorph_issue_score(array($out[$key]))) {
            $out[$key]=$issue;
        }
    }
    return array_values($out);
}
/** Recover one orphaned property opener on a negative review, never approval. */
function syndamorph_decode_scoped_revision_review(string $raw): ?array {
    $text=syndamorph_native_json_text($raw);
    $record=json_decode($text,true,32);
    if(is_array($record))return $record;
    if(json_last_error()!==JSON_ERROR_SYNTAX||strlen($text)>16000||
        substr_count($text,',"}')!==1)return null;
    // The observed complete issue finished a string value, then emitted
    // a comma and opening quote before immediately closing the object.
    $clean=preg_replace('/(?<="),"}(?=\s*(?:,\s*\{|\]))/', '}', $text, 1, $count);
    if($count!==1||!is_string($clean))return null;
    $record=json_decode($clean,true,32);
    if(($record['decision']??null)!=='changes_requested'||!is_string($record['summary']??null)||
        !is_array($record['issues']??null)||!array_is_list($record['issues'])||!$record['issues'])return null;
    foreach($record['issues'] as $issue){
        if(!is_array($issue)||!is_string($issue['id']??null)||!is_string($issue['component']??null)||
            !is_string($issue['detail']??null)||trim($issue['detail'])==='')return null;
    }
    return $record;
}

function syndamorph_reviewer_issue_detail_bytes(): int { return 2000; }
function syndamorph_issue_model(array $issue,array $plan): ?array {
    if(!is_string($issue['detail']??null)||trim($issue['detail'])==='')return null;
    $detail=trim($issue['detail']);
    $detailLimit=syndamorph_reviewer_issue_detail_bytes();
    $detailTruncated=strlen($detail)>$detailLimit;
    if($detailTruncated)$detail=mb_strcut($detail,0,$detailLimit,'UTF-8');
    if(isset($issue['status']) && $issue['status']!=='open')return null;
    if(isset($issue['kind']) && $issue['kind']!=='implementation')return null;
    $id=$issue['component']??'';
    if(!is_string($id)||syndamorph_collab_find($plan['blocks'],$id)===null)return null;
    $key=sanitize_key((string)($issue['id']??''));
    if($key==='')return null;
    $category=$issue['category']??'';
    $root=$plan['blocks'][0]['id']??'blocks[0]';
    // Support older QA responses while current prompts name the measured categories.
    if($category==='' && preg_match('/^(?:layout-root-.*centering|spacing-root-(?:gap-collapse|min-height))$/D',$key)) {
        $category=str_contains($key,'centering')?'alignment':(str_contains($key,'min-height')?'height':'spacing');
        $issue['scope']='section';
    }
    $normalized=array('id'=>$key,'component'=>$id,
        'severity'=>in_array($issue['severity']??'',array('high','medium','low'),true)?$issue['severity']:'medium',
        'detail'=>$detail,'source'=>'model');
    if($detailTruncated)$normalized['detailTruncated']=true;
    if(array_key_exists('repairStrategy',$issue))$normalized['repairStrategy']=$issue['repairStrategy'];
    if($category==='content' || str_starts_with($key,'copy-'))$normalized['category']='content';
    if(in_array($category,array('alignment','height','spacing','typography','wrapping'),true)) {
        $owner=($issue['scope']??'')==='section'?$root:$id;
        $normalized['group']=$category.'|'.$owner;
        $normalized['category']=$category;
    }
    return $normalized;
}
/** Safe measured leaf repair: only a value stable at every inspected width,
 * unique matching text, and a supported property. Never infer responsive CSS
 * from one viewport. Compilation and browser QA remain mandatory. */
function syndamorph_repair_measured(array $node,array $reference,array $native): ?array {
    if(!in_array($node['type']??'',array('heading','paragraph','button'),true)||empty($node['text']))return null;
    $text=trim($node['text']);$maps=array();$widths=array();
    if(!$reference||array_column($reference,'width')!==array_column($native,'width'))return null;
    foreach(array($reference,$native) as $samples) {
        $set=array();$boxes=array();
        foreach($samples as $sample) {
            $matches=array_values(array_filter($sample['snapshot']['elements']??array(),static fn($e)=>trim((string)($e['text']??''))===$text && in_array(strtolower($e['tag']??''),array('h1','h2','h3','h4','h5','h6','p','a','button'),true)));
            if(count($matches)!==1)return null;
            $set[]=$matches[0]['styles']??array();
            $boxes[]=array($matches[0]['rect'][2]??null,$matches[0]['styles']['padding']??null);
        }
        $maps[]=$set;
        $widths[]=$boxes;
    }
    $count=count($reference);
    if($count<3||count($maps[0])!==$count||count($maps[1])!==$count)return null;
    $replacement=$node;
    // Fluid theme typography can rescale a fixed native CTA declaration.
    // Hold only the observed fixed size; do not infer a size for fluid references.
    $fixed=array_column($maps[0],'fontSize');
    $rendered=array_column($maps[1],'fontSize');
    $fixedButtonSize=$node['type']==='button'&&count($fixed)===$count&&count($rendered)===$count&&
        count(array_unique($fixed))===1&&count(array_unique($rendered))>1&&
        in_array($fixed[0],$rendered,true)&&preg_match('/^\d{1,3}(?:\.\d{1,3})?px$/D',$fixed[0])&&
        preg_match('/^\d{1,3}(?:\.\d{1,4})?(?:px|rem)$/D',$node['style']['fontSize']??'');
    if($fixedButtonSize){
        $size=$fixed[0];
        $replacement['style']['fontSize']="clamp($size,$size,$size)";
        // Use a unitless ratio only when the reference line height is stable.
        $line=array_column($maps[0],'lineHeight');$currentLine=array_column($maps[1],'lineHeight');
        if(count($line)===$count&&count($currentLine)===$count&&count(array_unique($line))===1&&
            $line!==$currentLine&&preg_match('/^\d{1,3}(?:\.\d{1,3})?px$/D',$line[0])&&(float)$size>0){
            $ratio=round((float)$line[0]/(float)$size,4);
            if($ratio>=1&&$ratio<=2.5&&abs($ratio*(float)$size-(float)$line[0])<0.01)
                $replacement['style']['lineHeight']=$ratio;
        }
    }
    $sourceFonts=array_map('syndamorph_production_font_identity',array_column($maps[0],'fontFamily'));
    $nativeFonts=array_map('syndamorph_production_font_identity',array_column($maps[1],'fontFamily'));
    $matchedBoxes=$widths[0]===$widths[1]&&!in_array(null,array_column($widths[0],0),true)&&
        !in_array(null,array_column($widths[0],1),true);
    $needsSerif=in_array($node['type'],array('heading','paragraph'),true)&&
        $sourceFonts===array_fill(0,$count,'system-serif')&&count($nativeFonts)===$count&&$nativeFonts!==$sourceFonts;
    if($needsSerif&&$matchedBoxes)$replacement['style']['fontFamily']='system-serif';
    foreach(array('fontWeight','fontSize','letterSpacing','color') as $key) {
        if($key==='fontSize'&&$fixedButtonSize)continue;
        $values=array_column($maps[0],$key);$current=array_column($maps[1],$key);
        if($key==='letterSpacing'){
            if($needsSerif&&!$matchedBoxes)continue;
            $values=array_map('syndamorph_production_letter_spacing',$values);
            $current=array_map('syndamorph_production_letter_spacing',$current);
        }
        if(count($values)!==$count||count($current)!==$count||count(array_unique($values))!==1||$values===$current)continue;
        $v=$values[0];
        if($key==='color'&&preg_match('/^rgb\(\s*(\d{1,3}),\s*(\d{1,3}),\s*(\d{1,3})\s*\)$/D',$v,$m)&&max(array_slice($m,1))<=255)$v=sprintf('#%02x%02x%02x',$m[1],$m[2],$m[3]);
        if($key==='fontWeight'&&!preg_match('/^[1-9]00$/D',$v))continue;
        if($key==='fontSize'&&!preg_match('/^\d{1,3}(?:\.\d{1,3})?px$/D',$v))continue;
        if($key==='letterSpacing'&&!preg_match('/^-?\d{1,3}(?:\.\d{1,3})?px$/D',$v))continue;
        if($key==='color'&&!preg_match('/^#[0-9a-f]{6}$/iD',$v))continue;
        $replacement['style'][$key]=$v;
    }
    return SyndaMorph_Job_Memory::fingerprint($replacement)===SyndaMorph_Job_Memory::fingerprint($node)?null:array('id'=>$node['id'],'replacement'=>$replacement);
}

/** Combine independently measured leaf typography fixes within an existing style-only scope. */
function syndamorph_repair_measured_typography_group(array $plan,array $assignment,array $focus,array $reference,array $native): ?array {
    if(($assignment['strategy']??null)!=='style'||count($focus)<2)return null;
    $changes=array();$seen=array();
    foreach($focus as $issue){
        $id=$issue['component']??null;
        if(($issue['category']??null)!=='typography'||($issue['source']??null)!=='browser'||empty($issue['measurement'])||
            !is_string($id)||!in_array($id,$assignment['nodes']??array(),true))return null;
        if(isset($seen[$id]))continue;
        $seen[$id]=true;
        $node=syndamorph_collab_find($plan['blocks'],$id);
        if($node===null)return null;
        $replacement=syndamorph_repair_measured($node,$reference,$native);
        if($replacement===null)return null;
        $patch=syndamorph_surgery_from_replacement($node,$replacement);
        if(empty($patch['changes']))return null;
        foreach($patch['changes'] as $change){
            if(!in_array($change['path']??null,array('style.fontWeight','style.fontSize','style.letterSpacing'),true))return null;
            $changes[]=$change+array('target'=>$id);
        }
    }
    if(count($seen)<2||count($changes)>syndamorph_production_setting('developer_surgery_edits'))return null;
    return array('diagnosis'=>'Match independently measured typography for affected leaves at all inspected widths.',
        'changes'=>$changes);
}

/** Scope can belong to a parent even when all findings target one Button. */
function syndamorph_repair_measured_button_typography(array $plan,array $assignment,array $focus,array $reference,array $native): ?array {
    if(($assignment['strategy']??null)!=='style'||!$focus)return null;
    $id=$focus[0]['component']??null;
    if(!is_string($id)||!in_array($id,$assignment['nodes']??array(),true))return null;
    $measured=false;
    foreach($focus as $issue){
        if(($issue['component']??null)!==$id||!in_array($issue['category']??null,array('typography','height'),true))return null;
        $measured=$measured||(($issue['category']??null)==='typography'&&
            ($issue['source']??null)==='browser'&&!empty($issue['measurement']));
    }
    $leaf=syndamorph_collab_find($plan['blocks'],$id);
    if(!$measured||($leaf['type']??null)!=='button')return null;
    $replacement=syndamorph_repair_measured($leaf,$reference,$native);
    if($replacement===null)return null;
    $patch=syndamorph_surgery_from_replacement($leaf,$replacement);
    $changes=array();
    foreach($patch['changes']??array() as $change){
        if(!in_array($change['path']??null,array('style.fontWeight','style.fontSize','style.lineHeight','style.letterSpacing'),true))return null;
        $changes[]=$change+array('target'=>$id);
    }
    if(!$changes||count($changes)>syndamorph_production_setting('developer_surgery_edits'))return null;
    return array('diagnosis'=>'Match the scoped Button typography measured at all inspected widths.','changes'=>$changes);
}

/** Try the existing conservative font inheritance normalizer on a measured button. */
function syndamorph_repair_measured_button_family(array $plan,array $node,array $reference,array $native): ?array {
    if(($node['type']??null)!=='button'||empty($node['id'])||isset($node['style']['fontFamily'])||
        count($native)<3||array_column($reference,'width')!==array_column($native,'width'))return null;
    foreach($native as $i=>$sample){
        $matches=array_values(array_filter(syndamorph_collab_pairs($reference[$i]['snapshot']['elements']??array(),
            $sample['snapshot']['elements']??array(),$plan),static fn($pair)=>$pair['owner']===$node['id']&&
                in_array(strtolower($pair['reference']['tag']??''),array('a','button'),true)&&
                strtolower($pair['native']['tag']??'')==='a'));
        if(count($matches)!==1||
            syndamorph_production_font_identity($matches[0]['reference']['styles']['fontFamily']??null)!=='system-serif'||
            !trim((string)($matches[0]['native']['styles']['fontFamily']??''))||
            syndamorph_production_font_identity($matches[0]['native']['styles']['fontFamily'])==='system-serif')return null;
    }
    $probe=$plan;
    $leaf=&syndamorph_collab_find($probe['blocks'],$node['id']);
    if($leaf===null)return null;
    $leaf['style']['fontFamily']='system-serif';
    unset($leaf);
    $error=syndamorph_compile_block_plan(wp_json_encode($probe));
    if(!is_wp_error($error))return null;
    $fixed=syndamorph_surgery_normalize($probe,array('code'=>$error->get_error_code(),
        'field'=>$error->get_error_data()['field']??null,'message'=>$error->get_error_message()));
    $receipt=$fixed['normalization']??array();
    if(($receipt['operation']??null)!=='inherit_uniform_button_font'||($receipt['component']??null)!==$node['id']||
        empty($receipt['ancestorId'])||$receipt['ancestorId']===($plan['blocks'][0]['id']??null))return null;
    return array('diagnosis'=>'The same reference control measures the built-in serif family at every width. The nearest eligible Group can inherit it without changing other authored text families; verify the rendered candidate.',
        'changes'=>array(array('target'=>$receipt['ancestorId'],'path'=>'style.fontFamily','value'=>'system-serif')));
}

/** Compare a single standalone design CTA with the locally rendered native Button baseline. */
function syndamorph_standalone_cta_font_findings(array $reference, array $native): array {
    if(count($reference)<3||array_column($reference,'width')!==array_column($native,'width'))return array();
    $views=array();$label=null;
    foreach($reference as $i=>$sample){
        $links=static fn(array $view):array=>array_values(array_filter($view['snapshot']['elements']??array(),
            static fn($el)=>($el['tag']??null)==='A'&&($el['visible']??false)===true));
        $r=$links($sample);$n=$links($native[$i]);
        if(count($r)!==1||count($n)!==1)return array();
        $text=$r[0]['normalizedText']??null;
        $rFont=$r[0]['styles']['fontFamily']??null;$nFont=$n[0]['styles']['fontFamily']??null;
        if(!is_string($text)||$text===''||($label!==null&&$text!==$label)||
            !is_string($rFont)||trim($rFont)===''||!is_string($nFont)||trim($nFont)==='')return array();
        $label=$text;
        $views[]=array('width'=>$sample['width'],'reference'=>$rFont,'nativeDefault'=>$nFont,
            'same'=>syndamorph_production_font_identity($rFont)===syndamorph_production_font_identity($nFont));
    }
    if(!array_filter($views,static fn($view)=>!$view['same']))return array();
    return array(array('id'=>'standalone-cta-native-font','target'=>$label,'views'=>$views,
        'reason'=>'The native Button baseline does not inherit the assumed reference CTA font. If the target host supports the exact installed preset, compile and measure it on the Button before deciding whether a conflict exists. If unsupported and styling is optional, use the measured native family. If unsupported and required, keep the requirement and report the conflict. Verify changed line boxes and height.'));
}

function syndamorph_standalone_cta_font_probe(array $viewports): array {
    $probe=array('version'=>1,'blocks'=>array(array('id'=>'font-probe','type'=>'group','children'=>array(
        array('id'=>'font-probe-heading','type'=>'heading','level'=>2,'text'=>'Native style sample'),
        array('id'=>'font-probe-actions','type'=>'buttons','children'=>array(
            array('id'=>'font-probe-link','type'=>'button','text'=>'Native button sample','href'=>'#sample')
        ))
    ))));
    $artifact=syndamorph_compile_block_plan(wp_json_encode($probe));
    if(is_wp_error($artifact)||empty($artifact['preview']))return array();
    $samples=syndamorph_production_tool('designer','playwright.inspect',
        array('html'=>$artifact['preview'],'viewports'=>$viewports));
    return is_array($samples)?$samples:array();
}

/** Preflight checks for reference-only features the current native schema cannot reproduce.
 * Host-owned interaction states are intentionally not section repair targets. */
function syndamorph_reference_capability_notes(string $html): array {
    $notes=array();
    if(preg_match('/(?<![\w-])max-width\s*:\s*[^;{}]+/i',$html))$notes[]='Leaf max-width requires a constrained group layout; verify wrapping.';
    if(preg_match('/(?<![\w-])(?:grid-template-areas\s*:|position\s*:\s*(?:absolute|fixed|sticky)|transform\s*:|clip-path\s*:)/i',$html))$notes[]='Reference contains layout effects outside current native block capabilities.';
    if(preg_match('/(?<![\w-])text-wrap(?:-style)?\s*:\s*(?:balance|pretty)\b/i',$html))
        $notes[]='Paragraph text-wrap: pretty can use the registered native paragraph style. Check other wrapping effects for native feasibility.';
    if(preg_match('/(?<![\w-])(?:row-gap|column-gap|gap)\s*:\s*clamp\(/i',$html))
        $notes[]='Core WordPress discards fluid blockGap. Evaluate supported child spacing or request a design decision.';
    if(preg_match('/<\\s*(?:img|video|svg|canvas|table|ul|ol)\\b/i',$html))$notes[]='Reference contains elements outside current native block schema.';
    return $notes;
}
/**
 * Active effects that the native section contract cannot render. The renderer
 * supplies observed style and geometry at the requested widths.
 */
function syndamorph_reference_unrealizable(array $samples,array $approvedScrollIds=array()): array {
    $features=array();$controlWidths=array();
    foreach($samples as $sample) {
        $width=$sample['width'];
        if(($sample['snapshot']['overflow']??false)===true) {
            $features['horizontal-overflow']['capability']='horizontal-overflow';
            $features['horizontal-overflow']['target']='section';
            $features['horizontal-overflow']['views'][$width]='Document scroll width exceeds the viewport.';
        }
        foreach($sample['snapshot']['elements']??array() as $index=>$element) {
            $tag=$element['tag']??'';
            $target=mb_substr((string)($element['normalizedText']??$element['text']??''),0,110);
            if(($element['localHorizontalScroll']??false)===true&&
                !in_array($element['scrollReference']??null,$approvedScrollIds,true)){
                $key='unclassified-horizontal-scroll|'.$index;
                $features[$key]['capability']='unclassified-horizontal-scroll';
                $features[$key]['target']=$element['scrollReference']??'section';
                $features[$key]['views'][$width]='Horizontal scroll area needs an approved native interaction.';
            }
            $wrap=$element['styles']['textWrapStyle']??null;
            if(in_array($wrap,array('balance','pretty'),true) && ($element['wrapChangesGeometry']??false)===true&&
                !($wrap==='pretty'&&$tag==='P')) {
                $key='text-wrap|'.$index;
                $features[$key]['capability']='text-wrap';
                $features[$key]['target']=$target;
                $features[$key]['views'][$width]=$wrap;
            }
            if(in_array($tag,array('A','BUTTON'),true) && ($element['visible']??true)!==false &&
                !empty($element['rect'][2]) && isset($element['widthValue'])) {
                $identity=$tag.'|'.$target.'|'.($element['href']??'').'|'.$index;
                $controlWidths[$identity]['target']=$target;
                $parentWidth=($sample['snapshot']['elements'][$element['parent']??-1]['rect'][2]??null);
                $display=$element['styles']['display']??null;
                $fillsParent=is_numeric($parentWidth)&&$parentWidth>0&&abs($parentWidth-$element['rect'][2])<=2;
                $inlineIntrinsic=is_numeric($parentWidth)&&$parentWidth>0&&
                    $element['rect'][2]<$parentWidth-2&&in_array($display,array('inline','inline-block','inline-flex'),true);
                $effective=$element['widthValue']==='100%'||($display==='block'&&$fillsParent)?'full':
                    ($element['widthValue']==='auto'&&$inlineIntrinsic?'intrinsic':null);
                $controlWidths[$identity]['views'][$width]=array('value'=>$element['widthValue'],'borderBox'=>$element['rect'][2],
                    'display'=>$display,'parentWidth'=>$parentWidth,'effectiveWidth'=>$effective);
            }
        }
    }
    foreach($controlWidths as $index=>$control) {
        $percent=array_column($control['views'],'value');
        $effective=array_column($control['views'],'effectiveWidth');
        // Block-level auto width can fill its parent without an explicit 100%.
        if((in_array('100%',$percent,true)&&in_array('auto',$percent,true))||
            (in_array('full',$effective,true)&&in_array('intrinsic',$effective,true))) {
            $features['responsive-cta-width|'.$index]=array(
                'capability'=>'responsive-cta-width','target'=>$control['target'],'views'=>$control['views']);
        }
    }
    return array_values($features);
}

function syndamorph_repair_content_signature(array $node): array {
    $result=array();
    if(isset($node['text']))$result[]=array('text'=>$node['text'],'href'=>$node['href']??null,'type'=>$node['type']??null)+
        (!empty($node['preserveLineBreaks'])?array('preserveLineBreaks'=>true):array());
    if(($node['type']??null)==='tabs')$result[]=array('type'=>'tabs','id'=>$node['id']??null,'panels'=>$node['panels']??null);
    foreach($node['children']??array() as $child)if(is_array($child))$result=array_merge($result,syndamorph_repair_content_signature($child));
    return $result;
}

/** Find the nearest documented common container across distinct paired text branches. */
function syndamorph_repair_reference_frame(array $elements,array $pairs): ?array {
    $common=null;
    foreach($pairs as $pair){
        $parent=$pair['reference']['parent']??null;
        $chain=array();
        while(is_int($parent)&&isset($elements[$parent])&&!isset($chain[$parent])){
            $chain[$parent]=true;
            $parent=$elements[$parent]['parent']??null;
        }
        $common=$common===null?$chain:array_intersect_key($common,$chain);
        if(!$common)return null;
    }
    $key=$common?array_key_first($common):null;
    return $key===null?null:$elements[$key];
}

/**
 * In a vertical Stack, a sole constrained child can shrink and stay at the
 * start edge even though its own children have a valid contentSize.
 */
function syndamorph_repair_constrained_parent(array $node,array $reference,array $native): ?array {
    $inner=$node['children'][0]??array();
    if(($node['type']??'')!=='group'||
        array_key_exists('contentWidth',$node['style']??array()) ||
        !in_array($node['style']['justifyContent']??'left',array('left','center'),true) ||
        count($node['children']??array())!==1||($inner['type']??'')!=='group'||
        !isset($inner['id'],$inner['style']['contentWidth'])||!$reference||count($reference)!==count($native))return null;
    $needsStretch=false;$nativePadding=false;$referenceHasPadding=false;
    foreach($reference as $i=>$sample) {
        $ref=$sample['snapshot']['elements']??array();
        $out=$native[$i]['snapshot']['elements']??array();
        $bounded=array_values(array_filter($out,static fn($el)=>($el['node']??null)===$inner['id']));
        $pairs=syndamorph_collab_pairs($ref,$out,array('blocks'=>array($node)));
        $pairs=array_values(array_filter($pairs,static fn($pair)=>
            ($pair['reference']['visible']??true)&&($pair['native']['visible']??true)));
        $frame=count($pairs)>=2?syndamorph_repair_reference_frame($ref,$pairs):null;
        if($frame===null||!isset($out[0],$bounded[0]))return null;
        $root=$ref[0]['rect']??array();$r=$frame['rect']??array();$n=$bounded[0]['rect']??array();
        $nativeRoot=$out[0]['rect']??array();
        if(count($root)!==4||count($r)!==4||count($n)!==4||count($nativeRoot)!==4||
            ($out[0]['node']??null)!==$node['id']||($out[0]['styles']['display']??null)!=='flex')return null;
        $center=static fn(array $box):float=>$box[0]+$box[2]/2;
        if(abs($center($root)-$center($r))>2)return null;
        $needsStretch=$needsStretch||abs($center($nativeRoot)-$center($n))>12;
        $referenceHasPadding=$referenceHasPadding||($frame['styles']['padding']??null)!=='0px';
        $nativePadding=$nativePadding||(isset($bounded[0]['styles']['padding'])&&$bounded[0]['styles']['padding']!=='0px');
    }
    if(!$needsStretch)return null;
    $changes=array(array('target'=>$node['id'],'path'=>'style.justifyContent','value'=>'stretch'));
    if(!$referenceHasPadding && $nativePadding && !isset($inner['style']['padding']))
        $changes[]=array('target'=>$inner['id'],'path'=>'style.padding','value'=>0);
    return array('changes'=>$changes,
        'diagnosis'=>'The centered reference column and the native constrained Group have different parent allocation. Stretch the sole inner Group so its constraint can center its children.');
}

/** Container correction from unambiguous, stable alignment evidence.
 * Only adjust the assigned container; constrained width is never discarded. */
function syndamorph_repair_container(array $node,array $reference,array $native): ?array {
    if(($node['type']??'')!=='buttons')return null;
    $texts=syndamorph_memory_texts($node);
    if(count($texts)!==1)return null;
    $direction=null;
    foreach($reference as $i=>$sample) {
        $match=static function(array $s,string $text): ?array {
            $matches=array_values(array_filter($s['snapshot']['elements']??array(),static fn($e)=>trim((string)($e['text']??''))===$text&&in_array(strtolower($e['tag']??''),array('a','button'),true)));
            return count($matches)===1&&count($matches[0]['rect']??array())===4?$matches[0]['rect']:null;
        };
        $a=$match($sample,$texts[0]);$b=$match($native[$i]??array(),$texts[0]);
        if(!$a||!$b)return null;
        $width=(float)($sample['width']??0);
        if($width<=0)return null;
        // Infer only a clear viewport-relative direction; preserve ambiguity for Developer.
        $d=abs($a[0]+$a[2]/2-$width/2)<12?'center':($a[0]<$width*0.16?'left':($a[0]+$a[2]>$width*0.84?'right':null));
        if($d===null||($direction!==null&&$d!==$direction))return null;
        $direction=$d;
    }
    if($direction===null||($node['style']['justifyContent']??'left')===$direction)return null;
    $replacement=$node;$replacement['style']['justifyContent']=$direction;
    return array('id'=>$node['id'],'replacement'=>$replacement);
}

/** Keep the qualified browser verdict and handoff; remove duplicate inspection detail only. */
function syndamorph_revision_compact_context(array $context,int $limit): array {
    if(strlen(wp_json_encode($context))<=$limit)return $context;
    $before=$context['previousGeometry']??array();
    $after=$context['candidateGeometry']??array();
    if($before&&$after){
        foreach($after as $key=>$row)
            if(isset($before[$key])&&$before[$key]===$row)$after[$key]=array('sameAsPrevious'=>true);
        $context['candidateGeometry']=$after;
    }
    if(strlen(wp_json_encode($context))<=$limit)return $context;
    if(empty($context['computedTextPairs']))return $context;
    // The paired measurements already carry reference and candidate typography.
    // In the supplementary raw samples keep locations, wraps and parent allocation.
    foreach(array('referenceMeasurements','measurements') as $key){
        if(!is_array($context[$key]??null))continue;
        foreach($context[$key] as &$view){
            if(!is_array($view['elements']??null))continue;
            foreach($view['elements'] as &$row){
                if(!is_array($row['styles']??null))continue;
                $row['styles']=array_intersect_key($row['styles'],array_flip(
                    array('padding','maxWidth','margin','gap','borderTopWidth','borderTopStyle','borderTopColor')));
            }
            unset($row);
        }
        unset($view);
    }
    $context['revisionMeasurementCoverage']='Raw sample typography is omitted; use computedTextPairs for paired styles or request an exact diagnostic. Layout samples still contain the original viewports, rectangles and line counts.';
    return $context;
}

/** Compact repeated optional evidence only; never silently discard the assigned scope or findings. */
function syndamorph_repair_compact_context(array $context,int $limit): array {
    if(strlen(wp_json_encode($context))<=$limit)return $context;
    $keys=array('referenceMeasurements','nativeMeasurements','measurements');
    // Keep each viewport and at least one matching measurement; prioritize the original scoped order.
    foreach(array(6,4,2,1) as $count){
        foreach($keys as $key)if(is_array($context[$key]??null)){
            foreach($context[$key] as &$sample)if(is_array($sample['elements']??null))$sample['elements']=array_slice($sample['elements'],0,$count);
            unset($sample);
        }
        $context['measurementExtraction']='Scoped evidence excerpts compacted; issue focus, authorized nodes and independent validation retained. Request a precise diagnostic for missing evidence.';
        if(strlen(wp_json_encode($context))<=$limit)return $context;
    }
    // Tool receipts can be larger than the repair cap. Compact projections,
    // never the verified hashes, selected issue focus or requested evidence status.
    if(is_array($context['toolEvidence']['evidence']['viewports']??null)){
        foreach(array(4,2,1,0) as $count){
            $context['toolEvidence']['evidence']['viewports']=array_map(
                static fn($viewport)=>syndamorph_evidence_compact_view($viewport,$count),
                $context['toolEvidence']['evidence']['viewports']);
            $context['measurementExtraction']='Inspection projection compacted; tool receipt, requested widths and evidence coverage remain intact.';
            if(strlen(wp_json_encode($context))<=$limit)return $context;
        }
        // Preserve provenance and uncertainty rather than silently treating
        // excerpted-out elements as absent or manufacturing measurements.
        $views=$context['toolEvidence']['evidence']['viewports'];
        $context['toolEvidence']['evidence']=array(
            'status'=>'projection_compacted','source'=>'playwright.computed',
            'viewports'=>array_map(static fn($view)=>syndamorph_evidence_compact_view($view,0,true),$views));
        if(strlen(wp_json_encode($context))<=$limit)return $context;
    }
    if(is_array($context['previousAttempts']??null)){
        // The last rejected repair's cross-viewport deltas explain what must
        // not be repeated. Drop duplicate descriptions, not those measurements.
        $attempts=$context['previousAttempts'];
        $compact=static function(array $attempt): array {
            $out=array_intersect_key($attempt,array_flip(array('round','id','status','scoreBefore','scoreAfter',
                'validation','outcome','strategy','operationMode','operationSignature','contractDiagnostic')));
            foreach(array('reason','diagnosis') as $key)
                if(is_string($attempt[$key]??null))$out[$key]=mb_substr($attempt[$key],0,160);
            $out['introducedIssues']=array_slice(array_values(array_filter($attempt['introducedIssues']??array(),'is_string')),0,8);
            $out['geometryDeltas']=array_slice($attempt['geometryDeltas']??array(),0,4,true);
            return $out;
        };
        foreach(array(3,2,1) as $retain){
            $context['previousAttempts']=array_map($compact,array_slice(array_values(array_filter($attempts,'is_array')),-$retain));
            $context['previousAttemptsCoverage']=array('total'=>count($attempts),
                'returned'=>count($context['previousAttempts']),'fullAttemptsArchived'=>true);
            if(strlen(wp_json_encode($context))<=$limit)return $context;
        }
    }
    // Diagnostic result bodies and duplicate layout notes are convenience
    // copies. The latest receipt, authority and viewport measurements remain.
    if(isset($context['diagnosticEvidence']['receipts'])){
        $context['diagnosticEvidence']['receipts']=array();
        $context['diagnosticEvidence']['coverage']['returned']=0;
        $context['diagnosticEvidence']['coverage']['truncated']=!empty($context['diagnosticEvidence']['observations']);
    }
    if(strlen(wp_json_encode($context))<=$limit)return $context;
    if(isset($context['compiledLayout']))
        $context['compiledLayout']=array('status'=>'compacted','detail'=>'Use retained editableNodes and measured geometry; request a targeted diagnostic if a fact is missing.');
    // An explicit context-limit error is safer than omitting the issue focus,
    // authority, baseline hash or diagnostic provenance.
    return $context;
}
