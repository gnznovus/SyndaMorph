const { createHash } = require('node:crypto');
const { crc32 } = require('node:zlib');

const hash = bytes => createHash('sha256').update(bytes).digest('hex');

function zip(entries) {
    const files = [];
    const directory = [];
    let offset = 0;
    for (const [name, contents] of entries) {
        const filename = Buffer.from(name);
        const bytes = Buffer.from(contents);
        const local = Buffer.alloc(30);
        local.writeUInt32LE(0x04034b50);
        local.writeUInt16LE(20, 4);
        local.writeUInt32LE(crc32(bytes), 14);
        local.writeUInt32LE(bytes.length, 18);
        local.writeUInt32LE(bytes.length, 22);
        local.writeUInt16LE(filename.length, 26);
        const central = Buffer.alloc(46);
        central.writeUInt32LE(0x02014b50);
        central.writeUInt16LE(20, 4);
        local.copy(central, 6, 4, 30);
        central.writeUInt32LE(offset, 42);
        files.push(local, filename, bytes);
        directory.push(central, filename);
        offset += local.length + filename.length + bytes.length;
    }
    const end = Buffer.alloc(22);
    end.writeUInt32LE(0x06054b50);
    end.writeUInt16LE(entries.length, 8);
    end.writeUInt16LE(entries.length, 10);
    end.writeUInt32LE(directory.reduce((size, part) => size + part.length, 0), 12);
    end.writeUInt32LE(offset, 16);
    return Buffer.concat([...files, ...directory, end]);
}

function portableFixture({ badHash = false, extra = [], nativeStyle, fontRequirements } = {}) {
    const path = 'items/pattern-smoke.blocks.html';
    const content = '<!-- wp:paragraph --><p>Gateway portable smoke</p><!-- /wp:paragraph -->';
    const manifest = {
        schema: 2, type: 'wordpress-portable-content', components: {}, media: {},
        files: { [path]: { kind: 'blocks', bytes: Buffer.byteLength(content), sha256: badHash ? '0'.repeat(64) : hash(content) } },
        items: [{ id: 'pattern-smoke', kind: 'pattern', title: 'Gateway portable smoke', slug: 'gateway-portable-smoke',
            content: path, blocks: 1, regions: null, canvas: 'native', style: null }],
    };
    if (fontRequirements !== undefined) manifest.fontRequirements = fontRequirements;
    if (nativeStyle) {
        const style = 'items/pattern-smoke.css';
        manifest.items[0].style = style;
        manifest.components['native-layout'] = 1;
        manifest.files[style] = { kind: 'style', bytes: Buffer.byteLength(nativeStyle), sha256: hash(nativeStyle) };
        extra = [...extra, [style, nativeStyle]];
    }
    return zip([['manifest.json', JSON.stringify(manifest)], [path, content], ...extra]);
}

module.exports = { portableFixture, hash };
