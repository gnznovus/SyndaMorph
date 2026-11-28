const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require('../backend/node_modules/playwright');
const { portableFixture, hash } = require('./fixtures/gateway-portable-zip.cjs');

const origin = process.env.SM_SCOPE_ORIGIN || 'http://127.0.0.1:8085';
const target = origin + '/wp-admin/tools.php?page=syndamorph-transport';
const field = 'syndamorph_check_transport';

async function login(page, user, password) {
    await page.goto(origin + '/wp-login.php');
    await page.locator('#user_login').fill(user);
    await page.locator('#user_pass').fill(password);
    await Promise.all([page.waitForURL(/\/wp-admin\//), page.locator('#wp-submit').click()]);
}

function gatewayResponse(page, operation) {
    return page.waitForResponse(response => {
        const request = response.request();
        if (request.method() !== 'POST' || !new URL(request.url()).pathname.endsWith('/wp-admin/admin-ajax.php')) return false;
        if (operation === 'publish_version') return request.headers()['content-type']?.startsWith('multipart/form-data;');
        const form = new URLSearchParams(request.postData());
        return form.get('action') === 'syndamorph_gateway_admin' && form.get('operation') === operation;
    });
}

async function verifyGatewayIssuance(page, wordpressOrigin, customerOrigin) {
    await page.goto(wordpressOrigin + '/wp-admin/admin.php?page=syndamorph&tab=gateway');
    await page.getByRole('heading', { name: 'Client Access Manager' }).waitFor();
    const name = 'Transport credential test';
    await page.getByLabel('New client name').fill(name);
    const registered = gatewayResponse(page, 'create_customer');
    await page.getByRole('button', { name: 'Register client' }).click();
    const customer = await (await registered).json();
    assert.equal(customer.success, true, 'Nonempty JSON customer registration failed');
    const customerId = customer.data.id;
    await page.waitForFunction(id => document.querySelector('#syndamorph-gateway-root select')?.value === id, customerId);

    const denied = await page.request.post(wordpressOrigin + '/wp-admin/admin-ajax.php', { form: {
        action: 'syndamorph_gateway_admin', operation: 'issue_key', nonce: 'invalid',
        payload: JSON.stringify({ customerId }),
    } });
    assert.equal(denied.status(), 403, 'Issuance must require a valid WordPress nonce');

    const issued = gatewayResponse(page, 'issue_key');
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: 'Issue new client API key' }).click();
    const response = await issued;
    const result = await response.json();
    assert.equal(result.success, true, 'Empty JSON object issuance failed: ' + (result.data?.error ?? response.status()));
    assert.match(response.headers()['cache-control'] ?? '', /\bno-store\b/);
    const token = result.data.token;
    assert.ok(typeof token === 'string' && /^smup_[A-Za-z0-9_-]{43}$/.test(token), 'Issue response lacks a valid client token');
    assert.equal(result.data.customerId, customerId);
    const secret = page.locator('#syndamorph-gateway-root code');
    await secret.waitFor();
    assert.equal(await secret.count(), 1, 'Expected one one-time key display');
    assert.ok(await secret.textContent() === token, 'Displayed key differs from the issuance response');

    const identify = () => fetch(customerOrigin + '/v1/client/me', {
        headers: { Authorization: 'Bearer ' + token },
        redirect: 'error',
    });
    const identity = await identify();
    assert.equal(identity.status, 200, 'New credential failed on the customer API');
    assert.deepEqual(await identity.json(), { id: customerId, name });
    await page.getByRole('button', { name: 'Dismiss', exact: true }).click();
    assert.equal(await secret.count(), 0);
    const reloaded = gatewayResponse(page, 'overview');
    await page.reload();
    const overview = await (await reloaded).json();
    assert.ok(overview.success && !JSON.stringify(overview).includes(token), 'Overview must never return the raw key');
    assert.ok(overview.data.credentials.some(key => key.id === result.data.id && key.prefix === token.slice(0, 12)));
    await page.getByRole('button', { name: 'Revoke', exact: true }).waitFor();
    assert.equal(await secret.count(), 0, 'Reload redisplayed a dismissed key');
    assert.ok(!await page.evaluate(raw => [localStorage, sessionStorage].some(store =>
        Object.values(store).some(value => value.includes(raw))), token), 'Browser storage contains the raw key');

    await verifyPublication(page, customerOrigin, token);

    const revoked = gatewayResponse(page, 'revoke_key');
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: 'Revoke', exact: true }).click();
    assert.equal((await (await revoked).json()).success, true, 'Empty JSON object revocation failed');
    assert.equal((await identify()).status, 401, 'Revoked credential still authenticates');
    console.log('PASS: Gateway AJAX credential issuance, one-time display, customer API authentication, and revocation.');
}

