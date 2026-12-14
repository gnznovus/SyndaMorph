<?php
/** Bounded native-plan surgery shared by compiler recovery and browser QA. */
if (!defined('ABSPATH')) exit;
require_once __DIR__.'/production-settings.php';

/** Short-lived administrator-private working draft, never a public endpoint. */
function syndamorph_surgery_save(array $plan, string $key=''): string {
    $encoded=wp_json_encode($plan);
    if(!is_string($encoded)||strlen($encoded)>120000)return '';
    if($key==='' )$key='sm_surgery_'.bin2hex(random_bytes(12));
    if(!preg_match('/^sm_surgery_[a-f0-9]{24}$/D',$key))return '';
    $prior=get_transient($key);
    $saved=set_transient($key,array('plan'=>$plan,'sha256'=>hash('sha256',$encoded),
        'revision'=>is_array($prior)?(int)($prior['revision']??0)+1:1,
        'compilerRevision'=>syndamorph_learning_revision()),86400);
    return $saved ? $key : '';
}
function syndamorph_surgery_load(string $key): ?array {
    if(!preg_match('/^sm_surgery_[a-f0-9]{24}$/D',$key))return null;
    $item=get_transient($key);
    if(!is_array($item)||!is_array($item['plan']??null))return null;
    return hash_equals((string)($item['sha256']??''),hash('sha256',wp_json_encode($item['plan'])))?$item:null;
}
/** A compiler field identifies the smallest relevant node and local style key. */
function syndamorph_surgery_extract(array $plan,array $diagnostic): ?array {
    $field=(string)($diagnostic['field']??'');
    if(!preg_match('/^(blocks\\[0\\](?:\\.children\\[[0-9]{1,3}\\])*)(?:\\.(style(?:\\.[a-zA-Z][a-zA-Z0-9]*){0,3}|[a-zA-Z][a-zA-Z0-9]*))?$/D',$field,$matches))return null;
    $steps=array();
    preg_match_all('/\\.children\\[([0-9]{1,3})\\]/',$matches[1],$indices);
    $node=$plan['blocks'][0]??null;
    foreach($indices[1] as $index){$node=$node['children'][(int)$index]??null;}
    if(!is_array($node)||!is_string($node['id']??null))return null;
    // The target may be the root group of a large five-section design.
    // Surgical context must never drag the complete descendants into a model call.
    $local=$node;$childCount=is_array($local['children']??null)?count($local['children']):0;unset($local['children']);
    return array('id'=>$node['id'],'field'=>$field,'property'=>$matches[2]??'',
        'code'=>(string)($diagnostic['code']??''),'message'=>mb_substr((string)($diagnostic['message']??''),0,180),
        'node'=>$local,'childCount'=>$childCount);
}
/** Derive the editable paths from the compiler's failing property. */
function syndamorph_schema_patch_paths(array $focus): array {
    $property=$focus['property'];
    if(!preg_match('/^style\.[a-zA-Z]+$/D',$property))return array();
    $type=$focus['node']['type']??'';
    if($property==='style.margin' && in_array($type,array('group','columns','buttons'),true))
        return array($property,$property.'.top',$property.'.bottom');
    if(in_array($property,array('style.margin','style.padding'),true))
        return array($property,$property.'.top',$property.'.right',$property.'.bottom',$property.'.left');
    if(str_ends_with($focus['message'],'Invalid color.') && $property==='style.background' &&
        in_array($type,array('group','column','button'),true) && !isset($focus['node']['style']['gradient']))
        return array($property,'style.gradient');
    return array($property);
}

function syndamorph_schema_apply_patch(array $plan,array $proposal,array $focus,array $paths) {
    if(($proposal['id']??null)!==$focus['id'])
        return new WP_Error('sm_surgery_scope','Compiler repair target differs from the acknowledged diagnostic.');
    foreach((array)($proposal['changes']??array()) as $change) {
        if(!is_array($change)||!in_array($change['path']??null,$paths,true))
            return new WP_Error('sm_surgery_scope','A schema repair edit is outside the diagnostic paths.');
        if(($change['op']??'set')==='remove' &&
            !($change['path']==='style.background' && in_array('style.gradient',$paths,true)))
            return new WP_Error('sm_surgery_scope','Removing the failing value would discard the authored style.');
    }
    $candidate=syndamorph_surgery_apply($plan,$proposal,array($focus['id']));
    if(is_wp_error($candidate))return $candidate;
    if(in_array('style.gradient',$paths,true)){
        $node=syndamorph_collab_find($candidate['plan']['blocks'],$focus['id']);
        if(!isset($node['style']['background']) && !isset($node['style']['gradient']))
            return new WP_Error('sm_surgery_scope','A background correction must retain a valid background or gradient.');
    }
    return $candidate;
}

