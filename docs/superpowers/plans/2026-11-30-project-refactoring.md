# Project refactoring execution plan

Approved source: eight-stage plan in the current chat, 2026-11-30. This document records the initial implementation stage. The later instruction authorizes a commit and local main merge after the [event calculation continuation](2026-11-30-event-calculation-execution.md); remote publishing and deployment remain outside the task.

## Constraints

- Preserve Laravel 13 / Inertia 3 / Vue 3 module boundaries and existing HTTP contracts unless explicitly changed by a task.
- Preserve event v2/v3 results, class-wide ranking, linked finals, shared participants, stable seeds and exactly-once energy, payment and experience effects.
- Preserve event -> owners by ID -> pets by ID lock ordering and direct Action correctness.
- Use isolated test databases; do not migrate or modify the application database.
- Test observable behavior, retries, cancellation, concurrency and query work, not file sizes or implementation text.

## Tasks

- [x] 1. Establish baseline checks and current v3 event performance/recovery scenarios.
- [x] 2. Optimize event calculations and design durable phases before shortening transactions; verify output equivalence and existing atomic recovery.
- [x] 3a. Fix regulated-show dog switching without losing classification or saved entries.
- [x] 3b. Make deadline refreshes acknowledge success, retry failures/cancellations, coalesce deadlines and stop on unmount.
- [x] 3c. Separate required and optional care-supply readiness and failures.
- [x] 3d. Align care/work previews with future event reservations.
- [x] 3e. Exclude cancelled actions from admin pending counts.
- [x] 4a. Separate schedule maintenance from HTTP reads, preserving bootstrap, horizon and rules updates.
- [x] 4b. Remove unrelated page work from notification polling and thought creation from every history refresh.
- [x] 5a. Remove redundant lifecycle synchronization while retaining direct Actions and locked chronology guards.
- [x] 5b. Limit hot-path achievements to affected metrics with historical reconciliation and transactional awards.
- [x] 6. Split event read models and breeding preparation; optimize ancestor lookup after measurement.
- [x] 7. Split event-entry/results and breeding UI responsibilities after behavior is stable.
- [x] 8. Run project checks, concurrency/browser checks and comparable load measurements; document rollout compatibility.

## Verification and dependencies

Focused regression tests first, then relevant suites, project checks and isolated load tests. Event restructuring requires crash-between-phases, repeat, concurrent worker/lifecycle, shared-pet and output-equivalence checks before activation. 3a/3b/3c/3e are independent of phase design. 4b defines contracts for 7. Event chronology constrains 5a. 5b requires a reconciliation trigger before filtering. 6/7 preserve stabilized behavior from 3/4.

## Event transaction ruling

The initial Task 2 delivered pure nosework ranking optimization, fixed-input v3 benchmarks and a durable-phase design, retaining calculation inside locks. The [subsequent implementation](2026-11-30-event-calculation-results.md) moves eligible whole-event calculation before locks and validates its inputs before publication. It does not activate partial commits; atomic settlement remains the recovery boundary. Whole-event timings and SQL counts do not establish a general speedup. See [initial results and rollout conditions](2026-11-30-refactoring-results.md) and [event settlement design](2026-11-30-event-settlement-design.md).