async function verifyPublication(page, customerOrigin, token) {
    const packageName = 'BKKGO Portable Test';
    await page.getByLabel('New package name').fill(packageName);
    const created = gatewayResponse(page, 'create_package');
    await page.getByRole('button', { name: 'Create package' }).click();
    const result = await (await created).json();
    assert.ok(result.success);
    const packageId = result.data.id;
    const card = page.locator('.sm-gateway-panel').filter({ has: page.getByRole('heading', { name: packageName, exact: true }) });
    const version = card.getByLabel('Version to publish');
    const archive = card.getByLabel('Portable ZIP');
    const bytes = process.env.SM_GATEWAY_PORTABLE_FIXTURE ? fs.readFileSync(process.env.SM_GATEWAY_PORTABLE_FIXTURE) : portableFixture();
    const upload = async data => {
        await version.fill('1.0.0');
        await archive.setInputFiles({ name: 'portable-test.zip', mimeType: 'application/zip', buffer: data });
        const published = gatewayResponse(page, 'publish_version');
        await card.getByRole('button', { name: 'Publish version' }).click();
        return (await published).json();
    };
    assert.deepEqual(await upload(Buffer.from('not a portable ZIP')), { success: false, data: { error: 'invalid_portable_zip' } });
    const saved = await upload(bytes);
    assert.ok(saved.success);
    assert.equal(saved.data.sha256, hash(bytes));
    assert.equal(saved.data.size, bytes.length);
    assert.ok(!Object.hasOwn(saved.data, 'storageKey'));
    await card.getByText(/1 published version/).waitFor();
    assert.deepEqual(await upload(bytes), { success: false, data: { error: 'version_exists' } });
    await card.getByLabel('Lease expiry (optional)').fill('2099-01-01');
    const leased = gatewayResponse(page, 'create_lease');
    await card.getByRole('button', { name: 'Assign lease' }).click();
    assert.ok((await (await leased).json()).success);
    assert.equal((await fetch(customerOrigin + '/admin/v1/overview')).status, 404);
    const headers = { Authorization: 'Bearer ' + token };
    const listing = await fetch(customerOrigin + '/v1/packages', { headers });
    assert.equal(listing.status, 200);
    assert.equal((await listing.json()).packages.find(pkg => pkg.id === packageId).versions[0].sha256, hash(bytes));
    const createGrant = () => fetch(customerOrigin + '/v1/packages/' + packageId + '/downloads', {
        method: 'POST', headers: { ...headers, 'Content-Type': 'application/json' }, body: '{"version":"1.0.0"}',
    });
    const granted = await createGrant();
    assert.equal(granted.status, 200);
    const grant = await granted.json();
    const download = await fetch(customerOrigin + '/v1/downloads/' + grant.grant);
    assert.equal(download.status, 200);
    assert.equal(hash(Buffer.from(await download.arrayBuffer())), hash(bytes));
    await page.getByRole('button', { name: 'Refresh Gateway activity' }).click();
    await page.getByText('Served a package download', { exact: true }).waitFor();
    await page.getByText('Recently active', { exact: true }).waitFor();
    const revoked = gatewayResponse(page, 'update_lease');
    page.once('dialog', dialog => dialog.accept());
    await card.getByRole('button', { name: 'Revoke lease' }).click();
    assert.ok((await (await revoked).json()).success);
    assert.equal((await createGrant()).status, 403);
    console.log('PASS: WordPress ZIP publication, receipt, immutable version, leased download, activity refresh and revocation.');
}

async function main() {
    const channel = process.env.SM_BROWSER_CHANNEL;
    const browser = await chromium.launch({ headless: true, ...(channel ? { channel } : {}) });
    try {
        const page = await browser.newPage();
        const anonymous = await page.request.get(target, { maxRedirects: 0 });
        assert.equal(anonymous.status(), 302);
        assert.match(anonymous.headers().location, /wp-login\.php/);

        const subscriber = await browser.newPage();
        await login(subscriber, 'transport_subscriber', 'subscriber-local-test-password');
        assert.equal((await subscriber.request.get(target)).status(), 403);
        assert.equal((await subscriber.request.post(target, { form: { [field]: '1' } })).status(), 403);
        await subscriber.close();

        await login(page, 'ciadmin', 'ci-only-test-password');
        for (const form of [{ [field]: '1' }, { [field]: '1', _wpnonce: 'invalid' }]) {
            const denied = await page.request.post(target, { form });
            assert.equal(denied.status(), 403, 'A missing or invalid nonce must be rejected before admin output');
        }
        const settings = await page.goto(target);
        assert.equal(settings.status(), 200);
        assert.equal(await page.locator('dl dd').count(), 0, 'A GET must not run the probes');
        const submitted = page.waitForResponse(response => response.url() === target && response.request().method() === 'POST');
        await page.getByRole('button', { name: 'Run private service checks' }).click();
        assert.equal((await submitted).status(), 200);
        await page.locator('dl dd').last().waitFor();
        const services = await page.locator('dl dt').allTextContents();
        const statuses = await page.locator('dl dd').allTextContents();
        assert.deepEqual(services, ['Capture', 'Renderer', 'Gateway']);
        assert.deepEqual(statuses, ['Verified', 'Verified', 'Verified']);
        assert.doesNotMatch(await page.content(), /Private renderer check/);
        console.log('PASS: administrator transport check verifies Capture, framed Chromium inspection and Gateway. Anonymous, subscriber and invalid-nonce requests are denied.');
        await verifyGatewayIssuance(page, origin, process.env.SM_GATEWAY_CUSTOMER_ORIGIN || 'http://127.0.0.1:8087');
    } finally {
        await browser.close();
    }
}

if (require.main === module) main().catch(error => { console.error(error); process.exitCode = 1; });
module.exports = { verifyGatewayIssuance };
