# Issue #115 — CI deduplication (updated 8 December 2026)

## Scope and decision

Supersedes the October 25 draft/ready tiering proposal in this PR. Main has already consolidated the application from 7,897 to 100 PHPUnit cases; the current full suite is quick enough that draft risk tiering and parallel coverage sharding are unnecessary for this phase.

Base main: `d66f95fd659c439a8b6aa146099eb9429f59b34a`. Baseline [Tests run 47777497691](https://github.com/yusufbayuw/foundationOS/actions/runs/47777497691): 100 tests, 3,966 assertions, 14 jobs, 668 seconds aggregate job elapsed. Ten duplicate SQLite named-suite jobs account for 278 seconds; projected four core jobs total 390 seconds (41.6% lower aggregate elapsed, not billing minutes or wall-clock). Re-measure on the candidate, distinguish estimates from observed results, compare actual test count and assertions against the baseline when no application/test code changes.

## Implementation

- Execute all ten suites once in mandatory full PHPUnit (PHP 8.4) with existing PCOV scope, emitting both Clover and JUnit.
- Retain four independent core job names: PHPUnit, Coverage (80% minimum), PostgreSQL integration and migration smoke, MariaDB migration smoke. Preserve identical PHP/coverage config and existing test files, PostgreSQL priority suite commands, MariaDB schema smoke, and external CI security/lint/static/backup gates.
- Remove ten repeated SQLite suite jobs, not ten suites. Reuse the suite evidence attester from PR #129 inside the full job; fail if any named suite has no successful JUnit execution evidence. Preserve negative test parity and intentional failing regression fixture, add coordinated omission and empty JUnit negative fixtures.
- Run full tests on all PRs (including drafts) and main pushes. No skipping based on draft/risk or path. No new permanent PHPUnit cases or deletions. No fixed upper limit on future business-critical test cases.
- PR #127 and #128 are older stacked experiments; do not merge them. PR #129 overlaps the new JUnit attestation and obsolete security changes; reconcile after this PR is verified, not by blanket merge.

## Governance and acceptance

On 8 December 2026 Termalin read-only GitHub API inspection reported main protected=false and no active branch rules; required-status endpoint returned Branch not protected. No protection settings changed. This permits removing obsolete job names without silently breaking an existing required check, but does NOT authorize auto-merge. Before unattended merging, owner must enforce up-to-date required core and independent security/backup/static checks and reviews. Until then no merge without complete green evidence and explicit review.

- [ ] Candidate full PHPUnit/coverage passes with unchanged suite selection, current test count/assertions and all ten JUnit attestations.
- [ ] Both config omissions, intentionally failing regression and missing JUnit evidence are rejected.
- [ ] PostgreSQL, MariaDB, scoped >=80% coverage, all security/quality/backup/lint/static/release gates pass on integrated candidate.
- [ ] Measure actual four-job duration vs baseline; record exact head and actual checked-out integration SHA.
- [ ] Review PR #135 dependency/backup stabilization; do not mark release ready based on test speed.
- [ ] Independent review and manual merge decision. No production deployment.

Rollback: revert only workflow, parity script and attester changes to restore named suite reruns. No application runtime, tests, schema, secrets or production data changes.
