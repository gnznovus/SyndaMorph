<?php
/** Shared atomic exact-fragment surgery adapter. Never edits the original value in place. */
if(!defined('ABSPATH'))exit;
function syndamorph_text_surgery(string $base,$edits,?int $maxEdits=null,?int $maxFind=null,?int $maxReplace=null) {
    if(!is_array($edits)||!array_is_list($edits)||!$edits||($maxEdits!==null&&count($edits)>$maxEdits))
        return new WP_Error('sm_design_surgery_contract','Expected scoped {find,replace} edits.');
    $candidate=$base;$changes=array();
    foreach($edits as $edit){
        $find=$edit['find']??null;$replace=$edit['replace']??null;
        if(!is_string($find)||!is_string($replace)||$find===''||$find===$replace||
            ($maxFind!==null&&strlen($find)>$maxFind)||($maxReplace!==null&&strlen($replace)>$maxReplace)||
            substr_count($candidate,$find)!==1)
            return new WP_Error('sm_design_surgery_scope','Edit must replace exactly one existing authorized fragment.');
        $candidate=str_replace($find,$replace,$candidate);
        $changes[]=array('beforeHash'=>hash('sha256',$find),'afterHash'=>hash('sha256',$replace),
            'beforeBytes'=>strlen($find),'afterBytes'=>strlen($replace));
    }
    return array('text'=>$candidate,'changes'=>$changes);
}
