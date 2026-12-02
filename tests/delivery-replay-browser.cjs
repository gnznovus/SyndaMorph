'use strict';

const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { chromium } = require(process.env.SM_DELIVERY_PLAYWRIGHT || '../backend/node_modules/playwright');

const origin = process.env.SM_DELIVERY_ORIGIN || 'http://127.0.0.1:8085';
assert.equal(new URL(origin).hostname, '127.0.0.1', 'Use a disposable local WordPress site.');
const container = process.env.SM_DELIVERY_CONTAINER || 'syndamorph-wordpress-1';
const fixture = JSON.parse(readFileSync(join(__dirname, 'fixtures/gen-000051-delivery.json'), 'utf8'));
const php = readFileSync(join(__dirname, 'delivery-replay-wordpress.php'));
function phase(action, id = 0) {
    const result = spawnSync('docker', ['exec', '-i', '-e', 'SM_DELIVERY_ACTION='+action,
        '-e', 'SM_DELIVERY_JOB='+id, container, 'php'], { input: php, encoding: 'utf8', timeout: 120000 });
    assert.equal(result.status, 0, result.stderr || String(result.error));
    return result.stdout.trim();
}
async function main() {
    const stage = phase('stage').split(/\r?\n/).find(line=>line.startsWith('DELIVERY_TEST '));
    assert.ok(stage, 'No actual WordPress delivery fixture was archived.');
    const checkpoint = JSON.parse(stage.slice('DELIVERY_TEST '.length));
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage();
        await page.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
        await page.goto(origin + '/wp-login.php');
        await page.locator('#user_login').fill('ciadmin');
        await page.locator('#user_pass').fill(process.env.SM_DELIVERY_PASSWORD || 'ci-only-test-password');
        await page.locator('#wp-submit').click();
        await page.waitForURL(/\/wp-admin\//);
        await page.goto(origin + '/wp-admin/admin.php?page=syndamorph&tab=production');
        await page.waitForFunction(()=>window.SyndaMorphAIExport?.deliveryReceipt);
        const receipt = await page.evaluate(({ artifact, evidenceSha256 })=>
            window.SyndaMorphAIExport.deliveryReceipt(artifact.content,artifact.contentSha256,evidenceSha256),
        {artifact:fixture.artifact,evidenceSha256:checkpoint.evidenceSha256});
        assert.equal(receipt.valid,true);
        assert.equal(receipt.blockCount,6);
        const submit = (data,id=checkpoint.id,action='validate-native') => page.evaluate(async ({ id, data, action }) => {
            const cfg = window.SyndaMorphTeam;
            const response = await fetch(cfg.historyUrl+'/'+id+'/'+action,{
                method:'POST',credentials:'same-origin',
                headers:{'Content-Type':'application/json','X-WP-Nonce':cfg.nonce},
                body:JSON.stringify(data),
            });
            const json = await response.json();
            return {http:response.status,code:json.code,status:json.status,
                editor:json.result?.stageStatus?.wordpressEditor,
                sha:json.result?.artifact?.contentSha256,
                unresolved:json.result?.requirementLedger?.unresolved};
        },{id,data,action});
        const stale = await submit({...receipt,deliveryEvidenceSha256:'0'.repeat(64)});
        assert.deepEqual([stale.http,stale.code],[409,'sm_delivery_stale']);
        const wrongCount = await submit({...receipt,blockCount:7});
        assert.deepEqual([wrongCount.http,wrongCount.code],[422,'sm_native_validation']);
        const editor = await submit(receipt);
        assert.deepEqual([editor.http,editor.code],[409,'sm_delivery_settings']);
        phase('model_fixture',checkpoint.id);
        const completed = await submit(receipt);
        assert.deepEqual(completed,{http:200,code:undefined,status:'completed',editor:'passed',
            sha:fixture.artifact.contentSha256,unresolved:[]});
        assert.deepEqual(await submit(receipt),completed);
        assert.deepEqual(await submit({...receipt,valid:false,failureKind:'serialization'}),completed);
        const unbound = await submit({...receipt,deliveryEvidenceSha256:undefined});
        assert.deepEqual([unbound.http,unbound.code],[409,'sm_delivery_stale']);
        const blocked = await submit({...receipt,deliveryEvidenceSha256:checkpoint.blockedEvidence},checkpoint.blockedId);
        assert.equal(blocked.http,200);
        assert.equal(blocked.status,'verification_pending');
        assert.ok(blocked.unresolved.includes('unsupported-delivery-criterion'));
        assert.deepEqual(await submit({...receipt,deliveryEvidenceSha256:checkpoint.blockedEvidence},checkpoint.blockedId),blocked);
        assert.equal((await submit({action:'stop'},checkpoint.cancelledId,'control')).http,200);
        const stopped=await submit(receipt,checkpoint.cancelledId);
        assert.equal(stopped.status,'stopped');
        assert.deepEqual(await submit(receipt,checkpoint.cancelledId),stopped);
        console.log(phase('assert',checkpoint.id));
        console.log('PASS: exact GEN-051 artifact, real Chromium focus and Gutenberg verification, fresh ratios '+
            checkpoint.freshComparison.join(', ')+', stale, duplicate and out-of-order receipts');
    } finally {
        await browser.close();
    }
}
main().catch(error=>{console.error(error);process.exitCode=1;});