/**
 * Field-only transaction. QA may edit a descendant of an issue-owning group,
 * but never a node outside that group's existing subtree.
 */
function syndamorph_surgery_apply(array $plan,array $proposal,?array $authorized=null) {
    $owner=$proposal['id']??null;$changes=$proposal['changes']??null;
    if(!is_string($owner)||!is_array($changes)||!array_is_list($changes)||
        count($changes)<1||count($changes)>syndamorph_production_setting('developer_surgery_edits'))
        return new WP_Error('sm_surgery_contract','Expected {id,changes:[{path,value,target?}]} with at most '.syndamorph_production_setting('developer_surgery_edits').' changes.');
    $base=$plan;
    $scope=syndamorph_collab_find($plan['blocks'],$owner);
    if($scope===null)return new WP_Error('sm_surgery_target','Assigned repair component not found.');
    $allowed=array('color','background','gradient','fontFamily','fontSize','fontWeight','lineHeight','letterSpacing',
        'textTransform','textDecoration','textWrap','fontSmoothing','literalApostrophes','padding','margin','gap','minHeight','contentWidth','contentAlignment','flow','row','justifyContent','verticalAlignment','align','borderRadius','width');
    $touches=array();
    foreach($changes as $change){
        if(!is_array($change)||!is_string($change['path']??null)||
            !preg_match('/^style\\.([a-zA-Z]+)(?:\\.(top|right|bottom|left))?$/D',$change['path'],$m)||
            !in_array($m[1],$allowed,true)||
            !in_array($change['op']??'set',array('set','remove'),true)||
            (($change['op']??'set')==='set'&&!array_key_exists('value',$change))||
            (isset($m[2])&&!in_array($m[1],array('padding','margin'),true)))
            return new WP_Error('sm_surgery_scope','Surgery may only update supported native style properties.');
        $id=$change['target']??$owner;
        if(!is_string($id))return new WP_Error('sm_surgery_scope','Invalid patch target.');
        if($authorized!==null && !in_array($id,$authorized,true))
            return new WP_Error('sm_surgery_scope','Patch target was not authorized for this operation.');
        // Resolve against the assigned subtree first; global lookup alone would
        // allow unrelated siblings and approved design components to be edited.
        $within=array($scope);
        if(syndamorph_collab_find($within,$id)===null)
            return new WP_Error('sm_surgery_scope','Patch target escapes assigned component subtree.');
        $target=&syndamorph_collab_find($plan['blocks'],$id);
        if($target===null)return new WP_Error('sm_surgery_target','Patch target missing.');
        $remove=($change['op']??'set')==='remove';
        if(isset($m[2])){
            $spacing=$target['style'][$m[1]]??null;
            if(!is_array($spacing)) {
                $target['style'][$m[1]]=$spacing===null?array():array_fill_keys(array('top','right','bottom','left'),$spacing);
            }
            if($remove)unset($target['style'][$m[1]][$m[2]]);
            else $target['style'][$m[1]][$m[2]]=$change['value'];
            if(!$target['style'][$m[1]])unset($target['style'][$m[1]]);
        }elseif($remove)unset($target['style'][$m[1]]);
        else $target['style'][$m[1]]=$change['value'];
        $touches[$id]=true;
        unset($target);
    }
    if(syndamorph_repair_content_signature($base['blocks'][0])!==syndamorph_repair_content_signature($plan['blocks'][0]))
        return new WP_Error('sm_surgery_content','Surgical patch changed protected content.');
    $unique=syndamorph_collab_validate_ids($plan);
    if(is_wp_error($unique))return $unique;
    $compile=syndamorph_compile_block_plan(wp_json_encode($plan));
    return array('plan'=>$plan,'artifact'=>is_wp_error($compile)?null:$compile,
        'error'=>is_wp_error($compile)?$compile:null,
        'impact'=>syndamorph_collab_impact($base,$plan),'touched'=>array_keys($touches));
}

