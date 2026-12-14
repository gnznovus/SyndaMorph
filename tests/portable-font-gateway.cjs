const assert = require('node:assert/strict');
const { mkdtemp, writeFile, rm } = require('node:fs/promises');
const { tmpdir } = require('node:os');
const { join } = require('node:path');
const { hash, portableFixture } = require('./fixtures/gateway-portable-zip.cjs');
const { validatePortableZip } = require('../backend/gateway/portable-zip');
(async () => {
    const temp = await mkdtemp(join(tmpdir(), 'portable-font-gateway-'));
    const path = join(temp, 'fixture.zip');
    const check = async opts => {
        await writeFile(path, portableFixture(opts));
        await validatePortableZip(path);
    };
    const face = {family: 'Example Face', style: 'normal', weight: '400'};
    const asset = 'assets/' + hash('Example Face\nnormal\n400') + '.woff2';
    const css = '@font-face{font-family:"Example Face";font-style:normal;font-weight:400;src:url(sm-asset:' + asset + ') format("woff2")}';
    try {
        await check({});
        await check({nativeStyle: css, fontRequirements: {[asset]: face}});
        await assert.rejects(check({nativeStyle: css}));
        await assert.rejects(check({nativeStyle: css, fontRequirements: {[asset]: {...face, weight: '700'}}}));
        await assert.rejects(check({fontRequirements: {[asset]: face}}));
        await assert.rejects(check({nativeStyle: css.replace('font-weight:400', 'font-weight:700'), fontRequirements: {[asset]: face}}));
        await assert.rejects(check({fontRequirements: null}));
        console.log('PASS: legacy Gateway ZIP, local font manifest, denied missing, orphaned, invalid and mismatched faces');
    } finally { await rm(temp, {recursive: true, force: true}); }
})().catch(err => { console.error(err); process.exitCode = 1; });
