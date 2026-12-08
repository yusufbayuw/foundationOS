# FoundationOS Knowledge-Driven AI Factory — Wave 0

Status: governance bootstrap, NOT a production acceptance or verification of a domain. Baseline: `d66f95fd659c439a8b6aa146099eb9429f59b34a` (main, inspected 2026-12-07 WIB). Existing release issues #73, #74, #81–#84 remain authoritative work trackers. This framework supplements them.

## Start here
- [Governance](GOVERNANCE.md): decision rights, orchestration, evidence and release gates.
- [Council](council.json): logical specialist roster and reviewer requirements.
- [Module readiness registry](module-readiness.json): all 47 enabled modules, one proposed golden path each; L0 means only manifest/directory observed, not that more functionality is absent.
- [Master backlog](backlog.json): reconcile current P0 issues and in-flight PRs before new work.
- [Domain evidence standard](DOMAIN_EVIDENCE.md): provenance and acceptance pack contract.
- [Finance pilot](domains/finance/vendor-bill-posting.json): deliberately unverified candidate rule pack for #131 / PR #136.
- [Runtime runbook](RUNTIME.md): conservative VM02 orchestration and handoff.

Run from repository root: `python3 scripts/validate-knowledge-factory.py`. Run negative contracts with `python3 scripts/test-knowledge-factory.py`. The Wave 0 validator checks registry consistency and unverified domain-pack references, rejects every maturity promotion (even with apparently valid metadata), and is not a release gate. CI checks PR head and synthetic integration separately and logs their actual SHAs. It does not certify domain correctness, application security, or operational readiness. A separate human acceptance decision is required.

First release profile is proposed as multi-unit private K-12 foundations, with Campus as a subsequent edition and other capabilities opt-in. All existing modules remain in scope for inventory and development. This change does not enable/disable modules or alter application code, schema, permissions, or deployment.
