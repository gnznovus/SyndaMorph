/* Shared Backend AI Integration — original two-tab layout, provider secrets remain on Plesk. */
/* global SyndaMorphAI */
( function () {
    'use strict';
    const byId = id => document.getElementById( id );
    const tabs = Array.from( document.querySelectorAll( '#syndamorph-ai-integration .sm-ai-settings-tabs [role="tab"]' ) );
    const panels = Array.from( document.querySelectorAll( '#syndamorph-ai-integration .sm-ai-settings-panel' ) );
    if ( tabs.length !== 2 || panels.length !== 2 || !window.SyndaMorphAI ) return;
    const consoleOutput = byId( 'syndamorph-ai-output' );
    const statusPill = byId( 'syndamorph-ai-state' );
    const lastTest = byId( 'syndamorph-ai-last-test' );
    const configured = byId( 'syndamorph-ai-configured' );
    const test = byId( 'syndamorph-ai-test' );
    const testLabel = byId( 'syndamorph-ai-test-label' );
    const copy = byId( 'syndamorph-ai-copy' );
    const keyInput = byId( 'syndamorph-ai-key' );
    const keyToggle = byId( 'syndamorph-ai-toggle-key' );
    const modelSelect = byId( 'syndamorph-model-choice' );
    const providerSelect = byId( 'syndamorph-model-provider' );
    const providerStatus = byId( 'syndamorph-model-provider-status' );
    const modelStatus = byId( 'syndamorph-model-status' );
    const modelBudget = byId( 'syndamorph-model-budget' );
    const modelRate = byId( 'syndamorph-model-pricing' );
    const modelCost = byId( 'syndamorph-model-cost' );
    const events = byId( 'syndamorph-provider-budget-limit' );
    const spent = byId( 'syndamorph-provider-budget-remaining' );
    const usageNote = byId( 'syndamorph-provider-budget-note' );
    const endpointHeaders = { 'X-WP-Nonce': SyndaMorphAI.nonce };
    let currentStatus = null;
    let testing = false;
    const setConsoleState = ( label, type ) => {
        if ( statusPill ) {
            statusPill.textContent = label;
            statusPill.dataset.state = type;
        }
    };
    const report = ( data ) => {
        if ( consoleOutput ) consoleOutput.textContent = JSON.stringify( data, null, 2 );
    };
    const get = async url => {
        const response = await fetch( url, { credentials: 'same-origin', headers: endpointHeaders } );
        const data = await response.json();
        if ( !response.ok ) throw new Error( String( data.message || data.code || 'Backend request failed.' ) );
        return data;
    };
    const selectTab = ( name, focus = false ) => {
        for ( const tab of tabs ) {
            const active = tab.dataset.panel === name;
            tab.setAttribute( 'aria-selected', String( active ) );
            tab.tabIndex = active ? 0 : -1;
            if ( active && focus ) tab.focus();
        }
        for ( const panel of panels ) panel.hidden = panel.id !== 'sm-ai-panel-' + name;
        if ( name === 'model' ) void refreshModel();
    };
    tabs.forEach( ( tab, index ) => {
        tab.addEventListener( 'click', () => selectTab( tab.dataset.panel ) );
        tab.addEventListener( 'keydown', event => {
            let target = null;
            if ( event.key === 'ArrowRight' ) target = ( index + 1 ) % tabs.length;
            if ( event.key === 'ArrowLeft' ) target = ( index + tabs.length - 1 ) % tabs.length;
            if ( event.key === 'Home' ) target = 0;
            if ( event.key === 'End' ) target = tabs.length - 1;
            if ( target === null ) return;
            event.preventDefault();
            selectTab( tabs[target].dataset.panel, true );
        } );
    } );
    selectTab( 'provider' );
    keyToggle?.addEventListener( 'click', () => {
        if ( !keyInput ) return;
        const visible = keyInput.type === 'text';
        keyInput.type = visible ? 'password' : 'text';
        keyToggle.setAttribute( 'aria-pressed', String( !visible ) );
        keyToggle.setAttribute( 'aria-label', visible ? 'Show consumer key' : 'Hide consumer key' );
    } );
    copy?.addEventListener( 'click', async () => {
        if ( !consoleOutput ) return;
        try {
            await navigator.clipboard.writeText( consoleOutput.textContent );
            copy.textContent = 'Copied';
        } catch {
            copy.textContent = 'Copy unavailable';
        }
    } );
    const runTest = async ( explicit = false ) => {
        if ( testing ) return;
        testing = true;
        if ( test ) test.disabled = true;
        if ( testLabel ) testLabel.textContent = 'Checking backend…';
        setConsoleState( 'Checking', 'busy' );
        try {
            const data = await get( SyndaMorphAI.testUrl );
            currentStatus = data;
            if ( configured ) configured.textContent = 'Connected';
            if ( lastTest ) lastTest.textContent = 'PASS';
            setConsoleState( data.renderer?.ok ? 'Ready' : 'AI only', data.renderer?.ok ? 'success' : 'idle' );
            if ( explicit ) report( {
                ok: true, transport: 'HTTPS', authentication: 'consumer_key',
                backend: data.backend, provider: data.provider,
                selectedModel: data.selectedModel,
                perJobBudgetUsd: data.maxJobBudgetUsd,
                providerCredential: 'backend_managed', paidInferenceExecuted: false,
                renderer: data.renderer || { ok: false, code: 'renderer_check_missing' },
            } );
            return data;
        } catch ( error ) {
            currentStatus = null;
            if ( configured ) configured.textContent = 'Disconnected';
            if ( lastTest && explicit ) lastTest.textContent = 'Failed';
            setConsoleState( 'Unavailable', 'error' );
            if ( explicit ) report( { ok: false, error: error.message,
                note: 'No paid inference attempted; check saved consumer credentials and backend availability.' } );
            return null;
        } finally {
            testing = false;
            if ( test ) test.disabled = false;
            if ( testLabel ) testLabel.textContent = 'Run connection test';
        }
    };
    test?.addEventListener( 'click', () => { void runTest( true ); } );

    const refreshModel = async () => {
        if ( modelStatus ) modelStatus.textContent = 'Loading backend-selected model…';
        if ( modelSelect ) { modelSelect.disabled = true; modelSelect.replaceChildren( new Option( 'Loading…', '' ) ); }
        try {
            const data = await ( currentStatus ? Promise.resolve( currentStatus ) : get( SyndaMorphAI.statusUrl ) );
            currentStatus = data;
            if ( providerSelect ) {
                // The backend currently exposes one active provider. Keep the UI schema
                // ready for a future providers[] capability without inventing support.
                const providers = Array.isArray( data.providers ) && data.providers.length
                    ? data.providers : [ { id: data.provider, label: data.provider === 'anthropic' ? 'Anthropic (Claude)' : data.provider } ];
                providerSelect.replaceChildren();
                for ( const entry of providers ) {
                    if ( typeof entry.id !== 'string' || !entry.id ) continue;
                    providerSelect.add( new Option( entry.label || entry.id, entry.id ) );
                }
                providerSelect.value = data.provider;
                providerSelect.disabled = true;
            }
            if ( providerStatus ) providerStatus.textContent =
                'Selected by the shared backend. Future multi-provider selection requires backend support.';
            if ( modelBudget ) modelBudget.value = '$' + Number( data.maxJobBudgetUsd ).toFixed( 2 );
            const price = data.pricing || {};
            if ( modelRate ) modelRate.textContent = 'Selected model rates: $' + price.input +
                ' input / $' + price.output + ' output per 1M tokens (backend reference).';
            const estimated = ( Number( price.input ) * 6000 + Number( price.output ) * 4000 ) / 1000000;
            if ( modelCost ) modelCost.textContent = Number.isFinite( estimated ) ? '$' + estimated.toFixed( 6 ) : 'Unavailable';
            const catalog = await get( SyndaMorphAI.modelsUrl );
            const models = Array.isArray( catalog.models ) ? catalog.models : [];
            if ( modelSelect ) {
                modelSelect.replaceChildren();
                const available = models.some( m => m.id === data.selectedModel );
                for ( const m of models ) modelSelect.add( new Option( m.name || m.id, m.id ) );
                if ( !available ) modelSelect.add( new Option( data.selectedModel + ' (selected on backend)', data.selectedModel ) );
                modelSelect.value = data.selectedModel;
                modelSelect.disabled = true; // Backend-owned selection.
            }
            if ( modelStatus ) modelStatus.textContent = 'Model selection is read-only. Change the active model on Plesk.';
        } catch ( error ) {
            if ( providerSelect ) providerSelect.replaceChildren( new Option( 'Unavailable', '' ) );
            if ( providerStatus ) providerStatus.textContent = error.message;
            if ( modelSelect ) modelSelect.replaceChildren( new Option( 'Unavailable', '' ) );
            if ( modelStatus ) modelStatus.textContent = error.message;
        }
        await refreshUsage();
    };
    const refreshUsage = async () => {
        if ( usageNote ) usageNote.textContent = 'Reading consumer usage ledger…';
        try {
            const data = await get( SyndaMorphAI.providerBudgetUrl );
            if ( events ) events.textContent = String( data.events );
            if ( spent ) spent.textContent = '$' + Number( data.estimatedCostUsd ).toFixed( 6 );
            if ( usageNote ) usageNote.textContent = 'Backend-estimated cost; not the provider invoice or remaining organization credit.';
        } catch ( error ) {
            if ( usageNote ) usageNote.textContent = error.message;
        }
    };
    byId( 'syndamorph-model-refresh' )?.addEventListener( 'click', () => { void refreshModel(); } );
    byId( 'syndamorph-provider-budget-refresh' )?.addEventListener( 'click', () => { void refreshUsage(); } );
    void runTest( false );
} )();
