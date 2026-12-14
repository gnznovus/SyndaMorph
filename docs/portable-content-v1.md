# Portable Gutenberg content V1

The exporter reads explicitly selected, saved `page` and `wp_block` records. It does so in local WordPress with no capture, AI, publication, or changes to the selected records. The recipient installs a draft or unsynced Pattern using native WordPress records. A draft's expanded Pattern content is part of that draft. Only explicit Pattern selections become new Pattern records.

## ZIP contract

The Gateway limits the ZIP to 25 MiB. The UTF-8 `manifest.json` declares `schema: 2`, `type: wordpress-portable-content`, and the following fields.

| Field | Meaning |
| --- | --- |
| `items` | Ordered list of `id`, `kind`, `title`, `slug`, `content`, `blocks`, `regions`, `canvas`, and `style`. A `kind` is `page` or `pattern`. IDs are package-local. `content` names the Gutenberg serialization for import. Pages install as drafts. `canvas` is `native` or `production-v1`. `style` is nullable and names item-specific CSS. `regions` is nullable and counts independently verified source placements. |
| `files` | Inventory keyed by path. Each entry has a `kind` of `blocks`, `image`, `font`, or `style`, a `bytes` length and a lowercase `sha256`. The ZIP must contain exactly the inventory and the manifest. |
| `media` | Named bindings with `sourceId`, `sourceUrl`, `path`, and `alt`. Source values identify references in the original blocks. The destination rewrites them to a local attachment ID and URL. Asset paths are content-addressed. |
| `components` | Map of required Runtime component names to exact integer compatibility versions. An empty map requires no Runtime. JavaScript and render callbacks come from the installed Runtime version. The archive carries no executable component code. |

Paths are ASCII and canonical. Content entries live in `items/`. CSS references a packaged font or image using `url(sm-asset:assets/...)`; Unpacker resolves that reference to a permanent local URL before storing the stylesheet. Navigation URLs are retained. Runtime validates the package dependencies before import and owns the isolated production template after import.

The isolated production canvas preserves the selected page's stylesheet. The exporter binds generated per-block layout rules to classes stored in the exported Core block attributes and markup. WordPress may generate different layout class names on the destination based on its theme defaults. Native pages and Patterns can carry local typography. An inserted unsynced Pattern inherits the destination theme's layout and uses the Runtime's component styles and installed font faces. The initial contract supports the Core and Runtime block types used by the fixture and rejects unregistered blocks, synced Pattern references, and unlisted resource fetches.

Unpacker identifies a previously installed item using its content, item metadata, stylesheet, and selected dependency identities. It reuses that WordPress record when the item arrives in a larger selection and retains the user's edits. Reused attachments are verified against their local bytes. Unpacker stages new records as drafts and reverses its changes if installation fails. Patterns become available in the inserter when installation finishes.

## Font handoff

New exports reference destination fonts by default. The optional `fontRequirements` map declares each destination-only font marker with its exact family, weight (or variable range), and style. The marker is a digest of those three fields, not a digest or URL of the private font. It is not a ZIP entry. Both Gateway and Unpacker reject unknown, orphaned, descriptor-mismatched, or bundled destination-only markers. Update both together before sending a ZIP with this field; older consumers reject it.

To bundle a publishable WOFF or WOFF2, pass an explicit list of its SHA-256 byte hashes as the third argument to `syndamorph_export_portable_content`. This is an operator attestation that those exact files may be delivered to and served from the destination. OTF/TTF never bundle through this opt-in. Legacy schema-2 packages continue to import unchanged.

Unpacker resolves destination bindings only against same-origin, on-disk theme and WordPress Font Library faces. It does not fetch fonts from the producer. An exact declaration takes precedence over a covering variable range; missing or ambiguous faces stop installation before any records or files are written. Install or choose the approved face on the destination and retry. Pages still stage as drafts. This preflight does not add a font mapping UI.

## Private font shelf

