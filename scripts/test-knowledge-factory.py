#!/usr/bin/env python3
"""Isolated negative contracts; no application DB or external services."""
import contextlib
import copy
import importlib.util
import io
import json
import shutil
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location("factory_validator", ROOT / "scripts/validate-knowledge-factory.py")
validator = importlib.util.module_from_spec(spec)
spec.loader.exec_module(validator)

class FactoryContracts(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        shutil.copyfile(ROOT / "modules_statuses.json", self.root / "modules_statuses.json")
        self.base = self.root / "docs/knowledge-factory"
        shutil.copytree(ROOT / "docs/knowledge-factory", self.base)
        for name, enabled in validator.load(self.root / "modules_statuses.json").items():
            if enabled:
                (self.root / "Modules" / name).mkdir(parents=True)
        self.matrix = self.base / "module-readiness.json"
        self.pack = self.base / "domains/finance/vendor-bill-posting.json"

    def mutate(self, path, change):
        data = validator.load(path)
        change(data)
        path.write_text(json.dumps(data), encoding="utf-8")

    def check(self, expected):
        with contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
            self.assertEqual(expected, validator.validate(self.root))

    def test_current_registry(self):
        self.check(0)

    def test_forged_promotion_rejected(self):
        def promote(data):
            row = data["modules"][0]
            row.update(maturity="L5_PRODUCTION_READY", human_process_owner="fake-owner", knowledge_status="VERIFIED", implementation_status="VERIFIED")
            for gate in ("knowledge", "business", "integration", "operational", "release"):
                row["evidence"][gate] = [{"id":"fake", "locator":"fake", "sha":"a"*40, "reviewed_by":"fake", "reviewed_at":"2026-12-07", "status":"VERIFIED"}]
        self.mutate(self.matrix, promote)
        self.check(1)

    def test_duplicate_module_rejected(self):
        self.mutate(self.matrix, lambda d: d["modules"].append(copy.deepcopy(d["modules"][0])))
        self.check(1)

    def test_missing_module_rejected(self):
        self.mutate(self.matrix, lambda d: d["modules"].pop())
        self.check(1)

    def test_unknown_source_rejected(self):
        self.mutate(self.pack, lambda d: d["rules"][0].update(source_ids=["MISSING"]))
        self.check(1)

    def test_unknown_rule_rejected(self):
        self.mutate(self.pack, lambda d: d["scenarios"][0].update(rule_ids=["MISSING"]))
        self.check(1)

    def test_duplicate_source_rejected(self):
        self.mutate(self.pack, lambda d: d["sources"].append(copy.deepcopy(d["sources"][0])))
        self.check(1)

    def test_verified_pack_rejected(self):
        self.mutate(self.pack, lambda d: d.update(status="VERIFIED"))
        self.check(1)

    def test_verified_rule_rejected(self):
        self.mutate(self.pack, lambda d: d["rules"][0].update(status="VERIFIED"))
        self.check(1)

    def test_verified_source_rejected(self):
        self.mutate(self.pack, lambda d: d["sources"][0].update(status="VERIFIED"))
        self.check(1)

    def test_missing_negative_scenario_rejected(self):
        self.mutate(self.pack, lambda d: d.update(scenarios=[s for s in d["scenarios"] if s["type"] == "positive"]))
        self.check(1)

    def test_deleted_pilot_rejected(self):
        self.pack.unlink()
        self.check(1)

if __name__ == "__main__":
    unittest.main(verbosity=2)
