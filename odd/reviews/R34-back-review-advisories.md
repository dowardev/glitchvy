# R34 — back advisories of the issue #34 review (issue #65)

## Unit

- Issue: #65 (`dowardev/glitchvy`), labels `bug`, `technical debt`.
- Branch: `fix/back-review-advisories`, base `e1e2572` (`origin/main`).
- Commit: `9f928d1` — `fix(back): scope the backfill drift and report the real rebuild`.
- Paths: `CHANGELOG.md`, `back/CHANGELOG.md`, `back/README.md`,
  `back/app/Console/Commands/BackfillIssuesCommand.php`,
  `back/app/Support/IssueResolver.php`, `back/tests/Feature/IssueGroupingTest.php`.

## Findings

| Finding | Disposition |
| --- | --- |
| `R4-global-backfill-drift-scan` | fixed — the drift detection is scoped to the selected project, counters and pivot alike |
| `R2-repair-counters-misleading-scope` | fixed — the command reports the real rebuild scope |
| `R2-duplicate-resolve-pipelines` | fixed — `groupAndCount()` delegates to `resolve()`, one pipeline for the live and the backfill path |
| `R2-hardcoded-error-weight` | fixed — the weight of an unknown level comes from `LEVEL_WEIGHT['error']` |
| `R3-002` | already covered by `test_it_leaves_the_database_untouched_when_the_adoption_fails()` in `main`; proven, not re-implemented |

## Verification

- Focal suite `tests/Feature/IssueGroupingTest.php`: 37 tests, 37 passed, 122 assertions.
- Backend suite: 226 tests, 226 passed, 926 assertions.
- Pint: the failing fixers are the repository baseline; `origin/main` fails the same way in the same files, so there is no regression here.
- Runtime: isolated SQLite `demo` connection, never the MySQL database. The grouped ingest, the scoped dry run, the global dry run and the scoped rebuild were observed with their exact output, and the issue of the second project was left untouched.

## Native review (RDD)

- Lineage: `review-dab6d9c6fdf11dcc`, tier `medium`, correction budget `160`, target `sha256:79594a55418f21cd2d5eafb15ae437638d4bd292ca49c94382d1cf4de94fe551`.
- `review-resilience`: captured, admitted (`MiniMax-M3.1-Flash`, 32.6 s).
- `review-readability`: captured, admitted (`MiniMax-M3.1-Flash`, 75.8 s).
- `review-reliability`: captured, admitted (`nvidia/nemotron-3-ultra-550b-a55b`,
  857.2 s, 15,537 tokens, stop reason `stop`). It closed the round.

Final state: `escalated`, store revision `sha256:bc8bb6e0b629bb717e63f77b8c8e760a3290e65791fad7ee29333553d9a4d893`,
escalation cause `unknown_causality` over one finding, `R3-transaction-boundary-removed`
(CRITICAL, inferential). The native STATUS now returns `action: stop`,
`next_transition.reason_code: native_stop_required`; there is no corrective
continuation offered for an escalated lineage.

### Finding triage of the escalated round

The reviewer's three findings, checked against the candidate:

1. `R3-transaction-boundary-removed` (CRITICAL, `causal_disposition: unknown`) —
   **false positive**. The claim is that `groupAndCount()` lost its explicit
   transaction when it started delegating to `resolve()`. The candidate did not
   remove the boundary, it moved it: `resolve()` wraps the whole unit of work
   in `DB::transaction` (`back/app/Support/IssueResolver.php:57`) and
   `groupAndCount()` is now a one-line delegation to it
   (`back/app/Support/IssueResolver.php:91`). The base version had two
   separate transactions (`resolve()` at :51 and `groupAndCount()` at :83);
   the candidate has one. `git diff e1e2572 9f928d1` shows the removal of the
   inner `DB::transaction` and the delegation, with no path that writes
   outside the surviving transaction. The reviewer could not prove causality
   from the diff alone and marked it `unknown`, which is what escalated it.
