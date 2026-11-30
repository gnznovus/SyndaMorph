# Playground-only shared backend runtime integration

This is an opt-in branch overlay against `feat/secure-gateway-leasing-v1`. WordPress owns the original Production Team, adaptive repair, Gutenberg compiler, QA decisions, persistence and history. The shared bridge conditionally routes provider model discovery, settings, generation and Protocol v2 renderer operations.

## Safety / scope

- This branch is **not** merged into `main` or `feat/secure-gateway-leasing-v1`, is not a GitHub release, does not bump the original plugin version, and must not be delivered through the updater.
- When `SYNDAMORPH_SHARED_BACKEND_ENABLED` is undefined or `false`, the original implementation remains the default. The source code at the provider boundary is otherwise unchanged.
- Provider credentials **never** need to be entered into the WordPress SyndaMorph AI Integration screen. Backend has the Anthropic credential; WordPress holds only a consumer-scoped backend key.
- The WordPress UI still has the original provider-connection controls and description; those are not yet redesigned for remote mode. Do not enter an Anthropic key there during shared-backend testing.
- The separate generic backend currently enforces one **consumer-month reservation** and per-request budget, independently from SyndaMorph's 80% job cutoff. Requests can be rejected for an exhausted allowance.
- The original renderer/inspection services are still required for the native Gutenberg AI Team; this branch does **not** replace the full production renderer with the generic POC's restricted HTML inspector.
- This branch has not yet passed live end-to-end SyndaMorph job testing on Playground. No automatic retry of paid calls.

## Manual Playground install (no wp-config edit)

1. Back up the existing Playground SyndaMorph plugin directory and database.
2. Download the `syndamorph-playground-direct-install` artifact from the passing `Shared backend Playground integration` workflow. Its downloaded artifact ZIP is the direct WordPress plugin ZIP (root `syndamorph/`); do not unzip another layer.
3. Install/replace SyndaMorph **only on playground.syndacast.com**.
4. Open **SyndaMorph → AI Integration**. The migrated **Shared AI Backend** connection screen has replaced the old Anthropic API key form.
5. Paste the already-issued `syndamorph_wp` *consumer key*, click **Save & Connect**, then confirm read-only provider, model and budget display. The backend URL is pinned to `https://poc.syndacast.com` and cannot be changed from this POC UI.
6. The credential is encrypted with existing WordPress auth salts and persisted server-side in non-autoloaded WordPress options. It is not sent back to the browser, embedded into page HTML, or exposed through REST. The user must have `manage_options` and an admin nonce to change it.
7. Use **Disconnect** to disable routing and delete the stored consumer key. When disabled, provider generation reverts to the original local adapter; the migrated Playground configuration screen remains available so the consumer can reconnect.

Existing `SYNDAMORPH_SHARED_BACKEND_*` wp-config constants are accepted for backwards compatibility and take precedence over saved options when present. If defined, remove or update those constants before expecting UI changes to override them.

## Original Protocol v2 renderer migration

The standalone generic Chromium POC was insufficient for the original Production Team. This branch now forwards the original renderer's `/healthz`, `/inspect`, `/compare`, `/crop`, `/render` and all supported `/check-*` tools through `/api/capabilities/renderer/` on the shared backend. The WordPress renderer preflight still validates Protocol v2 and the renderer's SHA-256 build, and full inspect still validates screenshots, geometry, fonts, accessibility and viewport evidence without any downgraded fallback.

The existing consumer must include `browser:inspect` (the validated `syndamorph_wp` key already does). No renderer token, private Docker URL or additional `wp-config.php` constant is needed in WordPress. Do not expose renderer tokens in the browser or paste them into WordPress UI.

Renderer configuration checks for visual comparison, functional QA and import use the same routing decision as renderer requests. Successful QA still requires the original comparison and functional evidence.

## Reference capture and replay

