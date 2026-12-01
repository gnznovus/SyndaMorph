<?php
/** Generic bounded message execution. No production decisions or specialist policy. */
if(!defined('ABSPATH'))exit;
function syndamorph_dispatch_conversation(array $initial,array $routes,callable $execute,?callable $emit=null,int $limit=12,int $repeatLimit=2) {
    $next=$initial;$history=array();$seen=array();
    for($i=0;$i<$limit;$i++){
        $recipient=$next['recipient']??null;
        if(!is_string($recipient)||!isset($routes[$recipient]))
            return new WP_Error('sm_dispatch_permission','Recipient is outside the authorized conversation.');
        $route=$routes[$recipient];
        $answer=$execute($recipient,$route,$next,$history);
        if(is_wp_error($answer))return $answer;
        $action=$answer['action']??null;
        if(!is_string($action)||!in_array($action,$route['actions'],true))
            return new WP_Error('sm_dispatch_permission','Action is outside the sender authority.');
        if($action==='send'){
            $target=$answer['recipient']??null;
            if(!is_string($target)||!isset($routes[$target])||$target===$recipient)
                return new WP_Error('sm_dispatch_permission','Invalid message recipient.');
        }elseif(($answer['recipient']??null)!==null)
            return new WP_Error('sm_dispatch_contract','Terminal action must not specify a recipient.');
        $entry=array('sender'=>$recipient,'turn'=>$i+1,'response'=>$answer);
        $history[]=$entry;
        if($emit)$emit('conversation_message',$entry);
        if($action!=='send')return array('state'=>'terminal','sender'=>$recipient,'response'=>$answer,'history'=>$history);
        $fingerprint=hash('sha256',json_encode(array($recipient,$answer)));
        $seen[$fingerprint]=($seen[$fingerprint]??0)+1;
        if($seen[$fingerprint]>=$repeatLimit)
            return array('state'=>'execution_limit','reason'=>'repeated_identical_message','history'=>$history);
        $next=array('recipient'=>$target,'sender'=>$recipient,'message'=>$answer['summary'],
            'focusRefs'=>array_slice((array)($answer['focusRefs']??array()),0,6));
    }
    return array('state'=>'execution_limit','reason'=>'conversation_turn_limit','history'=>$history);
}
