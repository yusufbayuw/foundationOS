#!/usr/bin/env python3
"""Wave 0 structural and candidate-pack validation, never release certification."""
import json
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SHA = re.compile(r"^[0-9a-f]{40}$")
KINDS = {"AS_IS", "LAW", "STANDARD", "POLICY", "DESIGN", "UNKNOWN"}
SOURCE_STATES = {"REPORTED_NOT_REPRODUCED", "REVIEW_REQUIRED", "CANDIDATE_ONLY"}
ID = re.compile(r"^[A-Z0-9][A-Z0-9_-]+$")

def load(path):
    return json.loads(path.read_text(encoding="utf-8"))

def nonempty(value):
    return isinstance(value, str) and bool(value.strip())

def indexed(items, label, errors):
    out = {}
    if not isinstance(items, list) or not items:
        errors.append(f"{label}: nonempty list required")
        return out
    for item in items:
        if not isinstance(item, dict):
            errors.append(f"{label}: object required")
            continue
        key = item.get("id")
        if not isinstance(key, str) or not ID.fullmatch(key):
            errors.append(f"{label}: invalid ID")
        elif key in out:
            errors.append(f"{label}: duplicate ID {key}")
        else:
            out[key] = item
    return out

def validate_pack(pack, label, errors):
    def fail(message):
        errors.append(f"{label}: {message}")
    if pack.get("schema_version") != 1:
        fail("unsupported schema_version")
    if not isinstance(pack.get("pack_id"), str) or not ID.fullmatch(pack["pack_id"]):
        fail("invalid pack_id")
    if pack.get("status") != "UNVERIFIED":
        fail("Wave 0: pack must remain UNVERIFIED")
    for key in ("scope", "acceptance"):
        if not nonempty(pack.get(key)):
            fail(f"missing {key}")
    for key in ("issues", "existing_prs"):
        values = pack.get(key)
        if not isinstance(values, list) or not values or any(type(x) is not int or x <= 0 for x in values) or len(values) != len(set(values)):
            fail(f"invalid {key}")
    sources = indexed(pack.get("sources"), f"{label}: sources", errors)
    rules = indexed(pack.get("rules"), f"{label}: rules", errors)
    scenarios = indexed(pack.get("scenarios"), f"{label}: scenarios", errors)
    for key, source in sources.items():
        if source.get("kind") not in KINDS or source.get("status") not in SOURCE_STATES or not nonempty(source.get("locator")):
            fail(f"invalid candidate source {key}")
    for key, rule in rules.items():
        if rule.get("status") != "CANDIDATE" or rule.get("classification") not in KINDS or not nonempty(rule.get("statement")):
            fail(f"invalid candidate rule {key}")
        refs = rule.get("source_ids")
        if not isinstance(refs, list) or not refs or any(not isinstance(x, str) or x not in sources for x in refs):
            fail(f"unknown or missing source reference {key}")
        elif len(refs) != len(set(refs)):
            fail(f"duplicate source reference {key}")
    for key, scenario in scenarios.items():
        if scenario.get("type") not in {"positive", "negative"} or not all(nonempty(scenario.get(k)) for k in ("input", "expected")):
            fail(f"invalid scenario {key}")
        refs = scenario.get("rule_ids")
        if not isinstance(refs, list) or not refs or any(not isinstance(x, str) or x not in rules for x in refs):
            fail(f"unknown or missing rule reference {key}")
        elif len(refs) != len(set(refs)):
            fail(f"duplicate rule reference {key}")
    if {s.get("type") for s in scenarios.values()} != {"positive", "negative"}:
        fail("both positive and negative scenarios required")

def validate(root=ROOT):
    errors = []
    base = root / "docs" / "knowledge-factory"
    manifest = load(root / "modules_statuses.json")
    matrix = load(base / "module-readiness.json")
    council = load(base / "council.json")
    backlog = load(base / "backlog.json")
    expected = {k for k, v in manifest.items() if v is True}
    role_ids = [r["id"] for r in council["roles"]]
    roles = set(role_ids)
    if len(roles) != len(role_ids):
        errors.append("duplicate council role")
    rows = matrix["modules"]
    names = [r["module"] for r in rows]
    if len(names) != len(set(names)) or set(names) != expected:
        errors.append(f"Manifest mismatch: missing={expected-set(names)}, extra={set(names)-expected}, duplicate={len(names)!=len(set(names))}")
    if not SHA.fullmatch(matrix["baseline_sha"]) or backlog["baseline_sha"] != matrix["baseline_sha"]:
        errors.append("Invalid or inconsistent baseline SHA")
    for row in rows:
        module = row["module"]
        def fail(message):
            errors.append(f"{module}: {message}")
        if module not in expected or not (root / "Modules" / module).is_dir():
            fail("enabled module directory missing")
        if row["domain_owner"] not in roles or row["risk"] not in {"high", "medium", "low"}:
            fail("unmapped role or risk")
        if row["wave"] not in {1, 2, 3, 4} or row["release_issue"] != 80 + row["wave"]:
            fail("invalid wave or release issue")
        if not nonempty(row["golden_path"]):
            fail("golden path missing")
        # Until independently authenticated gate-specific evidence and human approval
        # exist, even syntactically perfect evidence must not unlock a promotion.
        if row["maturity"] != "L0_STRUCTURAL":
            fail("Wave 0: maturity promotion disabled")
        if row["knowledge_status"] != "UNVERIFIED" or row["implementation_status"] != "UNASSESSED":
            fail("Wave 0: verification claims disabled")
        for gate in ("knowledge", "business", "integration", "operational", "release"):
            if row["evidence"].get(gate) != []:
                fail(f"Wave 0: {gate} evidence must remain empty; candidate records belong in rule packs")
    if backlog.get("no_auto_merge") is not True or council["execution"].get("initial_max_concurrent_heavy_jobs") != 1:
        errors.append("unsafe bootstrap execution configuration")
    packs = sorted((base / "domains").rglob("*.json"))
    if not packs or not (base / "domains/finance/vendor-bill-posting.json").is_file():
        errors.append("missing required Finance pilot pack")
    pack_ids = set()
    for path in packs:
        pack = load(path)
        validate_pack(pack, str(path.relative_to(base)), errors)
        key = pack.get("pack_id")
        if isinstance(key, str):
            if key in pack_ids:
                errors.append(f"duplicate pack ID {key}")
            pack_ids.add(key)
    print(f"Knowledge factory (Wave 0 only): {len(rows)} module rows, {len(roles)} logical roles, {len(packs)} candidate packs, {len(errors)} error(s)")
    for e in errors:
        print(f"FAIL: {e}", file=sys.stderr)
    return 1 if errors else 0

if __name__ == "__main__":
    try:
        sys.exit(validate())
    except (OSError, ValueError, TypeError, KeyError, AttributeError) as exc:
        print(f"FAIL: malformed input: {exc}", file=sys.stderr)
        sys.exit(1)
