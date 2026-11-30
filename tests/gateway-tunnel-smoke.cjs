const assert = require('node:assert/strict');

const origin = process.env.SM_GATEWAY_CUSTOMER_ORIGIN || 'http://127.0.0.1:8087';

async function main() {
    for (const [path, expectedStatus, method = 'GET'] of [
        ['/v1/client/me', 401],
        ['/v1/packages', 401],
        ['/admin/v1/overview', 404],
        ['/admin/v1/customers/cus_000000000000000000000000/packages/pkg_000000000000000000000000/versions/1.0.0/artifact', 404, 'POST'],
        ['/healthz', 404],
        ['/v1/client/me', 401],
    ]) {
        const response = await fetch(new URL(path, origin), {
            method,
            redirect: 'manual',
            signal: AbortSignal.timeout(8000),
        });
        assert.equal(response.status, expectedStatus, path);
        if (expectedStatus === 401) {
            assert.deepEqual(await response.json(), { error: 'unauthorized' }, path);
        } else {
            await response.arrayBuffer();
        }
    }
    console.log('PASS: Gateway proxy serves customer authentication and denies admin and internal health routes.');
}

main().catch(error => { console.error(error); process.exitCode = 1; });
