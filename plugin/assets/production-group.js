/* Read-only conversation projection; History owns durable storage. */
(() => {
'use strict';
const $=id=>document.getElementById(id), chat=$('sm-group-chat'), job=$('sm-group-job'), back=$('sm-group-clear'), roster=$('sm-group-roster'), footer=$('sm-group-footer');
if(!chat||!job||!back)return;
const labels={boss:'Bossy',designer:'Designer',developer:'Developer',validator:'QA',reference:'Developer',orchestrator:'Orchestrator'};
const tasks={
meeting_boss:['Urgent meeting','I’ll help resolve the issue with the invited specialists.'],
meeting_designer:['Urgent meeting','I’ll assess design alternatives with the team.'],
meeting_developer:['Urgent meeting','I’ll assess implementation alternatives with the team.'],
meeting_validator:['Urgent meeting','I’ll assess the quality risks and required verification.'],
boss:['Analyzing requirements','I’ll review the brief and establish the production requirements.'],
designer:['Designing reference','I’ll build the visual reference from the approved requirements.'],
developer:['Compiling blocks','I’ll translate the approved design into editable native blocks.'],
reference:['Building reference','I’ll create the HTML reference for visual comparison.'],
validation:['Checking fidelity','I’ll compare the implementation with the reference and verify the requirements.'],
validator:['Reviewing implementation','I’ll inspect the implementation for quality and correctness.'],
final_approval:['Reviewing design','I’ll review the reference and its evidence before authorizing implementation.'],
repair:['Applying surgical fix','I’ll address the identified defect without replacing approved work.'],
revision_validation:['Verifying repair','I’ll verify the changed components and check for regressions.'],
schema_repair:['Correcting schema','I’ll correct the invalid block schema while preserving the design.'],
plan_design:['Planning layout','I’ll propose a responsive visual strategy and identify design constraints.'],
plan_feasibility:['Assessing feasibility','I’ll check the design proposal against the native compiler capabilities.'],
plan_agreement:['Reviewing strategy','I’ll evaluate both proposals against the work order before production begins.'],
design_correction:['Refining design','I’ll address the design findings in the reference.'],
dispute_resolution:['Resolving disagreement','I’ll review the specialist challenge against the recorded evidence.'],
scope_resolution:['Resolving scope','I’ll assess the capability gap against the agreed scope.'],
delivery_decision:['Reviewing delivery','I’ll assess the remaining findings and delivery readiness.']};
const label=t=>tasks[t]?.[0]||String(t||'Assigned task').replaceAll('_',' ');
const clean=v=>typeof v==='string'?v:'';
const el=(tag,value,cls)=>{const n=document.createElement(tag);if(value!=null)n.textContent=String(value);if(cls)n.className=cls;return n;};
let active=null,view=null,listMode=false,request=0,follow=true,historyPage=1;
const renderers=new Set();
let replay=false, activity=null, activityNode=null, activityTimer=null, queueTimer=null, pending=[], lastShown=0;
const pace=650, stall=20000;
function removeActivity(){if(activityTimer!==null)clearInterval(activityTimer);activityTimer=null;activityNode?.remove();activityNode=null;}
function paintActivity(){
 if(!activity||replay||view!==active||listMode){removeActivity();return;}
 if(!activityNode){activityNode=el('div',null,'sm-group-activity');activityNode.setAttribute('role','status');activityNode.setAttribute('aria-live','polite');const dots=el('span',null,'sm-group-dots');dots.setAttribute('aria-hidden','true');for(let i=0;i<3;i++)dots.append(el('i'));activityNode.append(dots,el('span',null,'sm-group-activity-label'),el('span',null,'sm-group-activity-clock'));chat.append(activityNode);}
 const now=Date.now(),waiting=now-activity.last>=stall;
 const message=waiting?'Awaiting backend response…':(labels[activity.role]||'Production')+' is '+activity.phase+'…';
 const label=activityNode.querySelector('.sm-group-activity-label');if(label.textContent!==message)label.textContent=message;
 activityNode.querySelector('.sm-group-activity-clock').textContent=Math.floor((now-activity.start)/1000)+'s';
 activityNode.classList.toggle('is-waiting',waiting);followChat();
 if(activityTimer===null)activityTimer=setInterval(paintActivity,1000);
}
function track(type,d){
 const now=Date.now(),role=d.role||'orchestrator',key=role+'|'+(d.task||role);
 if(type==='agent_start')activity={role,key,phase:'thinking',start:now,last:now};
 else if(type==='agent_delta'&&activity?.key===key){activity.phase='typing';activity.last=now;}
 else if(type==='tool_activity_start')activity={role,key:'tool|'+role+'|'+d.tool,phase:d.tool==='playwright.inspect'?'inspecting':'checking the build',start:now,last:now};
 else if(type==='tool_activity_end'&&activity?.key==='tool|'+role+'|'+d.tool)activity=null;
 else if(['agent_complete','agent_failure'].includes(type)&&activity?.key===key)activity=null;
 else if(['job_complete','job_error'].includes(type))activity=null;
 paintActivity();
}
function flushQueue(){if(queueTimer!==null)clearTimeout(queueTimer);queueTimer=null;for(const row of pending)insertRow(row);pending=[];}
function insertRow(row){chat.querySelector('.sm-team-empty')?.remove();chat.insertBefore(row,activityNode);lastShown=Date.now();followChat();}
function scheduleQueue(){if(queueTimer!==null||!pending.length)return;queueTimer=setTimeout(()=>{queueTimer=null;if(pending.length)insertRow(pending.shift());scheduleQueue();},Math.max(0,pace-(Date.now()-lastShown)));}
function present(row,streaming){if(replay||view!==active||streaming){flushQueue();insertRow(row);return;}pending.push(row);if(pending.length===1&&Date.now()-lastShown>=pace)insertRow(pending.shift());scheduleQueue();}
function streamClosed(){activity=null;removeActivity();flushQueue();}
function setReplay(value){replay=Boolean(value);if(replay)streamClosed();}
function clearChat(...children){if(queueTimer!==null)clearTimeout(queueTimer);queueTimer=null;pending=[];lastShown=0;removeActivity();for(const renderer of renderers)renderer.destroy();renderers.clear();chat.replaceChildren(...children);}
function followChat(){if(follow)chat.scrollTop=chat.scrollHeight;}
const make=record=>({record,events:[],nodes:new Map(),messages:new Map(),messageSeq:0,format:record?.context?.outputType||record?.outputType||'html',status:record?.status||'running'});
// Projection only: mentions come from event metadata; they never route model calls.
const safeTag=value=>typeof value==='string'&&/^[a-z][a-z0-9_-]{0,63}$/i.test(value)?value:null;
function tagsFor(meta={}){
 const receivers=Array.isArray(meta.receivers)?meta.receivers:[meta.receiver];
 const people=[...new Set(receivers.map(safeTag).filter(Boolean))].map(x=>x==='all'?'@all':'@'+(labels[x]||x));
 const topics=[...new Set((Array.isArray(meta.topics)?meta.topics:[]).map(safeTag).filter(Boolean))].slice(0,3).map(x=>'#'+x);
 return {people,topics};
}
function append(role,heading,body,complete=true,meta={}){
 chat.querySelector('.sm-team-empty')?.remove();
 const contentText=clean(body),key=role+'|'+contentText.trim();
 const ordinal=++view.messageSeq,prior=complete&&contentText.trim().length>=40?view.messages.get(key):null;
 const incoming=tagsFor(meta);
 if(prior&&ordinal-prior.ordinal<=6){
   for(const mention of incoming.people)prior.people.add(mention);
   for(const topic of incoming.topics)prior.topics.add(topic);
   if(/Approval|approved|Decision:/.test(heading))prior.heading=heading;
   prior.title.textContent=(labels[role]||role)+' · '+prior.heading+
       (prior.people.size?' '+[...prior.people].join(' '):'')+
       (prior.topics.size?' '+[...prior.topics].join(' '):'');
   prior.ordinal=ordinal;
   return prior.result;
 }
 const row=el('article',null,'sm-group-message');row.dataset.role=role;
 const avatar=el('span',(labels[role]||'System').charAt(0),'sm-group-avatar'),
 content=el('div',null,'sm-group-message-content'),
 title=el('strong','','sm-group-message-title'),text=el('div',null,'sm-group-bubble');
 content.append(title,text);row.append(avatar,content);present(row,!complete);
 const renderer=window.SyndaMorphRichContent?.mount(text,'markdown',{toolbar:false,onPaint:followChat});
 if(renderer)renderers.add(renderer);
 const update=(value,done=true)=>{if(!done&&!row.isConnected){flushQueue();if(!row.isConnected)insertRow(row);}if(renderer)renderer.update(clean(value),done);else{text.textContent=clean(value);followChat();}};
 const result={text,title,update};
 const entry={result,title,heading,people:new Set(incoming.people),topics:new Set(incoming.topics),ordinal};
 title.textContent=(labels[role]||role)+' · '+heading+
     (entry.people.size?' '+[...entry.people].join(' '):'')+
     (entry.topics.size?' '+[...entry.topics].join(' '):'');
 if(complete&&contentText.trim().length>=40)view.messages.set(key,entry);
 update(body,complete);return result;
}
function annotateRow(row,role,heading,meta={}){
 if(!row)return;
 const {people,topics}=tagsFor(meta);
 row.title.textContent=(labels[role]||role)+' · '+heading+
     (people.length?' '+people.join(' '):'')+
     (topics.length?' '+topics.join(' '):'');
}
function rememberMessage(role,body,row,heading){
 const value=clean(body).trim();
 if(value.length<40||!row)return;
 const entry={result:row,title:row.title,heading,people:new Set(),topics:new Set(),ordinal:++view.messageSeq};
 view.messages.set(role+'|'+value,entry);
}
function issueTopics(payload){
 const rows=payload?.decision?.issues||payload?.issues||[];
 const explicit=Array.isArray(rows)?rows.flatMap(x=>[x.component,x.id]):[];
 const unresolved=Array.isArray(payload?.unresolved)?payload.unresolved:[];
 return [...explicit,...unresolved].filter(Boolean).slice(0,3);
}
function partialSummary(text){const m=text.match(/"summary"\s*:\s*"((?:[^"\\]|\\[\s\S])*)(?:"|$)/);if(!m)return '';let value=m[1];for(let i=0;i<6;i++){try{return JSON.parse('"'+value+'"');}catch{value=value.slice(0,-1);}}return '';}
function parsed(text){try{return JSON.parse(text.replace(/^\s*```(?:json)?\s*/i,'').replace(/\s*```\s*$/,''));}catch{return null;}}
function qaReport(a){
const issues=Array.isArray(a.issues)?a.issues:[],summary=clean(a.summary);
const findings=issues.map(x=>{
 const detail=clean(x.detail||x.problem||x.message||x.reason||x.description);
 if(!detail)return '';
 return '- **'+[x.severity,x.component||x.target,x.category].filter(Boolean).join(' · ')+'** — '+detail+(x.requiredChange?'\n  Requested change: '+clean(x.requiredChange):'');
}).filter(Boolean);
return [summary,findings.length?'**Actionable findings**\n'+findings.join('\n'):'',!summary&&!findings.length?'QA recorded '+String(a.decision||'a review')+'. See the technical evidence for verification details.':''].filter(Boolean).join('\n\n');
}
function report(task,role,text){
const a=parsed(text);
if(a&&typeof a==='object'){
if(task==='boss'&&Array.isArray(a.requirements))return 'I established '+a.requirements.length+' requirements for '+(a.title||'this job')+'. '+a.requirements.filter(x=>x.basis==='brief').slice(0,4).map(x=>x.requirement).filter(Boolean).map(x=>'\n- '+x).join('');
if(role==='validator'&&Array.isArray(a.issues))return qaReport(a);
if(typeof a.summary==='string')return a.summary;
if(typeof a.reason==='string')return a.reason;
if(Array.isArray(a.blocks))return 'The native block plan contains '+a.blocks.length+' top-level blocks. Compiler and browser verification are still required.';
if(Array.isArray(a.issues))return a.issues.length+' findings recorded'+(a.decision?' · '+a.decision:'')+'. '+a.issues.slice(0,3).map(x=>x.message||x.reason||x.description||'').filter(Boolean).join(' ');
}
if(view?.format==='html'&&['boss','designer','validator'].includes(role)&&!/^\s*</.test(text))return clean(text);
if(/<section\b/i.test(text))return 'The HTML section reference is prepared. Rendering and review remain separate checks.';
return '';
}
function render(type,d){
const role=d.role||d.sender||d.from||'orchestrator', task=d.task||role,key=role+'|'+task,n=view.nodes.get(key);
if(type==='agent_start'){
append(role,label(task),tasks[task]?.[1]||'I’ll work on the assigned '+label(task)+' task.');
view.nodes.set(key,{text:'',row:null,reported:false});return;}
if(type==='agent_delta'){
if(!n||typeof d.text!=='string')return;n.text=(n.text+d.text).slice(0,120000);
const prose=view.format==='html'&&['boss','designer','validator'].includes(role)&&!/^\s*[<{\[]/.test(n.text);
const readable=prose?n.text:partialSummary(n.text);
if(readable){if(!n.row)n.row=append(role,'Working update',readable,false);else n.row.update(readable,false);}return;}
if(type==='agent_complete'||type==='agent_failure'){
if(type==='agent_failure'){if(n?.row)n.row.update(partialSummary(n.text)||n.text,true);append(role,'Request interrupted',clean(d.message)||'The request failed; see the technical diagnostics.');return;}
if(!n)return;const result=report(task,role,n.text);
if(result&&!task.startsWith('plan_')&&!task.startsWith('meeting_')){if(n.row){n.row.title.textContent=(labels[role]||role)+' · Report';n.row.update(result,true);}else n.row=append(role,'Report',clean(result));rememberMessage(role,result,n.row,'Report');n.reported=true;}
return;}
if(type==='meeting_open'){append(role,'Urgent meeting',[d.reason,d.question].filter(Boolean).join('\n\n'),true,{receivers:d.participants||[]});return;}
if(type==='meeting_message'){
 const node=view.nodes.get(role+'|meeting_'+role),heading=d.action==='send'?'Meeting → '+(labels[d.recipient]||d.recipient):'Meeting · '+d.action;
 if(node?.row){node.row.title.textContent=(labels[role]||role)+' · '+heading;node.row.update(d.summary,true);}else append(role,heading,d.summary,true,{receiver:d.recipient});return;
}
if(type==='meeting_close'){append('orchestrator',d.status==='resolved'?'Meeting resolved · Resuming task':'Meeting '+d.status,d.summary);return;}
if(type==='proposal_surgery'){append(role,'Proposal surgery','Updated '+(d.changes||[]).length+' targeted fragment(s); previous discussion preserved.');return;}
if(type==='planning_correction'){append('orchestrator','Message correction',clean(d.message)||'The agent will correct its message before routing.');return;}
if(type==='planning_proposal'||type==='planning_agreement'){
const actor=type==='planning_agreement'?'boss':role, t=type==='planning_agreement'?'plan_agreement':role==='designer'?'plan_design':'plan_feasibility', node=view.nodes.get(actor+'|'+t), heading=(d.action==='approve'?'Approved':d.action==='escalate'?'Escalated':'Planning message')+(d.action==='send'?' → '+(labels[d.recipient]||d.recipient):'');
const body=[d.decision,d.summary].filter(Boolean).join('\n\n');if(node?.row){node.row.update(body,true);annotateRow(node.row,actor,heading,{receiver:type==='planning_agreement'?'all':d.recipient,topics:[...issueTopics(d),...(d.focusRefs||[])]});}else append(actor,heading,body,true,{receiver:type==='planning_agreement'?'all':d.recipient,topics:[...issueTopics(d),...(d.focusRefs||[])]});return;}
if(type==='handoff'&&d.type==='assignment'){append('boss','To Designer','The work order is ready. Please propose a design for '+(d.requirements?.title||'the assigned brief')+'.');return;}
if(type==='agent_message'){if(role==='validator'&&['approval','changes_requested'].includes(d.type))return;const p=d.payload||{}, reason=clean(p.reason||p.summary||p.decision?.summary||p.resolution?.reason);if(reason)append(role,(d.type||'Message').replaceAll('_',' '),reason,true,{receiver:d.receiver,topics:issueTopics(p)});return;}
if(type==='agent_decision'){
 const owner=d.owner||role;
 if(owner==='validator'){
   const t=d.stage==='implementation_qa'?'validation':d.stage, node=view.nodes.get(owner+'|'+t);
   const body=qaReport({...d.payload,summary:d.payload?.summary||d.summary,issues:d.issues||[]});
   if(node?.row){node.row.title.textContent='QA · '+String(d.decision).replaceAll('_',' ');node.row.update(body,true);node.reported=true;}
   else append(owner,String(d.decision).replaceAll('_',' '),body);
 }else append(owner,'Decision: '+d.decision,clean(d.summary)||'Recorded decision: '+d.decision,true,{topics:issueTopics(d)});
 return;
}
if(type==='tool_invocation'){append(role,'Tool request',clean(d.reason)||String(d.tool||'Browser evidence'));return;}
if(type==='job_error'){append('orchestrator','Production interrupted',clean(d.message)||'Inspect History before retrying.');return;}
if(type==='job_resumed'){append('orchestrator','Resumed','Continuing from the recorded checkpoint.');return;}
if(type==='job_complete')append('orchestrator','Production status',String(d.controlAction||d.status||'Review required')+' · Work preserved in History.');
}
function recordEvent(thread,type,data){thread.events.push({type,data});if(type==='job_title')thread.record={...thread.record,title:data.title};if(type==='job_error')thread.status='failed';if(type==='job_complete')thread.status=data.status||data.controlAction||'completed';}
function show(thread){
++request;listMode=false;view=thread;follow=true;clearChat();job.textContent=thread.record.jobId+' · '+(thread.record.title||'Production');
roster.hidden=thread!==active;footer.hidden=thread!==active;back.textContent='Threads';
thread.nodes.clear();const wasReplay=replay;replay=true;try{for(const e of thread.events)render(e.type,e.data);}finally{replay=wasReplay;}paintActivity();
if(!chat.children.length)chat.append(el('p','No conversation events yet.','sm-team-empty'));
}
async function get(path='',params={}){
const cfg=window.SyndaMorphTeam,url=new URL(cfg.historyUrl+path,location.href);Object.entries(params).forEach(([k,v])=>url.searchParams.set(k,v));const res=await fetch(url,{credentials:'same-origin',headers:{'X-WP-Nonce':cfg.nonce}});if(!res.ok)throw Error('History request failed ('+res.status+').');return res.json();
}
async function openThread(id){
if(active&&Number(active.record.id)===Number(id)){show(active);return;}
const token=++request;clearChat(el('p','Loading conversation…','sm-team-empty'));
try{const record=await get('/'+encodeURIComponent(id));if(token!==request)return;const thread=make(record);thread.events=record.events||[];show(thread);}catch(e){if(token===request)clearChat(el('p',e.message,'sm-team-empty'));}
}
async function threads(page=1){
const token=++request;listMode=true;view=null;historyPage=page;roster.hidden=true;footer.hidden=true;job.textContent='Job conversations';back.textContent=active?'Current job':'Refresh';clearChat(el('p','Loading threads…','sm-team-empty'));
try{const data=await get('',{category:'GEN',sort:'newest',page});if(token!==request)return;clearChat();const rows=data.jobs||[];
for(const item of rows){const b=el('button',null,'sm-group-thread');b.type='button';b.append(el('strong',item.jobId+' · '+item.title),el('small',item.status+' · '+item.createdAt));b.addEventListener('click',()=>openThread(item.id));chat.append(b);}
if(!rows.length)chat.append(el('p','No saved production conversations.','sm-team-empty'));
const nav=el('div',null,'sm-group-pages');for(const [name,target,disabled] of [['Previous',page-1,page<=1],['Next',page+1,!data.more]]){const b=el('button',name,'sm-team-secondary');b.type='button';b.disabled=disabled;b.addEventListener('click',()=>threads(target));nav.append(b);}chat.append(nav);
}catch(e){if(token===request)clearChat(el('p',e.message,'sm-team-empty'));}
}
back.addEventListener('click',()=>listMode&&active?show(active):threads(listMode?historyPage:1));
chat.addEventListener('scroll',()=>{follow=chat.scrollHeight-chat.scrollTop-chat.clientHeight<70;},{passive:true});
function reset(record=null){activity=null;++request;active=record?make(record):null;view=null;listMode=false;if(active)show(active);else{clearChat(el('p','Start a job or open saved threads.','sm-team-empty'));job.textContent='No job selected';back.textContent='Threads';roster.hidden=false;footer.hidden=false;}}
function event(type,data){
if(type==='ready'){reset(data);return;}
if(!active)return;
recordEvent(active,type,data);
if(!replay)track(type,data);
if(view===active&&!listMode){if(type==='job_title')job.textContent=active.record.jobId+' · '+data.title;render(type,data);}
}
window.SyndaMorphProductionGroup=Object.freeze({reset,event,setReplay,streamClosed,taskLabel:label});
})();