/**
 * The Orchestrator owns the assignment. New responses address edits directly
 * to their targets. Archived responses may still echo the assigned owner.
 */
function syndamorph_surgery_check_response($proposal,array $authority): ?WP_Error {
    if(!is_array($proposal))return new WP_Error('sm_surgery_contract','Repair did not return a JSON operation.',
        array('field'=>'response','expected'=>'JSON object','editsNotEvaluated'=>true));
    if(array_key_exists('id',$proposal) && $proposal['id']!==$authority['id']) {
        return new WP_Error('sm_surgery_owner','Repair response echoed a different assignment owner. No edits were evaluated.',
            array('field'=>'id','expected'=>$authority['id'],
                'received'=>is_string($proposal['id'])?mb_substr($proposal['id'],0,100):null,'editsNotEvaluated'=>true));
    }
    if(!isset($proposal['id']) && is_array($proposal['changes']??null)) {
        foreach($proposal['changes'] as $index=>$change) {
            if(!is_string($change['target']??null))return new WP_Error('sm_surgery_target',
                'Each change must explicitly identify its target.',
                array('field'=>'changes['.$index.'].target','expected'=>'authorized component ID','editsNotEvaluated'=>true));
        }
    }
    return null;
}

/** A well-formed empty edit is a request to measure, never a silent approval. */
function syndamorph_surgery_is_verification_request($patch): bool {
    return is_array($patch)&&
        in_array($patch['action']??'verify',array('verify'),true)&&
        !isset($patch['blocked'])&&($patch['changes']??null)===array()&&
        empty($patch['wraps'])&&!isset($patch['squareGrid']);
}

/** Verification is permitted only for independently measurable, stable issue IDs. */
function syndamorph_surgery_verifiable_focus(array $issues): bool {
    if(!$issues)return false;
    foreach($issues as $issue){
        if(!is_array($issue))return false;
        $measured=($issue['source']??null)==='browser'&&($issue['measurement']??false)===true;
        $modelTypography=($issue['source']??null)==='model'&&($issue['category']??null)==='typography'&&
            is_string($issue['component']??null)&&
            ($issue['id']??null)==='style-'.substr(hash('sha256',$issue['component']),0,12);
        if(!$measured&&!$modelTypography)return false;
    }
    return true;
}

/** Identify the ordered edit intent independently of strategy labels and explanation. */
function syndamorph_surgery_operation_identity(array $patch,array $assignment): array {
    $changes=$patch['changes']??array();
    if(is_array($changes))foreach($changes as &$change) {
        if(!is_array($change))continue;
        $change['target']=$change['target']??$assignment['id'];
        $change['op']=$change['op']??'set';
        if($change['op']==='remove')unset($change['value']);
    }
    unset($change);
    $wraps=$patch['wraps']??array();
    $squareGrid=$patch['squareGrid']??null;
    $targets=array($assignment['id']);
    if(is_string($squareGrid))$targets[]=$squareGrid;
    if(is_array($changes))array_push($targets,...array_column($changes,'target'));
    if(is_array($wraps))foreach($wraps as $wrap) {
        $targets[]=$wrap['parent']??null;
        if(is_array($wrap['children']??null))array_push($targets,...array_values($wrap['children']));
    }
    $targets=array_values(array_unique(array_filter($targets,static fn($target)=>is_string($target)&&strlen($target)<=100)));
    sort($targets);
    $intent=array('targets'=>$targets,'changes'=>$changes,'wraps'=>$wraps);
    if(array_key_exists('squareGrid',$patch))$intent['squareGrid']=$squareGrid;
    return array('targets'=>$targets,'signature'=>SyndaMorph_Job_Memory::fingerprint($intent));
}

