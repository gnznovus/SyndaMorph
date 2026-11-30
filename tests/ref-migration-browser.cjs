'use strict';

const assert = require('node:assert/strict');
const { chromium } = require(process.env.SYNDAMORPH_REF_TEST_PLAYWRIGHT || '../backend/node_modules/playwright');
const origin = process.env.SYNDAMORPH_REF_TEST_ORIGIN || 'http://127.0.0.1:8098';
const accepted = Number(process.env.SYNDAMORPH_REF_TEST_DRAFT);
const copy = Number(process.env.SYNDAMORPH_REF_TEST_EDITOR_COPY);
const freshJob = Number(process.env.SYNDAMORPH_REF_TEST_FRESH_JOB || 0);
const expectedCount = 501;

assert.equal(new URL(origin).hostname, '127.0.0.1', 'Use the disposable local WordPress site');
assert.ok(Number.isSafeInteger(accepted) && Number.isSafeInteger(copy) && accepted > 0 && copy > 0 && accepted !== copy);

async function openEditor(page, id) {
    await page.goto(`${origin}/wp-admin/post.php?post=${id}&action=edit`);
    await waitForEditor(page, id);
}

async function waitForEditor(page, id) {
    await page.waitForFunction(post => Number(window.wp?.data?.select('core/editor')?.getCurrentPostId()) === post &&
        wp.data.select('core/block-editor').getBlocks().length > 0, id);
    const actual = await page.evaluate(() => {
        const flatten = blocks => blocks.flatMap(block => [block, ...flatten(block.innerBlocks)]);
        const blocks = flatten(wp.data.select('core/block-editor').getBlocks());
        return {count: blocks.length, invalid: blocks.filter(block => block.isValid !== true).map(block => block.name),
            status: wp.data.select('core/editor').getEditedPostAttribute('status')};
    });
    assert.deepEqual(actual, {count: expectedCount, invalid: [], status: 'draft'});
}

async function paragraph(page, index = null, content = null) {
    return page.evaluate(({index, content}) => {
        const flatten = blocks => blocks.flatMap(block => [block, ...flatten(block.innerBlocks)]);
        const paragraphs = flatten(wp.data.select('core/block-editor').getBlocks())
            .filter(block => block.name === 'core/paragraph');
        const position = index ?? paragraphs.findIndex(block => String(block.attributes.content || '').length > 15);
        const block = paragraphs[position];
        if (content !== null) wp.data.dispatch('core/block-editor').updateBlockAttributes(block.clientId, {content});
        return {index: position, content: String(block.attributes.content)};
    }, {index, content});
}

async function saveAndReload(page, id) {
    await page.waitForFunction(() => wp.data.select('core/editor').isEditedPostDirty());
    await page.evaluate(() => wp.data.dispatch('core/editor').savePost());
    await page.waitForFunction(() => !wp.data.select('core/editor').isSavingPost() &&
        wp.data.select('core/editor').didPostSaveRequestSucceed());
    await page.reload();
    await waitForEditor(page, id);
}

async function saveFreshHeader(page, jobId) {
    await page.goto(`${origin}/wp-admin/tools.php?page=syndamorph`);
    await page.waitForFunction(() => window.SyndaMorphTeam?.scopeUrl && window.SyndaMorphAIExport?.validateNative);
    const saved = await page.evaluate(async id => {
        const cfg = window.SyndaMorphTeam;
        const endpoint = `${cfg.scopeUrl}/${id}`;
        const request = async (params, body) => {
            const target = new URL(endpoint);
            for (const [name, value] of Object.entries(params)) target.searchParams.set(name, value);
            const response = await fetch(target, {method: body ? 'POST' : 'GET', credentials: 'same-origin',
                headers: {'X-WP-Nonce': cfg.nonce, 'Content-Type': 'application/json'}, body: JSON.stringify(body)});
            const data = await response.json();
            if (!response.ok) throw Error(`${data.code}: ${data.message}`);
            return data;
        };
        const scope = await request({});
        const header = Object.values(scope.regions).find(region => region.kind === 'header');
        const candidate = await request({region: header.id});
        if (!candidate.eligible || candidate.verifiedLayout !== 'recordedHeader') throw Error('Fresh header QA is pending');
        const blockCount = window.SyndaMorphAIExport.validateNative(candidate.content, 200, true);
        const result = await request({}, {action:'save_pattern', region: header.id,
            checksum: candidate.checksum, blockCount, valid: true});
        const saved = Object.values(result.regions).find(region => region.id === header.id);
        return {job: result.jobId, pattern: saved.patternId, status: saved.status, blockCount};
    }, jobId);
    assert.ok(saved.pattern > 0 && saved.status === 'pattern_saved' && saved.blockCount === 1);
    console.log(`PASS: Gutenberg validated the fresh Recorded Header and ${saved.job} saved Pattern ${saved.pattern}.`);
}

