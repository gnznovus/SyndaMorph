'use strict';

const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { chromium } = require(process.env.SM_DELIVERY_PLAYWRIGHT || '../backend/node_modules/playwright');

const origin = process.env.SM_DELIVERY_ORIGIN || 'http://127.0.0.1:8085';
assert.equal(new URL(origin).hostname, '127.0.0.1', 'Use a disposable local WordPress site.');
const container = process.env.SM_DELIVERY_CONTAINER || 'syndamorph-wordpress-1';
const runner = readFileSync(join(__dirname, 'native-binding-wordpress.php'));

function phase(action, id = 0) {
    const result = spawnSync('docker', ['exec', '-i', '-e', 'SM_NATIVE_BINDING_ACTION=' + action,
        '-e', 'SM_NATIVE_BINDING_JOB=' + id, container, 'php'], { input: runner, encoding: 'utf8', timeout: 120000 });
    assert.equal(result.status, 0, result.stdout + result.stderr || String(result.error));
    return result.stdout.trim();
}

async function main() {
    const staged = phase('stage').split(/\r?\n/).find(line => line.startsWith('NATIVE_BINDING_TEST '));
    assert.ok(staged, 'No GEN-055 replay checkpoint was created.');
    const checkpoint = JSON.parse(staged.slice('NATIVE_BINDING_TEST '.length));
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
        await page.waitForFunction(() => window.SyndaMorphAIExport?.deliveryReceipt);
        const receipt = await page.evaluate(({ content, sha, evidenceSha256 }) =>
            window.SyndaMorphAIExport.deliveryReceipt(content, sha, evidenceSha256), checkpoint);
        assert.equal(receipt.valid, true, JSON.stringify(receipt));
        assert.equal(receipt.blockCount, 7);
        const submit = data => page.evaluate(async ({ id, data }) => {
            const cfg = window.SyndaMorphTeam;
            const response = await fetch(cfg.historyUrl + '/' + id + '/validate-native', {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
                body: JSON.stringify(data),
            });
            const body = await response.json();
            return { http: response.status, code: body.code, status: body.status,
                sha: body.result?.artifact?.contentSha256, unresolved: body.result?.requirementLedger?.unresolved };
        }, { id: checkpoint.id, data });
        const pending = await submit(receipt);
        assert.deepEqual([pending.http, pending.code], [409, 'sm_delivery_settings']);
        phase('owner', checkpoint.id);
        const complete = await submit(receipt);
        assert.deepEqual(complete, { http: 200, code: undefined, status: 'completed', sha: checkpoint.sha, unresolved: [] });
        console.log('PASS: GEN-055 target binding, coupled typography, eight widths, 7/7 Gutenberg blocks, and controlled owner recovery.');
        console.log(JSON.stringify({ content: checkpoint.sha, preview: checkpoint.previewSha256,
            pixelsBefore: checkpoint.before, pixelsAfter: checkpoint.after }));
    } finally {
        await browser.close();
    }
}
main().catch(error => { console.error(error); process.exitCode = 1; });