The shared backend can route the existing capture worker's health, capture, production-source and production-touch operations. On WordPress, enable the shared connection and set the boolean `SYNDAMORPH_SHARED_BACKEND_CAPTURE_ENABLED` constant in server configuration. Keep the original `SYNDAMORPH_CAPTURE_HOSTS` and `SYNDAMORPH_REFERENCE_ARCHIVE` policies. The worker owns the sealed archive directory and its source/resource allowlists. The shared connection sends WordPress's scoped consumer key. The capture worker credential stays in the backend. Use the same archive volume to replay previously saved references; a fresh empty volume cannot replay existing source IDs.

### Disposable Docker verification

Use `compose.ref-migration-test.yaml` with the backend-poc migration checkout. It runs a disposable WordPress and database, a TLS proxy with a local test certificate, the shared backend and the original SingleFile-enabled capture worker. Only WordPress is published, on host loopback port 8098 by default. The consumer has `browser:inspect` and `source:capture` scopes. The test backend has no provider configuration or inference scope. WordPress trusts the test certificate only for the fixture origin and still verifies TLS.

Set `SYNDAMORPH_POC_CHECKOUT` to the local backend-poc checkout path. Generate three distinct disposable random hex tokens of at least 32 characters for `SYNDAMORPH_REF_TEST_OPERATOR_TOKEN`, `SYNDAMORPH_REF_TEST_CONSUMER_TOKEN` and `SYNDAMORPH_REF_TEST_CAPTURE_TOKEN`. Keep them in the test process environment or a private `--env-file`. Start and test the stack from the SyndaMorph checkout.

```bash
docker compose -f compose.ref-migration-test.yaml up -d --build
docker compose -f compose.ref-migration-test.yaml exec -T -e SYNDAMORPH_REF_TEST_MODE=install wordpress php < tests/ref-migration-wordpress.php
docker compose -f compose.ref-migration-test.yaml exec -T -u www-data wordpress php < tests/ref-migration-wordpress.php
docker compose -f compose.ref-migration-test.yaml exec -T -u www-data -e SYNDAMORPH_REF_TEST_MODE=discover wordpress php < tests/ref-migration-wordpress.php
```

In PowerShell, pass the PHP file with `Get-Content -Raw tests/ref-migration-wordpress.php | docker compose ... exec -T ... wordpress php`. Allow the WordPress container to complete entrypoint initialization before running `install`. The fixture administrator is `ref_test_admin` with local-only password `ref-local-editor-fixture-password`.

For the accepted REF replay, seed a private copy of the accepted WordPress draft, its 16 Patterns and their history, referenced attachment records and bytes, custom Twenty Twenty-Five style record and its font files. Copy the exact sealed BKKGO archive into the disposable capture volume. Retain the link between the upload URL used in the accepted serialization and the copied upload files. The fixture's browser script serves the captured `http://localhost:8085/wp-content/uploads/` URLs from the disposable site's own uploads. Keep these artifacts outside Git. The capture and replay tests preserve the source and artifact hashes.

The runtime files used by production fingerprints are pinned to LF in the migration checkout. Some historic Windows receipts were produced with a mixed checkout. To verify those exact receipts, use `SYNDAMORPH_REF_TEST_PLUGIN_DIR` to mount a copy built from the migration plugin with the archived bytes of unchanged runtime files. Otherwise rerun the applicable QA to produce fresh receipts. Keep the fingerprint checks enabled.

After seeding, run the PHP test with `SYNDAMORPH_REF_TEST_MODE=assemble` and `SYNDAMORPH_REF_TEST_JOB_ID` set to the internal numeric job ID for the seeded `REF-000030`. It replays the sealed reference at all three widths and calls the normal Full Page assembly and browser quality gates. Run `editor-copy` with the same job ID, then pass its two post IDs as `SYNDAMORPH_REF_TEST_DRAFT` and `SYNDAMORPH_REF_TEST_EDITOR_COPY` to `node tests/ref-migration-browser.cjs`. Install Playwright Chromium before running that script. It prints the draft and copy verification separately and leaves the accepted document unpublished. Use `docker compose -f compose.ref-migration-test.yaml down` to stop the disposable stack while retaining its volumes.

To verify new conversion, run `stage-header` with the internal ID from `discover`, then include that ID as `SYNDAMORPH_REF_TEST_FRESH_JOB` when running the browser script. It validates the staged native header with the existing Gutenberg validator and saves it through the normal Pattern endpoint, which reruns its independent visual and functional checks.

