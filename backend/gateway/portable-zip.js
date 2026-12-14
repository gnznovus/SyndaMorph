'use strict';
const { createHash } = require('node:crypto');
const { crc32 } = require('node:zlib');
const yauzl = require('yauzl');

const maxZipSize = 25 * 1024 * 1024;
const maxExpandedSize = 32 * 1024 * 1024;
const digest = /^[a-f0-9]{64}$/;
const itemId = /^[a-z][a-z0-9-]{0,63}$/;
const object = value => !!value && typeof value === 'object' && !Array.isArray(value);
const hasKeys = (value, names) => object(value) && Object.keys(value).length === names.length &&
    names.every(key => Object.hasOwn(value, key));
function requireValid(valid) {
    if (!valid) throw new Error('Invalid portable ZIP');
}
function kindFor(name) {
    if (/^items\/[a-z][a-z0-9-]{0,63}\.blocks\.html$/.test(name)) return 'blocks';
    if (/^items\/[a-z][a-z0-9-]{0,63}\.css$/.test(name)) return 'style';
    if (/^assets\/[a-f0-9]{64}\.(?:png|jpe?g|webp|gif|avif)$/.test(name)) return 'image';
    if (/^assets\/[a-f0-9]{64}\.(?:woff2?|ttf|otf)$/.test(name)) return 'font';
    return null;
}
const limits = { blocks: 2097152, style: 524288, image: 8388608, font: 1048576, manifest: 65536 };
const text = new TextDecoder('utf-8', { fatal: true });
const fontFamily = '"[A-Za-z0-9][A-Za-z0-9 ._-]{0,63}"';
const fontFace = String.raw`@font-face\{font-family:${fontFamily};font-style:(?:normal|italic);font-weight:[0-9]{1,4}(?: [0-9]{1,4})?;` +
    String.raw`src:url\(sm-asset:assets/[a-f0-9]{64}\.(?:woff2?|ttf|otf)\) format\("(?:woff2?|truetype|opentype)"\)\}`;
const fontAlias = String.raw`\.has-[a-z][a-z0-9-]{0,63}-font-family\{font-family:${fontFamily},system-ui,sans-serif!important\}`;
const nativeTypography = new RegExp(fontFace + '|' + fontAlias, 'g');

async function readEntry(zip, entry, keepText) {
    const stream = await zip.openReadStreamPromise(entry);
    const hash = createHash('sha256');
    const chunks = [];
    let checksum = 0;
    for await (const chunk of stream) {
        hash.update(chunk);
        checksum = crc32(chunk, checksum);
        if (keepText) chunks.push(chunk);
    }
    requireValid(checksum === entry.crc32);
    return { sha256: hash.digest('hex'), content: keepText ? text.decode(Buffer.concat(chunks)) : null };
}

