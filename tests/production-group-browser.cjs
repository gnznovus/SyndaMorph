'use strict';
const assert=require('node:assert/strict');
const {join}=require('node:path');
const {chromium}=require('../backend/node_modules/playwright');
(async()=>{
const browser=await chromium.launch({headless:true,args:['--no-sandbox']});
try{
const page=await browser.newPage({viewport:{width:375,height:700}});
await page.setContent('<main id="syndamorph-production-team"><div id="sm-group-job"></div><button id="sm-group-clear">Threads</button><div id="sm-group-roster"></div><div id="sm-group-chat"></div><div id="sm-group-footer"></div></main>');
for(const file of ['production-rich-content.js','production-group.js'])await page.addScriptTag({path:join(__dirname,'../plugin/assets',file)});
await page.evaluate(()=>{
const g=window.SyndaMorphProductionGroup;
g.reset({id:1,jobId:'GEN-000001',outputType:'gutenberg'});
g.event('agent_start',{role:'designer',task:'plan_design'});
const summary='**Palette**\n- Ivory `#F5F1EA`\n- Ink `#1B2430`\n\n| Item | Value |\n| --- | --- |\n| Width | 40rem |\n\n```mermaid\nflowchart TD\nA[Design] --> B[Review]\n```\n<img src=x onerror=alert(1)>\n[Unsafe](javascript:alert(1))';
const response=JSON.stringify({summary});
for(let i=0;i<response.length;i+=7)g.event('agent_delta',{role:'designer',task:'plan_design',text:response.slice(i,i+7)});
g.event('planning_proposal',{role:'designer',decision:'proposed',summary});
});
const chat=page.locator('#sm-group-chat');
await chat.locator('li').first().waitFor();
assert.equal(await chat.locator('li').count(),2);
assert.equal(await chat.locator('.sm-rich-swatch').count(),2);
assert.equal(await chat.locator('table').count(),1);
assert.equal(await chat.locator('svg.sm-rich-diagram').count(),1);
assert.equal(await chat.locator('img,a,script').count(),0);
assert.match(await chat.innerText(),/<img src=x onerror=alert\(1\)>/);
await page.evaluate(()=>{const g=window.SyndaMorphProductionGroup;g.event('agent_complete',{role:'designer',task:'plan_design'});g.event('agent_start',{role:'developer',task:'plan_feasibility'});});
await chat.locator('.sm-group-activity-label').filter({hasText:'Developer is thinking'}).waitFor();
await page.evaluate(()=>window.SyndaMorphProductionGroup.event('agent_delta',{role:'developer',task:'plan_feasibility',text:'{'}));
await chat.locator('.sm-group-activity-label').filter({hasText:'Developer is typing'}).waitFor();
await page.evaluate(()=>window.SyndaMorphProductionGroup.streamClosed());
assert.equal(await chat.locator('.sm-group-activity').count(),0);
await page.evaluate(()=>{const g=window.SyndaMorphProductionGroup;g.reset({id:2,jobId:'GEN-2',outputType:'gutenberg'});g.setReplay(true);g.event('agent_start',{role:'validator',task:'revision_validation'});g.event('agent_delta',{role:'validator',task:'revision_validation',text:JSON.stringify({decision:'changes_requested',issues:[{component:'hero',severity:'high',detail:'CTA contrast is 2.4:1'}]})});g.event('agent_complete',{role:'validator',task:'revision_validation'});g.event('agent_decision',{owner:'validator',stage:'revision_validation',decision:'changes_requested',issues:[{component:'hero',severity:'high',detail:'CTA contrast is 2.4:1'}]});g.event('meeting_open',{role:'developer',participants:['designer'],reason:'Contrast blocker',question:'Alternative?'});g.event('meeting_close',{role:'developer',status:'resolved',summary:'Use supported fields'});g.setReplay(false);});
assert.equal(await chat.locator('.sm-group-bubble').filter({hasText:'CTA contrast is 2.4:1'}).count(),1);
assert.match(await chat.innerText(),/Urgent meeting/);
assert.match(await chat.innerText(),/Meeting resolved/);
// GEN-039: four persisted events describing the same approval become one bubble.
await page.evaluate(()=>{
 const g=window.SyndaMorphProductionGroup;
 g.reset({id:39,jobId:'GEN-000039',outputType:'gutenberg'});
 const summary='Approved. The headline wrap fix is confirmed in computed styles at all three widths. Carry the CTA focus check to implementation QA.';
 g.event('agent_start',{role:'boss',task:'final_approval'});
 g.event('agent_delta',{role:'boss',task:'final_approval',text:JSON.stringify({summary})});
 g.event('agent_complete',{role:'boss',task:'final_approval'});
 g.event('agent_decision',{owner:'boss',stage:'final_approval',decision:'approved',summary});
 for(const receiver of ['designer','developer'])
   g.event('agent_message',{sender:'boss',receiver,type:'approval',payload:{decision:{summary},unresolved:['hero-cta']}});
});
assert.equal(await chat.locator('.sm-group-bubble').filter({hasText:'The headline wrap fix is confirmed'}).count(),1);
assert.match(await chat.innerText(),/@Designer/);
assert.match(await chat.innerText(),/@Developer/);
assert.match(await chat.innerText(),/#hero-cta/);
await page.evaluate(()=>{
 const g=window.SyndaMorphProductionGroup;
 g.reset({id:40,jobId:'GEN-000040',outputType:'gutenberg'});
 const summary='Review the CTA component for keyboard visibility; preserve the approved layout.';
 g.event('agent_start',{role:'designer',task:'plan_design'});
 g.event('agent_delta',{role:'designer',task:'plan_design',text:JSON.stringify({summary})});
 g.event('planning_proposal',{role:'designer',action:'send',recipient:'developer',summary,decision:'Check CTA',focusRefs:['hero-cta']});
});
assert.match(await chat.innerText(),/#hero-cta/);
assert.match(await chat.innerText(),/@Developer/);
await page.evaluate(()=>window.SyndaMorphProductionGroup.reset());
assert.equal(await chat.locator('.sm-rich-diagram').count(),0);
console.log('PASS: streamed conversation Markdown, color swatches, tables, safe flowcharts and cleanup.');
}finally{await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
