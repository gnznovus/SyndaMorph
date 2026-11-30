/* Native Client Access Manager. Secrets live only in the one-time dialog. */
(() => {
    'use strict';
    const cfg = window.SyndaMorphGatewayAdmin;
    const root = document.getElementById('syndamorph-gateway-root');
    const notices = document.getElementById('syndamorph-gateway-status');
    if (!cfg?.configured || !root || !notices) return;
    let data = {customers:[], credentials:[], packages:[], leases:[]};
    let selected = '', tab = 'packages', search = '', busy = false, dialog = null, returnFocus = null;
    let requestSequence = 0;
    const revokedThisPage = new Set();
    const el = (tag, text, attrs = {}) => {
        const node = document.createElement(tag);
        if (text != null) node.textContent = String(text);
        Object.entries(attrs).forEach(([key,value]) => key === 'className' ? node.className = value : node.setAttribute(key,String(value)));
        return node;
    };
    const add = (node,...children) => {node.append(...children);return node;};
    const div = (cls,...children) => add(el('div',null,{className:cls}),...children);
    const button = (label,fn,secondary = false,attrs = {}) => {
        const node = el('button',label,{type:'button',className:'sm-gateway-button sm-gateway-button-'+(secondary?'secondary':'primary'),...attrs});
        node.addEventListener('click',fn);return node;
    };
    const state = value => el('span',value,{className:'sm-gateway-state is-'+value.split(' ')[0].toLowerCase()});
    const date = value => value ? new Date(value).toLocaleString() : 'Never';
    const owner = () => data.customers.find(c=>c.id===selected);
    const packages = id => data.packages.filter(p=>p.customerId===id);
    const lease = id => data.leases.find(l=>l.packageId===id && l.status!=='revoked');
    const notice = (message,error=false) => notices.replaceChildren(el('p',message,{className:'sm-gateway-message '+(error?'is-error':'is-success')}));
    const errors = {invalid_dates:'Choose a lease duration from 1 to 7 days.', invalid_name:'Enter a valid name (maximum 120 bytes).', lease_exists:'This package already has a lease.', revoked_lease:'A revoked lease cannot be resumed.', gateway_storage_unavailable:'Gateway storage is unavailable. No package should be created on a failed transaction; refresh before retrying.', gateway_unreachable:'Gateway is unavailable.'};
    async function call(operation,payload={}) {
        const response = await fetch(cfg.ajaxUrl,{method:'POST',credentials:'same-origin',body:new URLSearchParams({action:'syndamorph_gateway_admin',nonce:cfg.nonce,operation,payload:JSON.stringify(payload)})});
        const result = await response.json().catch(()=>null);
        if (!response.ok || !result?.success) throw new Error(errors[result?.data?.error] || result?.data?.error || 'Gateway request failed.');
        return result.data;
    }
    async function refresh() {
        const sequence = ++requestSequence;
        const result = await call('overview');
        if(sequence !== requestSequence)return;
        data=result;
        if(!owner())selected=data.customers[0]?.id||'';
        render();
    }
    async function mutate(operation,payload,message,onSuccess=()=>{}) {
        if(busy)return false;
        busy=true; root.setAttribute('aria-busy','true');
        try {
            const result=await call(operation,payload);
            onSuccess(result);
            notice(message);
            try {await refresh();} catch(error){notice(message+' Refresh failed: '+error.message,true);}
            return true;
        } catch(error) {notice(error.message,true);return false;}
        finally {busy=false;root.removeAttribute('aria-busy');}
    }
    async function copy(value) {
        try {await navigator.clipboard.writeText(value);notice('Copied.');}catch{notice('Clipboard unavailable. Select and copy the value manually.',true);}
    }
    function closeDialog(force=false) {
        if(!dialog || (busy && !force))return;
        dialog.close();dialog.remove();dialog=null;
        if(returnFocus?.isConnected)returnFocus.focus();
        returnFocus=null;
    }
    function openDialog(title,content,actionLabel,action,{drawer=true,danger=false}={}) {
        if(busy||dialog)return;
        returnFocus=document.activeElement;
        dialog=el('dialog',null,{className:'sm-gateway-dialog '+(drawer?'is-drawer':'is-modal'),'aria-label':title});
        const header=div('sm-gateway-dialog-header',el('h2',title),button('×',()=>closeDialog(),true,{'aria-label':'Close'}));
        const footer=div('sm-gateway-dialog-footer',button('Cancel',()=>closeDialog(),true));
        const form=el('form',null,{className:'sm-gateway-dialog-form'});
        const error=el('p',null,{className:'sm-gateway-form-error',role:'alert'});
        const body=div('sm-gateway-dialog-body',...content,error);
        if(action){
            const submit=el('button',actionLabel,{type:'submit',className:'sm-gateway-button sm-gateway-button-primary'+(danger?' is-danger':'')});
            footer.append(submit);
            form.addEventListener('submit',async e=>{
                e.preventDefault();if(busy||submit.disabled)return;
                submit.disabled=true;error.textContent='';
                try {if(await action())closeDialog(true);else error.textContent='Request failed. Check the status message and retry.';}
                catch(err){error.textContent=err.message;}
                finally{submit.disabled=false;}
            });
        }
        add(form,header,body,footer);dialog.append(form);
        dialog.addEventListener('cancel',e=>{e.preventDefault();closeDialog();});
        root.append(dialog);dialog.showModal();
    }
    function confirmAction(title,message,action) {
        openDialog(title,[el('p',message)],'Confirm',action,{drawer:false,danger:true});
    }
    function nameField(label) {
        const input=el('input',null,{type:'text',className:'sm-control',required:'required',maxlength:'120',placeholder:label});
        return {input,wrapper:add(el('label',null,{className:'sm-gateway-field'}),el('span',label,{className:'sm-field-label'}),input)};
    }
    function durationField() {
        const input=el('input',null,{type:'range',min:1,max:7,step:1,value:3,'aria-label':'Lease duration in days'});
        const output=el('strong','3 days',{className:'sm-gateway-duration-value'});
        const description=el('p','Access expires after 72 hours. Default duration: 3 days.',{className:'sm-gateway-muted'});
        input.addEventListener('input',()=>{const days=Number(input.value);output.textContent=days+' '+(days===1?'day':'days');description.textContent='Access expires after '+days*24+' hours.';});
        const ticks=div('sm-gateway-ticks',...Array.from({length:7},(_,i)=>el('span',i+1)));
        return {input,wrapper:div('sm-gateway-duration',div('sm-gateway-line',el('strong','Lease duration'),output),input,ticks,description)};
    }
    function patternSelector() {
        const selectedPatterns=new Set();
        const inventory=Array.isArray(cfg.patterns)?cfg.patterns:[];
        const list=div('sm-gateway-pattern-list');
        const count=el('span','0 selected',{className:'sm-gateway-muted'});
        const filter=el('input',null,{type:'search',className:'sm-control',placeholder:'Search patterns…','aria-label':'Search patterns'});
        const all=el('input',null,{type:'checkbox'});
        const visible=()=>inventory.filter(p=>p.name.toLowerCase().includes(filter.value.toLowerCase()));
        function draw(){
            const shown=visible();list.replaceChildren();
            for(const p of shown){
                const check=el('input',null,{type:'checkbox'});check.checked=selectedPatterns.has(p.id);
                check.addEventListener('change',()=>{if(check.checked)selectedPatterns.add(p.id);else selectedPatterns.delete(p.id);draw();});
                list.append(add(el('label',null,{className:'sm-gateway-pattern'}),check,el('span','▧',{className:'sm-gateway-thumbnail','aria-hidden':'true'}),el('span',p.name)));
            }
            if(!shown.length)list.append(el('p',inventory.length?'No matching patterns.':'No saved patterns available for preview.'));
            count.textContent=selectedPatterns.size+' selected';
            all.checked=shown.length>0&&shown.every(p=>selectedPatterns.has(p.id));
            all.indeterminate=shown.some(p=>selectedPatterns.has(p.id))&&!all.checked;
            all.disabled=!shown.length;
        }
        filter.addEventListener('input',draw);
        all.addEventListener('change',()=>{for(const p of visible())all.checked?selectedPatterns.add(p.id):selectedPatterns.delete(p.id);draw();});
        draw();
        return div('sm-gateway-pattern-selector',div('sm-gateway-line',el('strong','Select patterns'),count),filter,
            add(el('label',null,{className:'sm-gateway-pattern-all'}),all,el('span','Select all matching')),
            list,el('p','Preview only: pattern selections are not saved or exported yet. Dependent assets will be resolved when package delivery is enabled.',{className:'sm-gateway-muted'}));
    }
    function createClient(){
        const name=nameField('Client name');
        openDialog('Register client',[name.wrapper],'Register client',()=>mutate('create_customer',{name:name.input.value.trim()},'Client registered.',r=>{selected=r.id;search='';tab='packages';}));
    }
    function createPackage(client){
        const name=nameField('Package name'), duration=durationField();
        openDialog('Create package',[el('p','Assigned client: '+client.name),name.wrapper,duration.wrapper,patternSelector()],
            'Create package record',()=>mutate('create_package',{customerId:client.id,name:name.input.value.trim(),durationDays:Number(duration.input.value)},'Package record and lease created. Publication remains pending.'));
    }
    function renew(client,pkg,currentLease){
        const duration=durationField();
        openDialog(currentLease?'Renew lease':'Assign lease',[el('p',pkg.name),duration.wrapper],currentLease?'Renew lease':'Assign lease',()=>mutate(
            currentLease?'update_lease':'create_lease',currentLease?{customerId:client.id,leaseId:currentLease.id,status:currentLease.status,durationDays:Number(duration.input.value)}:
            {customerId:client.id,packageId:pkg.id,durationDays:Number(duration.input.value)},'Lease saved.'));
    }
    function issueKey(client){
        confirmAction('Issue API key','Generate a unique credential? It will be displayed only once.',async()=>{
            let secret;
            const ok=await mutate('issue_key',{customerId:client.id},'Key issued. Copy it now.',r=>{secret=r.token;});
            if(ok){
                closeDialog(true);
                // No local/session storage, URL, or overview contains the raw token.
                const code=el('code',secret,{className:'sm-gateway-secret'});
                openDialog('New API key — shown once',[el('p','Copy this credential now. It cannot be retrieved again.'),code,button('Copy key',()=>copy(secret),true)],null,null,{drawer:false});
                return false; // the new dialog must remain open
            }
            return false;
        });
    }
    function keyContent(client){
        const fragment=document.createDocumentFragment();
        for(const key of data.credentials.filter(k=>k.customerId===client.id&&(k.status!=='revoked'||revokedThisPage.has(k.id)))){
            const detail=div('sm-gateway-item-main',el('strong',key.prefix+'…'),el('small','Issued '+date(key.createdAt)+' · Last used '+date(key.lastUsedAt)));
            const row=div('sm-gateway-item'+(key.status==='revoked'?' is-revoked':''),detail,state(key.status));
            if(key.status==='active'){
                const revoke=button('×',()=>confirmAction('Revoke API key','This credential will immediately lose Gateway access. Installed designs remain intact.',()=>mutate('revoke_key',{customerId:client.id,keyId:key.id},'Credential revoked.',()=>revokedThisPage.add(key.id))),true,{className:'sm-gateway-revoke','aria-label':'Revoke API key '+key.prefix,title:'Revoke API key'});
                row.append(revoke);
            }
            fragment.append(row);
        }
        if(!fragment.childNodes.length)fragment.append(el('p','No active API keys.'));
        return fragment;
    }
    function packageContent(client){
        const fragment=document.createDocumentFragment();
        for(const pkg of packages(client.id)){
            const l=lease(pkg.id);
            const main=div('sm-gateway-item-main',el('strong',pkg.name),el('small',pkg.versions?.length?pkg.versions.length+' published version(s)':'Awaiting publication'));
            const menu=el('details',null,{className:'sm-gateway-menu'});
            menu.append(el('summary','⋯',{'aria-label':'Package actions'}));
            const actions=div('sm-gateway-menu-actions');
            const action=(label,fn)=>button(label,()=>{menu.open=false;fn();},true);
            actions.append(action(l?'Renew lease':'Assign lease',()=>renew(client,pkg,l)));
            if(l){
                if(l.expiresAt||l.status==='active')actions.append(action(l.status==='active'?'Suspend lease':'Resume lease',()=>mutate('update_lease',{customerId:client.id,leaseId:l.id,status:l.status==='active'?'suspended':'active'},'Lease updated.')));
                actions.append(action('Revoke lease',()=>confirmAction('Revoke lease','Future downloads will be denied. Installed content remains intact.',()=>mutate('update_lease',{customerId:client.id,leaseId:l.id,status:'revoked'},'Lease revoked.'))));
            }
            menu.append(actions);
            const expiration=l?(l.expiresAt?'Expires '+date(l.expiresAt):'Legacy unlimited lease — renew to limit'):'No lease assigned';
            fragment.append(div('sm-gateway-package-card',div('sm-gateway-line',main,menu),div('sm-gateway-line sm-gateway-package-footer',state(l?l.effectiveStatus+' lease':'Unassigned'),el('small',expiration))));
        }
        if(!fragment.childNodes.length)fragment.append(el('p','No packages yet. Create a package for this client.'));
        return fragment;
    }
    const left=div('sm-card sm-gateway-master');
    const right=div('sm-card sm-gateway-detail');
    const searchInput=el('input',null,{type:'search',className:'sm-control',placeholder:'Search clients…','aria-label':'Search clients'});
    const leftCount=el('small','');
    const clientList=div('sm-gateway-scroll');
    add(left,div('sm-gateway-fixed',el('h2','Clients',{className:'sm-card-title'}),searchInput),clientList,div('sm-gateway-panel-footer',leftCount));
    searchInput.addEventListener('input',()=>{search=searchInput.value;drawClients();});
    root.append(left,right);
    function drawClients(){
        const scroll=clientList.scrollTop;clientList.replaceChildren();
        const visible=data.customers.filter(c=>c.name.toLowerCase().includes(search.toLowerCase()));
        for(const c of visible){
            const item=button('',()=>{selected=c.id;tab='packages';render(false);},true,{className:'sm-gateway-client'+(c.id===selected?' is-selected':''),'aria-pressed':c.id===selected});
            add(item,el('strong',c.name),state(c.status),el('small',packages(c.id).length+' packages'));
            clientList.append(item);
        }
        if(!visible.length)clientList.append(el('p','No matching clients.'));
        leftCount.textContent=visible.length+' of '+data.customers.length+' clients';clientList.scrollTop=scroll;
    }
    function render(preserve=true){
        if(searchInput.value!==search)searchInput.value=search;
        drawClients();
        const stats=document.getElementById('syndamorph-gateway-stats');
        for(const [key,value] of Object.entries({customers:data.customers.length,packages:data.packages.length,leases:data.leases.filter(l=>l.effectiveStatus==='active').length})){
            const target=stats?.querySelector('[data-stat="'+key+'"]');if(target)target.textContent=String(value).padStart(2,'0');
        }
        const previous=preserve?right.querySelector('.sm-gateway-scroll')?.scrollTop||0:0;
        right.replaceChildren();
        const client=owner();
        if(!client){right.append(div('sm-gateway-fixed',el('h2','Select a client'),el('p','Register a client to manage access.')));return;}
        const header=div('sm-gateway-fixed');
        const clientMenu=el('details',null,{className:'sm-gateway-menu'});
        clientMenu.append(el('summary','⋯',{'aria-label':'Client actions'}),div('sm-gateway-menu-actions',button(client.status==='active'?'Suspend client':'Resume client',()=>{
            clientMenu.open=false;confirmAction('Change client access','Change access for '+client.name+'?',()=>mutate('set_customer_status',{customerId:client.id,status:client.status==='active'?'suspended':'active'},'Client status updated.'));
        },true)));
        header.append(div('sm-gateway-line',div('sm-gateway-item-main',el('h2',client.name,{className:'sm-card-title'}),state(client.status)),clientMenu),el('small','Last seen: '+date(client.lastSeenAt)));
        const tabs=div('sm-gateway-tabs');
        for(const [id,label] of [['packages','Packages'],['keys','API keys'],['activity','Activity']]){
            tabs.append(button(label,()=>{tab=id;render(false);},true,{className:'sm-gateway-tab'+(tab===id?' is-selected':''),'aria-pressed':tab===id}));
        }
        header.append(tabs);
        if(tab==='packages')header.append(div('sm-gateway-line',el('strong','Assigned packages ('+packages(client.id).length+')'),button('+ New package',()=>createPackage(client))));
        if(tab==='keys'){
            const heading=div('sm-gateway-line',el('strong','API credentials'));
            if(client.status==='active')heading.append(button('+ Issue key',()=>issueKey(client)));
            header.append(heading);
        }
        const body=div('sm-gateway-scroll');
        if(tab==='packages')body.append(packageContent(client));
        else if(tab==='keys')body.append(keyContent(client),el('p','Full credentials are disclosed only when issued.',{className:'sm-gateway-muted'}));
        else body.append(el('strong','Latest recorded activity'),el('p',client.lastActivity?client.lastActivity.replaceAll('_',' '):'No recorded activity'),el('small',date(client.lastSeenAt)),el('p','Only the most recent Gateway event is stored.',{className:'sm-gateway-muted'}));
        right.append(header,body,div('sm-gateway-panel-footer',el('small',tab==='packages'?packages(client.id).length+' packages':tab==='keys'?'Client credentials':'Gateway activity')));
        body.scrollTop=previous;
    }
    function sizeWorkspace(){
        const height=Math.max(320,window.innerHeight-root.getBoundingClientRect().top-24);
        root.style.setProperty('--sm-gateway-workspace-height',height+'px');
    }
    document.getElementById('sm-gateway-new-client')?.addEventListener('click',createClient);
    document.getElementById('sm-gateway-refresh')?.addEventListener('click',()=>{if(!busy)refresh().catch(e=>notice(e.message,true));});
    document.getElementById('sm-gateway-copy-url')?.addEventListener('click',()=>copy(cfg.gatewayUrl));
    window.addEventListener('resize',sizeWorkspace);
    if(typeof ResizeObserver!=='undefined')new ResizeObserver(sizeWorkspace).observe(notices);
    sizeWorkspace();refresh().catch(e=>notice(e.message,true));
})();
