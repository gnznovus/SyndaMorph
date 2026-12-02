<?php
/** Read-only projections of server-owned renderer snapshots. */
if(!defined('ABSPATH'))exit;
function syndamorph_inspection_surgery_allowed_fields(): array {
    return array('attributes'=>array('aria-label','aria-labelledby','aria-describedby','aria-hidden','role','title','alt'),
        'styles'=>array('color','backgroundColor','backgroundImage','fontFamily','fontSize','fontWeight','lineHeight','letterSpacing','maxWidth','overflowWrap','padding','margin','gap','display','textAlign','textTransform','textWrapStyle','alignItems','justifyContent','borderRadius','borderTopWidth','borderTopStyle','borderTopColor'));
}
function syndamorph_inspection_surgery_query($request,array $widths) {
    $mode=$request['mode']??'auto';
    $query=$request['query']??array();
    if(!in_array($mode,array('auto','fresh','targeted'),true)||!is_array($query)||
        array_diff(array_keys($query),array('selector','width','attributes','resolveAccessibleName','styles','channels')))
        return new WP_Error('sm_tool_input','Invalid inspection mode or query.');
    if(isset($query['selector'])&&(!is_string($query['selector'])||
        !preg_match('/^(?:[a-z][a-z0-9-]{0,31})?(?:[.#][a-zA-Z][a-zA-Z0-9_-]{0,62})?$/D',$query['selector'])||$query['selector']===''))
        return new WP_Error('sm_tool_input','Use a simple tag, class, ID, or tag with one class or ID.');
    if(isset($query['width'])&&!in_array($query['width'],$widths,true))
        return new WP_Error('sm_tool_input','Diagnostic width must be a required viewport.');
    $allowed=syndamorph_inspection_surgery_allowed_fields();
    foreach($allowed as $field=>$values)if(array_key_exists($field,$query)){
        if(!is_array($query[$field])||!array_is_list($query[$field])||
            count($query[$field])>count($values)||array_filter($query[$field],static fn($v)=>!is_string($v)||!in_array($v,$values,true)))
            return new WP_Error('sm_tool_input','Unsupported inspection '.$field.'.');
        $query[$field]=array_values(array_unique($query[$field]));
    }
    if(array_key_exists('channels',$query)){
        $channels=array_diff(array_keys(syndamorph_evidence_channels()),array('source'));
        if(!is_array($query['channels'])||!array_is_list($query['channels'])||!$query['channels']||
            count($query['channels'])>count($channels)||
            array_filter($query['channels'],static fn($channel)=>!is_string($channel)||!in_array($channel,$channels,true)))
            return new WP_Error('sm_tool_input','Unsupported inspection evidence channel.');
        $query['channels']=array_values(array_unique($query['channels']));
    }
    if(array_key_exists('resolveAccessibleName',$query)&&!is_bool($query['resolveAccessibleName']))
        return new WP_Error('sm_tool_input','resolveAccessibleName must be boolean.');
    if($mode==='targeted'&&empty($query['selector']))return new WP_Error('sm_tool_input','Targeted inspection requires a selector.');
    return array('mode'=>$mode,'query'=>$query,'widths'=>isset($query['width'])?array($query['width']):$widths);
}
function syndamorph_inspection_surgery_matches(array $element,string $selector): bool {
    preg_match('/^([a-z][a-z0-9-]*)?([.#])?([a-zA-Z][a-zA-Z0-9_-]*)?$/D',$selector,$m);
    if(!empty($m[1])&&strtolower($element['tag']??'')!==$m[1])return false;
    if(($m[2]??'')==='#')return ($element['id']??null)===($m[3]??null);
    if(($m[2]??'')==='.')return in_array($m[3]??'',(array)($element['classes']??array()),true);
    return !empty($m[1]);
}
function syndamorph_inspection_surgery_fields(array $element,array $query): array {
    $result=array();
    $a=$element['accessibility']??null;
    if(isset($query['attributes'])){
        foreach($query['attributes'] as $key){
            $known=is_array($a)&&is_array($a['attributes']??null)&&array_key_exists($key,$a['attributes']);
            $result['attributes'][$key]=array('status'=>$known?'observed':'unavailable','value'=>$known?$a['attributes'][$key]:null);
        }
    }
    if(!empty($query['resolveAccessibleName'])){
        // This is DOM label evidence, not a complete browser accessible-name computation.
        $result['labelEvidence']=is_array($a)?array('status'=>'observed','labelledBy'=>$a['labelledBy']??array(),
            'referencedLabelText'=>$a['referencedLabelText']??null,'labelledByTruncated'=>$a['labelledByTruncated']??null,
            'ariaLabel'=>$a['attributes']['aria-label']??null,'accessibleNameStatus'=>'not_computed'):
            array('status'=>'unavailable','accessibleNameStatus'=>'not_computed');
    }
    if(isset($query['styles']))foreach($query['styles'] as $key){
        $known=array_key_exists($key,(array)($element['styles']??array()));
        $result['requestedStyles'][$key]=array('status'=>$known?'observed':'unavailable','value'=>$known?$element['styles'][$key]:null);
    }
    return $result;
}
function syndamorph_inspection_surgery_compatible(array $samples,array $query): bool {
    foreach($samples as $sample){
        if(isset($query['width'])&&$sample['width']!==$query['width'])continue;
        $snapshot=$sample['snapshot']??array();$elements=$snapshot['elements']??array();
        if(in_array('keyboard',$query['channels']??array(),true)&&!is_array($snapshot['keyboardFocus']??null))return false;
        if(isset($query['selector'])&&($snapshot['elementCount']??count($elements)+1)>count($elements))return false;
        foreach($elements as $el){
            if(isset($query['selector'])&&!syndamorph_inspection_surgery_matches($el,$query['selector']))continue;
            $fields=syndamorph_inspection_surgery_fields($el,$query);
            foreach(array_merge($fields['attributes']??array(),$fields['requestedStyles']??array()) as $field)
                if($field['status']==='unavailable')return false;
            if(($fields['labelEvidence']['status']??null)==='unavailable')return false;
        }
    }
    return true;
}
function syndamorph_inspection_surgery_key(string $html,array $widths): string {
    return hash('sha256',wp_json_encode(array('playwright.inspect','snapshot-v1',hash('sha256',$html),$widths,
        $GLOBALS['syndamorph_production_renderer_build']??null)));
}
