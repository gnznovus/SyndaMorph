# Secure Gateway leasing V1 — native WordPress connectivity

> **2026-11-30 — connectivity redesign:** The default Gateway now lives inside the SyndaMorph producer plugin. No separate Node service, Docker deployment, administrator token, or Gateway wp-config values are required for the hosted WordPress deployment. The following original Node design is retained as an explicitly selected legacy compatibility/testing reference, not the default deployment.

## Native Gateway — phase 1

1. Install the patched SyndaMorph producer on the HTTPS WordPress site (target: `https://playground.syndacast.com`). Open **SyndaMorph → Client Access Manager**. The administrator-only page initializes the native WordPress database registry on first visit (including upgrades).
2. Register a client and issue a unique `smup_` client credential. The complete randomly generated 256-bit token is shown once; only its SHA-256 digest and a short prefix are stored. Revoke compromised keys or suspend clients in the same manager.
3. In Unpacker 0.1.6, enter the producer site's HTTPS origin and the client key. Existing `GET /v1/client/me` and `GET /v1/packages` contracts are preserved via exact WordPress REST aliases. The canonical REST routes are `/wp-json/syndamorph-gateway/v1/client/me` and `/wp-json/syndamorph-gateway/v1/packages`.
4. The root aliases require normal WordPress front-controller routing / pretty permalinks, a root-installed WordPress site, and forwarding of the Authorization header to PHP. Production uses HTTPS; local loopback fixtures alone can use HTTP. Exclude these API paths from page/CDN caches.
5. Package and lease metadata can be created and managed in the existing Client Access Manager. Listing is scoped to the authenticated customer and active, unexpired leases. **No versions are published in native phase 1.** The native publication control is disabled and publication requests fail closed. Native download grants/artifact storage are deferred until the existing exporter and package validation contract have been reviewed. No native package delivery, update listener, or installed-content migration is claimed.

Native tables use the site's WordPress table prefix. No legacy Node registry, keys, or ZIP artifacts are silently imported; reissue native client credentials for this connectivity test. Existing installations and locally installed designs are unaffected. WordPress capabilities and nonce checks protect admin mutations; public client endpoints use bearer authentication, not WordPress accounts. Gateway administrator tokens are not used in native mode.

The native HTTP acceptance workflow tests actual WordPress/MariaDB without starting a Node Gateway. The separate legacy fixtures remain available with explicit `SYNDAMORPH_GATEWAY_MODE=legacy` (constant or environment setting). Local Compose retains legacy mode for archived integration regressions; it is not required on Playground.

## Archived legacy Node Gateway contract


