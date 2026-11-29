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

## Manual test install (Playground only)

1. Back up the **existing Playground SyndaMorph plugin directory**, WordPress DB, and any job data first. Record its current plugin version and commit.
2. Open the passing GitHub Actions run of `Shared backend Playground integration` on this branch; download the disposable `syndamorph-playground-integration` artifact containing `syndamorph-playground-integration.zip`. Its archive root is `syndamorph/` so WordPress can replace the existing plugin; **do not upload the GitHub repository source ZIP directly**.
3. Install the ZIP to the **Playground WordPress installation only**. Do not approve changes to `main`, production, or updater releases.
4. Set the following **server-side** values in Playground's `wp-config.php`, before the `wp-settings.php` include:

```php
define( 'SYNDAMORPH_SHARED_BACKEND_URL', 'https://poc.syndacast.com' );
define( 'SYNDAMORPH_SHARED_BACKEND_CONSUMER_KEY', 'YOUR_EXISTING_SYNDAMORPH_WP_CONSUMER_KEY' );
define( 'SYNDAMORPH_SHARED_BACKEND_ENABLED', true );
```

Never paste the actual consumer key into GitHub, screenshots, browser consoles or chat. This is the same scoped `syndamorph_wp` key previously validated for catalog/AI/browser/usage.

## Read-only acceptance gate

In WordPress, open SyndaMorph → AI Integration → Model Configuration and verify the remote `claude-haiku-5-5` model, backend-controlled USD rates and per-job budget load without storing an Anthropic key in WordPress. WordPress may show an unconfigured credential on its legacy Provider Connection panel; it is not authoritative in remote mode. On failure, disable the bridge; don't delete backend provider settings or rotate keys.

## First paid runtime attempt (separate explicit authorization)

Only after read-only verification succeeds, run a **small, bounded** production brief in SyndaMorph → AI Production Team, use its original Gutenberg mode and monitor each original role/stream. Avoid URL/package source for the first attempt; those require additional renderer/capture dependencies. Check final persisted job, compiler and validator outputs, cost cutoff, and compare backend `/api/capabilities/ai/usage` before/after.

The full job can produce **several billable model calls** and may fail on quota/renderer availability even though standalone backend inference passed. Never blindly retry a failed/timeout paid job.

## Rollback

Set `SYNDAMORPH_SHARED_BACKEND_ENABLED` to `false` or remove it to restore the original provider path. Reinstall the backed-up SyndaMorph plugin build if any other regression occurs. Avoid clearing cached jobs or provider settings during rollback.

## Proven automatically

The branch CI runs `tests/shared-backend-bridge-test.php` using fixture provider responses through the *real SyndaMorph provider entry points*, and reruns the original `tests/real-ai-poc-test.php` engine regression with the bridge disabled. CI also creates an uploadable, manual-install ZIP artifact **only after both tests pass**. This is an offline gate, not live Playground certification.