function syndamorph_surgery_baseline_identity(array $candidate,string $referenceHash,int $version,int $round): array {
    return array('version'=>$version,'round'=>$round,'referenceSha256'=>$referenceHash,
        'planSha256'=>SyndaMorph_Job_Memory::fingerprint($candidate['plan']),
        'contentSha256'=>hash('sha256',$candidate['artifact']['content']),
        'previewSha256'=>hash('sha256',$candidate['artifact']['preview']),
        'evidenceSha256'=>hash('sha256',wp_json_encode(array($candidate['evidence'],$candidate['metrics'],
            $candidate['styles'],$candidate['comparison']))),
        'issuesSha256'=>SyndaMorph_Job_Memory::fingerprint($candidate['issues']),
        'reviewSha256'=>SyndaMorph_Job_Memory::fingerprint(array($candidate['bossFindings'],$candidate['bossApproved'])),
        'score'=>$candidate['score']);
}

/** Replace a decorative column matrix, preserving existing tile identities and visual order. */
function syndamorph_surgery_columns_to_square_grid(array $plan,string $id,array $authority) {
    $reject=static fn(): WP_Error=>new WP_Error('sm_surgery_grid','Grid repair requires an authorized rectangular matrix of empty painted Groups.');
    $authorized=$authority['nodes']??array();
    if(!in_array($authority['mode']??null,array('adaptive','structure'),true)||
        !in_array($id,$authorized,true))return $reject();
    $candidate=$plan;
    $target=&syndamorph_collab_find($candidate['blocks'],$id);
    if(($target['type']??null)!=='columns'||
        array_diff(array_keys($target['style']??array()),array('gap','margin')))return $reject();
    $columns=$target['children']??array();
    $count=count($columns);$rows=count($columns[0]['children']??array());
    if($count<2||$count>4||$rows<1||$rows*$count>12)return $reject();
    $tiles=array();$ids=array();$touched=array($id);
    foreach($columns as $column){
        if(($column['type']??null)!=='column'||!in_array($column['id']??null,$authorized,true)||
            array_diff(array_keys($column),array('type','id','style','children'))||
            !empty($column['style'])||count($column['children']??array())!==$rows)
            return $reject();
        $touched[]=$column['id'];
        foreach($column['children'] as $row=>$tile){
            $paint=array_intersect_key($tile['style']??array(),array('background'=>true,'gradient'=>true));
            $tileId=$tile['id']??null;
            if(($tile['type']??null)!=='group'||!is_string($tileId)||!in_array($tileId,$authorized,true)||
                isset($ids[$tileId])||!empty($tile['children'])||
                array_diff(array_keys($tile),array('id','type','style','children'))||count($paint)!==1||
                array_diff(array_keys($tile['style']??array()),array('background','gradient','minHeight','margin')))return $reject();
            $ids[$tileId]=true;$touched[]=$tileId;
            $tile['style']=$paint;
            $tiles[$row][]=$tile;
        }
    }
    $target['type']='group';
    $target['squareGrid']=$count;
    $target['children']=array_merge(...$tiles);
    unset($target);
    $verified=syndamorph_surgery_verify($plan,$candidate);
    return is_wp_error($verified)?$verified:array_merge($verified,array('error'=>null,'touched'=>$touched));
}