Storage → Fonts accepts preview-only, site-scoped faces from administrators with upload permission. The site database holds a non-autoloaded option per face; there is no font file in the web root, attachment, or public read endpoint. Identical bytes reuse a face. Different bytes for the same family, weight and style require explicit removal first. The shelf is bounded to 40 faces and 256 KiB per face. Database backups may contain the original bytes.

Verify local render sends a fixed specimen and just one face to the authenticated Docker or loopback Chromium endpoint with network assets disabled for the specimen. It returns only a verified load receipt; it never uses the shared-renderer bridge. The shelf intentionally does not change site typography, the public font registry, normal REF acceptance, or any export. Do not export this specimen or add private faces to the normal shared-renderer payload. The private shelf requires local renderer access to produce evidence; it can store a face without it.

The dev-only Rooms diagnostic can read an existing authoritative REF checkpoint on the same WordPress:

```sh
wp eval-file scripts/private-rooms-typography.php <history-id> <REF-label> --user=<authorized-admin>
```

It requires the full local source checkpoint and its Rooms replay receipt, not a History summary export. At 1440, 768, and 375 px, it compares the identical passive native markup with fallback fonts and with exact private faces, then compares each against the saved source screenshot. It emits numerical evidence only, never screenshots, markup, or the font data. It fails on missing faces, incomplete receipts, or a renderer build change. It never updates history or publishes anything.

If the full checkpoint is on a different WordPress, an administrator can choose **Download private Rooms diagnostic** from the selected Rooms checkpoint. Keep the JSON private. It contains native blocks and three source screenshots, not the raw source HTML, original fonts, credentials, or unrelated History. Analyze it on the local WordPress host with the private renderer: `wp eval-file scripts/private-rooms-typography.php packet /private/REF-000008-rooms-diagnostic.json REF-000008 --user=<authorized-admin>`. A packet checksum detects edits in transit, not authenticity; use downloads from the verified source site only. The output is diagnostic-only.

## Advisory review of verified Rooms

After native visual, markup, responsive and interaction QA passes on the authoritative REF host, **Agent review of verified Rooms** allows one explicitly confirmed Validator call on the capped shared backend. The review binds the saved source checkpoint, exact Gutenberg bytes, current Rooms runtime, and measured evidence. The provider gets the native blocks and bounded measurements, not source HTML, font files, or screenshot claims. An advisory result is not a production completion, editor approval, or publication.

The review consumes the existing scope budget. A transport or metering failure is recorded and blocks automatic repeats. The downloadable local diagnostic packet is intentionally not an authority for this paid action. If hosted native QA cannot run with approved fonts and the corrected renderer, the paid review stops before any provider call.

## Local fixture and Runtime

Run the exporter in PHP CLI with WordPress and SyndaMorph loaded. The exporter requires PHP ZipArchive and a private output directory. For example, evaluate this with a local WordPress CLI bootstrap.

```php
require '/path/to/SyndaMorph/scripts/export-portable-content.php';
syndamorph_export_portable_content([66], '/path/to/private/draft-66-b.zip');
```

Export a second copy to `draft-66-c.zip` and compare the bytes. The BKKGO reproduction begins with unpublished source Draft 66, serialized content SHA-256 `c66c8ad973b1349d4955c4c64a622ec8dbf96547832bc314612570edae94636b`. Its 16 verified regions occupy 17 top-level blocks and total 501 blocks. The fixture has one selected item and zero Pattern entries. Keep the private ZIP, fonts, images, and screenshots in local test storage.

The layout-corrected Draft 66 fixture ZIPs are 710,312 bytes with SHA-256 `3c1047cb9070b3bd42617a6b26328ca33d200e78158ce627fde33575d31c51ac`. The exported blocks have SHA-256 `3409a237bfd4d9ac32391472e2d6710f96fa6cc35ca64d54ffc83d58f1baf05d` and carry 49 stable layout selectors alongside the original content. The inventory has six images, six font faces, one block document, and one stylesheet.

The other selection inputs are `[223]` for `draft-66-header.zip`, `[223, 254]` for `draft-66-patterns.zip`, and `[66, 223, 254]` for `draft-66-mixed.zip`. Save the original SyndaMorph page-template response as `draft-66-source.html` for comparison, including its installed font declarations. Keep the local source WordPress serving its assets.

