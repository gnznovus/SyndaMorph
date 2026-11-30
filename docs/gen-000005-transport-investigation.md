# GEN-000005 Validator transport investigation

## Recorded incident

The GEN-000005 export identifies WordPress job ID 5. The Validator attempt started at 04:53:22 UTC on November 30, 2026. The four upstream model calls completed, Boss approved the reference, and five compiler normalizations were accepted. The submission recorded reference SHA-256 e1bb7f3ae03ab00999b8852381d994d9392375d54f460ea9c11e71124a7e623c and native content SHA-256 cc93916334fe33d1b78bca4a0959de55cd10a17f78f64a149b1660d9920a91ba. Validator returned no deltas and stopped after 153 ms. Its generic transport error carried zero observed tokens and unavailable metering.

The four completed calls account for an estimated $0.009666. The $0.067015 Validator allowance is a reserve for possible unknown spend. It was outside the observed cost. The export contains no Validator request ID, HTTP status, curl error code, or shared service outcome.

## Where the evidence ends

The WordPress bridge at commit 50fca02 generated X-Request-Id inside the curl setup and collapsed non-200 responses, curl failures, parser errors, and missing terminal frames into sm_generation_transport. It discarded the response before saving status or request identity. The backend at 54153ae used an authenticated write-ahead claim and logged completed usage. The old journal lacked request IDs and the claim carried no dispatch or completion result. The archive therefore establishes the WordPress shared stream failure and identifies the lost diagnostics. The particular network, admission, provider, or parser failure and whether inference was dispatched remain unresolved. Matching historical hosted access logs, provider error metadata, and private claim or usage records were unavailable during the investigation.

The historical pause-and-resume route rejected failed GEN jobs. Its cached-call reader also kept the unsuccessful Validator call open because it omitted failure events. The old workflow recorded the compiler handoff before the reviewed candidate baseline, so failed initial validation had no applicable completed-QA checkpoint.

## Recovery

The current bridge archives a request ID and a bounded diagnostic with HTTP status, curl error number, observed delta bytes, and a recognized failure category. Partial token counters stay separate from the unresolved portion of the original reservation. The backend's companion feature branch adds a consumer-scoped lookup of request status and optional encrypted short-term final-response retention.

Open the failed standalone Gutenberg GEN in History and choose **Resume Validator**. The recovery action uses the original job, checks the saved model configuration and renderer build, and reconstructs the exact approved reference and normalized implementation from archived replies. A changed plan or artifact stops before any new provider invocation. New checkpoints preserve the Validator's original evidence. The orchestrator routes a later Validator challenge through the normal Boss dispute path.

When a request ID is present, recovery checks its outcome first. An active request is held for later lookup. A completed response is used as the existing attempt's result. A completed request whose result has expired requires manual review of its recorded accounting. A confirmed pre-dispatch failure may use the one retry. A partial or unknown attempt requires explicit confirmation for one replacement, with the earlier reservation preserved in the budget check. GEN-000005 lacks a historical request ID and follows that last path. Opening History and the confirmation screen makes no model call. If an operator pauses at the same boundary as a Validator failure, Resume applies the same checks and carries the existing reservation forward.

For a new failure, provide the WordPress job identifier, shared request ID, UTC time, sanitized diagnostic, and backend status or usage record to the operator. Keep consumer credentials, prompts, raw provider errors, and screenshot bytes out of incident reports.

## Regressions

The recorded GEN-000005 responses and hashes drive the offline WordPress audit. It verifies exact reconstruction before Validator, exhausted budget, stale artifact refusal, recovered completion, and Boss dispute routing. The same audit replays GEN-000004 and GEN-000060. The backend HTTP fixture injects pre-dispatch rejection, interrupted dispatch, a partial stream, and loss of a completion acknowledgment. Its provider adapter is a deterministic fixture.
