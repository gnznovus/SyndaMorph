# SyndaMorph architectural invariant
The orchestrator is deterministic execution infrastructure, never a production decision-maker.
- Agents own specialist decisions and choose their collaborators. Boss owns production authorization and escalation. Do not hardcode rejection-to-human-review or fixed repair sequences.
- Enforce registered recipients, action authority, message schema, artifact/evidence integrity, budget, permissions, cancellation, output/context bounds, tool allowlists and execution limits. Never interpret an execution suspension as agent agreement or successful production.
- Use the reusable dispatcher for new agent-directed conversations. Do not create parallel orchestration engines. Keep the immutable work order and recorded discussion available; record messages before routing. Never execute untrusted message text as code or tool instructions.
- Preserve protected main and releases unless explicitly authorized. No paid AI calls without approval.
- Test dynamic routing, ordinary disagreement reconciliation, unauthorized actions, termination limits and propagation of execution guard failures. Migrate existing workflows incrementally; do not claim global compliance while legacy decision paths remain.

- Agent communication may use plain text or concise Markdown, tables, code spans and supported Mermaid flowcharts in existing human-readable fields. Reuse the safe shared rich-content renderer; preserve artifact schemas, raw technical evidence and execution authority.

- Operational agent settings belong in the production settings registry and Model Configuration UI; resolve task > agent > global preferences, enforce provider/budget bounds, snapshot each job. Do not introduce duplicate hardcoded operational caps. Security and schema invariants remain code-enforced.

- Urgent meetings are agent-initiated advisory discussions using the shared dispatcher; never automatically approve artifacts or replace stage ownership. Reuse existing budgets, role scope and validation gates. Prefer transactional targeted surgery for existing proposals, HTML and native plans; use artifact-specific adapters, preserve approved content and retain rejected candidates separately.
