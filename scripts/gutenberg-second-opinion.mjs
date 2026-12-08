// Local Developer diagnostic only. No WordPress writes or production integration.
import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

const [, , dependencyDir, inputPath, buttonId, fontSlug] = process.argv;
if (!dependencyDir || !inputPath || !/^[a-z0-9_.-]{1,100}$/i.test(buttonId ?? '') ||
    !/^[a-z0-9-]{1,48}$/.test(fontSlug ?? '')) {
  throw Error('Usage: node scripts/gutenberg-second-opinion.mjs <Block Runner package dir> <local replay JSON> <button ID> <installed font slug>');
}
const root = resolve(dependencyDir);
const pkg = JSON.parse(readFileSync(resolve(root, 'package.json'), 'utf8'));
if (pkg.name !== 'block-runner' || pkg.version !== '1.0.1') throw Error('Expected the approved local Block Runner 1.0.1 package.');

const data = readFileSync(inputPath === '-' ? 0 : inputPath);
if (data.length > 512000) throw Error('Replay input exceeds the diagnostic bound.');
const doc = JSON.parse(data.toString('utf8').trim());
if (typeof doc.content !== 'string' || doc.content.length > 120000 ||
    !Array.isArray(doc.plan?.blocks) || !Array.isArray(doc.buttons)) throw Error('Expected a local SyndaMorph archive export.');

const sha256 = createHash('sha256').update(doc.content).digest('hex');
const find = nodes => nodes.flatMap(n => [n, ...(Array.isArray(n.children) ? find(n.children) : [])]);
const matchedNodes = find(doc.plan.blocks).filter(n => n.id === buttonId && n.type === 'button');
if (matchedNodes.length !== 1) throw Error('Button ID absent or ambiguous.');
const [n] = matchedNodes;
if (typeof n.text !== 'string' || !n.text || n.text.length > 240 || !/^#[a-z][\w-]{0,100}$/i.test(n.href)) {
  throw Error('Only a plain button label and a local fragment are supported in this probe.');
}
const matches = doc.buttons.filter(x => x.text === n.text && x.href === n.href);
if (matches.length !== 1 || !matches[0].attrs || typeof matches[0].attrs !== 'object') {
  throw Error('The rendered button could not be bound uniquely to serialized attributes.');
}

const { realize } = await import(pathToFileURL(resolve(root, 'dist/index.js')));
const attrs = matches[0].attrs;
const probe = async requested => {
  const block = { block: 'core/button', text: n.text, url: n.href,
    attrs: requested ? { ...attrs, fontFamily: requested } : attrs };
  const report = await realize(JSON.stringify({ blocks: [{ block: 'core/buttons', children: [block] }] }),
    { isolateConfig: true, strict: true });
  const markup = report.output;
  if (typeof markup !== 'string' || markup.length > 24000) throw Error('Invalid or oversized Block Runner output.');
  return { requested, ok: report.ok, summary: report.summary, markup };
};
const baseline = await probe(null);
const candidate = await probe(fontSlug);
console.log(JSON.stringify({ advisoryOnly: true, tool: 'block-runner', version: pkg.version,
  contentSha256: sha256, buttonId, baseline, candidate }));
