# GEN-000053 agent evidence and dispute recovery

The December 2 archive ended in `needs_review` with `design_dispute_review`. Its exact reference SHA-256 was `b2ee5ef43bbf337d5ac08e2ebbee30b7ab999cb6bb32638729252bf4902d2d6f`. The original export SHA-256 was `dc7a09aedaf9c6073a707549b2e680299ed3a253894094b7c68576f4f127168f`.

Replaying those bytes against the prior plugin and a compatible Chromium renderer returned a visible Tab focus indicator for the CTA at 1440, 768 and 375 CSS px. The original review and diagnostic projections omitted the keyboard observations, and the tool catalog exposed only unfocused style observations for this question. The exact authored focus rule was present. The dispute also took a direct escalation path without the existing three-specialist rebase.

## Evidence contract

The shared projection registers DOM, computed styles, geometry, accessibility audit, keyboard interaction, and registered behavior observations. Runtime projections carry the inspected artifact hash and renderer build. Each viewport includes a channel version, observation location, availability, and coverage. Bounds for model context, row counts and excerpts use the production settings registry. Projection truncation and incomplete input are explicit. An incomplete projection cannot establish that a target is absent. Existing separate layout comparisons and specialized QA receipts remain authoritative for their scope.

The existing `playwright.inspect` tool supports `query.channels`, for example `["keyboard"]`, with the usual width, optional simple selector, and cache mode. Keyboard evidence comes from observed Tab navigation. Some old renderer proofs cannot be uniquely associated with a targeted DOM element; the channel reports partial coverage in that case. A focus indicator observation alone does not certify contrast or complete accessibility. Registered behavior evidence represents tests already run for the artifact. Unsupported or unmeasured behaviors are reported as unavailable.

The read-only `artifact.source` tool accepts a server-owned `reference`, native preview, or compiled `plan` when the current stage grants access to it. Request an exact `query.needle`, `offset`, or bounded `length`. The response gives the artifact SHA-256, source byte length, half-open excerpt offsets, coverage, and the result of the complete exact-literal search. Source proof establishes authored bytes. Runtime claims require the applicable runtime channel. Supplied artifact hashes and renderer builds must match the current authority. Tools retain their existing role permissions, cache and execution budgets.

## Dispute and replay

Design escalation shares the existing bounded Boss/Designer/Developer rebase. The retained reference, authorized work order and recorded evidence are pinned. Recovered diagnostic evidence becomes part of the owner reassessment and subsequent requirement ledger. The meeting is advisory and only the Boss can issue the fresh decision. An interrupted browser or model operation retains its infrastructure or execution status. A genuinely failed measured focus requirement still blocks design approval.

The [reduced exact archive fixture](../tests/fixtures/gen-000053-evidence.json) retains the original reference and historical decisions. The regression runs real WordPress and Chromium with controlled specialist responses. It deliberately replays the archived unsupported change request, proves the exact source and observed behavior are available, exercises the real dispute and rebase workflow, and verifies that the fresh owner response reaches Developer with the same reference bytes. Separate negative fixtures cover unreachable controls, missing indicators, stale bindings, unavailable capabilities, incomplete projections and bounded requests. The original archive remains historical. Controlled responses do not establish a live-model approval.

Run the branch's `MVP autonomous pipeline checks` or use a disposable Compose WordPress and renderer stack.

```sh
docker compose cp tests/fixtures/gen-000053-evidence.json wordpress:/tmp/gen-000053-evidence.json
docker compose exec -T wordpress php < tests/evidence-replay-wordpress.php
```

The plugin change uses the existing Protocol 2 renderer with keyboard-focus capability v1 introduced for GEN-051. On a shared backend, the hosted renderer must already serve that capability end to end.
