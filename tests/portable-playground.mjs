import assert from 'node:assert/strict';
import { createHash, randomBytes } from 'node:crypto';
import { createServer, request } from 'node:http';
import { cp, mkdir, mkdtemp, readdir, readFile, writeFile } from 'node:fs/promises';
import { once } from 'node:events';
import { createRequire } from 'node:module';
import { join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const [toolRoot, browserRoot, core, fixtureRoot, unpacker, runtime, work] = process.argv.slice(2).map(arg => resolve(arg));
assert.ok(work, 'Provide Playground and Playwright dependency roots, clean WP core, fixtures, plugin directories, and evidence directory.');
const workspace = await mkdtemp(join(work, 'acceptance-'));
const load = dir => createRequire(join(dir, 'test.cjs'));
const { runCLI } = load(toolRoot)('@wp-playground/cli');
const { chromium } = load(browserRoot)('playwright');
const require = createRequire(import.meta.url);
const { createGateway } = require('../backend/gateway/core');
const { createFileRepository } = require('../backend/gateway/store');
const { makeServer } = require('../backend/gateway/server');
const runtimePlugin = 'syndamorph-runtime/syndamorph.php';
const unpackerPlugin = 'syndamorph-unpacker-poc/syndamorph-unpacker-poc.php';
const useDashboard = process.env.SM_PORTABLE_WORDPRESS_PUBLISHER === '1';
const fixtureHash = '3c1047cb9070b3bd42617a6b26328ca33d200e78158ce627fde33575d31c51ac';
const exportedBlockHash = '3409a237bfd4d9ac32391472e2d6710f96fa6cc35ca64d54ffc83d58f1baf05d';
const adminToken = randomBytes(48).toString('hex');
const sha = bytes => createHash('sha256').update(bytes).digest('hex');
const rootOf = server => 'http://127.0.0.1:' + server.address().port;
const close = server => new Promise((done, reject) => server.close(error => error ? reject(error) : done()));
const listen = async (server, port = 0) => {
    server.listen(port, '127.0.0.1');
    await once(server, 'listening');
    return rootOf(server);
};
const php = async (site, code) => {
    const response = await site.playground.run({ code: `<?php
        require '/wordpress/wp-load.php';
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        wp_set_current_user(1);
        ${code}` });
    if (response.exitCode || response.errors) {
        throw new Error('WordPress PHP execution failed: ' + response.errors + '\n' + response.text);
    }
    return JSON.parse(response.text);
};
const install = (site, plugin) => php(site, `
    $result=activate_plugin('${plugin}');
    echo wp_json_encode(is_wp_error($result)?$result->get_error_message():is_plugin_active('${plugin}'));
`);
const report = { fixture: fixtureHash, exportedBlocks: exportedBlockHash };
const sitePath = join(workspace, 'wordpress');
const publisherPath = join(workspace, 'publisher');
const artifactDir = join(workspace, 'store');
await mkdir(artifactDir);
async function prepareWordPress(directory) {
    const plugins = join(directory, 'wp-content', 'plugins');
    await mkdir(plugins, { recursive: true });
    for (const entry of await readdir(core, { withFileTypes: true })) {
        if (entry.name === 'wp-admin' || entry.name === 'wp-includes' ||
            (entry.isFile() && /^[a-z][\w.-]+\.(?:php|html|txt)$/.test(entry.name) && entry.name !== 'wp-config.php')) {
            await cp(join(core, entry.name), join(directory, entry.name), { recursive: true });
        }
    }
    await cp(join(core, 'wp-content', 'themes'), join(directory, 'wp-content', 'themes'), { recursive: true });
    return plugins;
}
const pluginsPath = await prepareWordPress(sitePath);
const destinationMuPlugins = join(pluginsPath, '..', 'mu-plugins');
await mkdir(destinationMuPlugins, { recursive: true });
await writeFile(join(destinationMuPlugins, 'destination-layout.php'), `<?php
    add_filter('wp_theme_json_data_theme', static fn($theme) => $theme->update_with([
        'version' => 3, 'styles' => ['spacing' => ['blockGap' => '37px']],
    ]));
`);
if (useDashboard) {
    const plugins = await prepareWordPress(publisherPath);
    const producer = fileURLToPath(new URL('../plugin/', import.meta.url));
    await cp(producer, join(plugins, 'syndamorph'), { recursive: true });
}
await cp(unpacker, join(pluginsPath, 'syndamorph-unpacker-poc'), { recursive: true });
const runtimeProvider = site => php(site, `
    $plugins=get_plugins();
    ksort($plugins);
    $provider=function_exists('syndamorph_runtime_components')?'syndamorph_runtime_components':
        'SyndaMorph\\Unpacker\\Runtime\\syndamorph_runtime_components';
    echo wp_json_encode([
        'file'=>plugin_basename((new ReflectionFunction($provider))->getFileName()),
        'block'=>WP_Block_Type_Registry::get_instance()->is_registered('syndamorph/recorded-header'),
        'active'=>array_values(get_option('active_plugins')), 'installed'=>array_keys($plugins),
    ]);
`);
const bundledProvider = { file: 'syndamorph-unpacker-poc/runtime/syndamorph.php', block: true,
    active: [unpackerPlugin] };
let now = Date.now();
const gateway = createGateway({
    repository: createFileRepository(join(workspace, 'gateway.json')),
    pepper: randomBytes(48).toString('hex'),
    now: () => new Date(now),
});
const gatewayServer = makeServer({ gateway, artifactDir, adminToken });
const gatewayRoot = await listen(gatewayServer, useDashboard ? 3200 : 0);
// Mirror the private Gateway admin and customer edge split.
const edge = createServer((incoming, response) => {
    if (!/^\/v1\/(?:client\/me|packages(?:\/pkg_[a-f0-9]{24}\/downloads)?|downloads\/[A-Za-z0-9_-]{43})$/.test(incoming.url)) {
        response.writeHead(404).end();
        return;
    }
    const headers = { ...incoming.headers };
    delete headers['x-syndamorph-admin-token'];
    const upstream = request(gatewayRoot + incoming.url, { method: incoming.method, headers }, result => {
        response.writeHead(result.statusCode, result.headers);
        result.pipe(response);
    });
    upstream.on('error', () => response.writeHead(502).end());
    incoming.pipe(upstream);
});
const origin = await listen(edge);

let site, publisher, browser, client, owner;
const evidence = join(workspace, 'result.json');
const admin = async (path, payload, method = 'POST') => {
    const response = await fetch(gatewayRoot + '/admin/v1' + path, {
        method, headers: { 'x-syndamorph-admin-token': adminToken, 'content-type': 'application/json' },
        body: JSON.stringify(payload),
    });
    assert.ok(response.ok, 'Gateway admin route failed: ' + path + ' ' + response.status);
    return response.json();
};
async function publish(name, fixture, from = fixtureRoot) {
    const bytes = await readFile(join(from, fixture));
    const target = await admin('/customers/' + owner.id + '/packages', { name });
    const root = '/customers/' + owner.id + '/packages/' + target.id;
    if (fixture === 'corrupt-core.zip') {
        // The pre-provisioned route simulates an older sender for the Unpacker integrity regression.
        await writeFile(join(artifactDir, fixture), bytes, { flag: 'wx' });
        await admin(root + '/versions', { version: '1.0.0', sha256: sha(bytes), size: bytes.length, storageKey: fixture });
    } else {
        const response = await fetch(gatewayRoot + '/admin/v1' + root + '/versions/1.0.0/artifact', {
            method: 'POST', body: bytes, headers: { 'x-syndamorph-admin-token': adminToken,
                'content-type': 'application/zip', 'x-syndamorph-artifact-sha256': sha(bytes) },
        });
        assert.equal(response.status, 201);
        const published = await response.json();
        assert.equal(published.sha256, sha(bytes));
        assert.equal(published.size, bytes.length);
        assert.ok(!Object.hasOwn(published, 'storageKey'));
    }
    const lease = await admin(root + '/leases', { expiresAt: new Date(now + 60 * 60 * 1000).toISOString() });
    return { ...target, lease, sha: sha(bytes) };
}
function acquire(id, token = client.token) {
    return fetch(origin + '/v1/packages/' + id + '/downloads', {
        method: 'POST', headers: { authorization: 'Bearer ' + token, 'content-type': 'application/json' },
        body: JSON.stringify({ version: '1.0.0' }),
    });
}
const download = (site, target) => php(site, `
    $transport=[];
    add_action('http_api_debug',static function($response,$context,$class,$args,$url)use(&$transport){
        $path=wp_parse_url($url,PHP_URL_PATH);
        $path=preg_replace('~(/v1/downloads/).*~','$1<redacted>',$path);
        $transport[]=[$args['method'],$path,is_wp_error($response)?$response->get_error_message():wp_remote_retrieve_response_code($response)];
    },10,5);
    $result=smup_gateway_import('${target.id}','1.0.0');
    echo wp_json_encode(is_wp_error($result)?['error'=>$result->get_error_message(),'transport'=>$transport]:$result);
`);
async function writeCoreFixture(site, name, corrupt) {
    const made = await php(site, `
        $content='<!-- wp:paragraph --><p>Portable Core-only Pattern</p><!-- /wp:paragraph -->';
        $path='items/pattern-core.blocks.html';
        $item=['id'=>'pattern-core','kind'=>'pattern','title'=>'Portable Core-only Pattern','slug'=>'portable-core-only',
            'content'=>$path,'blocks'=>1,'regions'=>null,'canvas'=>'native','style'=>null];
        $manifest=['schema'=>2,'type'=>'wordpress-portable-content','items'=>[$item],'media'=>(object)[],
            'components'=>(object)[],'files'=>[$path=>['kind'=>'blocks','sha256'=>hash('sha256',$content),'bytes'=>strlen($content)]]];
        $zip=new ZipArchive();
        $zip->open('/tmp/${name}',ZipArchive::CREATE|ZipArchive::OVERWRITE);
        $zip->addFromString('manifest.json',wp_json_encode($manifest));
        $zip->addFromString($path,${corrupt ? "str_replace('Pattern','Changed',$content)" : '$content'});
        echo wp_json_encode($zip->close());
    `);
    assert.equal(made, true);
    await writeFile(join(workspace, name), await site.playground.readFileAsBuffer('/tmp/' + name));
    await site.playground.unlink('/tmp/' + name);
}
function boot(port, networking, directory = sitePath, settings = { SMUP_LOCAL_GATEWAY_ORIGIN: origin }) {
    return runCLI({
        command: 'server', php: '8.3', port, workers: 2, quiet: true,
        define: { WP_ENVIRONMENT_TYPE: 'local', FS_METHOD: 'direct', ...settings },
        ...(networking ? {} : { 'define-bool': { WP_HTTP_BLOCK_EXTERNAL: true } }),
        blueprint: { features: { networking } },
        wordpressInstallMode: 'install-from-existing-files-if-needed',
        'mount-before-install': [{ hostPath: directory, vfsPath: '/wordpress' }],
    });
}
async function cookies(site) {
    const cookie = await php(site, `
        $expiration=time()+7200;
        $token=WP_Session_Tokens::get_instance(1)->create($expiration);
        echo wp_json_encode([
            LOGGED_IN_COOKIE=>wp_generate_auth_cookie(1,$expiration,'logged_in',$token),
            AUTH_COOKIE=>wp_generate_auth_cookie(1,$expiration,'auth',$token),
        ]);
    `);
    return Object.entries(cookie).map(([name, value]) => ({ name, value, url: site.serverUrl, httpOnly: true }));
}

async function publishFromDashboard(browser, site, bytes) {
    const context = await browser.newContext();
    try {
        await context.addCookies(await cookies(site));
        const page = await context.newPage();
        const ajax = (operation, multipart = false) => page.waitForResponse(response => {
            const request = response.request();
            if (request.method() !== 'POST' || !new URL(response.url()).pathname.endsWith('/wp-admin/admin-ajax.php')) return false;
            if (multipart) return request.headers()['content-type']?.startsWith('multipart/form-data;');
            const form = new URLSearchParams(request.postData());
            return form.get('action') === 'syndamorph_gateway_admin' && form.get('operation') === operation;
        });
        await page.goto(site.serverUrl + '/wp-admin/admin.php?page=syndamorph&tab=gateway');
        await page.getByLabel('Manage client').selectOption(owner.id);
        await page.getByLabel('New package name').fill('BKKGO Portable Test');
        const created = ajax('create_package');
        await page.getByRole('button', { name: 'Create package', exact: true }).click();
        const result = await (await created).json();
        assert.ok(result.success, 'Publisher could not create the test package');
        const card = page.locator('.sm-gateway-panel').filter({
            has: page.getByRole('heading', { name: 'BKKGO Portable Test', exact: true }),
        });
        await card.getByLabel('Version to publish').fill('1.0.0');
        await card.getByLabel('Portable ZIP').setInputFiles({ name: 'draft-66.zip', mimeType: 'application/zip', buffer: bytes });
        const uploaded = ajax('publish_version', true);
        await card.getByRole('button', { name: 'Publish version' }).click();
        const receipt = await (await uploaded).json();
        assert.ok(receipt.success, 'Publisher rejected the fixture: ' + (receipt.data?.error ?? 'unknown'));
        assert.equal(receipt.data.sha256, sha(bytes));
        assert.equal(receipt.data.size, bytes.length);
        assert.ok(!Object.hasOwn(receipt.data, 'storageKey'));
        await card.getByText(/1 published version/).waitFor();
        const expiry = new Date(now + 24 * 60 * 60 * 1000).toISOString().slice(0, 10);
        await card.getByLabel('Lease expiry (optional)').fill(expiry);
        const assigned = ajax('create_lease');
        await card.getByRole('button', { name: 'Assign lease' }).click();
        const lease = await (await assigned).json();
        assert.ok(lease.success && lease.data.expiresAt, 'Publisher did not assign a finite lease');
        report.publisher = { transport: 'WordPress dashboard', sha256: receipt.data.sha256, bytes: receipt.data.size,
            version: receipt.data.version, leaseExpiresAt: lease.data.expiresAt };
        return { ...result.data, lease: lease.data };
    } finally {
        await context.close();
    }
}

async function connectAndRetry(page, wordpressOrigin, token) {
    const toolsUrl = wordpressOrigin + '/wp-admin/tools.php?page=smup-poc';
    await page.goto(toolsUrl);
    const form = page.locator('#smup-gateway-connect');
    const urlInput = form.getByLabel('Gateway URL');
    const keyInput = form.getByLabel('Customer API key');
    const submit = form.getByRole('button', { name: 'Connect to Gateway' });
    const invalid = 'smup_' + '0'.repeat(43);
    await urlInput.fill(origin);
    await keyInput.fill(invalid);
    const rejected = page.waitForResponse(response => response.url().endsWith('/wp-admin/admin-ajax.php') &&
        response.request().method() === 'POST');
    await submit.click();
    assert.equal((await rejected).status(), 401);
    assert.ok(!(await (await rejected).text()).includes(invalid), 'The failure echoed the key');
    await form.getByText(/authentication rejected/).waitFor();
    assert.equal(await urlInput.inputValue(), origin);
    assert.ok(await keyInput.inputValue() === invalid, 'The form cleared the key after a recoverable failure');
    assert.ok(!await page.evaluate(raw => [localStorage, sessionStorage].some(store =>
        Object.values(store).some(value => value.includes(raw))), invalid), 'The rejected key was persisted to browser storage');
    await form.getByRole('button', { name: 'Cancel' }).click();
    assert.equal(await urlInput.inputValue(), '');
    assert.ok(await keyInput.inputValue() === '', 'Cancel did not clear the key');
    await urlInput.fill(origin);
    await keyInput.evaluate((input, secret) => { input.value = secret; }, token);
    await submit.click();
    await page.getByText('Connected customer:', { exact: true }).waitFor();
    assert.equal(await form.count(), 0, 'Successful connection left the plaintext input in the document');
    assert.ok(!(await page.content()).includes(token), 'The connected page exposed the plaintext key');
    assert.ok(!(new URL(page.url())).search.includes(token), 'The connected URL exposed the plaintext key');
    return toolsUrl;
}

async function frontendFacts(page, url, width) {
    await page.setViewportSize({ width, height: 980 });
    assert.equal((await page.goto(url)).status(), 200);
    await page.locator('#syndamorph-page').waitFor();
    const pause = page.locator('[data-sm-room-pause]').first();
    if (await pause.isVisible() && await pause.getAttribute('aria-pressed') === 'false') {
        await pause.evaluate(button => button.click());
    }
    return page.evaluate(async () => {
        await document.fonts.ready;
        const main = document.querySelector('#syndamorph-page');
        const regions = [...main.children].filter(element => element.tagName !== 'STYLE');
        const hero = main.querySelector('.bkkgo-desktop-hero-lead');
        const images = await Promise.all([...document.images].map(async img => {
            if (img.loading === 'lazy') img.loading = 'eager';
            return img.decode().then(() => [img.alt, img.naturalWidth, img.naturalHeight], () => null);
        }));
        return {
            roots: regions.length,
            width: document.documentElement.scrollWidth,
            height: document.documentElement.scrollHeight,
            fonts: [...document.fonts].filter(face => face.status === 'loaded').map(face => face.family).sort(),
            images: images.filter(Boolean),
            hero: hero && {
                direction: getComputedStyle(hero).flexDirection,
                wordpressClass: [...hero.classList].find(name => name.startsWith('wp-container-')),
                portableClass: [...hero.classList].find(name => name.startsWith('sm-portable-layout-')),
                children: [...hero.children].slice(0, 3).map(element => {
                    const bounds = element.getBoundingClientRect();
                    return [bounds.x, bounds.y + window.scrollY];
                }),
            },
            boxes: regions.map(region => {
                const rect = region.getBoundingClientRect();
                return [rect.x, rect.y + window.scrollY, rect.width, rect.height];
            }),
        };
    });
}

function comparePaint(page, left, right) {
    return page.evaluate(async ([a, b]) => {
        const pixels = async encoded => {
            const bytes = Uint8Array.from(atob(encoded), char => char.charCodeAt(0));
            const image = await createImageBitmap(new Blob([bytes], { type: 'image/png' }));
            const width = Math.min(image.width, 320);
            const height = Math.round(image.height * width / image.width);
            const canvas = new OffscreenCanvas(width, height);
            const ctx = canvas.getContext('2d');
            ctx.drawImage(image, 0, 0, width, height);
            const rgba = ctx.getImageData(0, 0, width, height).data;
            image.close();
            return { width, height, rgba };
        };
        const [source, saved] = await Promise.all([pixels(a), pixels(b)]);
        const rows = Math.min(source.height, saved.height);
        let different = 0;
        for (let i = 0; i < rows * source.width * 4; i += 4) {
            const score = Math.abs(source.rgba[i] - saved.rgba[i]) +
                Math.abs(source.rgba[i + 1] - saved.rgba[i + 1]) + Math.abs(source.rgba[i + 2] - saved.rgba[i + 2]);
            if (score > 72) different++;
        }
        return { difference: different / (rows * source.width), heightDelta: Math.abs(source.height - saved.height) };
    }, [left.toString('base64'), right.toString('base64')]);
}

async function exercise(page, url) {
    await page.setViewportSize({ width: 1920, height: 980 });
    await page.goto(url);
    const offer = page.locator('.sm-offer-dismiss');
    await offer.click();
    assert.equal(await page.locator('[data-sm-offer]').getAttribute('hidden'), '');
    const guests = page.locator('.sm-booking-toggle').first();
    await guests.click();
    assert.equal(await guests.getAttribute('aria-expanded'), 'true');
    const guestLabel = page.locator('[data-sm-booking-guests]');
    const beforeGuests = await guestLabel.textContent();
    await page.locator('[data-sm-counter="adults"] [data-sm-step="1"]').click();
    assert.notEqual(await guestLabel.textContent(), beforeGuests);
    await guests.press('Escape');
    assert.equal(await guests.getAttribute('aria-expanded'), 'false');
    const carousel = page.locator('[data-sm-room-photo]');
    await page.locator('[data-sm-room-pause]').click();
    const current = Number(await carousel.getAttribute('data-sm-room-photo'));
    await page.locator('[data-sm-room-next]').click();
    assert.equal(Number(await carousel.getAttribute('data-sm-room-photo')), (current + 1) % 3);
    const category = page.locator('[data-sm-room-category]').nth(3);
    await category.focus();
    await category.press('Enter');
    assert.equal(await category.getAttribute('aria-expanded'), 'true');
    const columns = await page.locator('.sm-rooms-grid').evaluate(grid => {
        const boxes = [...grid.children].map(child => child.getBoundingClientRect());
        return boxes.map(box => box.height);
    });
    assert.ok(Math.abs(columns[0] - columns[1]) <= 1, 'Rooms columns disagree in height');
    const newsletter = page.locator('.sm-newsletter-trigger');
    await newsletter.click();
    const country = page.locator('[data-sm-country]').nth(1);
    const countryLabel = await country.getAttribute('data-sm-country');
    await country.click();
    assert.equal(await newsletter.locator('[data-sm-country-label]').textContent(), countryLabel);
    assert.equal(await newsletter.getAttribute('aria-expanded'), 'false');
    const faq = page.locator('.sm-disclosure-group details');
    assert.ok(await faq.count() > 1);
    await faq.nth(1).locator('summary').click();
    assert.equal(await faq.nth(1).evaluate(detail => detail.open), true);
    assert.equal(await faq.nth(0).evaluate(detail => detail.open), false);
    const reveal = page.locator('[data-sm-reveal-card]').first();
    const revealPanel = reveal.locator('.sm-reveal-panel');
    assert.equal(await revealPanel.evaluate(node => getComputedStyle(node).opacity), '0');
    await reveal.hover();
    assert.equal(await revealPanel.evaluate(node => getComputedStyle(node).opacity), '1');

    await page.setViewportSize({ width: 375, height: 850 });
    await page.goto(url);
    const header = page.locator('.sm-header-open');
    await header.click();
    assert.equal(await header.getAttribute('aria-expanded'), 'true');
    await page.keyboard.press('Escape');
    await page.waitForFunction(() => document.querySelector('.sm-header-open').getAttribute('aria-expanded') === 'false');
    const strip = page.locator('.sm-rooms-strip');
    await strip.focus();
    const scrollBefore = await strip.evaluate(node => node.scrollLeft);
    await strip.press('ArrowRight');
    await page.waitForFunction(start => document.querySelector('.sm-rooms-strip').scrollLeft > start, scrollBefore);
    return { rooms: true, newsletter: true, faq: true, reveal: true, booking: true, offer: true, compactHeader: true, compactStrip: true };
}

async function editAndReload(site, context, id) {
    const editor = await context.newPage();
    const url = site.serverUrl + '/wp-admin/post.php?post=' + id + '&action=edit';
    const ready = async () => {
        assert.equal((await editor.goto(url, { waitUntil: 'domcontentloaded' })).status(), 200);
        await editor.waitForFunction(() => window.wp?.data?.select('core/block-editor')?.getBlocks().length === 17);
    };
    const editText = ' [Portable edit verification]';
    try {
        await ready();
        const frame = editor.frames().find(candidate => candidate.name() === 'editor-canvas') ?? editor.mainFrame();
        await frame.waitForFunction(() => [...document.fonts].some(face => face.family.includes('Beausite')));
        const before = await editor.evaluate(suffix => {
            const data = wp.data.select('core/block-editor');
            const flatten = block => [block, ...block.innerBlocks.flatMap(flatten)];
            const blocks = data.getBlocks().flatMap(flatten);
            const original = blocks.find(block => block.name === 'core/paragraph' &&
                String(block.attributes.content ?? '').trim().length >= 12);
            const invalid = blocks.filter(block => !block.isValid || !wp.blocks.getBlockType(block.name));
            if (original && invalid.length === 0) {
                wp.data.dispatch('core/block-editor').updateBlockAttributes(original.clientId, {
                    content: String(original.attributes.content) + suffix,
                });
            }
            return { count: blocks.length, invalid: invalid.map(block => block.name), editable: !!original };
        }, editText);
        assert.deepEqual(before, { count: 501, invalid: [], editable: true });
        const saved = await editor.evaluate(async () => {
            await wp.data.dispatch('core/editor').savePost();
            const store = wp.data.select('core/editor');
            return { success: store.didPostSaveRequestSucceed(), status: store.getCurrentPostAttribute('status') };
        });
        assert.deepEqual(saved, { success: true, status: 'draft' });
        await ready();
        const reopened = await editor.evaluate(suffix => {
            const flatten = block => [block, ...block.innerBlocks.flatMap(flatten)];
            const blocks = wp.data.select('core/block-editor').getBlocks().flatMap(flatten);
            return { count: blocks.length, valid: blocks.every(block => block.isValid),
                retained: blocks.some(block => String(block.attributes.content ?? '').endsWith(suffix)) };
        }, editText);
        assert.deepEqual(reopened, { count: 501, valid: true, retained: true });
        return { ...reopened, localTypography: true };
    } finally {
        await editor.close();
    }
}
try {
    const bytes = await readFile(join(fixtureRoot, 'draft-66-b.zip'));
    assert.equal(sha(bytes), fixtureHash);
    assert.deepEqual(bytes, await readFile(join(fixtureRoot, 'draft-66-c.zip')));
    owner = await admin('/customers', { name: 'Test-01' });
    client = await admin('/customers/' + owner.id + '/keys', {});
    let draft;
    if (useDashboard) {
        publisher = await boot(9493, true, publisherPath, {
            SYNDAMORPH_GATEWAY_MODE: 'legacy', SYNDAMORPH_GATEWAY_URL: gatewayRoot, SYNDAMORPH_GATEWAY_ADMIN_TOKEN: adminToken,
        });
        assert.equal(await install(publisher, 'syndamorph/syndamorph.php'), true);
        browser = await chromium.launch({ headless: true, executablePath: process.env.SM_PORTABLE_CHROMIUM });
        draft = await publishFromDashboard(browser, publisher, bytes);
        await publisher[Symbol.asyncDispose]();
        publisher = null;
    } else {
        draft = await publish('BKKGO Portable Test', 'draft-66-b.zip');
    }
    assert.equal((await fetch(origin + '/admin/v1/overview')).status, 404);
    assert.equal((await fetch(origin + '/v1/client/me')).status, 401);
    const other = await admin('/customers', { name: 'Separate client' });
    const otherKey = await admin('/customers/' + other.id + '/keys', {});
    const crossCustomer = await acquire(draft.id, otherKey.token);
    assert.ok([403, 404].includes(crossCustomer.status));
    const grant = await (await acquire(draft.id)).json();
    const oneTime = origin + '/v1/downloads/' + grant.grant;
    const granted = await fetch(oneTime);
    assert.equal(sha(Buffer.from(await granted.arrayBuffer())), fixtureHash);
    assert.equal((await fetch(oneTime)).status, 404);
    const expired = await (await acquire(draft.id)).json();
    now += 61000;
    assert.equal((await fetch(origin + '/v1/downloads/' + expired.grant)).status, 404);
    report.lease = { crossCustomer: crossCustomer.status, replay: 404, expiredGrant: 404, noCredential: 401, adminEdge: 404 };

    site = await boot(9489, true);
    const baseline = await php(site, `
        echo wp_json_encode(['wordpress'=>get_bloginfo('version'),'theme'=>get_stylesheet(),
            'plugins'=>get_option('active_plugins'),'portable'=>count(get_posts(['post_type'=>'page',
                'post_status'=>'draft','meta_key'=>'_sm_portable_identity']))]);
    `);
    assert.deepEqual(baseline.plugins, []);
    assert.equal(baseline.portable, 0);
    report.cleanSite = baseline;
    assert.equal(await install(site, unpackerPlugin), true);
    report.bundledRuntime = await runtimeProvider(site);
    assert.deepEqual(report.bundledRuntime, { ...bundledProvider, installed: [unpackerPlugin] });
    browser ??= await chromium.launch({ headless: true, executablePath: process.env.SM_PORTABLE_CHROMIUM });
    const context = await browser.newContext();
    await context.addCookies(await cookies(site));
    const page = await context.newPage();
    const toolsUrl = await connectAndRetry(page, site.serverUrl, client.token);
    await page.getByRole('cell', { name: 'BKKGO Portable Test', exact: true }).waitFor();
    report.connectionForm = { invalidKeyRejected: true, urlAndKeyRetained: true, cancelCleared: true, connected: true };
    const prerequisites = await php(site, `
        $sample=smup_import(smup_read_package());
        $legacy=is_array($sample)&&get_post_type($sample['id'])==='wp_block';
        if($legacy)wp_delete_post($sample['id'],true);
        echo wp_json_encode(['legacy'=>$legacy,'runtime'=>function_exists('SyndaMorph\\Unpacker\\Runtime\\syndamorph_runtime_components')]);
    `);
    assert.deepEqual(prerequisites, { legacy: true, runtime: true });
    report.coreOnlyLegacy = prerequisites;
    await writeCoreFixture(site, 'core-only.zip', false);
    const coreTarget = await publish('Core-only selection', 'core-only.zip', workspace);
    const coreResult = await download(site, coreTarget);
    const coreId = coreResult.items?.['pattern-core'];
    assert.ok(coreId, coreResult.error);
    assert.deepEqual((await download(site, coreTarget)).items, coreResult.items);
    await writeCoreFixture(site, 'corrupt-core.zip', true);
    const corruptTarget = await publish('Corrupt package fixture', 'corrupt-core.zip', workspace);
    const corrupt = await download(site, corruptTarget);
    assert.match(corrupt.error, /checksum check/, JSON.stringify(corrupt));
    const coreProof = await php(site, `
        $id=${coreId};
        $post=get_post($id);
        $result=['type'=>$post->post_type,'status'=>$post->post_status,
            'sync'=>get_post_meta($id,'wp_pattern_sync_status',true),
            'render'=>str_contains(render_block(parse_blocks($post->post_content)[0]),'>Portable Core-only Pattern</p>'),
            'files'=>get_option('active_plugins')];
        wp_delete_post($id,true);
        echo wp_json_encode($result);
    `);
    assert.deepEqual(coreProof, { type: 'wp_block', status: 'publish', sync: 'unsynced', render: true, files: [unpackerPlugin] });
    report.coreOnly = { ...coreProof, malformedDenied: corrupt.error };
    const rollback = await php(site, `
        add_filter('wp_insert_post_empty_content',static fn($empty,$post)=>
            $empty||($post['post_type']==='page'&&str_contains($post['post_title'],'REF-000030')),10,2);
        $result=smup_gateway_import('${draft.id}','1.0.0');
        $uploads=wp_get_upload_dir();
        echo wp_json_encode(['failed'=>is_wp_error($result),'message'=>is_wp_error($result)?$result->get_error_message():'',
            'drafts'=>count(get_posts(['post_type'=>'page','post_status'=>'draft','meta_key'=>'_sm_portable_identity'])),
            'images'=>count(get_posts(['post_type'=>'attachment','post_status'=>'inherit','numberposts'=>-1])),
            'fonts'=>count(glob($uploads['basedir'].'/syndamorph-portable/*')?:[])]);
    `);
    assert.deepEqual(rollback, { failed: true, message: 'WordPress could not save portable content.', drafts: 0, images: 0, fonts: 0 });
    report.rollback = rollback;
    await page.goto(toolsUrl);
    const draftRow = page.getByRole('row').filter({ has: page.getByRole('cell', { name: 'BKKGO Portable Test', exact: true }) });
    await draftRow.getByRole('button', { name: 'Download & Unpack' }).click();
    const itemLink = page.getByRole('link', { name: /SyndaMorph draft.*REF-000030/ });
    await itemLink.waitFor();
    const destinationId = Number(new URL(await itemLink.getAttribute('href')).searchParams.get('post'));
    assert.ok(Number.isInteger(destinationId) && destinationId > 0, 'Unpacker did not link to the imported draft');
    const imported = { items: { 'page-66': destinationId } };
    assert.deepEqual((await download(site, draft)).items, imported.items);
    await site.playground.writeFile('/tmp/draft-66-reference.zip', bytes);
    const document = await php(site, `
        $id=${destinationId};
        $post=get_post($id);
        $patterns=get_posts(['post_type'=>'wp_block','post_status'=>'any','numberposts'=>-1]);
        $attachments=get_posts(['post_type'=>'attachment','post_status'=>'inherit','numberposts'=>-1]);
        $blocks=parse_blocks($post->post_content);
        $count=static function(array $blocks)use(&$count):int{
            return array_sum(array_map(static fn($b)=>$b['blockName']===null?0:1+$count($b['innerBlocks']),$blocks));
        };
        $reference=new ZipArchive();
        $reference->open('/tmp/draft-66-reference.zip',ZipArchive::RDONLY);
        $manifest=json_decode($reference->getFromName('manifest.json'),true);
        $original=$reference->getFromName('items/page-66.blocks.html');
        $reference->close();
        $reverse=array();
        $imageIds=array();
        foreach($manifest['media'] as $asset){
            $expected=substr($asset['path'],7,64);
            foreach($attachments as $attachment){
                if(hash_file('sha256',get_attached_file($attachment->ID))===$expected){
                    $reverse[wp_get_attachment_url($attachment->ID)]=$asset['sourceUrl'];
                    $imageIds[$attachment->ID]=$asset['sourceId'];
                    break;
                }
            }
        }
        $restored=strtr($post->post_content,$reverse);
        $restored=preg_replace_callback('/(wp-image-|"id":|"logoId":)([0-9]+)(?![0-9])/u',
            static fn($m)=>$m[1].($imageIds[(int)$m[2]]??$m[2]),$restored);
        echo wp_json_encode(['status'=>$post->post_status,'count'=>$count($blocks),'patterns'=>count($patterns),
            'attachments'=>count($attachments),'roots'=>array_column(array_filter($blocks,static fn($b)=>$b['blockName']!==null),'blockName'),
            'regions'=>$manifest['items'][0]['regions'],'sourceHash'=>hash('sha256',$original),
            'lossless'=>count($imageIds)===6&&$restored===serialize_blocks(parse_blocks($original)),
            'preview'=>get_preview_post_link($post)]);
    `);
    await site.playground.unlink('/tmp/draft-66-reference.zip');
    assert.equal(document.status, 'draft');
    assert.equal(document.count, 501);
    assert.equal(document.patterns, 0);
    assert.equal(document.attachments, 6);
    assert.equal(document.regions, 16);
    assert.equal(document.sourceHash, exportedBlockHash);
    assert.ok(document.lossless, 'Saved block serialization diverged outside the attachment bindings');
    assert.equal(document.roots.length, 17); // One of the 16 approved placements contains two top-level blocks.
    report.install = document;
    console.log('Draft 66 crossed the Gateway and installed as 16 regions and 501 blocks in Playground.');

    const source = await context.newPage();
    const sourceHtml = await readFile(join(fixtureRoot, 'draft-66-source.html'));
    const sourceURL = 'http://localhost:8085/portable-draft-66-reference';
    await source.route(sourceURL, route => route.fulfill({ contentType: 'text/html', body: sourceHtml }));
    page.on('pageerror', error => console.warn('Page error:', error.message));
    for (const width of [375, 600, 768, 781, 782, 1023, 1024, 1180, 1279, 1280, 1440, 1920]) {
        const [output, expected] = await Promise.all([
            frontendFacts(page, document.preview, width),
            frontendFacts(source, sourceURL, width),
        ]);
        assert.equal(output.roots, 17);
        assert.ok(output.width <= width, 'Unexpected page overflow at ' + width);
        assert.deepEqual(output.images, expected.images, 'Image or alt text mismatch at ' + width);
        assert.ok(output.fonts.length > 0, 'No local font loaded at ' + width);
        if (width === 1440) {
            assert.ok(output.hero.wordpressClass && expected.hero.wordpressClass && output.hero.portableClass);
            assert.notEqual(output.hero.wordpressClass, expected.hero.wordpressClass, 'Destination must generate a different layout class');
            assert.equal(output.hero.direction, 'column');
            assert.deepEqual(output.hero.children, expected.hero.children, 'Desktop hero copy moved under different theme defaults');
        }
        const maxDelta = Math.max(...output.boxes.flatMap((box, index) => box.map((value, metric) => Math.abs(value - expected.boxes[index][metric]))));
        (report.viewports ??= {})[width] = { output, expected, maxDelta };
        if ([375, 768, 1440, 1920].includes(width)) {
            const [savedPixels, sourcePixels] = await Promise.all([
                page.screenshot({ path: join(workspace, 'draft-' + width + '.png'), fullPage: true }),
                source.screenshot({ path: join(workspace, 'source-' + width + '.png'), fullPage: true }),
            ]);
            const paint = await comparePaint(page, sourcePixels, savedPixels);
            report.viewports[width].paint = paint;
            assert.ok(paint.difference <= 0.0075 && paint.heightDelta <= 2,
                'Full-page paint exceeded the portability tolerance at ' + width + ' px: ' + JSON.stringify(paint));
        }
        assert.ok(maxDelta <= 2, 'Region geometry changed at ' + width + ' by ' + maxDelta + ' px');
    }
    await source.close();
    console.log('Preview matched the original region geometry and local media.');
    report.interactions = await exercise(page, document.preview);
    report.editor = await editAndReload(site, context, destinationId);
    const headerPackage = await publish('Recorded Header only', 'draft-66-header.zip');
    const header = await download(site, headerPackage);
    assert.ok(header.items?.['pattern-223'], header.error);
    const patternsPackage = await publish('Two explicitly selected Patterns', 'draft-66-patterns.zip');
    const patterns = await download(site, patternsPackage);
    assert.deepEqual(Object.keys(patterns.items ?? {}).sort(), ['pattern-223', 'pattern-254'], patterns.error);
    assert.equal(patterns.items['pattern-223'], header.items['pattern-223']);
    const mixedPackage = await publish('Draft with two selected Patterns', 'draft-66-mixed.zip');
    const mixed = await download(site, mixedPackage);
    assert.deepEqual(mixed.items, { 'page-66': destinationId, ...patterns.items }, mixed.error);
    const patternProof = await php(site, `
        $patterns=get_posts(['post_type'=>'wp_block','post_status'=>'publish','meta_key'=>'_sm_portable_identity','numberposts'=>-1]);
        $types=array_map(static fn($p)=>array_values(array_column(array_filter(parse_blocks($p->post_content),
            static fn($b)=>$b['blockName']!==null),'blockName')),$patterns);
        $rendered=render_block(parse_blocks(get_post(${patterns.items['pattern-223']})->post_content)[0]);
        echo wp_json_encode(['types'=>$types,'unsynced'=>array_map(static fn($p)=>get_post_meta($p->ID,'wp_pattern_sync_status',true),$patterns),
        'headerRendered'=>str_contains($rendered,'data-sm-header-logo'),
            'images'=>count(get_posts(['post_type'=>'attachment','post_status'=>'inherit','numberposts'=>-1]))]);
    `);
    assert.deepEqual(patternProof.types.flat().sort(), ['syndamorph/recorded-header', 'syndamorph/recorded-newsletter']);
    assert.deepEqual(patternProof.unsynced, ['unsynced', 'unsynced']);
    assert.ok(patternProof.headerRendered);
    assert.equal(patternProof.images, 6);
    const patternPreview = await php(site, `
        $ids=[${patterns.items['pattern-223']},${patterns.items['pattern-254']}];
        $content=implode("\n\n",array_map(static fn($id)=>get_post($id)->post_content,$ids));
        $post=wp_insert_post(wp_slash(['post_type'=>'page','post_status'=>'draft',
            'post_title'=>'Unsynced Pattern proof','post_content'=>$content]),true);
        echo wp_json_encode(is_wp_error($post)?['error'=>$post->get_error_message()]:['url'=>get_preview_post_link($post)]);
    `);
    assert.ok(patternPreview.url, patternPreview.error);
    await page.setViewportSize({ width: 1440, height: 980 });
    assert.equal((await page.goto(patternPreview.url)).status(), 200);
    await page.locator('[data-sm-header]').waitFor();
    await page.locator('.sm-newsletter-trigger').click();
    assert.equal(await page.locator('.sm-newsletter-trigger').getAttribute('aria-expanded'), 'true');
    const copiedFonts = await page.evaluate(async () => {
        await document.fonts.ready;
        return [...document.fonts].filter(face => face.status === 'loaded').map(face => face.family).sort();
    });
    assert.ok(copiedFonts.some(name => name.includes('Beausite Classic')));
    assert.ok(copiedFonts.some(name => name.includes('Beausite Grand')));
    report.selections = { header: header.items, patterns: patterns.items, mixed: mixed.items, ...patternProof, copiedFonts };
    await admin('/customers/' + owner.id + '/leases/' + draft.lease.id, { status: 'revoked' }, 'PATCH');
    assert.equal((await acquire(draft.id)).status, 403);
    assert.match((await download(site, draft)).error, /not leased/);
    report.lease.revokedLease = 403;
    now += 61 * 60 * 1000;
    assert.equal((await acquire(mixedPackage.id)).status, 403);
    report.lease.expiredLease = 403;
    const guest = await fetch(document.preview, { redirect: 'manual' });
    assert.ok(!guest.ok || !(await guest.text()).includes('id="syndamorph-page"'), 'An anonymous request received the draft.');
    await page.goto(toolsUrl);
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: 'Disconnect' }).click();
    await page.locator('#smup-gateway-connect').waitFor();
    report.afterDisconnect = await exercise(page, document.preview);
    // An upgraded client may still have the old standalone Runtime active.
    await cp(runtime, join(pluginsPath, 'syndamorph-runtime'), { recursive: true });
    assert.equal(await install(site, runtimePlugin), true);
    const coexistence = await runtimeProvider(site);
    const both = [runtimePlugin, unpackerPlugin];
    assert.deepEqual(coexistence, { file: runtimePlugin, block: true, active: both, installed: both });
    assert.equal(await php(site, `deactivate_plugins(['${runtimePlugin}']);
        echo wp_json_encode(!is_plugin_active('${runtimePlugin}'));`), true);
    const fallback = await runtimeProvider(site);
    assert.deepEqual(fallback, { ...bundledProvider, installed: both });
    report.migration = { coexistence, fallback, interactions: await exercise(page, document.preview) };
    await context.close();
    await site[Symbol.asyncDispose]();
    site = null;
    await close(edge);
    await close(gatewayServer);
    site = await boot(9489, false);
    const reopened = await php(site, `
        $post=get_post(${destinationId});
        echo wp_json_encode(['status'=>$post->post_status,
            'edit'=>str_contains($post->post_content,'[Portable edit verification]'),
            'httpBlocked'=>defined('WP_HTTP_BLOCK_EXTERNAL')&&WP_HTTP_BLOCK_EXTERNAL,
            'active'=>array_values(get_option('active_plugins'))]);
    `);
    assert.deepEqual(reopened, { status: 'draft', edit: true, httpBlocked: true, active: [unpackerPlugin] });
    const offline = await browser.newContext();
    await offline.route('**/*', route => new URL(route.request().url()).origin === new URL(site.serverUrl).origin
        ? route.continue() : route.abort());
    await offline.addCookies(await cookies(site));
    const offlinePage = await offline.newPage();
    const offlineFacts = await frontendFacts(offlinePage, document.preview, 1440);
    assert.equal(offlineFacts.roots, 17);
    assert.deepEqual(offlineFacts.images, report.viewports[1440].output.images);
    assert.deepEqual(offlineFacts.fonts, report.viewports[1440].output.fonts);
    report.reopenedOffline = { ...reopened, interactions: await exercise(offlinePage, document.preview) };
} finally {
    await writeFile(evidence, JSON.stringify(report, null, 2));
    console.log('Evidence folder: ' + workspace);
    if (browser) await browser.close();
    if (publisher) await publisher[Symbol.asyncDispose]();
    if (site) await site[Symbol.asyncDispose]();
    if (edge.listening) await close(edge);
    if (gatewayServer.listening) await close(gatewayServer);
}
