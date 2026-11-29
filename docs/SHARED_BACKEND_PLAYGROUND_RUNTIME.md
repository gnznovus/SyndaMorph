# Playground-only shared backend runtime integration

This is an opt-in branch overlay against `feat/secure-gateway-leasing-v1`. It preserves the original SyndaMorph WordPress UI, Boss/Designer/Developer/Validator collaboration, adaptive repair, Gutenberg compiler, browser inspection/QA, job persistence and history. Only provider model discovery/settings/generation are conditionally routed to the shared backend when explicitly enabled.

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

## Read-only acceptance gate

In WordPress, open SyndaMorph → AI Integration → Shared AI Backend and verify the remote `claude-haiku-5-5` model, backend-controlled USD rates and per-job budget load without storing an Anthropic key in WordPress. The legacy WordPress Anthropic credential panel is no longer presented on the Playground integration build. On failure, disable the bridge; don't delete backend provider settings or rotate keys.

## First paid runtime attempt (separate explicit authorization)

Only after read-only verification succeeds, run a **small, bounded** production brief in SyndaMorph → AI Production Team, use its original Gutenberg mode and monitor each original role/stream. Avoid URL/package source for the first attempt; those require additional renderer/capture dependencies. Check final persisted job, compiler and validator outputs, cost cutoff, and compare backend `/api/capabilities/ai/usage` before/after.

The full job can produce **several billable model calls** and may fail on quota/renderer availability even though standalone backend inference passed. Never blindly retry a failed/timeout paid job.

## Rollback

Set `SYNDAMORPH_SHARED_BACKEND_ENABLED` to `false` or remove it to restore the original provider path. Reinstall the backed-up SyndaMorph plugin build if any other regression occurs. Avoid clearing cached jobs or provider settings during rollback.

## Proven automatically

The branch CI runs `tests/shared-backend-bridge-test.php` using fixture provider responses through the *real SyndaMorph provider entry points*, and reruns the original `tests/real-ai-poc-test.php` engine regression with the bridge disabled. CI also creates an uploadable, direct-install ZIP artifact **only after both tests pass**. This is an offline gate, not live Playground certification.