(async () => {
    const browser = await chromium.launch({headless: true});
    try {
        const page = await browser.newPage({viewport: {width: 1440, height: 900}});
        const blocked = [];
        await page.route('**/*', async route => {
            const url = new URL(route.request().url());
            if (url.origin === origin) return route.continue();
            if (url.origin === 'http://localhost:8085' && url.pathname.startsWith('/wp-content/uploads/')) {
                return route.fulfill({response: await route.fetch({url: `${origin}${url.pathname}${url.search}`, maxRedirects: 0})});
            }
            blocked.push(url.origin);
            return route.abort();
        });
        await page.goto(`${origin}/wp-login.php`);
        await page.locator('#user_login').fill('ref_test_admin');
        await page.locator('#user_pass').fill('ref-local-editor-fixture-password');
        await page.locator('#wp-submit').click();
        await page.waitForURL(/\/wp-admin\//);

        await openEditor(page, accepted);
        await openEditor(page, copy);
        const original = await paragraph(page);
        assert.ok(original.index >= 0);
        const updated = `${original.content} Migration edit fixture.`;
        await paragraph(page, original.index, updated);
        await saveAndReload(page, copy);
        assert.equal((await paragraph(page, original.index)).content, updated);
        await paragraph(page, original.index, original.content);
        await saveAndReload(page, copy);
        assert.equal((await paragraph(page, original.index)).content, original.content);
        console.log('PASS: the accepted draft and the edited, saved, reloaded and restored copy each have 501 valid Gutenberg blocks.');

        for (const width of [1440, 768, 375]) {
            await page.setViewportSize({width, height: 900});
            blocked.length = 0;
            const response = await page.goto(`${origin}/?page_id=${accepted}&preview=true`);
            assert.equal(response.status(), 200);
            await page.locator('#syndamorph-page').waitFor();
            await page.evaluate(() => document.fonts.ready);
            const measured = await page.evaluate(() => document.documentElement.scrollWidth);
            assert.ok(measured <= width, `${width}px preview overflowed to ${measured}px`);

            if (width === 1440) {
                const offer = page.locator('[data-sm-offer]');
                await offer.getByRole('button', {name: 'Continue to website'}).click();
                await offer.waitFor({state: 'hidden'});
                const country = page.locator('.sm-newsletter-trigger');
                await country.press('Enter');
                assert.equal(await country.getAttribute('aria-expanded'), 'true');
                await country.press('Escape');
                assert.equal(await country.getAttribute('aria-expanded'), 'false');
            } else {
                const opener = page.getByRole('button', {name: 'Open menu', exact: true});
                await opener.press('Enter');
                assert.equal(await opener.getAttribute('aria-expanded'), 'true');
                await page.keyboard.press('Escape');
                await page.waitForFunction(() => document.querySelector('.sm-header-open').getAttribute('aria-expanded') === 'false');
            }
            assert.deepEqual(blocked, [], `${width}px preview attempted requests outside the fixture`);
        }
        console.log('PASS: exact draft preview stays within 1440, 768 and 375px. Desktop offer and country picker and both compact menus work.');
        if (freshJob > 0) await saveFreshHeader(page, freshJob);
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
