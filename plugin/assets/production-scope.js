(() => {
    'use strict';
    const $ = id => document.getElementById(id);
    const cfg = window.SyndaMorphTeam;
    const scope = $('syndamorph-team-scope');
    const panel = $('syndamorph-team-scope-progress');
    if (!scope || !panel || !cfg?.scopeUrl) return;
    const source = $('syndamorph-team-source');
    const sourceType = $('syndamorph-team-source-type');
    const format = $('syndamorph-team-output-type');
    const renderMode = $('syndamorph-team-render-mode');
    const section = $('syndamorph-team-section');
    const run = $('syndamorph-real-run');
    const message = $('syndamorph-team-validation');
    let manifest = null;
    let running = false;
    let activeRegion = null;

    function node(tag, value) {
        const element = document.createElement(tag);
        if (value !== undefined) element.textContent = value;
        return element;
    }
    async function request(url, body, params = null) {
        const target = new URL(url, window.location.href);
        for (const [name, value] of Object.entries(params || {})) target.searchParams.set(name, value);
        const headers = {'X-WP-Nonce': cfg.nonce};
        if (body) headers['Content-Type'] = 'application/json';
        const response = await fetch(target, {method: body ? 'POST' : 'GET', credentials: 'same-origin', headers,
            body: body ? JSON.stringify(body) : undefined});
        const data = await response.json().catch(() => null);
        if (!response.ok || !data) throw new Error(data?.message || 'Scope response unavailable (HTTP ' + response.status + '). Refresh before retrying.');
        return data;
    }
    const url = () => cfg.scopeUrl + '/' + manifest.id;
    const targets = () => Object.values(manifest.regions).filter(row => manifest.mode === 'page' || row.id === (manifest.selected || section.value));
    const budget = () => Number(manifest?.budgetUsd ?? cfg.scopeBudgetUsd);
    const canSpend = () => manifest.meteringComplete && manifest.spentUsd < budget() * 0.8;
    const budgetField = node('input');
    budgetField.type = 'number'; budgetField.min = '0.01'; budgetField.step = '0.01';
    budgetField.id = 'syndamorph-scope-budget'; budgetField.className = 'sm-control';
    const layoutOptions = node('details');
    const layoutWidths = [768,375].map(width => {
        const checkbox = node('input');
        checkbox.type = 'checkbox';
        checkbox.value = String(width);
        const label = node('label');
        label.append(checkbox, document.createTextNode(' ' + width + ' px'));
        return {checkbox,label};
    });
    const layoutReason = node('textarea');
    layoutReason.id = 'syndamorph-scope-layout-reason';
    layoutReason.maxLength = 240;
    layoutReason.rows = 2;
    layoutReason.className = 'sm-control';
    const layoutReasonLabel = node('label', 'Reason for changing the source layout');
    layoutReasonLabel.htmlFor = layoutReason.id;
    layoutOptions.append(node('summary','Allow a responsive source layout change'),
        node('p','Select the widths where layout may change. Source copy, links, assets, behavior and desktop fidelity still require verification.'),
        ...layoutWidths.map(({label}) => label), layoutReasonLabel, layoutReason);
    function clearLayoutOptions() {
        for (const {checkbox} of layoutWidths) checkbox.checked = false;
        layoutReason.value = '';
        layoutOptions.open = false;
    }
    function button(label, callback) {
        const control = node('button', label);
        control.type = 'button';
        control.className = 'sm-team-secondary';
        control.disabled = running;
        control.addEventListener('click', () => execute(callback));
        return control;
    }
    function link(label, href) {
        const anchor = node('a', label);
        anchor.href = href;
        return anchor;
    }
    function render() {
        panel.replaceChildren();
        panel.hidden = !manifest;
        if (!manifest) return;
        const saved = targets().filter(row => row.patternId).length;
        const label = manifest.mode === 'page' ? 'Full Page' : 'Section';
        panel.append(node('h3', label + ' · ' + manifest.jobId),
            node('p', (manifest.status === 'completed' ? 'Completed' : 'Acceptance pending') + ' · ' + saved + '/' + targets().length + ' patterns · $' + Number(manifest.spentUsd).toFixed(6) + ' estimated'));
        if (manifest.budgetUsd) panel.append(node('p', 'Scope budget $' + budget().toFixed(2) + ' · ' + (manifest.outputTokens || 0).toLocaleString() + ' output tokens used'));
        if (!manifest.budgetUsd) {
            for (const {checkbox} of layoutWidths) checkbox.disabled = running;
            layoutReason.disabled = running;
            panel.append(layoutOptions);
        } else if (manifest.layoutAuthorization) {
            panel.append(node('p','Source layout change authorized at ' + manifest.layoutAuthorization.widths.join(', ') +
                ' px. ' + manifest.layoutAuthorization.reason));
        }
        if (manifest.mode === 'page' || manifest.budgetUsd) {
            const budgetLabel = node('label', manifest.budgetUsd ? 'New total budget (USD)' : 'Full Page total budget (USD)');
            budgetLabel.htmlFor = budgetField.id;
            budgetField.disabled = running;
            if (!budgetField.value) budgetField.value = budget().toFixed(2);
            panel.append(budgetLabel,budgetField);
            if (manifest.budgetUsd) panel.append(button('Raise scope budget', async () => {
                manifest = await request(url(), {action:'increase_budget',limitUsd:Number(budgetField.value)});
            }));
        }
        if (!manifest.meteringComplete) panel.append(node('p', 'Metering is incomplete. New paid attempts are paused.'));
        const list = node('ol');
        for (const row of targets()) {
            const entry = node('li');
            const checkpoint = row.recoveryStage;
            const states = {pattern_saved:'Pattern saved',needs_review:'Review needed',verification_pending:'Editor and delivery verification pending',uncompleted:'QA pending',completed:'Pattern save pending'};
            entry.append(node('strong', row.label), node('span', ' · ' + (row.id === activeRegion ? 'Running' :
                row.designDecisionRequired ? 'Design decision pending' : row.reviewPending ? 'Team review pending' : states[row.status] || row.status)));
            for (const attempt of row.attempts) entry.append(node('span', ' · ' + attempt.jobId));
            if (row.patternEditor) entry.append(node('span',' · '),link('Edit pattern',row.patternEditor));
            if (row.blockers.length || row.issue) {
                const details = node('details');
                details.append(node('summary','Limitations and QA'));
                for (const issue of [...row.blockers, row.issue].filter(Boolean)) details.append(node('p',issue));
                entry.append(details);
            }
            if (row.sourceCopyPlacement) {
                const target = manifest.regions[row.sourceCopyPlacement.destinationRegion];
                const widths = row.sourceCopyPlacement.views.filter(view => view.placement === 'destination')
                    .map(view => view.width).join(', ');
                if (target && widths) entry.append(node('p', 'Recorded title placement in ' + target.label + ' at ' + widths + ' px.'));
                const crop = row.sourceCopyPlacement.ownedCrop;
                if (crop?.status === 'verified') {
                    entry.append(node('p', 'Verified desktop source crop. The original page capture retains the ' + crop.overlap + ' px overlap.'));
                } else if (target && row.status === 'blocked') {
                    if (crop?.status === 'pending') entry.append(node('p', 'Desktop source crop pending.'));
                    entry.append(button('Recheck recorded source placement', async () => {
                        manifest = await request(url(), {action:'verify_copy_placement',region:row.id,destinationRegion:target.id});
                    }));
                }
            } else if (manifest.mode === 'page' && manifest.referenceArchive?.runtimeSha256 && row.status === 'blocked' &&
                row.kind === 'content' && Object.keys(row.variants).join(',') === '1440' && row.blockers.length === 2 &&
                row.blockers.every(issue => issue.startsWith('No proven source variant'))) {
                const id = 'sm-placement-' + row.id;
                const label = node('label', 'Responsive title destination');
                label.htmlFor = id;
                const select = node('select');
                select.id = id;
                const empty = node('option', 'Choose a region');
                empty.value = '';
                select.append(empty);
                for (const target of Object.values(manifest.regions)) {
                    if (target.kind !== 'content' || ![1440,768,375].every(width => target.variants[width])) continue;
                    const option = node('option', target.label);
                    option.value = target.id;
                    select.append(option);
                }
                const verify = button('Verify title placement', async () => {
                    manifest = await request(url(), {action:'verify_copy_placement',region:row.id,destinationRegion:select.value});
                });
                verify.disabled = true;
                select.addEventListener('change', () => { verify.disabled = !select.value || running; });
                entry.append(label,select,verify);
            }
            if (!row.patternId && !row.reviewPending && ['needs_review','verification_pending','completed'].includes(row.status)) entry.append(button('Validate and save pattern', () => finishRegion(row.id)));
            if (row.status === 'blocked' && row.imageReplayAvailable) {
                if (row.imageEvidence) entry.append(button('Verify native image strip', async () => {
                    manifest = await request(url(), {action:'stage_image_strip',region:row.id});
                    await finishRegion(row.id);
                }));
                else entry.append(button('Verify and import archived image', async () => {
                    manifest = await request(url(), {action:'verify_image',region:row.id});
                }));
            }
            if (row.linkedImageReplayAvailable && (row.status === 'blocked' ||
                (row.status === 'uncompleted' && row.patternId && row.linkedImageEvidence))) {
                if (row.linkedImageEvidence) entry.append(button('Verify native editorial section', async () => {
                    manifest = await request(url(), {action:'stage_linked_editorial',region:row.id});
                    if (!row.patternId) await finishRegion(row.id);
                }));
                else entry.append(button('Verify archived image and link', async () => {
                    manifest = await request(url(), {action:'verify_image',region:row.id});
                }));
            }
            if (row.revealReplayAvailable && (row.status === 'blocked' || (row.status === 'uncompleted' && row.patternId))) {
                entry.append(button('Verify native reveal cards', async () => {
                    manifest = await request(url(), {action:'stage_reveal_layout',region:row.id});
                    if (!row.patternId) await finishRegion(row.id);
                }));
            }
            if (row.roomsReplayAvailable && manifest.selected === row.id && /^REF-\d{6,}$/.test(manifest.jobId)) {
                entry.append(button('Download private Rooms diagnostic', async () => {
                    const packet = await request(url(), null, {private_rooms_diagnostic:'1',job:manifest.jobId});
                    if (packet.type !== 'sm-private-rooms-diagnostic-v1' || packet.jobId !== manifest.jobId)
                        throw new Error('This diagnostic does not match the selected REF.');
                    const blob = new Blob([JSON.stringify(packet)], {type:'application/json'});
                    const blobUrl = URL.createObjectURL(blob);
                    const anchor = document.createElement('a');
                    anchor.href = blobUrl;
                    anchor.download = manifest.jobId + '-rooms-diagnostic.json';
                    document.body.append(anchor);
                    anchor.click();
                    anchor.remove();
                    window.setTimeout(() => URL.revokeObjectURL(blobUrl), 1000);
                }));
            }
            if (row.roomsQa?.passed && manifest.selected === row.id && canSpend()) {
                const review = node('details');
                review.append(node('summary','Agent review of verified Rooms'),
                    node('p','One advisory Validator call via the capped shared backend, up to $0.05. This does not mark the REF Completed.'),
                    button('Confirm paid Rooms review', async () => {
                        const result = await request(url(), {action:'review_rooms_artifact',region:row.id,confirmed:true});
                        if (result.status !== 'advisory_only') throw new Error('The Rooms review receipt was not recorded.');
                        message.textContent = 'Advisory review: ' + result.review.decision.replaceAll('_',' ') + '. ' + result.review.summary;
                        manifest = await request(url());
                    }));
                entry.append(review);
            }
            if (row.roomsReplayAvailable && (row.status === 'blocked' || (row.status === 'uncompleted' && row.patternId))) {
                entry.append(button('Verify native room showcase', async () => {
                    manifest = await request(url(), {action:'stage_rooms',region:row.id});
                    if (!row.patternId) await finishRegion(row.id);
                }));
            }
            if ((row.compactGuaranteeReplayAvailable || row.compactBookingReplayAvailable) && ['blocked','uncompleted'].includes(row.status)) {
                const kind = row.compactBookingReplayAvailable ? 'booking' : 'guarantee';
                entry.append(button('Verify archived compact ' + kind, async () => {
                    manifest = await request(url(), {action:'stage_compact_' + kind,region:row.id});
                    if (!row.patternId) await finishRegion(row.id);
                }));
            }
            if (row.recordedHeaderReplayAvailable && ['blocked','uncompleted'].includes(row.status)) {
                entry.append(button('Verify archived site header', async () => {
                    manifest = await request(url(), {action:'stage_recorded_header',region:row.id});
                    if (!row.patternId) await finishRegion(row.id);
                }));
            }
            if (row.desktopOfferReplayAvailable && ['blocked','uncompleted'].includes(row.status)) {
                entry.append(button('Verify archived desktop offer', async () => {
                    manifest = await request(url(), {action:'stage_desktop_offer',region:row.id});
                    if (!row.patternId) await finishRegion(row.id);
                }));
            }
            if (row.footerReplayAvailable && ['blocked','uncompleted'].includes(row.status)) {
                entry.append(button('Verify archived footer',async()=>{
                    manifest=await request(url(),{action:'stage_recorded_footer',region:row.id});
                    if(!row.patternId)await finishRegion(row.id);
                }));
            }
            if (row.newsletterReplayAvailable && ['blocked','uncompleted'].includes(row.status)) {
                entry.append(button('Verify archived newsletter',async()=>{
                    manifest=await request(url(),{action:'stage_recorded_newsletter',region:row.id});
                    if(!row.patternId)await finishRegion(row.id);
                }));
            }
            if (manifest.mode==='page' && row.settledPair?.regions?.adjacent) {
                const partner=row.settledPair.regions.adjacent.region;
                if (manifest.regions[partner]?.sourceCopyPlacement && ['blocked','uncompleted'].includes(row.status)) {
                    const input=node('input');
                    input.type='number'; input.min='1'; input.step='1';
                    const label=node('label','Retained WordPress draft ID ');
                    label.append(input);
                    entry.append(label,button('Verify and save the retained hero and intro',async()=>{
                        const draftId=Number(input.value);
                        if (!Number.isSafeInteger(draftId)||draftId<1) throw new Error('Enter the ID of the retained draft.');
                        manifest=await request(url(),{action:'stage_first_fold',region:row.id,draftId});
                        for (const id of [row.id,partner]) {
                            if (!manifest.regions[id].patternId) await finishRegion(id);
                        }
                    }));
                }
            }
            if (row.checkpointAvailable) entry.append(button('Recheck browser', () => recheck(row)));
            if (checkpoint && manifest.costBounded &&
                Number(manifest.spentUsd) + Number(manifest.unmeteredReserveUsd) < budget() * 0.8) {
                const label = checkpoint === 'planning' ? 'Resume from saved work order' :
                    checkpoint === 'staged_planning' ? 'Retry saved interaction classification' :
                    checkpoint === 'staged_format' ? 'Resume formatted work order' :
                    checkpoint === 'staged_disclosure_qa' ? 'Resume disclosure implementation QA' :
                    checkpoint === 'designer_css' ? 'Continue retained Designer CSS' :
                    checkpoint === 'design_evidence' ? 'Review bounded browser evidence' :
                    checkpoint === 'developer' ? 'Resume Developer' :
                    checkpoint === 'native_review' ? 'Review recovered implementation' : 'Resume design review';
                entry.append(button(label, async () => {
                    if (window.confirm('Resume the saved job within its original budget?'))
                        await runRegion(row.id, 'resume_checkpoint');
                }));
            }
            if (manifest.mode === 'section' && row.status === 'failed' && !row.checkpointAvailable && !checkpoint &&
                !row.designDecisionRequired && !manifest.layoutAuthorization) entry.append(button('Recapture section evidence', async () => {
                manifest = await request(url(), {action:'recapture'});
            }));
            if (canSpend() && ['failed','uncompleted'].includes(row.status) && !row.checkpointAvailable && !checkpoint && !row.designDecisionRequired) {
                entry.append(button('Retry section', async () => {
                    if (window.confirm('Start one new paid attempt for this section within the remaining scope budget?')) await runRegion(row.id, 'retry');
                }));
            }
            list.append(entry);
        }
        panel.append(list);
        if (manifest.page?.editor) {
            const {qa,allRegions,editorVerified} = manifest.page;
            const states = [allRegions ? 'All regions placed' : 'Partial draft',
                editorVerified ? 'Gutenberg verified' : 'Gutenberg verification pending'];
            if (qa?.fullExtent && qa?.firstFold) {
                states.push(qa.fullExtent.passed && qa.firstFold.passed ? 'Page visual QA passed' : 'Page visual QA pending');
                const responsive = qa.continuousResponsive?.status;
                states.push(responsive === 'passed' ? 'Responsive QA passed' :
                    responsive === 'failed' ? 'Responsive QA failed' : 'Responsive QA pending');
                if (qa.browserIssues?.length) states.push('Browser checks found issues');
            } else {
                states.push(qa?.reason || 'Page visual QA pending');
            }
            panel.append(link('Open WordPress draft', manifest.page.editor),node('span',' · '),
                link('Preview draft',manifest.page.preview),node('p',states.join(' · ')));
        }
        panel.append(button('Refresh checkpoint', async () => { manifest = await request(url()); }));
        if (manifest.mode === 'page' && saved > 0) panel.append(button('Assemble and verify draft', finishPage));
        if (manifest.budgetUsd && canSpend() && targets().some(row => row.status === 'ready'))
            panel.append(button('Resume remaining sections', async () => {
                if (window.confirm('Run the remaining ready sections within this scope’s recorded budget?')) await runRemaining();
            }));
    }
    async function execute(operation) {
        if (running) return;
        running = true;
        run.disabled = true;
        render();
        try { await operation(); }
        catch (error) { message.textContent = error.message; }
        finally { running = false; run.disabled = false; activeRegion = null; render(); }
    }
    async function finishRegion(id) {
        const candidate = await request(url(), null, {region: id});
        if (candidate.deliveryEvidenceSha256) {
            const validationUrl=cfg.historyUrl+'/'+candidate.id+'/validate-native';
            const receipt=window.SyndaMorphAIExport.deliveryReceipt(candidate.content,candidate.checksum,candidate.deliveryEvidenceSha256);
            const verified=await request(validationUrl,receipt);
            if(verified.status!=='completed') {
                manifest=await request(url());
                throw new Error('The retained section still has open delivery requirements.');
            }
            manifest=await request(url(),{action:'save_pattern',region:id});
            return;
        }
        if (!candidate.eligible) throw new Error('This section is still pending source or production QA.');
        if (candidate.boundEditorReceipt?.passed) {
            manifest=await request(url(),{action:'save_pattern',region:id});
            return;
        }
        if (candidate.assetKind || candidate.verifiedLayout) {
            const count = window.SyndaMorphAIExport.validateNative(candidate.content, 200,
                ['recordedHeader','desktopOffer','firstFold','recordedNewsletter'].includes(candidate.verifiedLayout));
            manifest = await request(url(), {action:'save_pattern',region:id,checksum:candidate.checksum,blockCount:count,valid:true});
            return;
        }
        const validationUrl = cfg.historyUrl + '/' + candidate.id + '/validate-native';
        let count;
        try { count = window.SyndaMorphAIExport.validateNative(candidate.content); }
        catch (error) {
            await request(validationUrl, {valid: false, contentSha256: candidate.checksum, failureKind:'serialization'});
            throw error;
        }
        await request(validationUrl, {valid:true, contentSha256:candidate.checksum, blockCount: count});
        manifest = await request(url(), {action:'save_pattern',region:id});
    }
    async function recheck(row) {
        const result = await request(cfg.historyUrl + '/' + row.attempts.at(-1).id + '/reinspect-reference', {});
        manifest = await request(url());
        message.textContent = result.responsive
            ? 'Responsive QA ' + result.responsive.status + '. The saved artifact was used.'
            : result.message || 'Browser inspection completed. Full visual approval remains pending.';
    }
    async function runRegion(id, action = 'run') {
        activeRegion = id;
        render();
        manifest = await request(url(), {action,region:id,confirmed:true});
        activeRegion = null;
        if (['needs_review','verification_pending'].includes(manifest.regions[id].status) && !manifest.regions[id].reviewPending) {
            try { await finishRegion(id); }
            catch (error) { message.textContent = manifest.regions[id].label + ': ' + error.message; }
        }
        render();
    }
    async function finishPage() {
        manifest = await request(url(), {action:'assemble'});
        render();
        const draft = await request(url(), null, {draft:'1'});
        const count = window.SyndaMorphAIExport.validateNative(draft.content,7200,true);
        manifest = await request(url(), {action:'verify_page',checksum:draft.checksum,blockCount:count,valid:true});
    }
    async function runRemaining() {
        for (const row of targets()) {
            if (!canSpend()) break;
            if (row.status === 'ready') await runRegion(row.id);
        }
        if (manifest.mode === 'page' && targets().some(row => row.patternId)) await finishPage();
    }
    function sync() {
        const fullPage = sourceType.value === 'url' && scope.value === 'page';
        if (fullPage && format.value !== 'gutenberg') {
            format.value = 'gutenberg';
            format.dispatchEvent(new Event('change'));
        }
        format.disabled = fullPage;
        renderMode.disabled = fullPage;
        renderMode.closest('.sm-team-capture-options').hidden = fullPage;
    }
    scope.addEventListener('change',sync);
    sourceType.addEventListener('change',sync);
    section.addEventListener('change',render);
    $('syndamorph-team-reset').addEventListener('click',() => { if (!running) { manifest = null; render(); } });
    window.SyndaMorphScope = {
        usesSource: () => sourceType.value === 'url' && (scope.value === 'page' ||
            (format.value === 'gutenberg' && !!source.value.trim() && !$('sm-ai-source')?.open)),
        async discover(raw) {
            if (scope.value !== 'page' && renderMode.value === 'static') throw new Error('Native AI source inspection requires browser capture.');
            return request(cfg.scopeUrl, {url:raw,scope:scope.value});
        },
        set(result) { manifest = result; budgetField.value = ''; clearLayoutOptions(); render(); },
        clear() { if (!running) { manifest = null; render(); } },
        preview: id => request(url(), null, {preview:'1',selected:id}),
        async open(id) {
            await execute(async () => {
                const saved = await request(cfg.scopeUrl + '/' + id);
                sourceType.value = 'url';
                sourceType.dispatchEvent(new Event('change'));
                scope.value = saved.mode;
                scope.dispatchEvent(new Event('change'));
                source.value = saved.sourceUrl;
                format.value = 'gutenberg';
                format.dispatchEvent(new Event('change'));
                section.replaceChildren(...Object.values(saved.regions).map(row => new Option(row.label,row.id)));
                if (saved.selected) section.value = saved.selected;
                section.hidden = saved.mode === 'page';
                section.labels[0].hidden = section.hidden;
                $('syndamorph-team-source-inspection').hidden = false;
                $('syndamorph-team-convert').disabled = saved.mode === 'page';
                $('syndamorph-team-source-summary').textContent = 'Pinned source from ' + saved.jobId;
                manifest = saved;
                budgetField.value = '';
                clearLayoutOptions();
                $('sm-team-tab-setup').click();
                message.textContent = 'Loaded the saved scope checkpoint.';
            });
        },
        start: brief => execute(async () => {
            if (!manifest || (manifest.sourceUrl !== source.value.trim() && manifest.requestedUrl !== source.value.trim()) || manifest.mode !== scope.value)
                throw new Error('Inspect the current page URL before starting production.');
            if (manifest.budgetUsd) throw new Error('Use the saved scope controls to resume or retry. Inspect the source again to start a new conversion.');
            const selected = manifest.mode === 'section' ? section.value : null;
            if (manifest.mode === 'section' && !manifest.regions[selected]) throw new Error('Select a captured section.');
            const ready = targets().filter(row => row.status === 'ready').length;
            const limitUsd = manifest.mode === 'page' ? Number(budgetField.value) : budget();
            if (!Number.isFinite(limitUsd) || limitUsd <= 0) throw new Error('Enter a positive total budget.');
            const widths = layoutWidths.filter(({checkbox}) => checkbox.checked).map(({checkbox}) => Number(checkbox.value));
            const reason = layoutReason.value.trim();
            if (widths.length && reason.length < 12) throw new Error('Describe the layout change in at least 12 characters.');
            if (ready && !window.confirm('Run ' + ready + ' section job(s) within a total $' + limitUsd.toFixed(2) + ' estimated AI budget?')) return;
            const sourceLayoutChange = widths.length ? {authorized:true,widths,reason} : undefined;
            manifest = await request(url(), {action:'configure',brief,region:selected,limitUsd,sourceLayoutChange});
            render();
            await runRemaining();
        }),
    };
    sync();
})();