/** Apply one authorized style or layout operation to an isolated copy. */
function syndamorph_surgery_operation(array $plan,array $proposal,array $authority) {
    $error=syndamorph_surgery_check_response($proposal,$authority);
    if($error)return $error;
    $id=$authority['id'];
    $authorized=$authority['nodes'];
    $changes=$proposal['changes']??array();
    $wraps=$proposal['wraps']??array();
    if(array_key_exists('squareGrid',$proposal)){
        if(!is_string($proposal['squareGrid'])||$changes!==array()||$wraps!==array())
            return new WP_Error('sm_surgery_grid','A grid repair must name one authorized matrix as its sole operation.');
        return syndamorph_surgery_columns_to_square_grid($plan,$proposal['squareGrid'],$authority);
    }
    if(!is_array($changes)||!array_is_list($changes) ||
        !is_array($wraps)||!array_is_list($wraps) || count($wraps)>2 ||
        count($changes)+count($wraps)<1 || count($changes)+count($wraps)>syndamorph_production_setting('developer_surgery_edits')) {
        return new WP_Error('sm_surgery_contract','Expected one to '.syndamorph_production_setting('developer_surgery_edits').' scoped style changes or authorized wraps in total (at most two wraps).');
    }
    if($wraps && !in_array($authority['mode']??'style',array('adaptive','structure'),true)) {
        return new WP_Error('sm_surgery_scope','Structural changes require a structural repair assignment.');
    }
    // Current core ignores fluid blockGap. Reject a newly authored fluid gap
    // before requesting browser or model QA, while retaining legacy plans.
    foreach(array_merge($changes,array_map(static fn($wrap)=>array(
        'path'=>'style.gap','value'=>$wrap['style']['gap']??null),$wraps)) as $change) {
        $value=$change['value']??null;
        if(($change['path']??null)==='style.gap' && is_string($value) && str_starts_with($value,'clamp(') &&
            !syndamorph_native_gap_supported($value)) {
            return new WP_Error('sm_surgery_capability','WordPress discards fluid blockGap. Use supported child spacing or report a capability blocker.');
        }
    }
    if(!$wraps)return syndamorph_surgery_apply($plan,array('id'=>$id,'changes'=>$changes),$authorized);

    $candidate=$plan;
    $structureTargets=array();
    foreach($wraps as $wrap) {
        if(!is_array($wrap) || array_diff(array_keys($wrap),array('parent','children','id','style'))) {
            return new WP_Error('sm_surgery_structure','A wrap must specify parent, children, new group id and style.');
        }
        $parentId=$wrap['parent']??null;$groupId=$wrap['id']??null;
        $children=$wrap['children']??null;$style=$wrap['style']??array();
        if(!is_string($parentId)||!in_array($parentId,$authority['wrapParents']??array(),true) ||
            !is_string($groupId)||!preg_match('/^[a-zA-Z0-9_-]{1,80}$/D',$groupId) ||
            syndamorph_collab_find($candidate['blocks'],$groupId)!==null ||
            !is_array($children)||!array_is_list($children)||count($children)<1||count($children)>12 ||
            !is_array($style)||array_diff(array_keys($style),array('contentWidth','contentAlignment','flow','row','justifyContent','verticalAlignment','gap','minHeight','padding'))) {
            return new WP_Error('sm_surgery_structure','Wrap exceeds the assigned native layout scope.');
        }
        foreach($children as $child)if(!is_string($child)||!in_array($child,$authorized,true)) {
            return new WP_Error('sm_surgery_structure','Wrap would move an unauthorized block.');
        }
        $parent=&syndamorph_collab_find($candidate['blocks'],$parentId);
        if($parent===null||!in_array($parent['type'],array('group','column'),true)) {
            return new WP_Error('sm_surgery_structure','Wrap parent must be an existing group or column.');
        }
        if(($parent['scrollStrip']??false)===true)
            return new WP_Error('sm_surgery_structure','A scroll strip must preserve its approved direct cards.');
        $childIds=array_column($parent['children']??array(),'id');
        $start=array_search($children[0],$childIds,true);
        if($start===false||array_slice($childIds,$start,count($children))!==$children) {
            return new WP_Error('sm_surgery_structure','A wrap must preserve the order of consecutive direct children.');
        }
        $group=array('id'=>$groupId,'type'=>'group','style'=>$style,
            'children'=>array_slice($parent['children'],$start,count($children)));
        array_splice($parent['children'],$start,count($children),array($group));
        unset($parent);
        array_push($structureTargets,$parentId,$groupId,...$children);
    }
    // Only the combined structure and final styles are compiled.
    $operation=$changes ? syndamorph_surgery_apply($candidate,array('id'=>$id,'changes'=>$changes),$authorized):
        syndamorph_surgery_verify($plan,$candidate);
    if(is_wp_error($operation)||is_wp_error($operation['error']??null))return $operation;
    if(syndamorph_repair_content_signature($plan['blocks'][0])!==syndamorph_repair_content_signature($operation['plan']['blocks'][0])) {
        return new WP_Error('sm_surgery_content','Structural surgery changed approved content or its order.');
    }
    $operation['error']=null;
    $operation['touched']=array_values(array_unique(array_merge($operation['touched']??array(),$structureTargets)));
    $operation['impact']=syndamorph_collab_impact($plan,$operation['plan']);
    return $operation;
}
/**
 * Convert a safe deterministic old-style replacement to field-only surgery.
 * Never accept structural or copy changes from this compatibility adapter.
 */
