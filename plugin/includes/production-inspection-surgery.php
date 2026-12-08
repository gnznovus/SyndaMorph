<?php
/** Read-only projections of server-owned renderer snapshots. */
if(!defined('ABSPATH'))exit;
function syndamorph_tool_input_error(string $field,string $message): WP_Error {
    return new WP_Error('sm_tool_input',$message,array('field'=>$field));
}
function syndamorph_inspection_surgery_allowed_fields(): array {
    return array('attributes'=>array('aria-label','aria-labelledby','aria-describedby','aria-hidden','role','title','alt'),
        'styles'=>array('color','backgroundColor','backgroundImage','fontFamily','fontSize','fontWeight','lineHeight','letterSpacing','maxWidth','overflowWrap','padding','margin','gap','display','textAlign','textTransform','textWrapStyle','alignItems','justifyContent','borderRadius','borderTopWidth','borderTopStyle','borderTopColor'));
}
function syndamorph_inspection_surgery_query($request,array $widths) {
    $mode=$request['mode']??'auto';
    $query=$request['query']??array();
    if(!in_array($mode,array('auto','fresh','targeted'),true))
        return syndamorph_tool_input_error('mode','Use auto, fresh or targeted at the request root.');
    if(!is_array($query))return syndamorph_tool_input_error('query','Inspection query must be an object.');
    $unknown=array_values(array_diff(array_keys($query),array('selector','node','width','attributes','resolveAccessibleName','styles','channels')));
    if($unknown)return syndamorph_tool_input_error('query.'.$unknown[0],
        $unknown[0]==='mode'?'Put mode at the request root only. query.mode is not supported.':'Unsupported inspection query field.');
    if(isset($query['selector'])&&(!is_string($query['selector'])||
        !preg_match('/^(?:[a-z][a-z0-9-]{0,31})?(?:[.#][a-zA-Z][a-zA-Z0-9_-]{0,62})?$/D',$query['selector'])||$query['selector']===''))
        return syndamorph_tool_input_error('query.selector','Use a simple tag, class, ID, or tag with one class or ID.');
    if(array_key_exists('node',$query)&&(!is_string($query['node'])||
        !preg_match('/^[a-zA-Z0-9_.\[\]-]{1,100}$/D',$query['node'])))
        return syndamorph_tool_input_error('query.node','Use an exact native plan component ID.');
    if(isset($query['width'])&&!in_array($query['width'],$widths,true))
        return syndamorph_tool_input_error('query.width','Diagnostic width must be one of the pinned viewports.');
    $allowed=syndamorph_inspection_surgery_allowed_fields();
    foreach($allowed as $field=>$values)if(array_key_exists($field,$query)){
        if(!is_array($query[$field])||!array_is_list($query[$field])||
            count($query[$field])>count($values)||array_filter($query[$field],static fn($v)=>!is_string($v)||!in_array($v,$values,true)))
            return syndamorph_tool_input_error('query.'.$field,'Unsupported inspection '.$field.'.');
        $query[$field]=array_values(array_unique($query[$field]));
        sort($query[$field],SORT_STRING);
    }
    if(array_key_exists('channels',$query)){
        $channels=array_diff(array_keys(syndamorph_evidence_channels()),array('source'));
        if(!is_array($query['channels'])||!array_is_list($query['channels'])||!$query['channels']||
            count($query['channels'])>count($channels)||
            array_filter($query['channels'],static fn($channel)=>!is_string($channel)||!in_array($channel,$channels,true)))
            return syndamorph_tool_input_error('query.channels','Unsupported inspection evidence channel.');
        $query['channels']=array_values(array_unique($query['channels']));
        sort($query['channels'],SORT_STRING);
    }
    if(array_key_exists('resolveAccessibleName',$query)&&!is_bool($query['resolveAccessibleName']))
        return syndamorph_tool_input_error('query.resolveAccessibleName','resolveAccessibleName must be boolean.');
    if($mode==='targeted'&&!isset($query['selector'])&&!isset($query['node']))
        return syndamorph_tool_input_error('query.selector','Targeted inspection requires a selector or native component ID.');
    return array('mode'=>$mode,'query'=>$query,'widths'=>isset($query['width'])?array($query['width']):$widths);
}
function syndamorph_inspection_surgery_matches(array $element,string $selector): bool {
    preg_match('/^([a-z][a-z0-9-]*)?([.#])?([a-zA-Z][a-zA-Z0-9_-]*)?$/D',$selector,$m);
    if(!empty($m[1])&&strtolower($element['tag']??'')!==$m[1])return false;
    if(($m[2]??'')==='#')return ($element['id']??null)===($m[3]??null);
    if(($m[2]??'')==='.')return in_array($m[3]??'',(array)($element['classes']??array()),true);
    return !empty($m[1]);
}
function syndamorph_inspection_surgery_matches_query(array $element,array $query): bool {
    return (!isset($query['node'])||($element['node']??null)===$query['node'])&&
        (!isset($query['selector'])||syndamorph_inspection_surgery_matches($element,$query['selector']));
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
        if((isset($query['selector'])||isset($query['node']))&&($snapshot['elementCount']??count($elements)+1)>count($elements))return false;
        foreach($elements as $el){
            if(!syndamorph_inspection_surgery_matches_query($el,$query))continue;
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