The local Docker baseline replay retained all 16 placements, 501 valid blocks, and the accepted draft SHA-256 `c66c8ad973b1349d4955c4c64a622ec8dbf96547832bc314612570edae94636b`. Full-page and first-fold visual QA and continuous responsive QA passed. Chromium verified edit, save, reload and restoration on a separate copy. Fresh Full Page intake saved `REF-000034` with all 16 regions and sealed source evidence at 1440, 768 and 375 px. The migrated tool path built its Recorded Header and saved private unsynced Pattern 262 following Gutenberg validation and fresh browser QA. [Accepted BKKGO reference](production-pilot-bkkgo.md#v01269-accepted-bkkgo-full-page-draft)

The backend POC must be updated separately to the current `feat/shared-capability-migration-poc` branch, and Plesk must run `npm run renderer:prepare` from the backend root, then restart the Node application. This command installs the original renderer-specific dependencies and matching Playwright Chromium. See backend `docs/RENDERER_PROTOCOL_V2_MIGRATION_2026-11-29.md`.

After deploying both branch revisions, run the existing **Provider Connection → Run connection test** button. The sanitized diagnostics include independent `renderer.ok`, `renderer.protocol` and `renderer.build` fields in addition to AI-provider connectivity. Require `renderer.ok=true`, protocol `2`, and a real 64-character build digest before trying a paid production job. A health pass **does not** prove the Chromium screenshot worker succeeds; a bounded real inspection remains the next gate.

## GEN-000002 inspection-only verification

The local backend audit reproduced Passenger's missing pinned Chromium cache and repaired the worker launcher. The Docker replay produced real evidence at 1440, 768 and 375 px using the archived Designer output. Collect the local replay recording using the backend Docker runbook, then run `php tests/shared-renderer-transport-test.php /path/to/gen-000002-response.json` here. It exercises the real PHP health and inspection validators on the recorded Docker response and checks that a required width cannot be removed from otherwise valid evidence.

The audit kept the live Plesk rollback revision in place. After separate deployment approval, rerun Provider Connection, then use the saved reference's inspection-only recheck while its checkpoint is valid. The recheck calls `syndamorph_inspection_recheck` and reports `aiCalls: 0`. If the transient has expired, an authorized WordPress operator can pass the archived Designer HTML and the same widths to `syndamorph_collab_inspect` in a disposable WordPress CLI session. Require complete Protocol v2 evidence at all three widths. This procedure does not approve the design, execute the rest of the agent pipeline, or publish a draft.

## Read-only acceptance gate

In WordPress, open SyndaMorph → AI Integration → Shared AI Backend and verify the remote `claude-haiku-5-5` model, backend-controlled USD rates and per-job budget load without storing an Anthropic key in WordPress. The legacy WordPress Anthropic credential panel is no longer presented on the Playground integration build. On failure, disable the bridge; don't delete backend provider settings or rotate keys.

## First paid runtime attempt (separate explicit authorization)

Only after read-only verification succeeds, run a **small, bounded** production brief in SyndaMorph → AI Production Team, use its original Gutenberg mode and monitor each original role/stream. Avoid URL/package source for the first attempt; those require additional renderer/capture dependencies. Check final persisted job, compiler and validator outputs, cost cutoff, and compare backend `/api/capabilities/ai/usage` before/after.

The full job can produce **several billable model calls** and may fail on quota/renderer availability even though standalone backend inference passed. Never blindly retry a failed/timeout paid job.

## Rollback

Set `SYNDAMORPH_SHARED_BACKEND_ENABLED` to `false` or remove it to restore the original provider path. Reinstall the backed-up SyndaMorph plugin build if any other regression occurs. Avoid clearing cached jobs or provider settings during rollback.

## Proven automatically

The branch CI runs `tests/shared-backend-bridge-test.php` using fixture provider responses through the *real SyndaMorph provider entry points*, and reruns the original `tests/real-ai-poc-test.php` engine regression with the bridge disabled. CI also creates an uploadable, direct-install ZIP artifact **only after both tests pass**. This is an offline gate, not live Playground certification.