function syndamorph_surgery_from_replacement(array $node,array $patch) {
    if(($patch['id']??null)!==($node['id']??null)||!is_array($patch['replacement']??null))return null;
    $after=$patch['replacement'];
    if(($after['type']??null)!==($node['type']??null))return null;
    $a=$node;$c=$after;unset($a['style'],$c['style']);
    if($a!==$c)return null;
    $oldStyle=$node['style']??array();$newStyle=$after['style']??array();
    $changes=array();
    foreach(array_unique(array_merge(array_keys($oldStyle),array_keys($newStyle))) as $key){
        if(($oldStyle[$key]??null)===($newStyle[$key]??null))continue;
        if(!array_key_exists($key,$newStyle))$changes[]=array('path'=>'style.'.$key,'op'=>'remove');
        else $changes[]=array('path'=>'style.'.$key,'value'=>$newStyle[$key]);
    }
    return $changes&&count($changes)<=syndamorph_production_setting('developer_surgery_edits')?array('id'=>$node['id'],'changes'=>$changes):null;
}
/** A compact, bounded set of existing nodes; never ship entire subtrees for QA. */
function syndamorph_surgery_context(array $node,int $max=14): array {
    $out=array();
    $walk=static function(array $n,int $depth)use(&$walk,&$out,$max):void{
        if(count($out)>=$max)return;
        $entry=array('id'=>$n['id']??'', 'type'=>$n['type']??'', 'depth'=>$depth,
            'style'=>$n['style']??array());
        if(isset($n['text']))$entry['text']=mb_substr((string)$n['text'],0,120);
        if(isset($n['href']))$entry['href']=mb_substr((string)$n['href'],0,100);
        $out[]=$entry;
        foreach($n['children']??array() as $child)if(is_array($child))$walk($child,$depth+1);
    };
    $walk($node,0);
    return $out;
}
/** Deterministic corrections are permitted only when semantics are unambiguous. */
function syndamorph_surgery_normalize(array $plan,array $diagnostic): ?array {
    $focus=syndamorph_surgery_extract($plan,$diagnostic);
    if(!$focus)return null;
    $target=&syndamorph_collab_find($plan['blocks'],$focus['id']);
    if($target===null)return null;
    $before=$target;
    if(isset($target['style'])&&!is_array($target['style']))return null;
    $key=$focus['property'];
    $normalization=null;
    $nativeStyle=array('color','background','gradient','fontFamily','fontSize','fontWeight','lineHeight','letterSpacing','textTransform','textWrap','fontSmoothing','literalApostrophes','width',
        'padding','margin','gap','minHeight','contentWidth','contentAlignment','justifyContent','verticalAlignment','align','borderRadius');
    // Unsupported node-level style properties can be moved without changing their values.
    if($key==='style.fontFamily'&&($target['type']??null)==='button'&&
        str_ends_with($focus['message'],'Unsupported style for block.')&&count($plan['blocks']??array())===1&&
        ($plan['blocks'][0]['type']??null)==='group'){
        $font=$target['style']['fontFamily']??null;
        if(!is_string($font)||$font==='')return null;
        // Find the closest existing Group that can represent inheritance
        // without changing any other text node's authored effective family.
        $walkPath=static function(array $node,array $path,?string $inherited)use(&$walkPath,$focus): ?array{
            if(($node['id']??null)===$focus['id'])return array('ancestors'=>array(),'found'=>true);
            $family=$node['type']==='group'?($node['style']['fontFamily']??$inherited):$inherited;
            foreach($node['children']??array() as $index=>$child){
                $match=$walkPath($child,array_merge($path,array($index)),$family);
                if($match===null)continue;
                if($node['type']==='group')$match['ancestors'][]=array('path'=>$path,'inherited'=>$inherited);
                return $match;
            }
            return null;
        };
        $path=$walkPath($plan['blocks'][0],array(),null);
        $accept=static function(array $node,?string $before,?string $after)use(&$accept,$focus): bool{
            $type=$node['type']??null;
            if(!in_array($type,array('group','columns','column','heading','paragraph','buttons','button'),true))return false;
            $explicit=$node['style']['fontFamily']??null;
            if(in_array($type,array('heading','paragraph','button'),true)){
                $newExplicit=($node['id']??null)===$focus['id']?null:$explicit;
                return ($explicit??$before)===($newExplicit??$after);
            }
            if($type==='group'&&$explicit!==null)$before=$after=$explicit;
            foreach($node['children']??array() as $child)if(!$accept($child,$before,$after))return false;
            return true;
        };
        $normalization=null;
        foreach($path['ancestors']??array() as $ancestor){
            $group=&$plan['blocks'][0];
            foreach($ancestor['path'] as $index)$group=&$group['children'][$index];
            $declaration=$group['style']['fontFamily']??null;
            if($declaration!==null&&$declaration!==$font){unset($group);continue;}
            $oldFamily=$declaration??$ancestor['inherited'];
            $preserves=true;
            foreach($group['children']??array() as $child)
                if(!$accept($child,$oldFamily,$font)){$preserves=false;break;}
            if(!$preserves){unset($group);continue;}
            $group['style']['fontFamily']=$font;
            unset($target['style']['fontFamily']);
            $normalization=array('operation'=>'inherit_uniform_button_font','component'=>$focus['id'],
                'from'=>'style.fontFamily','to'=>!$ancestor['path']?'root.style.fontFamily':'ancestor.style.fontFamily',
                'ancestorId'=>$group['id']??null,'preservedValue'=>$font);
            unset($group);
            break;
        }
        if($normalization===null)return null;    }elseif($key==='align'&&in_array($target['type']??'',array('heading','paragraph'),true)&&
        str_ends_with($focus['message'],'Alignment belongs inside style.align.')&&
        in_array($target['align']??null,array('left','center','right'),true)&&
        $target['align']===($target['style']['align']??null)){
        // The native text alignment already exists. Remove only the identical alias.
        unset($target['align']);
        $normalization=array('operation'=>'remove_duplicate_text_alignment','component'=>$focus['id'],
            'from'=>'align','to'=>'style.align','preservedValue'=>$target['style']['align']);
    }elseif(in_array($key,$nativeStyle,true)&&array_key_exists($key,$target)&&!array_key_exists($key,$target['style']??array())){
        $target['style'][$key]=$target[$key];unset($target[$key]);
        $normalization=array('operation'=>'move_style_key','component'=>$focus['id'],
            'from'=>$key,'to'=>'style.'.$key,'preservedValue'=>$target['style'][$key]);
    }elseif($key==='style.typography' && is_array($target['style']['typography']??null)){
        $nested=$target['style']['typography'];$supported=array('fontSize','fontWeight','lineHeight','letterSpacing','textTransform');
        if(array_diff(array_keys($nested),$supported) || array_intersect(array_keys($nested),array_keys($target['style'])))return null;
        unset($target['style']['typography']);foreach($nested as $k=>$v)$target['style'][$k]=$v;
    }elseif($key==='style.color' && is_array($target['style']['color']??null)){
        $nested=$target['style']['color'];$mapping=array('text'=>'color','background'=>'background','gradient'=>'gradient');
        if(array_diff(array_keys($nested),array_keys($mapping)))return null;
        foreach($nested as $k=>$v)if(array_key_exists($mapping[$k],$target['style']))return null;
        unset($target['style']['color']);foreach($nested as $k=>$v)$target['style'][$mapping[$k]]=$v;
    }elseif(str_ends_with($focus['message'],'Invalid length.') && preg_match('/^style\.([a-zA-Z]+)$/D',$key,$property) &&
        isset($target['style'][$property[1]])) {
        $commute=static function($value){
            if(!is_string($value))return $value;
            $length='[0-9]{1,3}(?:\.[0-9]{1,6})?(?:px|rem|em|vw|vh|svh|dvh)';
            $pattern='~^clamp\(\s*('.$length.')\s*,\s*-('.$length.')\s+\+\s+('.$length.')\s*,\s*('.$length.')\s*\)$~D';
            return preg_replace($pattern,'clamp($1,$3 - $2,$4)',$value);
        };
        $name=$property[1];
        $value=$target['style'][$name];
        $target['style'][$name]=is_array($value)?array_map($commute,$value):$commute($value);
        $normalization=array('operation'=>'commute_clamp_addition','component'=>$focus['id'],'field'=>$key);
    }elseif($key==='style.margin' && in_array($target['type']??'',array('group','columns','buttons'),true) &&
        str_ends_with((string)($diagnostic['message']??''),'This block supports only top and bottom margins.') &&
        is_string($target['style']['margin']??null)){
        // Native vertical margin accepts the equivalent longhand only when
        // both omitted horizontal margins are exactly zero.
        $sides=preg_split('/\s+/',trim($target['style']['margin']));
        if(count($sides)!==4)return null;
        [$top,$right,$bottom,$left]=$sides;
        foreach(array($right,$left) as $horizontal) {
            if(!preg_match('/^0(?:\.0+)?(?:px|rem|em|vw|vh|svh|dvh)?$/D',$horizontal))return null;
        }
        $target['style']['margin']=array('top'=>$top,'bottom'=>$bottom);
    }elseif(in_array($target['type']??'',array('group','column','button'),true) &&
        (($key==='style.gradient' && str_ends_with($focus['message'],'Invalid two-color gradient.')) ||
        ($key==='style.background' && str_ends_with($focus['message'],'Invalid color.') &&
            !array_key_exists('gradient',$target['style']))) &&
        ($gradient=syndamorph_native_gradient($target['style'][substr($key,6)]??null,true))!==null) {
        unset($target['style'][substr($key,6)]);
        $target['style']['gradient']=$gradient;
        $normalization=array('operation'=>'normalize_gradient','component'=>$focus['id'],'from'=>$key,'to'=>'style.gradient');
    }elseif(preg_match('/^style\\.(color|background)$/D',$key,$m) &&
        is_string($target['style'][$m[1]]??null)&&preg_match('/^#([a-f0-9]{3})$/iD',$target['style'][$m[1]],$hex)){
        $target['style'][$m[1]]='#'.implode('',array_map(static fn($v)=>$v.$v,str_split($hex[1])));
    }else return null;
    if($target===$before)return null;
    return array('plan'=>$plan,'id'=>$focus['id'],'property'=>$key,'normalization'=>$normalization);
}
/** Deterministic compiler-first transaction: never modify input or commit failed patches. */
function syndamorph_compiler_auto_repair(array $plan,array $diagnostic) {
    $candidate=syndamorph_surgery_normalize($plan,$diagnostic);
    if($candidate===null)return null;
    $verified=syndamorph_surgery_verify($plan,$candidate['plan']);
    $code=$diagnostic['code']??'';
    $field=$diagnostic['field']??'';
    $message=$diagnostic['message']??'';
    if(is_wp_error($verified) &&
        $verified->get_error_code()===$code &&
        ($verified->get_error_data()['field']??'')===$field &&
        $verified->get_error_message()===$message)return null;
    if($candidate['plan']===$plan)return null;
    // The caller persists the candidate only if this known compiler defect
    // advances. Other remaining schema defects are repaired in later rounds.
    return array('plan'=>$candidate['plan'],
        'compiled'=>!is_wp_error($verified),'next'=>$verified,
        'field'=>$field,'repair'=>$candidate['property']??'','normalization'=>$candidate['normalization']);
}
/** Both compiler and QA submit to an identical transactional validation boundary. */
function syndamorph_surgery_verify(array $before,array $candidate,?callable $visualGate=null,?array $pinnedSource=null,?string $pinnedUrl=null) {
    if(($before['sectionAlignment']??null)!==($candidate['sectionAlignment']??null))
        return new WP_Error('sm_surgery_alignment','Repair changed the approved section alignment.');
    $compile=syndamorph_compile_block_plan(wp_json_encode($candidate),$pinnedSource,$pinnedUrl);
    if(is_wp_error($compile))return $compile;
    if(is_wp_error(syndamorph_collab_validate_ids($candidate)))return new WP_Error('sm_surgery_identity','Identity regression.');
    if($visualGate!==null && $visualGate($compile,$candidate) !== true)
        return new WP_Error('sm_surgery_visual','Candidate did not pass visual regression gates.');
    return array('plan'=>$candidate,'artifact'=>$compile,'impact'=>syndamorph_collab_impact($before,$candidate));
}
