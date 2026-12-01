/* Human-readable projection of the existing production event stream. No model calls or storage. */
(() => {
    'use strict';
    const chat=document.getElementById('sm-group-chat'), job=document.getElementById('sm-group-job'), clear=document.getElementById('sm-group-clear');
    if(!chat||!job||!clear)return;
    const labels={boss:'Bossy',designer:'Designer',developer:'Developer',validator:'QA',orchestrator:'Orchestrator'};
    const tasks={boss:'Classifying requirements',designer:'Designing reference',developer:'Compiling native blocks',validation:'Validating implementation',validator:'Reviewing implementation',final_approval:'Reviewing design',repair:'Repairing component',revision_validation:'Checking revision',schema_repair:'Repairing schema',plan_design:'Proposing design strategy',plan_feasibility:'Checking feasibility',plan_agreement:'Deciding production plan'};
    const nodes=new Map();let identity=null,cleared=false,follow=true,format='html';
    const planTasks=new Set(['plan_design','plan_feasibility','plan_agreement']);
    // Decode only the explicitly human-readable JSON summary field, never raw artifacts.
    function partialSummary(text){
        const match=text.match(/"summary"\s*:\s*"((?:[^"\\]|\\[\s\S])*)(?:"|$)/);
        if(!match)return '';
        try{return JSON.parse('"'+match[1]+'"');}catch{return '';}
    }
    const el=(tag,value,cls)=>{const n=document.createElement(tag);if(value!=null)n.textContent=String(value);if(cls)n.className=cls;return n;};
    const clean=value=>typeof value==='string'?value.slice(0,1600):'';
    function append(role,heading,body){
        if(cleared)return null;
        chat.querySelector('.sm-team-empty')?.remove();
        const row=el('article',null,'sm-group-message');row.dataset.role=role;
        const avatar=el('span',(labels[role]||role||'System').charAt(0),'sm-group-avatar');
        const content=el('div',null,'sm-group-message-content');
        const title=el('strong',(labels[role]||role||'System')+' · '+heading);
        const text=el('p',body,'sm-group-bubble');content.append(title,text);row.append(avatar,content);chat.append(row);
        if(follow)chat.scrollTop=chat.scrollHeight;return {text,title};
    }
    function reset(record=null){
        identity=record;format=record?.outputType||record?.context?.outputType||'html';cleared=false;nodes.clear();follow=true;chat.replaceChildren(el('p','Start a production job to open its conversation.','sm-team-empty'));
        job.textContent=record?.jobId||'No job selected';clear.disabled=!record;
    }
    clear.addEventListener('click',()=>{
        if(!identity)return;
        cleared=true;nodes.clear();chat.replaceChildren(el('p','Conversation cleared from this workspace. Open the job in History to restore it.','sm-team-empty'));clear.disabled=true;
    });
    chat.addEventListener('scroll',()=>{follow=chat.scrollHeight-chat.scrollTop-chat.clientHeight<70;},{passive:true});
    function event(type,data){
        const role=data.role||data.sender||'orchestrator',task=data.task||role, key=role+'|'+task;
        if(type==='ready'){reset(data);return;}
        if(type==='job_title'&&identity){job.textContent=identity.jobId+' · '+data.title;return;}
        if(cleared)return;
        if(type==='agent_start'){
            const row=append(role,tasks[task]||'Working on '+task.replaceAll('_',' '),'Generating response…');
            nodes.set(key,{row,text:'',task});return;
        }
        if(type==='agent_delta'){
            const n=nodes.get(key);
            if(n&&n.row&&typeof data.text==='string'){
                const prose=format==='html'&&['boss','designer','validator'].includes(role);
                const summary=planTasks.has(task)||['validation','revision_validation','final_approval','delivery_decision'].includes(task);
                if(prose||summary){
                    n.text=(n.text+data.text).slice(0,120000);
                    const readable=prose?n.text:partialSummary(n.text);
                    if(readable){n.row.text.textContent=clean(readable);if(follow)chat.scrollTop=chat.scrollHeight;}
                }
            }
            return;
        }
        if(type==='agent_complete'||type==='agent_failure'){
            const n=nodes.get(key);
            if(n?.row){if(type==='agent_failure')n.row.text.textContent='Request failed. Inspect technical diagnostics.';else if(n.row.text.textContent==='Generating response…')n.row.text.textContent='Response completed. Technical output is available on the left.';}
            return;
        }
        if(type==='planning_proposal'){const n=nodes.get(role+'|'+(role==='designer'?'plan_design':'plan_feasibility'));if(n?.row){n.row.title.textContent=labels[role]+' · Planning proposal';n.row.text.textContent=clean(data.summary);}else append(role,'Planning proposal',clean(data.summary));return;}
        if(type==='planning_agreement'){const n=nodes.get('boss|plan_agreement');if(n?.row){n.row.title.textContent='Bossy · Planning decision: '+data.decision;n.row.text.textContent=clean(data.summary);}else append('boss','Planning decision: '+data.decision,clean(data.summary));return;}
        if(type==='agent_message'){
            const payload=data.payload||{}, reason=clean(payload.reason||payload.summary||payload.decision?.summary||payload.resolution?.reason);
            append(role,(data.type||'Message').replaceAll('_',' ')+' → '+(labels[data.receiver]||data.receiver||'Team'),reason||'Recorded '+(data.stage||'production')+' handoff.');return;
        }
        if(type==='agent_decision'){append(data.owner||role,'Decision: '+data.decision,clean(data.summary)||'Decision recorded.');return;}
        if(type==='tool_invocation'){append(role,'Tool request',clean(data.reason)||String(data.tool||'Diagnostic evidence'));return;}
        if(type==='revision'){append('orchestrator','Repair '+data.round,data.accepted?'Candidate accepted.':'Candidate not accepted.');return;}
        if(type==='job_resumed'){append('orchestrator','Resumed','Continuing from saved History.');return;}
        if(type==='job_error'){append('orchestrator','Production interrupted',clean(data.message)||'Inspect History before retrying.');return;}
        if(type==='job_complete'){append('orchestrator','Production status',String(data.controlAction||data.status||'Review required')+' · Recorded work remains in History.');}
    }
    window.SyndaMorphProductionGroup=Object.freeze({reset,event,taskLabel:task=>tasks[task]||String(task||'Generating').replaceAll('_',' ')});
})();
