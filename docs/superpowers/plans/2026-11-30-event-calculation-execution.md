# Event calculation outside participant locks

> For agentic workers: use superpowers:subagent-driven-development for the implementation and independent review of each task.

**Goal:** Calculate an already frozen, due v3 event before acquiring event/owner/pet locks, then atomically publish only a validated current result.

**Architecture:** A pure calculator produces the whole-event protocol and ordered awards. A preparation adapter captures immutable calculation inputs. The processor validates them under the event lock, retries a changed snapshot once, then uses the existing locked path as a bounded fallback. Effects remain in one transaction.

**Tech stack:** Existing PHP 8.3 / Laravel 13 / PostgreSQL / Pest stack; no dependency or schema changes.

**Spec:** [Event settlement design](2026-11-30-event-settlement-design.md), Recommended first change. The user approved continuing this plan and then committing and merging into local main on 30.11.2026. Pushing or deploying was not requested.

## Global constraints

- Preserve event v2/v3 results, class-wide ranking, linked finals, shared participants, stable seeds and exactly-once energy, payment and experience effects.
- Preserve event -> owners by ID -> pets by ID lock ordering and direct Action correctness.
- Use isolated test databases; do not migrate or modify the application database.
- Test observable behavior, retries, cancellation, concurrency and query work, not file sizes or implementation text.
- Preserve public processDue/processForOwner/hasDueEvents behavior, starts_at/id ordering, limits and processing counts. Existing public freeze/settle phase boundaries remain.
- All titles, career/progress, payouts, releases, notifications and terminal status publish atomically. No durable partial effects or schema migration in this stage.
- Preserve numeric types after the existing Eloquent JSON round trips, tied ranks, repeated award order and every currently supported discipline/regulation revision.
- Reuse current locked owner/member/boarding selection and per-attempt care draws. Prepared data cannot substitute for current mutable rows.

## Review focus

- Integral floating-point results are normalized by the old Eloquent JSON cast before ranking; extraction must preserve this.
- A deleted applicant can leave a foreign group member to release; a changed activity token must survive settlement.
- An event can be completed or rescheduled between preparation and locking; stale calculation must not publish.
- A processor invoked within an existing transaction cannot promise calculation outside that transaction; retain the locked path in that case.
- A transaction retry and two competing processors must not duplicate notifications, titles, career or XP, even when a receipt stores zero experience.

## Task 1: Extract pure regulated calculation

Files: new `Calculators/RegulatedEventResults.php`, `DTO/RegulatedEventCalculation.php`, adapt `Services/RegulatedEventSettlement.php`; tests and fixed reference fixtures.

- [x] Capture reference outputs from the pre-extraction code for fixed IDs/tokens/seeds before changing production. Use immutable expected results/ordered awards, not two calls to the same new calculator as the only parity proof.
- [x] Add failing tests for the pure calculation boundary, complete class ranking, runoff, ties, nosework stage qualification, odor test, canicross qualification, conformation policies 1/2 and group standings. Include integral float normalization and existing mixed-type semantics.
- [x] Extract `RegulatedEventResults::calculate(string $discipline, array $rules, string $seed, array $entries, bool $groupRing, int $showPlacements): RegulatedEventCalculation`. Entries are an ordered list with id, operation_token, is_npc, division, plan and snapshot. The readonly result DTO contains results and nullable ranks keyed by entry ID, plus the ordered award list. Refine PHPDoc shapes as required by PHPStan without introducing a generic framework.
- [x] The calculator uses no models, database, Illuminate collections or config calls. Reuse existing simulators/award calculators/NoseworkStandings. Pass the show placement setting explicitly. Preserve the original JSON normalization points.
- [x] The service still loads current frozen models, invokes the calculator under the existing transaction, applies every prepared result/rank before recording titles, and then performs existing effects. Index entries by ID for award lookup without changing order.
- [x] Run focused unit/architecture and regulated integration cases; obtain independent task review before enabling speculative preparation.

## Task 2: Prepare, validate and atomically apply

Files: `GameEventProcessor.php`, `GameEventSettlement.php`, `RegulatedEventSettlement.php`; new focused preparation service/DTO and PostgreSQL integration worker/test coverage.

- [x] Add regression tests proving preparation happens before owner-lock wait and before the outer transaction for an already frozen due v3 event. Use actual PostgreSQL processes and explicit barriers; a mocked transaction is insufficient.
- [x] Capture the full calculation input without locks. Fingerprint event id/status/discipline/frequency/seed/closes_at/starts_at/ends_at/full rules and ordered frozen entries with id/status/token/user_id/pet_id/is_npc/division/plan/snapshot. Include the runtime show placement scalar; use an unambiguous typed encoding. Prepared results live only in memory in the same call.
- [x] Restrict preparation to already frozen due v3 at top-level transaction depth zero. Registration, overdue combined freeze+settle, historical v2 and caller-owned transactions use the locked path.
- [x] Under the event lock, retain eligibility checks and compare fresh complete inputs before participant locks or writes. A finished/rescheduled event returns false. On mismatch release, recompute once; a second mismatch falls back to locked calculation. Database deadlock retries remain three, and care draws remain stable. Revalidate and lock the exact frozen rows again after participant lock waits, before boarding or any effects.
- [x] Pass a validated optional calculation through the existing settle phases. Resolve owners, members, breeders, boarding, balances and activity tokens from fresh locked rows. Combined registration processing re-reads frozen entries after virtual finalists are created. Use model IDs, not collection positions, when selecting the complete boarding kennel.
- [x] Cover changed rules/seed/entry/roster, terminal status/time changes, bounded repeated invalidation, two processors including owner-scoped processing, crash before apply, rollback after titles and between payout/XP, retry and repeat. Include current group members/activity tokens and boarding-before-prize behavior; retain existing v2/backlog and linked-ring tests.
- [x] Run relevant feature/integration suites and independent review. Never accept a large latency gain if parity, atomic visibility or chronology changed.

## Task 3: Measure, verify, commit and merge

- [x] Compare fixed-input v3 benchmarks before/after. Record elapsed/calculation/transaction time, SQL count/time and result/effect parity. Keep setup outside measurements and use separate clean dog_loadtest schemas.
- [x] Run full server checks after the final implementation, frontend checks/build as needed for the combined branch, and relevant browser cases if new UI behavior changes. Prior UI refactoring already has full browser coverage recorded in its report.
- [x] Update architecture/results documents with actual measurements, remaining limits and deployment requirements. Obtain final review of this continuation and reconcile all findings.
- **Final Git integration:** Commit the authorized refactoring, check main for unrelated edits, merge locally without overwriting user changes, then verify the merged tree and report commit IDs. Do not push/deploy. The actual commit ID and post-merge outcome are recorded in the completion message after this plan is committed.

## Progress

Implementation and independent reviews completed on `codex/project-refactoring`, base `e83a8bfa09eb8aa7a3a1760fddf83ddb94a01d6e`. Final full server run: 2456 passed, 3 skipped, 19757 assertions; frontend 354 passed; PHPStan, Pint, TypeScript, formatting/lint and build passed. See [results](2026-11-30-event-calculation-results.md). Local main was clean at the integration preflight; the user authorized the final commit and merge. The host-managed worktree is `C:/Users/user/.codex/worktrees/dog-refactoring/dog`.