/** Validate the portable envelope without extracting files or interpreting Gutenberg. */
async function validatePortableZip(filename) {
    const zip = await yauzl.openPromise(filename, { autoClose: false, strictFileNames: true, validateEntrySizes: true });
    try {
        requireValid(zip.entryCount >= 2 && zip.entryCount <= 161);
        let expanded = 0;
        const entries = new Map();
        for await (const entry of zip.eachEntry()) {
            const name = entry.fileName;
            const kind = name === 'manifest.json' ? 'manifest' : kindFor(name);
            const fileType = (entry.externalFileAttributes >>> 16) & 0o170000;
            requireValid(kind && !entries.has(name) && (fileType === 0 || fileType === 0o100000) &&
                !(entry.generalPurposeBitFlag & 1) && [0, 8].includes(entry.compressionMethod) &&
                entry.uncompressedSize > 0 && entry.uncompressedSize <= limits[kind] &&
                (expanded += entry.uncompressedSize) <= maxExpandedSize);
            entries.set(name, entry);
        }
        requireValid(entries.has('manifest.json'));
        const { content } = await readEntry(zip, entries.get('manifest.json'), true);
        const manifest = JSON.parse(content);
        entries.delete('manifest.json');
        const keys = ['schema', 'type', 'items', 'files', 'media', 'components'];
        if (Object.hasOwn(manifest, 'fontRequirements')) keys.push('fontRequirements');
        requireValid(hasKeys(manifest, keys) &&
            manifest.schema === 2 && manifest.type === 'wordpress-portable-content' &&
            Array.isArray(manifest.items) && manifest.items.length > 0 && manifest.items.length <= 40 &&
            object(manifest.files) && Object.keys(manifest.files).length === entries.size &&
            object(manifest.media) && object(manifest.components) && Object.keys(manifest.components).length <= 20);
        for (const [name, version] of Object.entries(manifest.components)) {
            requireValid(itemId.test(name) && Number.isSafeInteger(version) && version > 0);
        }
        const fonts = manifest.fontRequirements ?? {};
        const seenFonts = new Set();
        requireValid(!Object.hasOwn(manifest, 'fontRequirements') ||
            (object(manifest.fontRequirements) && Object.keys(fonts).length > 0 && Object.keys(fonts).length <= 64));
        for (const [path, face] of Object.entries(fonts)) {
            requireValid(hasKeys(face, ['family', 'style', 'weight']) &&
                typeof face.family === 'string' && /^[A-Za-z0-9][A-Za-z0-9 ._-]{0,63}$/.test(face.family) &&
                ['normal', 'italic'].includes(face.style) && typeof face.weight === 'string' &&
                /^(?:[1-9][0-9]{0,2}|1000)(?: (?:[1-9][0-9]{0,2}|1000))?$/.test(face.weight));
            const [min, max] = face.weight.split(' ').map(Number);
            requireValid((max === undefined || min < max) && !entries.has(path) &&
                path === 'assets/' + createHash('sha256').update([face.family, face.style, face.weight].join('\n')).digest('hex') + '.woff2');
        }
        const styles = new Map();
        for (const [name, entry] of entries) {
            const metadata = manifest.files[name];
            const kind = kindFor(name);
            requireValid(hasKeys(metadata, ['kind', 'bytes', 'sha256']) && kind === metadata.kind &&
                entry.uncompressedSize === metadata.bytes && typeof metadata.sha256 === 'string' && digest.test(metadata.sha256) &&
                (!name.startsWith('assets/') || name.slice(7, 71) === metadata.sha256));
            const file = await readEntry(zip, entry, kind === 'style' || kind === 'blocks');
            requireValid(file.sha256 === metadata.sha256);
            if (kind === 'blocks') requireValid(/<!--\s+wp:[a-z0-9-]+/.test(file.content));
            if (kind === 'style') styles.set(name, file.content);
        }
        const requested = new Set();
        const ids = new Set();
        for (const item of manifest.items) {
            requireValid(hasKeys(item, ['id', 'kind', 'title', 'slug', 'content', 'blocks', 'regions', 'canvas', 'style']) &&
                typeof item.id === 'string' && itemId.test(item.id) && !ids.has(item.id) && ['page', 'pattern'].includes(item.kind) &&
                typeof item.title === 'string' && item.title.trim() && Buffer.byteLength(item.title) <= 512 &&
                typeof item.slug === 'string' && /^[a-z0-9][a-z0-9-]{0,99}$/.test(item.slug) &&
                Number.isSafeInteger(item.blocks) && item.blocks > 0 && item.blocks <= 5000 &&
                (item.regions === null || (Number.isSafeInteger(item.regions) && item.regions > 0 && item.regions <= item.blocks)) &&
                ['native', 'production-v1'].includes(item.canvas) &&
                (item.canvas === 'native' || (item.kind === 'page' && item.style !== null)) &&
                item.content === 'items/' + item.id + '.blocks.html' && entries.has(item.content));
            ids.add(item.id);
            requested.add(item.content);
            if (item.style === null) continue;
            requireValid(item.style === 'items/' + item.id + '.css' && styles.has(item.style));
            requested.add(item.style);
            const css = styles.get(item.style);
            if (item.canvas === 'native') requireValid(css.replace(nativeTypography, '').trim() === '');
            requireValid(!/[\\\x00-\x08\x0b\x0c\x0e-\x1f]|<\s*[/!a-z]|\/\*|(?:https?|data|javascript)\s*:|(?:image-set|src|image|expression)\s*\(/i.test(css));
            const unmatched = css.replace(/(?<![\w-])url\s*\(([^)]*)\)/gi, (_, url) => {
                const asset = url.slice('sm-asset:'.length);
                requireValid(url.startsWith('sm-asset:') && ['image', 'font'].includes(kindFor(asset)));
                if (Object.hasOwn(fonts, asset)) {
                    const face = fonts[asset];
                    requireValid(css.includes('@font-face{font-family:"' + face.family + '";font-style:' + face.style +
                        ';font-weight:' + face.weight + ';src:url(' + url + ') format("woff2")}'));
                    seenFonts.add(asset);
                } else {
                    requireValid(entries.has(asset));
                    requested.add(asset);
                }
                return '';
            });
            requireValid(!/(?<![\w-])url\s*\(/i.test(unmatched) && !/@(?!media\b|supports\b|font-face\b|keyframes\b|container\b)/i.test(css));
        }
        const urls = new Set();
        for (const [id, media] of Object.entries(manifest.media)) {
            requireValid(hasKeys(media, ['sourceId', 'sourceUrl', 'path', 'alt']) &&
                Number.isSafeInteger(media.sourceId) && media.sourceId > 0 && id === 'media-' + media.sourceId &&
                typeof media.sourceUrl === 'string' && media.sourceUrl.length <= 2048 &&
                /^https?:\/\/[^/\s@]+\/[^\s?#"<>]+$/.test(media.sourceUrl) && !urls.has(media.sourceUrl) &&
                typeof media.alt === 'string' && Buffer.byteLength(media.alt) <= 512 &&
                typeof media.path === 'string' && kindFor(media.path) === 'image' && entries.has(media.path));
            urls.add(media.sourceUrl);
            requested.add(media.path);
        }
        requireValid(requested.size === entries.size && seenFonts.size === Object.keys(fonts).length);
    } finally {
        zip.close();
    }
}

module.exports = { validatePortableZip, maxZipSize };
