#!/usr/bin/env python3
"""Check public factory registry completeness; no domain or runtime certification."""
import json
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
BASE = ROOT / "docs" / "knowledge-factory"
LEVELS = ["L0_STRUCTURAL", "L1_KNOWLEDGE_VERIFIED", "L2_BUSINESS_COMPLETE",
          "L3_INTEGRATION_COMPLETE", "L4_OPERATIONALLY_VERIFIED", "L5_PRODUCTION_READY"]
GATES = ["knowledge", "business", "integration", "operational", "release"]
SHA = re.compile(r"^[0-9a-f]{40}$")
def load(path):
    return json.loads(path.read_text(encoding="utf-8"))
def validate():
    errors = []
    manifest = load(ROOT / "modules_statuses.json")
    matrix = load(BASE / "module-readiness.json")
    council = load(BASE / "council.json")
    backlog = load(BASE / "backlog.json")
    expected = {k for k, v in manifest.items() if v is True}
    roles = {r["id"] for r in council["roles"]}
    rows = matrix["modules"]
    names = [r["module"] for r in rows]
    if len(names) != len(set(names)) or set(names) != expected:
        errors.append(f"Manifest mismatch: missing={expected-set(names)}, extra={set(names)-expected}, duplicate={len(names)!=len(set(names))}")
    if not SHA.fullmatch(matrix["baseline_sha"]) or backlog["baseline_sha"] != matrix["baseline_sha"]:
        errors.append("Invalid or inconsistent baseline SHA")
    for row in rows:
        module = row["module"]
        def fail(msg):
            errors.append(f"{module}: {msg}")
        if not (ROOT / "Modules" / module).is_dir():
            fail("module directory missing")
        if row["domain_owner"] not in roles or row["risk"] not in {"high", "medium", "low"}:
            fail("unmapped role or risk")
        if row["wave"] not in {1, 2, 3, 4} or row["release_issue"] != 80 + row["wave"]:
            fail("invalid wave or release issue")
        if not row["golden_path"].strip():
            fail("golden path missing")
        if row["maturity"] not in LEVELS:
            fail("invalid maturity"); continue
        level = LEVELS.index(row["maturity"])
        if level >= 1 and (not row["human_process_owner"] or row["knowledge_status"] != "VERIFIED"):
            fail("L1+ requires human owner and verified knowledge")
        if level >= 2 and row["implementation_status"] != "VERIFIED":
            fail("L2+ requires verified implementation")
        for gate in GATES[:level]:
            evidence = row["evidence"].get(gate, [])
            if not evidence:
                fail(f"missing {gate} evidence")
            for e in evidence:
                if not isinstance(e, dict) or any(not e.get(k) for k in ("id", "locator", "sha", "reviewed_by", "reviewed_at")) or e.get("status") != "VERIFIED" or not SHA.fullmatch(str(e.get("sha", ""))):
                    fail(f"malformed/unverified {gate} evidence")
    if not backlog.get("no_auto_merge") or council["execution"].get("initial_max_concurrent_heavy_jobs") != 1:
        errors.append("unsafe bootstrap execution configuration")
    print(f"Knowledge factory: {len(rows)} module rows, {len(roles)} logical roles, {len(errors)} error(s)")
    for e in errors:
        print(f"FAIL: {e}", file=sys.stderr)
    return 1 if errors else 0

if __name__ == "__main__":
    sys.exit(validate())
