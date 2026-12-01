<?php
/** On-demand advisory collaboration. Only the requesting stage may submit its artifact. */
if(!defined('ABSPATH'))exit;
require_once __DIR__.'/production-dispatcher.php';
require_once __DIR__.'/production-settings.php';
function syndamorph_production_meeting_contract(): string {
    return ' If a material red flag or unresolved technical/design conflict prevents confident progress, you may call an urgent meeting instead of submitting the stage response: {"action":"urgent_meeting","participants":["designer","developer"],"reason":"specific blocker and evidence","question":"what the team needs to resolve"}. Invite only relevant other roles (boss, designer, developer, validator); do not invite yourself. Known unsupported implementation choices and known accessibility defects are not ordinary deferred QA checks. Discuss viable alternatives before committing. Meetings provide advice only; original approval, compiler and QA gates remain mandatory. Do not call a meeting for routine work you can solve yourself.';
}
function syndamorph_production_meeting_run(array $request,string $owner,string $stage,array $context,callable $call,?callable $emit,float $reserve=0.0,array $artifacts=array()) {
    $roles=array('boss','designer','developer','validator');
    $participants=$request['participants']??null;
    if(!in_array($owner,$roles,true)||!is_array($participants)||!array_is_list($participants)||!$participants||
        count($participants)!==count(array_unique(array_filter($participants,'is_string')))||
        array_diff($participants,array_diff($roles,array($owner)))||
        !is_string($request['reason']??null)||trim($request['reason'])===''||
        !is_string($request['question']??null)||trim($request['question'])==='')
        return new WP_Error('sm_meeting_contract','Meeting needs distinct registered specialists, a concrete reason and a question.');
    $routes=array();
    foreach(array_merge(array($owner),$participants) as $role){
        $actions=array('send');
        if($role===$owner)$actions[]='resolve';
        if($role==='boss')$actions[]='escalate';
        $routes[$role]=array('task'=>'meeting_'.$role,'actions'=>$actions);
    }
    $opening=array('role'=>$owner,'task'=>$stage,'participants'=>$participants,'reason'=>$request['reason'],'question'=>$request['question']);
    if($emit)$emit('meeting_open',$opening);
    // Reuse factual stage context rather than sending screenshots or raw artifacts to every participant.
    $base=array('meeting'=>$opening,'stageContext'=>$context);
    unset($base['stageContext']['meetingResolution'],$base['stageContext']['_meetingCount']);
    $execute=static function($role,$route,$incoming,$history)use($base,$routes,$call,$reserve,$artifacts,$emit){
        $instruction='Urgent specialist meeting. Discuss the precise issue and evidence; propose actionable alternatives. Do not generate or mutate artifacts or approve production. Return only JSON {"action":"send","recipient":"invited role","summary":"your substantive message"}. Allowed actions: '.implode(', ',$route['actions']).'. Invited roles: '.implode(', ',array_keys($routes)).'. Send to another invited role. Only the original requester can resolve, after obtaining relevant input; only Boss can escalate genuine human blockers. Terminal actions require recipient:null. For resolve, summarize the selected solution and required checks. No nested meetings.';
        $ctx=$base+array('incoming'=>$incoming,'discussion'=>$history);
        for($attempt=0;;$attempt++){
            $raw=$call($role,$instruction,$ctx,0,array(),$route['task'],$reserve,$artifacts);
            if(is_wp_error($raw))return $raw;
            $a=json_decode(syndamorph_native_json_text($raw),true);
            $valid=is_array($a)&&is_string($a['action']??null)&&in_array($a['action'],$route['actions'],true)&&
                array_key_exists('recipient',$a)&&is_string($a['summary']??null)&&trim($a['summary'])!==''&&
                !array_diff(array_keys($a),array('action','recipient','summary'))&&
                ($a['action']==='send'?(is_string($a['recipient'])&&isset($routes[$a['recipient']])&&$a['recipient']!==$role):$a['recipient']===null);
            if($valid)break;
            if($attempt>=syndamorph_production_setting('schema_retries'))return new WP_Error('sm_meeting_contract','Meeting message correction exhausted.');
            $ctx['messageCorrection']=array('diagnostic'=>'Use an authorized action, valid recipient and nonempty summary.','rejectedResponse'=>$raw);
        }
        if($emit)$emit('meeting_message',array('role'=>$role)+$a);
        return $a;
    };
    $result=syndamorph_dispatch_conversation(array('recipient'=>$participants[0],'sender'=>$owner,'message'=>$request['question']),$routes,$execute,null,
        syndamorph_production_setting('conversation_turns'),syndamorph_production_setting('identical_messages'));
    if(is_wp_error($result)){if($emit)$emit('meeting_close',array('role'=>$owner,'status'=>'interrupted','summary'=>$result->get_error_message()));return $result;}
    $resolved=$result['state']==='terminal'&&$result['response']['action']==='resolve';
    $receipt=array('role'=>$owner,'status'=>$resolved?'resolved':'needs_review','summary'=>$result['response']['summary']??$result['reason']??'Meeting did not resolve.','discussion'=>$result['history']);
    if($emit)$emit('meeting_close',$receipt);
    if(!$resolved)return new WP_Error('sm_agent_review_pending','Urgent meeting requires review.',array('stage'=>$stage,'resolution'=>array('stage'=>$stage,'reason'=>$receipt['summary'],'meeting'=>$receipt)));
    return $receipt;
}
function syndamorph_production_meeting_followup(string $reply,string $role,string $stage,string $instruction,array $context,int $cap,array $images,float $reserve,array $artifacts,callable $call,?callable $emit){
    $a=json_decode(syndamorph_native_json_text($reply),true);
    if(!is_array($a)||($a['action']??null)!=='urgent_meeting')return null;
    if(str_starts_with($stage,'meeting_'))return new WP_Error('sm_meeting_nested','Nested meetings are not authorized.');
    $count=(int)($context['_meetingCount']??0);
    if($count>=syndamorph_production_setting('meeting_requests'))return new WP_Error('sm_agent_review_pending','Meeting request allowance exhausted.',array('stage'=>$stage,'resolution'=>array('stage'=>$stage,'reason'=>'meeting_request_limit')));
    $receipt=syndamorph_production_meeting_run($a,$role,$stage,$context,$call,$emit,$reserve,$artifacts);
    if(is_wp_error($receipt))return $receipt;
    $context['_meetingCount']=$count+1;
    $context['meetingResolution']=$receipt;
    return $call($role,$instruction.' Resume the original assignment using the meeting resolution. Existing approval and validation gates still apply.',$context,$cap,$images,$stage,$reserve,$artifacts);
}
