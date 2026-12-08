# Production standards and readable agent communication


> **Current project status (2026-11-24):** Version 1.2.0 below is a documented historical standards baseline, not proof of every future capability. See [Master Plan](master-plan.md). Surgery v2 (commit [`54a1833`](https://github.com/gnznovus/SyndaMorph/commit/54a1833354081a04421138b6e993b2c347ccdc1e)) adds evidence-based native acceptance and learning tracking; it does **not** turn prompt-only standards into security enforcement. Future **AI Knowledge** management proposes Skills / Techniques / Rules / Adaptive Learning with Global, Boss, Designer and Developer scopes. Security, budget, authorization, content and compiler invariants must remain enforced in code.

## Production standard v1.2.0

`plugin/includes/production-standards.php` is the shared, versioned source of truth. Role-specific skills, shared techniques and default acceptance criteria are injected into each agent's system instructions. The user still supplies only a brief.

| Criterion | Scope |
| --- | --- |
| SEO-01 | Semantic HTML, meaningful headings and links |
| AIO-01 | Clear, factual, structured content; no ranking guarantees |
| RES-01 | Mobile/tablet/desktop layout, reflow, overflow |
| FLUID-01 | Fluid type, spacing, flexible layout and useful fallbacks |
| A11Y-01 | WCAG 2.2 AA target; distinguish static and runtime evidence |
| PERF-01 | Dependency and markup efficiency; no unmeasured claims |
| MAINT-01 | Scoped CSS, tokens and reusable structure |
| SAFE-01 | No executable scripts, external assets or unsupported integrations |
| WP-01 | Native Gutenberg compatibility planning; conversion not yet verified |

The deliverable remains an embeddable section with scoped CSS, not a standalone document. The preview host supplies viewport metadata. Page-level SEO belongs to the final host document. For the standard standalone-section boundary, a current editor receipt and native artifact can verify that the fragment excludes host markup. Record that result as host-owned with host integration unverified. A brief requiring actual host proof or an executable host check remains separate and cannot pass from the fragment alone. For the standalone root-section name check, target the sole approved top-level logical section (not a child or a guessed native node ID). The native root needs one visible H2 and a matching accessible name, with editor validation tied to the same markup. The Validator must report every criterion as Pass, Fail, N/A or Unverified with supporting evidence, and must not demand document wrappers in a section.

These are prompt-level requirements, not proof that a criterion passed. The existing four structural checks remain independent and unchanged. For native Gutenberg jobs, three-width browser snapshots, axe-core accessibility checks, screenshot similarity and vision reviews are collected by the collaborative engine; only affected components receive revision-specific AI reviews. WordPress registered-block validation is an independent client-side gate before completion. HTML-only jobs retain the original four-agent sequential flow and static checks.

## Native production agent responses

Boss writes the work order and provides explicit design, dispute, and delivery decisions. Designer owns the visual reference and scoped reference surgery. Developer owns the compiled block plan and surgical implementation repairs. Validator gives independent, artifact-specific evidence and repair recommendations. WordPress records each handoff against the current artifact and evidence versions.

A specialist may return a JSON challenge in place of an artifact or repair response. Set action to challenge, echo artifactSha256, artifactVersion and evidenceSha256 from challengeBinding, and provide evidenceIds, optional requirementIds, and a specific reason. Each citation must appear in the binding. In copy disputes, check literal copy and computed browser evidence. When the current evidence is inconclusive, request a scoped read-only inspection.

Boss echoes the challengeId and chooses upheld, revised, verification_required, or escalated. An upheld decision resumes the original assignment. A revised design dispute includes a replacement design review, with issues and requirement checks for the affected reference. A verification request names an authorized tool and its exact target. The verification receipt has its own evidence version.

On final native review, Boss echoes the candidate artifact and evidence checksums and supplies an explicit approved, changes_requested, or needs_review decision. Open mandatory checks remain visible in the ledger and the same candidate still requires a WordPress editor receipt.

## Feedback loop: skills, techniques, and rules

Keep model variation in the live smoke test. Turn a reproducible failure into a no-provider regression before changing shared guidance. Preserve the original job outcome, artifact identity, exact failed check, and negative controls. Add the smallest scoped technique or executable rule, and remove or revert it if an existing verified case regresses. Do not relax acceptance to make a streak pass.

| Type | Durable practice | Evidence |
| --- | --- | --- |
| Skill | Use authored-source evidence for static tag counts, and Chromium for layout, computed styles, and keyboard behavior. A truncated excerpt is not full markup coverage; a structured literal lookup can count across the full artifact. | GEN-000070 and the inspection suite |
| Technique | Use the same bounded selector grammar in work-order checks and the renderer evidence matcher. A native Gutenberg component ID is separate from an HTML ID. | GEN-000069 and native component inspection regression |
| Technique | Review native feasibility before repair. A CTA can fill its container on mobile with CSS width auto if its display changes; compare actual box size and display against its parent. An effect demanded by an external reference must be addressed or escalated, not silently removed. | GEN-000073 retained reference and consistent-width negative control |
| Rule | Authenticate the current artifact and evidence IDs at every handoff. A stale challenge may receive one correction, but an invalid challenge never approves its candidate. | GEN-000072 archived version mismatch |
| Rule | Check regression at each measured width, not just aggregate score. Compact duplicate repair context, not the latest cross-viewport failure evidence or authorized edit boundaries. | GEN-000071 mobile regression and repair-context test |

An authorized hybrid repair covers both style and structure requests. A patch that omits a requested operation class still needs a measured deviation explanation. Strategy coverage is not edit authorization or approval: validate targets, compile, and render before accepting a patch. GEN-000076 exposed the incorrect exact-label comparison.

Keep source-only standards bound to the approved reference bytes. A scoped CSS token receipt is not a claim about Gutenberg CSS and cannot replace browser, editor, or Boss acceptance. Unsupported syntax or absent proof stays unresolved (GEN-000077).

When the text starts at the correct x but lines end differently, inspect the actual measure before changing alignment. In GEN-000079 a left-aligned 36rem paragraph wrapper fixed desktop and tablet; it only avoided a mobile pixel regression once the external margin moved from the paragraph to that wrapper. Exact archived replay then had zero pixel difference at 1440, 768 and 375. Keep the original evidence and all normal QA gates.

If a native wrapper sits too low only at narrow widths, inspect the host theme gap as well as the preceding block margin. Preserve the width wrapper and test an explicit top margin on it. Use zero only if the preceding block already supplies the intended gap, and verify wider layouts are unchanged.

Repeatability smoke test: keep the default brief, source panel, Native Gutenberg output, provider settings, and collaborative-planning choice fixed. Only exact History status **Completed** counts. Restart the streak after a failure or code change. Three consecutive passes show this narrowly controlled scenario is repeatable, not that all input types are production-ready.

## Native section width

After Designer approval, the orchestrator uses the measured outer section box at every requested viewport to choose its WordPress placement. A box that reaches both viewport edges maps to Full width. Other sections are compared with the active WordPress content and wide layouts in Chromium, including theme gutters at narrow widths. Ambiguous or unmatched evidence keeps the default alignment. The approval record includes the measurements.

The compiler writes the placement on the outer Core Group. Inner blocks keep their original layouts and content widths. The isolated native preview applies the active theme's bounded width for content and wide sections. A saved Pattern or draft still needs a check in its WordPress template. A template with a fixed outer container can limit Full width to that container.

## Shared report renderer

`plugin/assets/production-rich-content.js` is used in both the live feed and Results. It renders headings, emphasis, inline code, lists, blockquotes, tables and fenced code. Raw mode preserves the original text. Code blocks include copy controls. Developer HTML remains inspectable source, separate from the isolated HTML preview.

Diagram support is a local, bounded subset of Mermaid flowchart notation: flowchart/graph TD, TB, LR, RL or BT; named nodes; single edges per line; optional edge labels. Unsupported syntax falls back to source text. This is not the full Mermaid engine and does not support sequence diagrams or arbitrary Mermaid directives. Code is displayed in monospace, not token-level syntax highlighting. Markdown rendering is similarly a limited subset, not a complete CommonMark/GFM engine.

The renderer constructs DOM/SVG nodes with textContent; raw HTML and Markdown links are never executed or activated. It does not request external assets or use a CDN. During streaming, repaints are throttled; diagrams appear only when the closing fence is present.

## Acceptance

1. Open Setup and start a brief-only job; verify the feed renders headings and lists incrementally.
2. Inspect the Validator report: all nine criteria should be addressed, and the section must not fail solely for missing host metadata.
3. Check a generated Markdown table, inline code, and Raw/Rendered switching in both feed and Results.
4. Request an optional simple Mermaid flowchart in the brief; check the diagram and original source. Unsupported diagrams should remain readable source.
5. Confirm a model-generated HTML tag in a report is displayed as text, not executed.
6. Inspect the Developer HTML preview at different widths; it is review-only and not browser QA.
7. Verify Source Import behavior and reset remain unchanged.

Run the MVP CI workflow for PHP/JS syntax and mocked orchestration checks. A live paid run and UI acceptance are separate from CI.

## AI-first architecture decision

AI Production is the primary development and workspace path. Deterministic Source Import remains available as an explicit fallback. HTML mode is brief-only; Native Gutenberg mode generates a separate HTML/CSS design reference internally, then compiles a restricted native block plan and validates browser evidence. Source Import is **not yet** connected as an externally supplied AI design reference. Retain capture, extraction, asset management, history, previews and save endpoints. Benchmark AI-native Gutenberg against the fallback on Fidelity > Editable > Reusable before considering retirement. No changes to the stable release.

## Production failure diagnostics

Terminal errors are displayed in the live feed and recorded in History. Model generation failure is distinct from successful generation followed by deterministic compiler rejection. The error payload includes stage, code, role, completed model calls and, where available, rejected field path, stop reason and usage metrics. Replay displays recorded failures without inference. Existing archived errors retain only the diagnostics originally recorded. HTML mode makes no automatic repair calls. Gutenberg mode can make paid, budget-authorized, component-scoped repair calls after real QA evidence; see [collaborative production](collaborative-production.md).

When every inner box is offset together on desktop but the mobile positions match, inspect the outermost ancestor before moving individual children. In GEN-000080, a stretch on an inner wrapper still left the stack 296 px off at 1440 px. Setting stretch on the outermost Group fixed the shift; replacing both wrappers with a single centered constrained root and one Flow child also cleared it, with no tablet/mobile pixel change. This centers the column, not its copy. Verify the measured width and all viewports against the approved artifact.

Test allocation before typography when the entire stack shifts. GEN-000081 improved at all widths after stretching the root and clearing unintended inner padding; only the CTA still missed mobile geometry. Its 16px reference size was constant while host fluid typography scaled the native CTA to 14.1px on mobile. An equal-bound clamp restored the measured fixed size and cleared the remaining geometry defect without changing the reference or the QA gates. Do not pin a deliberately fluid reference.

Native Buttons may select a local installed font preset when the host supports that field. If an approved Button must inherit the section body font instead, verify the inherited face in the browser and retain explicit heading overrides. Check the measured button text box and every other text role. Measure an eyebrow separately: changing its line box moves all later elements even if their own alignment and styles match.

When a paragraph's approved computed line height is `normal`, preserve that keyword rather than approximating it with one unitless multiplier. A numeric match at one width is not proof: font rounding moved the entire stack by under a pixel in GEN-000082, enough to fail raster comparison. The native paragraph compiler preserves this literal without allowing arbitrary CSS values. Check widths on both sides of a source breakpoint separately; a fluid clamp approximates a media query but does not reproduce the step.

Do not run a reference CSS selector unchanged against a transformed native control. Bind the approved CTA selector to the unique native plan node and browser observation, then measure visibility and clipping there. GEN-000083 also showed that asset safety needs proof from the final native fragment, not just from the approved HTML. Recollect supported missing evidence against the pinned artifact without changing the historical artifact, pixel baseline, editor receipt rules, or Boss authority.

GEN-000084 showed that an overall design approval can leave a subjective visual requirement undecided. Keep every machine check mandatory. Let Boss settle only an explicitly deferred, Boss-owned visual criterion tied to the current approved reference, with hash-matched screenshot pairs and a specific, current decision for each criterion. An overall approval alone cannot mark those items verified.

## Generic production playbook v1

The runtime loads Global Skills / Techniques / Rules and the current specialist's playbook from `plugin/includes/production-playbook.php`. This is versioned runtime guidance, not the planned AI Knowledge management UI. Guidance does not grant permissions or change artifact response schemas. Repair receives pinned requirement IDs, pass conditions and known review ownership, including previously satisfied requirements.

For an explicit machine-checkable authored native plan constraint, a work-order requirement may carry an optional `nativeGuard` with allowed block types, optional exact native node ID, a registered field and exact allowed values. With no node ID it applies to every matching block in this job; missing matches stay unverified. Null is absence of a local style override, not proof of a computed style. The same guard checks the compiled candidate and proposed repairs before browser QA; it does not replace browser, interaction, or editor verification. Archived specifications are not rewritten. No fixture values belong in the playbook.

Fresh work orders that explicitly restrict font families to inheritance or installed presets must carry the typed check before design. The existing Boss correction loop supplies the approved exact values, checked against the installed slug catalog, rather than the runtime inventing them. Designers receive the slug-to-family inventory. Merely banning remote font requests does not imply this narrower policy. GEN-86 is the regression evidence, not runtime input.

For a legacy unsupported Button font declaration, compiler repair may move it to the closest existing Group only if each text leaf keeps the same effective authored family, including explicitly different neighboring faces. Unknown inheritance, unsupported descendants or a conflicting Group declaration prevent the move. Keep the result subject to browser QA. The GEN-87 archive reproduced this pattern at three widths.

When measured on both artifacts, compare vertical text alignment using text rectangles on both sides. An in-flow decorative pseudo-element may enlarge the reference element box even when native draws the same decoration as its own block. Retain literal block geometry for spacing and overall height, keep screenshot gates and thresholds, and reject true text movement. A visible content CTA can use the same unique native control correspondence as a visual CTA when the reference selector identifies the control rather than making the CSS class itself mandatory.

A full-source literal lookup receipt binds the exact needle. Distinct queries over the same artifact can both find zero matches without becoming the same observation. Identical repeated queries remain stable and still trigger stagnation protection. Archived receipts are retained unchanged.

### Comparing measured CSS across widths

Use the typed style operator `increases` for a permitted computed pixel field when the requirement compares two tested viewport widths. Choose the widths from the job, not from an assumed design. Supply a numeric minimum only when the acceptance explicitly gives one for the narrower viewport. The check compares the rendered values; it does not establish readability, prove a trend between unmeasured widths, or replace visual and accessibility checks. Incomplete snapshots or ambiguous selectors cannot prove the comparison.