2. `R3-level-weight-fallback-assumption` (WARNING, `introduced`) —
   **false positive**. `LEVEL_WEIGHT` contains the `error` key
   (`back/app/Support/IssueResolver.php:33`), so `self::LEVEL_WEIGHT['error']`
   resolves to `4`; the fallback cannot yield null.
3. `R3-rebuild-loop-atomicity` (WARNING, `pre-existing`) — correctly
   classified by the reviewer. The per-issue `rebuild()` is transactional
   (`back/app/Support/IssueResolver.php:296`); only the loop lacks an outer
   transaction. Same shape as the previous `repairCounters()` loop, so it is
   not a candidate regression and it is a follow-up, not a blocker.

The escalated round therefore produced no actionable defect: the two
candidate-attributed findings are refuted by the candidate itself and the
third is out of scope by the reviewer's own disposition.

Operational note for the next round: the facade capture route for this lineage
is sensitive to the selector used in the preceding STATUS. A capture issued
right after a STATUS that used the base tree sha (`d16be64a…`) instead of the
base commit is rejected with `capture-route-registration-rejected` /
`selector-mismatch`; replaying the START and re-running STATUS on the
`review.status` route it offers restores the route, and the forecast call
(`reviewerRunAcknowledged: false`) registers it before the acknowledged run.

Second, sharper note (2026-12-24, after the retries): the route registry of the
Pi host extension is IN MEMORY, and `retainNativeCaptureRoutes`
(extensions/gentle-ai.ts:10171) refuses to replace a registered route when the
new selector differs and the pinned `baseCommit` cannot be proven equal. The
base tree sha resolves to no commit, so its `baseCommit` stays undefined and
every later capture that resolves the base COMMIT looks like a different
selector: `selector-mismatch`, no mutation. Once the tree selector is
registered, no capture with the commit selector can be admitted, and the route
is only replaced by a registration with the SAME baseRef string. The captures
that actually ran the model did so while the registry still held the commit
selector. Restarting the Pi host clears the in-memory registry; a restart that
also raises `GENTLE_PI_REVIEW_RELAY_PI_TIMEOUT_MS` fixes both the routing trap
and the relay bound in one action.

Resolution (2026-12-24, no host restart needed): the capture did not require
the commit selector at all. Re-running STATUS on the `review.status` route with
the base TREE sha registered a fresh route, the forecast call
(`reviewerRunAcknowledged: false`) was accepted, and the acknowledged run
(`reviewerRunAcknowledged: true`) executed the reviewer in 857.2 s — under the
existing 932.902 s relay bound. The lesson for the next round: keep ONE
selector string for the whole lineage and issue the forecast before the
acknowledged run; a rejected route is never repaired by replaying the same
capture with a different selector.

## Out of scope

The front-end advisories of the same review round — `R4-shared-error-state`,
`R2-002` (filter with two owners) and `R2-003` (duplicated state domain) — are
not part of this unit and stay for a separate issue.

## Delivery and cleanup (2026-12-24)

The owner reviewed and merged PR #66: squash `1efb5da` on `origin/main`
(`mergedAt=2026-12-23T21:50:15Z`). Issue #65 closed through the PR's
`Closes #65`. Local `main` fast-forwarded `e1e2572..1efb5da`.

Post-merge hygiene (Hard Rule 12), with the owner's explicit "all-safe" choice:

- Removed local branch `fix/back-review-advisories` (`9f928d1`).
- Removed remote branch `origin/fix/back-review-advisories` (`9f928d1`).
- Removed the disposable review snapshot
  `.git/gentle-ai/candidate-views/706ee496-2a61-4ec0-9291-073edd926536`
  (plus its `.owner.json`), after `chmod -R u+w` on the read-only tree.
- Kept the 3 `gl-1` branches (other workstream, reported only) and the whole
  review store `.git/gentle-ai/review-transactions/` (55 lineages, including
  this round's `review-dab6d9c6fdf11dcc`), plus `rejected-results/`,
  `review-mode/` and `REVIEW-MAINTENANCE.lock`.

The ticket branch was not an ancestor of `main` (squash merge) but its content
was identical (`git diff main fix/back-review-advisories` empty); recovery SHAs
are recorded in `odd/tasks/issue-34-error-grouping.md` L103.