Generate the Runtime for the existing Unpacker checkout.

```text
python runtime/build.py --bundle ../syndamorph-unpacker/syndamorph-unpacker-poc/runtime
```

Package the Unpacker ZIP from that checkout with its release packager. The generated Runtime uses the producer's existing render callbacks, styles, editor controls, and view scripts. Its allowlist excludes authoring services, capture, AI, and Gateway administration. Install one Unpacker plugin and keep it active for custom layouts and blocks. A Core-only selection has no Runtime requirement.

`python runtime/build.py /path/to/syndamorph-runtime.zip` still creates a standalone Runtime for testing migration from earlier installations.

## Leasing

This format uses the existing [Gateway leasing V1 protocol](secure-gateway-leasing-v1.md). Each published Gateway version has one immutable ZIP checksum and length. The customer lists authorized versions, requests a 60-second single-use grant, then downloads and checks the ZIP against both the listing and the grant. The Gateway enforces credential, package ownership, and lease state. WordPress installs locally after verification. Future expiry or revocation has no effect on installed records.

In Client Access Manager, select the owner and package, upload the fixture under an unused version, and assign a finite lease. The Gateway verifies the ZIP before making that version available. For a local destination, put the customer-edge origin in `SMUP_LOCAL_GATEWAY_ORIGIN` in its local `wp-config.php`. Connect in Tools → Unpacker with the customer key. Remote destinations use the same protocol through an HTTPS origin. The customer edge serves only customer routes.

To deliver a design revision, publish its ZIP under the next version of the same package. Downloading a changed page installs a separate draft for review. An identical item reuses its existing WordPress record.

## Acceptance runner

Use Node 22 or newer, WordPress Playground CLI, and Playwright. Install the Gateway ZIP dependency with `npm --prefix backend/gateway ci --ignore-scripts`. Supply a clean WordPress core tree with Twenty Twenty-Five, the private fixture directory, the extracted combined Unpacker ZIP, an extracted standalone Runtime for migration testing, and a writable evidence directory.

```text
node tests/portable-playground.mjs <playground-dependency-root> <playwright-dependency-root> <wordpress-core> <fixture-dir> <unpacker-plugin-dir> <runtime-plugin-dir> <evidence-dir>
```

The runner provisions a private Gateway and a fresh Playground, verifies Draft 66 with just Unpacker active, and tests coexistence with the older standalone Runtime. It saves screenshots and a JSON report, then reopens the WordPress site with external HTTP blocked and Unpacker active. `SM_PORTABLE_CHROMIUM` can select an installed Chromium executable. Set `SM_PORTABLE_WORDPRESS_PUBLISHER=1` to publish Draft 66 and assign its finite lease from a separate WordPress dashboard in the same run. That mode uses loopback ports `3200` for the disposable Gateway and `9493` for the publisher.

Local acceptance uses Twenty Twenty-Five with a different destination block gap to exercise the layout class mismatch. The browser compares the desktop hero's copy positions and checks the complete canvas across 12 widths.

The Playground 7.1.5 acceptance run preserved the saved serialization after attachment remapping. Chromium measured identical region geometry from 375 to 1920 px at 12 tested widths and zero changed pixels in the sampled full-page comparisons at 375, 768, 1440, and 1920 px. Gutenberg saved and reopened all 501 blocks with a retained text edit and local typography. The saved site reopened with Unpacker deleted and WordPress external HTTP blocked. Rooms, booking controls, offer dismissal, the newsletter picker, disclosures, reveal cards, and compact interactions passed again. The same run verified the lease denials, Core-only and Runtime Patterns, multi-item reuse, corrupt inventory, and rollback of an interrupted install.

The publishing and connection patch adds a Chromium test for the upload receipt, duplicate rejection, finite lease, customer download and activity refresh. The Playground runner uses a failed and retried Unpacker connection, imports from the leased package list, and verifies access denial after revocation. The imported draft also renders after the Gateway connection is removed. These checks use disposable records. A hosted verification requires an authenticated WordPress administrator session and the combined Unpacker build.