> **Current project status (2026-11-24):** This document remains the **specific experimental Gateway leasing V1 contract**. See [Master Plan](master-plan.md) for broader production architecture and roadmap. The [Surgery v2 milestone](https://github.com/gnznovus/SyndaMorph/commit/54a1833354081a04421138b6e993b2c347ccdc1e) does **not** constitute end-to-end acceptance of Gateway → package → WordPress Unpacker delivery. Planned Production Campaigns may produce multiple approved section artifacts, but their overall budget, package ownership and lease authorization must be enforced independently. **Already installed content must continue to function after lease expiry/revocation.**

The legacy service belongs to **SyndaMorph**, not the SyndaMorph Unpacker plugin. It is an independent Node HTTP server in `backend/gateway/`. It does not modify the current AI Production Team, WordPress plugin, or publishing pipeline.

## Agreed access model

- **One customer-level API credential per client** as the default. Multiple credentials can briefly coexist for safe rotation; no package-specific keys.
- Every package belongs to **exactly one customer**, with immutable numbered versions and potentially multiple sections/patterns per artifact.
- The client credential authenticates the customer. Package ownership **and** an active, unexpired lease authorize package discovery and download.
- One effective lease per customer/package. A revoked lease is terminal; creating a new lease restores future access. Suspension blocks download until resumed. Expiration is always evaluated at request time.
- Reusable internal templates and design policies remain **outside** this client package system.
- Leases and credentials affect future Gateway access only. Installed WordPress content and local archives are never contacted, disabled, or deleted.
- Unpacker plugin self-updates remain independent from leases.

## Local Docker Compose integration (Windows / PowerShell)

On the `feat/secure-gateway-leasing-v1` branch, from the repo root:

```powershell
.\\scripts\\setup_gateway_dev.ps1
docker compose up -d --build gateway wordpress
docker compose ps gateway wordpress
```

Then refresh `http://localhost:8085/wp-admin/tools.php?page=syndamorph&tab=gateway`.

The initializer adds two random 48-byte secrets to the ignored local `.env` file (preserving any existing nonempty values and other settings). **Never commit the secrets**, and don't use these development settings in production. The Gateway stores its registry in the dedicated `gateway_data` named volume and its private artifacts in `gateway_artifacts`. Neither is removed by `docker compose restart`. Do **not** use `docker compose down -v`.

The Gateway binds only to the internal Docker network and has no host-published port. WordPress PHP reaches it at `http://gateway:3200`; the administrator token is passed through the WordPress container environment and only used by PHP. An exact local-environment hostname exemption allows HTTP for this internal link; remote/production URLs must use HTTPS.

Useful health check:

```powershell
docker compose exec wordpress curl -fsS http://gateway:3200/healthz
docker compose logs --tail=50 gateway
```

After initial setup, `docker compose up -d --build gateway wordpress` is enough. If you rotate either secret, follow a planned credential rotation; changing the HMAC pepper invalidates existing client keys, and changing the admin token requires both containers to be recreated.

## Optional remote WordPress Playground connectivity

The Gateway itself remains private on the Docker network. To test a **remote** WordPress Playground, an optional Nginx proxy exposes only `/v1/` (customer-facing endpoints). **Never tunnel `gateway:3200` directly**: its administrator routes must remain private.

From the SyndaMorph repo:

```powershell
docker compose --profile gateway-tunnel up -d --wait gateway-tunnel
node tests/gateway-tunnel-smoke.cjs
```

The smoke check expects **401** from the customer API without a key and **404** from the admin and internal health routes. The proxy publishes port `8087` on IPv4 loopback. Nginx runs as UID/GID `101:101` with all capabilities dropped. Its PID and temporary files use a bounded writable tmpfs, and the container root stays read-only.

If Cloudflare's `cloudflared` CLI is installed locally, a temporary HTTPS tunnel can be started manually:

```powershell
cloudflared tunnel --url http://127.0.0.1:8087
```

Use the HTTPS URL generated by the tool as the Unpacker's Gateway URL. A quick tunnel is only appropriate for a **temporary development test** with disposable client credentials and packages; it is not a production distribution endpoint. Terminate the tunnel when testing ends. Keep administrator credentials out of public links and browser requests.

The Gateway accepts customer Bearer keys and enforces package ownership and leases as before. Revoking a key or lease blocks new downloads; downloaded WordPress patterns remain independent.

## Start the isolated MVP

Run from the repository root with Node 22+:

```bash
export SYNDAMORPH_GATEWAY_PEPPER='minimum-32-byte-random-secret-for-hmac'
export SYNDAMORPH_GATEWAY_ADMIN_TOKEN='minimum-32-byte-random-admin-token'
export SYNDAMORPH_GATEWAY_DATA='/absolute/private/gateway/state.json'
export SYNDAMORPH_GATEWAY_ARTIFACTS='/absolute/private/gateway/artifacts'
node backend/gateway/server.js
```

Default bind is `127.0.0.1:3200`; override with `SYNDAMORPH_GATEWAY_HOST` and `SYNDAMORPH_GATEWAY_PORT`. Use a TLS reverse proxy and prevent any direct public HTTP access. Never commit or log keys. Generate real secrets with a cryptographic random source, not the illustrative strings above.

## Admin onboarding API

In **Client Access Manager**, select the customer, create or select a package, then use **Publish version** with a portable ZIP and an unused major.minor.patch version. WordPress receives the multipart upload, computes its SHA-256 and forwards the bytes over its private Gateway admin connection. The Gateway checks the received length, checksum, ZIP paths, and portable manifest and inventory before registering the version. Published versions are immutable. After publication, assign a lease with an expiry date before the customer downloads it.

**Refresh Gateway activity** fetches the latest timestamps without leaving the dashboard. A customer has **Never connected** until a successful customer request. **Recently active** covers the last 15 minutes. **Inactive** means the last successful activity predates that window. Last-used timestamps belong to individual credentials. Activity stores a timestamp and event type, independent of lease and credential state.

Admin operations require `X-SyndaMorph-Admin-Token` and never accept customer Bearer tokens.

For portable uploads, `POST /admin/v1/customers/{customer}/packages/{package}/versions/{version}/artifact` accepts `application/zip` with a byte count and `X-SyndaMorph-Artifact-SHA256`. The receipt contains version, digest, size, and publication time. This endpoint is private and shares the same artifact store and version registry as pre-provisioned artifacts.

| Method | Path | JSON payload |
| --- | --- | --- |
| POST | /admin/v1/customers | `{"name":"Client A"}` |
| PATCH | /admin/v1/customers/{customerId}/status | `{"status":"suspended"}` |
| POST | /admin/v1/customers/{customerId}/keys | `{}` — key shown once |
| POST | /admin/v1/customers/{customerId}/keys/{keyId}/revoke | `{}` |
| POST | /admin/v1/customers/{customerId}/packages | `{"name":"Hotel Website"}` |
| POST | /admin/v1/customers/{customerId}/packages/{packageId}/versions | `{"version":"1.0.0","sha256":"<64 lowercase hex>","size":1234,"storageKey":"some-file.zip"}` |
| POST | /admin/v1/customers/{customerId}/packages/{packageId}/leases | `{"startsAt":"2026-11-23T00:00:00.000Z","expiresAt":"2027-11-23T00:00:00.000Z"}` |
| PATCH | /admin/v1/customers/{customerId}/leases/{leaseId} | `{"status":"suspended"}` or `{"status":"active","expiresAt":"..."}` or `{"status":"revoked"}` |

To publish a version, provision its ZIP **outside** the document root, under `SYNDAMORPH_GATEWAY_ARTIFACTS`, with a filename containing only letters, digits, underscore, hyphen, and `.zip`; supply the exact SHA-256 and byte length. Publish validates both. Never overwrite published ZIP files: versions are immutable by contract; a future artifact registry will enforce immutable object storage.

## Unpacker client API (not yet wired into the plugin)

All client routes except one-time download require `Authorization: Bearer smup_...`.

| Method | Path | Behavior |
| --- | --- | --- |
| GET | /v1/client/me | Authenticated client identity |
| GET | /v1/packages | Only this client's packages with active leases |
| GET | /v1/packages/{packageId}/versions | Only authorized published versions; no storage paths |
| POST | /v1/packages/{packageId}/downloads | `{"version":"1.0.0"}` → 60-second one-time grant, size and SHA-256 |
| GET | /v1/downloads/{grant} | Streams the verified ZIP bytes; single-use grant |

Errors: invalid credentials `401`, non-owned packages `404`, missing/expired/suspended leases `403`. Downloads recheck the customer's and lease's status at redemption; ZIP content is rehashed before sending. Download grants live in process memory and vanish on restart.

## Testing

```bash
node --test backend/gateway/gateway.test.js
npm test --prefix backend
```


## WordPress Client Access Manager (admin UI)

The existing SyndaMorph WordPress plugin now includes **Tools → SyndaMorph → Client Access Manager**. Only users with `manage_options` can open the page or send management requests.

For **explicit legacy mode only**, configure server-side in WordPress `wp-config.php`:

```php
define( 'SYNDAMORPH_GATEWAY_MODE', 'legacy' );
define( 'SYNDAMORPH_GATEWAY_URL', 'http://127.0.0.1:3200' );
define( 'SYNDAMORPH_GATEWAY_ADMIN_TOKEN', getenv( 'SYNDAMORPH_GATEWAY_ADMIN_TOKEN' ) ?: '' );
```

The WordPress administration transport accepts the fixed loopback origin above or the private Compose origin `http://gateway:3200`. Keep the admin token in server-only configuration and restrict network access to the management API. The Gateway's customer-facing leasing and download routes have their own transport and authentication contract. See [host WordPress staging](plesk-staging.md).

Supported operations in the UI:

1. Register a customer, select a customer, suspend/resume access.
2. Issue a client-level API key, display/copy it **once**, list only key prefixes, revoke an existing key.
3. Register private packages under the selected customer, view published version summaries.
4. Assign, suspend, resume, change expiration, or revoke package leases.

Browser requests use WordPress admin AJAX with `manage_options` and `check_ajax_referer`. PHP sends a fixed set of permitted requests to the Gateway. Neither the Gateway administrator token nor credential hashes are returned to the browser. The newly issued **client** key is intentionally returned once to the administrator and should be securely delivered to the client.

The UI does **not** upload or publish artifact ZIPs, connect to Unpacker, or provide an installation registry. These remain separate milestones. The Gateway administrator overview endpoint (`GET /admin/v1/overview`) returns only customer names/status, credential prefixes/status, package version summaries, and lease states.

**Additional production requirements:** add per-admin audit events, scoped roles, stronger admin authentication, CSRF review, rate limits, production-grade durable storage, and integration tests against a configured WordPress runtime before any live customer rollout.

## V1 limitations / required production hardening

This is an **MVP backend**, not a production-grade multi-tenant SaaS Gateway.

- JSON file storage is atomic for **one Node process only**, without multi-instance locking, relational constraints, transactional outbox, or audited admin edits. Move to PostgreSQL with migrations, constraints, backups, and service authorization before multi-replica deployment.
- Admin access uses one configured secret; replace with administrator identities, RBAC, key rotation, audit records, and rate limits before live client onboarding.
- Artifacts are supplied out of band and verified by SHA-256 but are **not cryptographically signed**. Add signed immutable manifests, ZIP contents validation, artifact size/type limits, and secure object storage before production distribution. A hash by itself is not proof of authenticity.
- The plugin client is not integrated yet. No automatic WordPress installation, UI, billing, or AI production artifact export is claimed.
- The package download is fully buffered in memory (25 MiB max). Replace with checked streamed object storage for large packages.
- Only internal administrators can create customers, keys, packages, and leases. Never expose `/admin/v1/` to a customer application or the public Internet.
