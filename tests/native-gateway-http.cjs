/* Native Gateway acceptance against real WordPress/PHP and MariaDB. No Node Gateway. */
'use strict';
const assert = require('node:assert/strict');
const origin = process.env.SM_NATIVE_ORIGIN || 'http://127.0.0.1:8085';
const loginPath = origin + '/wp-login.php';
const ajaxPath = origin + '/wp-admin/admin-ajax.php';
const tabPath = origin + '/wp-admin/admin.php?page=syndamorph&tab=gateway';
const route = (path, token) => fetch(origin + path, {
    redirect: 'error', headers: token ? { Authorization: 'Bearer ' + token } : {},
});

async function login(user, pass) {
    const cookies = new Map();
    const collect = response => {
        for (const header of response.headers.getSetCookie()) {
            const pair = header.split(';', 1)[0];
            const index = pair.indexOf('=');
            cookies.set(pair.slice(0, index), pair.slice(index + 1));
        }
    };
    const cookie = () => [...cookies].map(([key, value]) => key + '=' + value).join('; ');
    collect(await fetch(loginPath, { redirect: 'manual' }));
    const loggedIn = await fetch(loginPath, {
        method: 'POST', redirect: 'manual', headers: { Cookie: cookie() },
        body: new URLSearchParams({ log: user, pwd: pass, 'wp-submit': 'Log In', redirect_to: origin + '/wp-admin/', testcookie: '1' }),
    });
    collect(loggedIn);
    assert.ok([302, 303].includes(loggedIn.status), 'WordPress login failed');
    assert.ok([...cookies.keys()].some(key => key.startsWith('wordpress_logged_in_')), 'WordPress session missing');
    return cookie();
}
async function main() {
    const canonical = await route('/?rest_route=/syndamorph-gateway/v1/client/me');
    assert.equal(canonical.status, 401, 'Native REST registration: ' + (await canonical.text()).slice(0, 300));
    const anon = await route('/v1/client/me');
    assert.equal(anon.status, 401, 'Root contract must reach native authentication: ' + (await anon.text()).slice(0, 300));
    assert.match(anon.headers.get('cache-control') || '', /no-store/);
    assert.equal((await route('/v1/packages', 'smup_' + 'x'.repeat(43))).status, 503, 'Uninitialized registry must fail closed');

    const subscriber = await login('native_subscriber', 'subscriber-local-test-password');
    assert.equal((await fetch(tabPath, { headers: { Cookie: subscriber }, redirect: 'manual' })).status, 403);
    const cookie = await login('ciadmin', 'ci-only-test-password');
    const page = await fetch(tabPath, { headers: { Cookie: cookie }, redirect: 'error' });
    assert.equal(page.status, 200);
    const html = await page.text();
    assert.match(html, /Native Gateway/);
    assert.match(html, /Unpacker Gateway URL/);
    assert.doesNotMatch(html, /Legacy Secure Gateway is not configured/);
    const match = html.match(/window\.SyndaMorphGatewayAdmin\s*=\s*(\{[^\n]*?\});/);
    assert.ok(match, 'Native admin bootstrap missing');
    const cfg = JSON.parse(match[1]);
    assert.equal(cfg.configured, true, 'Native schema initialization failed');
    assert.equal(cfg.native, true);

    const admin = (operation, payload = {}, session = cookie, nonce = cfg.nonce) => fetch(ajaxPath, {
        method: 'POST', redirect: 'error',
        headers: session ? { Cookie: session } : {},
        body: new URLSearchParams({ action: 'syndamorph_gateway_admin', nonce, operation, payload: JSON.stringify(payload) }),
    });
    assert.equal((await admin('overview', {}, subscriber)).status, 403);
    assert.equal((await admin('overview', {}, cookie, 'invalid')).status, 403);
    assert.equal((await admin('overview', {}, '')).status, 400);
    const perform = async (operation, payload = {}, status = 200) => {
        const response = await admin(operation, payload);
        assert.equal(response.status, status, operation + ' returned unexpected status');
        const result = await response.json();
        assert.equal(result.success, status === 200, operation + ' returned unexpected envelope');
        return result.data;
    };
    assert.equal((await route('/v1/client/me', 'smup_' + 'x'.repeat(43))).status, 401);
    assert.equal((await route('/v1/packages')).status, 401);
    const client = await perform('create_customer', { name: 'Native connectivity client' });
    const other = await perform('create_customer', { name: 'Separate client' });
    assert.match(client.id, /^cus_[a-f0-9]{24}$/);
    const first = await perform('issue_key', { customerId: client.id });
    const second = await perform('issue_key', { customerId: other.id });
    assert.match(first.token, /^smup_[A-Za-z0-9_-]{43}$/);
    assert.notEqual(first.token, second.token);
    assert.equal(first.customerId, client.id);
    const overview = await perform('overview');
    assert.ok(overview.credentials.some(key => key.id === first.id && key.prefix === first.token.slice(0, 12)));
    assert.ok(!JSON.stringify(overview).includes(first.token) && !JSON.stringify(overview).includes(second.token));
    assert.ok(overview.credentials.every(key => !Object.hasOwn(key, 'digest') && !Object.hasOwn(key, 'hash')));
    const identity = await route('/v1/client/me', first.token);
    assert.equal(identity.status, 200);
    assert.match(identity.headers.get('cache-control') || '', /no-store/);
    assert.deepEqual(await identity.json(), { id: client.id, name: client.name });
    const namespaced = await route('/wp-json/syndamorph-gateway/v1/client/me', first.token);
    assert.equal(namespaced.status, 200);
    assert.deepEqual(await namespaced.json(), { id: client.id, name: client.name });
    const listing = async (token = first.token) => {
        const response = await route('/v1/packages', token);
        assert.equal(response.status, 200);
        assert.match(response.headers.get('cache-control') || '', /no-store/);
        return (await response.json()).packages;
    };
    assert.deepEqual(await listing(), []);
    const activity = (await perform('overview')).customers.find(row => row.id === client.id);
    assert.equal(activity.activityStatus, 'recently_active');
    assert.equal(activity.lastActivity, 'packages_listed');

    const pkg = await perform('create_package', { customerId: client.id, name: 'Design metadata only' });
    assert.deepEqual(pkg.versions, []);
    assert.deepEqual(await listing(), [], 'Unleased package was exposed');
    await perform('create_lease', { customerId: other.id, packageId: pkg.id }, 404);
    await perform('create_lease', { customerId: client.id, packageId: pkg.id, expiresAt: '2020-01-01T00:00:00.000Z' }, 400);
    for (const durationDays of [0,8,1.5,'3',null]) {
        await perform('create_lease', { customerId: client.id, packageId: pkg.id, durationDays }, 400);
        await perform('create_package', { customerId: client.id, name:'Invalid combined package', durationDays }, 400);
    }
    await perform('create_lease', { customerId: client.id, packageId: pkg.id, expiresAt:null }, 400);
    assert.equal((await perform('overview')).packages.length,1);
    const lease = await perform('create_lease', { customerId: client.id, packageId: pkg.id });
    assert.equal(Date.parse(lease.expiresAt)-Date.parse(lease.startsAt),3*86400000);
    assert.equal(lease.effectiveStatus, 'active');
    await perform('create_lease', { customerId: client.id, packageId: pkg.id }, 409);
    assert.deepEqual(await listing(), [{ id: pkg.id, name: pkg.name, versions: [] }]);
    assert.deepEqual(await listing(second.token), [], 'Another client discovered a private package');
    await perform('update_lease', { customerId: client.id, leaseId: lease.id, status: 'suspended' });
    assert.deepEqual(await listing(), []);
    await perform('update_lease', { customerId: client.id, leaseId: lease.id, status: 'active' });
    assert.equal((await listing()).length, 1);
    await perform('update_lease', { customerId: client.id, leaseId: lease.id, status: 'revoked' });
    assert.deepEqual(await listing(), []);
    await perform('update_lease', { customerId: client.id, leaseId: lease.id, status: 'active' }, 409);
    const expiresAt = new Date((Math.floor(Date.now() / 1000) + 3) * 1000).toISOString();
    await perform('create_lease', { customerId: client.id, packageId: pkg.id, expiresAt }, 400);
    const finite = await perform('create_lease', { customerId: client.id, packageId: pkg.id, durationDays:1 });
    assert.equal(Date.parse(finite.expiresAt)-Date.parse(finite.startsAt),86400000);
    await perform('update_lease',{customerId:client.id,leaseId:finite.id,status:'active',durationDays:8},400);
    await perform('update_lease',{customerId:client.id,leaseId:finite.id,status:'active',expiresAt:null},400);
    const renewed=await perform('update_lease',{customerId:client.id,leaseId:finite.id,status:'active',durationDays:7});
    assert.ok(Date.parse(renewed.expiresAt)-Date.now()>6*86400000);
    // Fixture-only database clock change: expiry enforcement remains exercised
    // without allowing short leases through the production admin endpoint.
    require('node:child_process').execFileSync('docker',['compose','exec','-T','wordpress','php','-r',
      'require "/var/www/html/wp-load.php"; global $wpdb; $wpdb->update(syndamorph_gateway_native_table("leases"), ["expires_at"=>time()-1], ["id"=>$argv[1]]);',finite.id]);
    assert.deepEqual(await listing(), [], 'Expired lease remained discoverable');
    const combined=await perform('create_package',{customerId:client.id,name:'Combined package',durationDays:3});
    const combinedLease=(await perform('overview')).leases.find(l=>l.packageId===combined.id);
    assert.equal(Date.parse(combinedLease.expiresAt)-Date.parse(combinedLease.startsAt),3*86400000);
    assert.deepEqual(await listing(),[{id:combined.id,name:combined.name,versions:[]}]);
    await perform('publish_version', { customerId: client.id, packageId: pkg.id, version: '1.0.0' }, 501);
    const download = await fetch(origin + '/v1/packages/' + pkg.id + '/downloads', {
        method: 'POST', headers: { Authorization: 'Bearer ' + first.token, 'Content-Type': 'application/json' },
        body: '{"version":"1.0.0"}', redirect: 'manual',
    });
    assert.equal(download.status, 404, 'Native phase one must not issue download grants');

    await perform('revoke_key', { customerId: other.id, keyId: first.id }, 404);
    await perform('set_customer_status', { customerId: client.id, status: 'suspended' });
    assert.equal((await route('/v1/client/me', first.token)).status, 401);
    await perform('set_customer_status', { customerId: client.id, status: 'active' });
    assert.equal((await route('/v1/client/me', first.token)).status, 200);
    await perform('revoke_key', { customerId: client.id, keyId: first.id });
    assert.equal((await route('/v1/client/me', first.token)).status, 401);
    assert.equal((await route('/v1/packages', first.token)).status, 401);
    assert.equal((await route('/v1/client/me', second.token)).status, 200);
    assert.equal((await route('/admin/v1/overview', second.token)).status, 404);
    console.log('PASS: native WordPress admin authorization, root and REST identity endpoints, key isolation/revocation, leased metadata, expiry, and publication gate.');
}
main().catch(error => { console.error(error); process.exitCode = 1; });
