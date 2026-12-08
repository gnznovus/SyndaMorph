# AI agent flow: production readiness

The MVP is already proven. This gate concerns reliability of the agent workflow, not the rest of the plugin.

## Handoff: 2026-12-08 (Bangkok)

- The live checkpoint stopped on its first non-Completed result. GEN-125 passed browser QA and editor validation (8 native blocks), but saved History is still **Verification Pending**. The live streak is **0/3**; there was no live rerun.
- The local verifier now confirms that standalone section markup excludes host-owned fields without claiming that the eventual WordPress page was verified. GEN-125 replay clears all blockers and is eligible for final review; no final owner decision was made.
- The full local WordPress inspection suite passed. The saved GEN-68 through GEN-125 replay rejected 14 stale editor receipts and all 3 changed-evidence approval controls.
- Pull this feature branch on the office laptop. If its Docker renderer predates this branch, rebuild with **docker compose up -d --build --force-recreate renderer** before testing. The Git handoff does not include either laptop's local WordPress History, settings, credentials or generated artifacts. GEN-125 replay needs the original local History.
- Next: freeze the updated build and keep the default prompt, Native Gutenberg, and collaborative planning off. For a separately approved live batch, use exact History Completed, stop on the first non-Completed result and leave the existing shared-backend budget cap unchanged.

## Saved delivery checkpoints (local, no AI)

From the local Docker checkout in PowerShell:

```powershell
Get-Content -Raw scripts/production-delivery-audit.php | docker compose exec -T wordpress php
```

Defaults to GEN-68–124. Override with `docker compose exec -T -e SM_GEN_MIN=115 -e SM_GEN_MAX=125 wordpress php`.
This command only reads History and replays the saved receipt and decision in memory. It neither marks a job complete nor calls a provider. A clear ledger is not equivalent to an approved delivery.

Record checkpoints that clear, ones that need new evidence, and boundaries that must keep rejecting (wrong target, stale editor evidence, changed approval digest). Do not use this mixed-build archive as a first-pass success rate.

## Production acceptance

1. Run the agreed default prompt three times in a row on one unchanged build. Only History status `Completed` qualifies. This is the first checkpoint, not the release gate.
2. On the same frozen build, preselect representative supported inputs and record every first attempt. Report exact completion and visual QA separately, plus failure stage and whether it recovered without a restart. Do not bury failures in retried successes.
3. Prove recovery at the largest handoff risks: repeat the exact editor receipt and reuse an identical saved Boss decision without paying twice; fail closed on a changed digest or an ambiguous unresolved dispatch. Also test interruption before final delivery and recovery of the same candidate.
4. Agree on the production completion target and supported input set before the batch. Keep paid spend within the existing $50 shared breakpoint. No release or deployment is implied by a passing test.
