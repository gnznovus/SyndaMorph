<?php
/** Shared browser correspondence for transformed native components. */
if(!defined('ABSPATH'))exit;

/** Map a rendered leaf to its native-plan owner, without injecting custom block markup. */
function syndamorph_collab_owner(array $nodes, string $text, string $fallback='blocks[0]'): string {
    foreach($nodes as $node) {
        if (!is_array($node)) continue;
        if (isset($node['text']) && syndamorph_evidence_text((string)$node['text'])===$text) return (string)($node['id']??$fallback);
        if (isset($node['children']) && is_array($node['children'])) {
            $found=syndamorph_collab_owner($node['children'],$text,'');
            if ($found!=='') return $found;
        }
    }
    return $fallback;
}
/** Match by explicit HTML identity first, then by unambiguous semantic text. */
function syndamorph_collab_pairs(array $reference,array $native,array $plan,bool $strict=false): array {
    $visible=static fn(array $element):bool=>($element['visible']??true)!==false;
    $reference=array_filter($reference,$visible);
    $native=array_filter($native,$visible);
    $index=static function(array $elements)use($strict):array {
        $out=array();
        foreach($elements as $position=>$element) {
            $text=$element['normalizedText']??syndamorph_evidence_text((string)($element['text']??''));
            if($text==='')continue;
            $tag=strtoupper($element['tag']??'');
            if(!$strict&&in_array($tag,array('A','BUTTON'),true))$tag='CTA';
            $key=$tag.'|'.$text;
            if($strict&&$tag==='A')$key.='|'.($element['href']??'');
            $out[$key][$position]=$element;
        }
        return $out;
    };
    $referenceIndex=$index($reference);
    $nativeIndex=$index($native);
    $byId=array();
    foreach($reference as $position=>$element)if(!empty($element['id']))$byId[$element['id']][$position]=$element;
    $pairs=array();
    foreach($nativeIndex as $key=>$elements)foreach($elements as $position=>$element) {
        $id=$element['node']??$element['id']??'';
        $matches=$byId[$id]??array();
        if(count($matches)!==1 || (reset($matches)['tag']??'')!==($element['tag']??'')) {
            $matches=count($elements)===1 ? ($referenceIndex[$key]??array()) : array();
        }
        if(count($matches)!==1||($strict&&empty($element['node'])))continue;
        $text=$element['normalizedText']??syndamorph_evidence_text((string)$element['text']);
        if($id==='' || !isset($element['node']))$id=syndamorph_collab_owner($plan['blocks'],$text);
        $pairs[]=array('owner'=>$id,'reference'=>reset($matches),'native'=>$element)+($strict?
            array('referenceIndex'=>array_key_first($matches),'nativeIndex'=>$position):array());
    }
    return $pairs;
}
/**
 * Bind an approved control selector to the uniquely corresponding compiled element.
 * The plan supplies the owner identity and Chromium supplies both element identities.
 */
function syndamorph_correspondence_control(array $reference,array $native,array $plan,
    string $selector,string $target,array $tags): array {
    $ref=$reference['elements']??array();
    $out=$native['elements']??array();
    if(($reference['elementCount']??count($ref))!==count($ref)||($native['elementCount']??count($out))!==count($out))
        return array('status'=>'unresolved','reason'=>'control_binding_evidence_incomplete');
    $source=array_filter($ref,static fn($element)=>in_array($element['tag']??null,$tags,true)&&
        syndamorph_design_matches($element,$selector));
    if(count($source)!==1)return array('status'=>'unresolved','reason'=>$source?
        'reference_control_ambiguous':'reference_control_missing');

    $nodes=array();
    $visit=static function(array $planNodes,?string $parent)use(&$nodes,&$visit):void{
        foreach($planNodes as $node){
            $id=$node['id']??null;
            if(!is_string($id)||$id==='')continue;
            $nodes[$id]=array('parent'=>$parent,'type'=>$node['type']??null,'href'=>$node['href']??null);
            $visit($node['children']??array(),$id);
        }
    };
    $visit($plan['blocks']??array(),null);
    $sourceIndex=array_key_first($source);
    $sourceElement=$source[$sourceIndex];
    $pairs=syndamorph_collab_pairs($ref,$out,$plan,true);
    // With an explicit plan leaf and a unique source label, keep the identity
    // when the allowed destination is changed; the requirement judges the URL.
    if(($sourceElement['tag']??null)==='A'&&($nodes[$target]['type']??null)==='button'){
        $label=$sourceElement['normalizedText']??'';
        $sameLabel=static fn(array $element):bool=>($element['tag']??null)==='A'&&
            ($element['visible']??null)===true&&$label!==''&&($element['normalizedText']??null)===$label;
        $targetLinks=array_filter($out,static fn(array $element):bool=>$sameLabel($element)&&($element['node']??null)===$target);
        if(count(array_filter($ref,$sameLabel))===1&&count($targetLinks)===1&&
            !in_array($sourceIndex,array_column($pairs,'referenceIndex'),true))
            $pairs[]=array('owner'=>$target,'referenceIndex'=>$sourceIndex,'nativeIndex'=>array_key_first($targetLinks),
                'native'=>reset($targetLinks));
    }
    $matches=array();
    foreach($pairs as $pair){
        if($pair['referenceIndex']!==$sourceIndex)continue;
        $owner=$pair['owner'];
        if(!isset($nodes[$owner])||!in_array($pair['native']['tag']??null,$tags,true))continue;
        if(($pair['native']['tag']??null)==='A'&&($nodes[$owner]['type']!=='button'||
            $nodes[$owner]['href']!==($pair['native']['href']??null)))continue;
        if(isset($nodes[$target])){
            for($ancestor=$owner;$ancestor!==null&&$ancestor!==$target;$ancestor=$nodes[$ancestor]['parent']){}
            if($ancestor!==$target)continue;
        }
        $matches[]=$pair;
    }
    if(count($matches)!==1)return array('status'=>'unresolved','reason'=>$matches?
        'native_control_ambiguous':'native_control_correspondence_unresolved');
    $match=$matches[0];
    $identity=static fn(array $element):array=>array_intersect_key($element,
        array_flip(array('tag','id','classes','normalizedText','href','parent')));
    return array('status'=>'bound','referenceIndex'=>$sourceIndex,'referenceSelector'=>$selector,
        'referenceElement'=>$identity($sourceElement),'nativePlanNode'=>$match['owner'],
        'nativeIndex'=>$match['nativeIndex'],'nativeElement'=>$identity($match['native']));
}

/** Include the evidence bytes to invalidate observations from an earlier render. */
function syndamorph_correspondence_identity(string $reference,array $candidate,array $plan,int $version,
    string $rendererBuild,array $refSamples,array $nativeSamples): array {
    return array('referenceSha256'=>hash('sha256',$reference),'contentSha256'=>hash('sha256',$candidate['content']),
        'previewSha256'=>hash('sha256',$candidate['preview']),'planSha256'=>SyndaMorph_Job_Memory::fingerprint($plan),
        'artifactVersion'=>$version,'rendererBuild'=>$rendererBuild,
        'observationSha256'=>syndamorph_correspondence_observation_sha($refSamples,$nativeSamples));
}

function syndamorph_correspondence_observation_sha(array $reference,array $native): string {
    $facts=static fn(array $samples):array=>array_map(static fn(array $sample):array=>
        array('width'=>$sample['width'],'snapshot'=>$sample['snapshot']??array()),$samples);
    return hash('sha256',wp_json_encode(array($facts($reference),$facts($native))));
}
