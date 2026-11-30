'use strict';
const fs = require('node:fs');
const { open } = require('node:fs/promises');
const path = require('node:path');
const { createHash, randomUUID } = require('node:crypto');
const { AccessError } = require('./core');
const { maxZipSize, validatePortableZip } = require('./portable-zip');

function createArtifactUpload(gateway, artifactDir) {
    let busy = false;
    return async function upload(req, customerId, packageId, version) {
        if (req.headers['content-type'] !== 'application/zip') throw new AccessError(415, 'zip_required');
        const length = Number(req.headers['content-length']);
        if (!Number.isSafeInteger(length) || length < 1) throw new AccessError(400, 'invalid_upload_size');
        if (length > maxZipSize) throw new AccessError(413, 'artifact_too_large');
        const expected = req.headers['x-syndamorph-artifact-sha256'];
        if (typeof expected !== 'string' || !/^[0-9a-f]{64}$/.test(expected)) throw new AccessError(400, 'invalid_upload_digest');
        gateway.checkPublication(customerId, packageId, version);
        if (busy) throw new AccessError(429, 'upload_busy');
        busy = true;
        const id = randomUUID();
        const staging = path.join(artifactDir, '.' + id + '.upload');
        const storageKey = id + '.zip';
        const destination = path.join(artifactDir, storageKey);
        let staged = false;
        let linked = false;
        let published = false;
        try {
            const handle = await open(staging, 'wx', 0o600);
            staged = true;
            const digest = createHash('sha256');
            let size = 0;
            try {
                req.setTimeout(20_000, () => req.destroy());
                for await (const chunk of req) {
                    if ((size += chunk.length) > length) throw new AccessError(413, 'invalid_upload_size');
                    digest.update(chunk);
                    await handle.writeFile(chunk);
                }
                await handle.sync();
            } finally {
                await handle.close();
            }
            const sha256 = digest.digest('hex');
            if (size !== length || sha256 !== expected) throw new AccessError(400, 'artifact_integrity_mismatch');
            try {
                await validatePortableZip(staging);
            } catch {
                throw new AccessError(422, 'invalid_portable_zip');
            }
            // Link exclusively before making the version visible, and undo the link if the registry write fails.
            fs.linkSync(staging, destination);
            linked = true;
            const row = gateway.publishVersion(customerId, packageId, { version, sha256, size, storageKey });
            published = true;
            return { version: row.version, sha256: row.sha256, size: row.size, status: row.status, publishedAt: row.publishedAt };
        } finally {
            busy = false;
            if (staged) fs.rmSync(staging, { force: true });
            if (linked && !published) fs.rmSync(destination, { force: true });
        }
    };
}

module.exports = { createArtifactUpload };
