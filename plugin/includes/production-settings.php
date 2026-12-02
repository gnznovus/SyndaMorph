<?php
/** Registry of local operational preferences; backend and protocol limits remain authoritative. */
if(!defined('ABSPATH'))exit;
function syndamorph_production_settings_tasks(): array {
    return array('boss'=>'boss','plan_agreement'=>'boss','final_approval'=>'boss','scope_resolution'=>'boss','dispute_resolution'=>'boss','delivery_decision'=>'boss','designer'=>'designer','plan_design'=>'designer','design_correction'=>'designer','reference'=>'developer','developer'=>'developer','plan_feasibility'=>'developer','schema_repair'=>'developer','repair'=>'developer','validator'=>'validator','validation'=>'validator','revision_validation'=>'validator','meeting_boss'=>'boss','meeting_designer'=>'designer','meeting_developer'=>'developer','meeting_validator'=>'validator');
}
function syndamorph_production_settings_registry(): array {
    $r=array(
        'output_tokens'=>array('Global Defaults','Output tokens',16384,256,128000,'Requested ceiling per response; backend and budget may reduce it.'),
        'context_bytes'=>array('Global Defaults','Native context bytes',160000,8000,160000,'Maximum serialized native request context.'),
        'html_context_bytes'=>array('Global Defaults','HTML context bytes',300000,8000,300000,'Maximum serialized HTML request context.'),
        'repair_context_bytes'=>array('Global Defaults','Repair context bytes',24000,4000,160000,'Maximum serialized scoped repair context.'),
        'working_percent'=>array('Global Defaults','Working budget (%)',80,10,95,'Remaining budget is reserved for final resolution.'),
        'job_seconds'=>array('Global Defaults','Job execution time (seconds)',1200,60,1200,'PHP execution time preference; server limits still apply.'),
        'repair_seconds'=>array('Recovery & Adaptive Surgery','Repair elapsed limit (seconds)',1000,30,1000,'Elapsed job time before ending repair.'),
        'review_percent'=>array('Recovery & Adaptive Surgery','Review reserve (% of working budget)',10,1,25,'Reserve for final review during repair.'),
        'dialogue_reason_bytes'=>array('Collaboration','Agent dispute explanation (bytes)',4096,512,8192,'Maximum UTF-8 bytes in a specialist challenge or Bossy dispute decision; invalid replies are corrected through schema recovery.'),
        'dispute_evidence_ids'=>array('Collaboration','Challenge evidence references',12,1,24,'Maximum existing evidence IDs cited by a challenge. No unknown citations are accepted.'),
        'dispute_requirement_ids'=>array('Collaboration','Challenge requirement references',20,1,48,'Maximum known requirement IDs cited by a challenge.'),
        'planning_focus_refs'=>array('Collaboration','Planning focus references',6,1,24,'Maximum distinct registered requirement IDs in a planning message.'),
        'tool_reason_bytes'=>array('Collaboration','Tool diagnostic reason (bytes)',4096,128,8192,'Maximum explanatory text for a diagnostic tool request.'),
        'designer_self_repairs'=>array('Recovery & Adaptive Surgery','Designer self-repair rounds',2,0,6,'Maximum fresh Designer corrections of a failed visual reference before escalation.'),
        'stm_recent_attempts'=>array('Recovery & Adaptive Surgery','Short-term repair attempts',5,1,8,'Maximum recent job-memory attempts sent to Developer in one repair context. RAM only.'),
        'stm_failure_patterns'=>array('Recovery & Adaptive Surgery','STM failure patterns',3,1,8,'Maximum recurring failure families shown in one Developer repair context.'),
        'stm_regressions_per_pattern'=>array('Recovery & Adaptive Surgery','STM regressions per pattern',4,1,12,'Maximum distinct regression IDs summarized for a recurring failure family.'),
        'learning_snapshot_rows'=>array('Recovery & Adaptive Surgery','Learning dashboard entries',100,20,300,'Maximum recent verified-learning entries shown to administrators, without changing retained rules.'),
        'learning_sources_per_rule'=>array('Recovery & Adaptive Surgery','Learning sources per rule',40,5,100,'Maximum distinct evidence sources remembered per verified lesson.'),
        'learning_rules_retained'=>array('Recovery & Adaptive Surgery','Learning rules retained',150,20,500,'Maximum compact cross-job learning rules stored by the existing verified learning system.'),
        'repair_issue_context'=>array('Recovery & Adaptive Surgery','Repair issue summary count',8,1,20,'Maximum unresolved issue summaries included in Developer repair context.'),
        'designer_surgery_edits'=>array('Recovery & Adaptive Surgery','Designer surgery edits',5,1,5,'Maximum atomic HTML reference edits in one correction; never expands the surgery contract.'),
        'developer_surgery_edits'=>array('Recovery & Adaptive Surgery','Developer surgery edits',8,1,8,'Maximum native patch operations per transaction; native compiler rejects larger payloads.'),
        'tool_record_reason_bytes'=>array('Collaboration','Archived tool reason (bytes)',1024,128,4096,'Maximum diagnostic reason copied into the job transcript after validation.'),
        'evidence_elements_per_view'=>array('Advanced Configuration','Evidence elements per viewport',28,8,64,'Maximum prioritized DOM elements in a design review context, not a limit on browser collection.'),
        'evidence_text_chars'=>array('Advanced Configuration','Evidence text characters',100,40,512,'Maximum displayed text characters per projected DOM element; literal source checks still use complete evidence.'),
        'evidence_visible_tail'=>array('Advanced Configuration','Evidence visible-text tail',6,1,24,'Number of recent visible text samples retained in an evidence summary.'),
        'evidence_a11y_issues'=>array('Advanced Configuration','Evidence accessibility issues',8,1,32,'Maximum accessibility issue records summarized per viewport.'),
        'tool_matched_elements'=>array('Advanced Configuration','Tool result DOM elements',16,4,48,'Maximum actual DOM elements returned in a targeted tool result; result reports truncation.'),
        'measured_style_pairs'=>array('Advanced Configuration','Measured typography pairs',24,4,64,'Maximum matched style pairs per viewport used in corrective reasoning.'),
        'native_excerpt_bytes'=>array('Advanced Configuration','Native evidence excerpt bytes',12000,1000,30000,'Maximum diagnostic/source excerpt size; raw transport limits remain authoritative.'),
        'meeting_requests'=>array('Collaboration','Urgent meetings per task',3,1,12,'Maximum meeting requests before the affected task requires review.'),
        'conversation_turns'=>array('Collaboration','Conversation turns',12,3,40,'Maximum messages before execution suspension.'),
        'identical_messages'=>array('Collaboration','Identical message occurrences',2,2,4,'Suspend on this occurrence of the same sender response.'),
        'design_tool_requests'=>array('Collaboration','Design diagnostic requests',3,1,12,'Maximum design review tool requests.'),
        'job_tool_calls'=>array('Collaboration','Diagnostic tool calls per job',12,1,24,'Total uncached diagnostic calls.'),
        'tool_followups'=>array('Collaboration','Tool follow-up depth',2,1,4,'Maximum nested tool follow-ups.'),
        'dispute_steps'=>array('Collaboration','Dispute resolution steps',2,1,4,'Maximum specialist dispute responses.'),
        'schema_retries'=>array('Recovery & Adaptive Surgery','Schema retries per identical error',3,1,8,'Bounded attempts for the same diagnostic.'),
        'focus_components'=>array('Recovery & Adaptive Surgery','Repair focus components',6,1,6,'Maximum prioritized focus components.'),
        'repair_nodes'=>array('Recovery & Adaptive Surgery','Repair context nodes',24,1,24,'Maximum nodes in scoped repair context.'),
        'learning_lessons'=>array('Recovery & Adaptive Surgery','Injected verified lessons',3,0,4,'Maximum verified learning rules per task.'),
        'pixel_view_bps'=>array('Advanced Configuration','Per-viewport pixel regression (basis points)',150,0,150,'100 basis points = 1 percentage point; cannot relax regression ceiling.'),
        'pixel_mean_bps'=>array('Advanced Configuration','Mean pixel regression (basis points)',50,0,50,'Cannot relax mean regression ceiling.'),
        'pixel_gain_bps'=>array('Advanced Configuration','Minimum pixel improvement (basis points)',20,1,100,'Minimum pixel improvement for visual benefit.'),
        'score_high'=>array('Advanced Configuration','High severity weight',10,1,100,'Relative issue score weight.'),
        'score_medium'=>array('Advanced Configuration','Medium severity weight',4,1,100,'Relative issue score weight.'),
        'score_low'=>array('Advanced Configuration','Low severity weight',1,1,100,'Relative issue score weight.')
    );
    foreach(array('boss'=>'Bossy','designer'=>'Designer','developer'=>'Developer','validator'=>'QA') as $role=>$label){
        $r['agent_'.$role.'_tokens']=array('Agent Configuration',$label.' output tokens',0,0,128000,'0 inherits global output tokens.');
        $r['agent_'.$role.'_instructions']=array('Agent Configuration',$label.' additional instructions','',0,4000,'Optional specialist guidance; does not change permissions or response contracts.');
    }
    foreach(syndamorph_production_settings_tasks() as $task=>$role)
        $r['task_'.$task.'_tokens']=array('Agent Configuration',str_replace('_',' ',$task).' output tokens',0,0,128000,'0 inherits agent or global setting.');
    return $r;
}
function syndamorph_production_settings_normalize(array $raw,bool $strict=false) {
    $out=array();
    foreach(syndamorph_production_settings_registry() as $key=>$def){
        $v=$raw[$key]??$def[2];
        if(is_string($def[2])){
            $ok=is_string($v)&&strlen($v)<=$def[4]&&!preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/',$v);
        }else{
            $ok=(is_int($v)||(is_string($v)&&preg_match('/^\d+$/D',$v)))&&(int)$v>=$def[3]&&(int)$v<=$def[4];
            if($ok&&str_ends_with($key,'_tokens')&&$key!=='output_tokens'&&(int)$v!==0&&(int)$v<256)$ok=false;
            if($ok)$v=(int)$v;
        }
        if(!$ok&&$strict)return new WP_Error('sm_production_settings','Invalid setting: '.$def[1]);
        $out[$key]=$ok?$v:$def[2];
    }
    if($out['score_high']<$out['score_medium']||$out['score_medium']<$out['score_low']){
        if($strict)return new WP_Error('sm_production_settings','Severity weights must remain ordered.');
        $out['score_high']=10;$out['score_medium']=4;$out['score_low']=1;
    }
    return $out;
}
function syndamorph_production_preferences(): array {
    return $GLOBALS['syndamorph_production_preferences']??syndamorph_production_settings_normalize(function_exists('get_option')?(array)get_option('syndamorph_production_preferences',array()):array());
}
function syndamorph_production_setting(string $key){return syndamorph_production_preferences()[$key];}
function syndamorph_production_preferences_pin(?array $saved=null): array {
    return $GLOBALS['syndamorph_production_preferences']=$saved===null?syndamorph_production_preferences():syndamorph_production_settings_normalize($saved);
}
function syndamorph_production_working_fraction(): float{return syndamorph_production_setting('working_percent')/100;}
function syndamorph_production_token_preference(string $role,string $task,int $providerLimit): int {
    $p=syndamorph_production_preferences();
    return min($providerLimit,($p['task_'.$task.'_tokens']??0)?: (($p['agent_'.$role.'_tokens']??0)?:$p['output_tokens']));
}
function syndamorph_production_extra_instructions(string $role): string {
    $v=syndamorph_production_preferences()['agent_'.$role.'_instructions']??'';
    return $v===''?'':"\nOptional administrator specialist guidance (subordinate to mandatory contracts and permissions):\n".$v;
}
