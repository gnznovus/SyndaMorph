# Gutenberg second opinion: local Developer diagnostic

Use this to investigate a native Button typography discrepancy. It is not a production
tool grant, fallback, conversion backend, or approval. Keep the original archived
job, plan, and quality decision unchanged. Run only against a local Docker checkout.
No provider, publication, WordPress drafts, or History writes are involved.

Use a Node version supported by Block Runner 1.0.1 (e.g. Node 22.23.4). Install the
pinned dependency in a disposable directory outside the checkout; no lifecycle
scripts or production dependencies are required.

```powershell
$tools = Join-Path $env:TEMP 'syndamorph-block-runner-1.0.1'
npm install --prefix $tools --ignore-scripts --no-audit --no-fund --save-exact block-runner@1.0.1
./scripts/gutenberg-second-opinion.ps1 -Sequence 118 -ButtonId hero-cta -FontSlug manrope `
  -BlockRunner (Join-Path $tools 'node_modules/block-runner')
```

Pass -Node with an absolute path if the installed Node is older. The tool accepts
a local fragment link with a unique text and destination and an installed font slug.
It asks Block Runner to serialize the archived Button's Gutenberg attributes twice:
unchanged, then with the explicit preset. It substitutes only that Button into
disposable copies of the same archived tree and uses the local WordPress preview
and Chromium to measure the computed family and width at 1440/768/375 px.

Interpretation: require baselineReproduced before drawing conclusions. If
mismatchReproduced and candidateMatchesReference are true and SyndaMorph rejects
the explicit preset, the evidence points to a SyndaMorph compiler/schema gap for
this field on this host. If the control doesn't reproduce, the comparison is
inconclusive. This does not prove whole-page fidelity, editor save/reopen,
compatibility on another host, or that the existing candidate passed. Do not use
alternate markup as delivery or upgrade the job. Investigate the smallest patch in
SyndaMorph's own compiler separately.
