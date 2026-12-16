"""Check that CI workflows delegate Laravel key handling to the CI helper."""

import os
from pathlib import Path
import re
import subprocess
import sys
from xml.etree import ElementTree


WORKFLOW_KEY_REFERENCE = re.compile(r"\bAPP_KEY\b", re.IGNORECASE)
DOTENV_KEY_ASSIGNMENT = re.compile(r"(?m)^[ \t]*(?:export[ \t]+)?APP_KEY[ \t]*=[ \t]*([^\r\n]*)")


EMPTY_DOTENV_VALUE = re.compile(r"""(?:''|""|null|~)?(?:[ \t]*#.*)?""")


def nonempty_assignment(value: str) -> bool:
    return EMPTY_DOTENV_VALUE.fullmatch(value.strip()) is None

def tracked_files(*patterns: str) -> list[Path]:
    result = subprocess.run(["git", "ls-files", "-z", "--", *patterns], capture_output=True, check=True)

    return [Path(os.fsdecode(path)) for path in result.stdout.split(b"\0") if path]


def read_fixture(path: Path) -> str:
    if path.is_symlink():
        raise OSError("Configuration fixtures must be files within the checkout")

    return path.read_text(encoding="utf-8")


def has_inline_workflow_key() -> bool:
    workflows = tracked_files(".github/workflows/*.yml", ".github/workflows/*.yaml")

    if not workflows:
        raise FileNotFoundError("GitHub workflow fixtures are missing")

    return any(WORKFLOW_KEY_REFERENCE.search(re.sub(r"\\\r?\n[ \t]*", "", read_fixture(path))) for path in workflows)


def has_static_phpunit_key() -> bool:
    return any(
        entry.tag in ("env", "server")
        and entry.get("name") == "APP_KEY"
        and bool((entry.get("value") or "").strip())
        for path in tracked_files("phpunit*.xml") if path.parent == Path(".")
        for entry in ElementTree.fromstring(read_fixture(path)).iter()
    )


def has_static_dotenv_key() -> bool:
    return any(
        nonempty_assignment(value)
        for path in tracked_files(".env*") if path.parent == Path(".")
        for value in DOTENV_KEY_ASSIGNMENT.findall(read_fixture(path))
    )

def main() -> int:
    try:
        if has_inline_workflow_key() or has_static_phpunit_key() or has_static_dotenv_key():
            print(
                "::error::Keep application key generation in the CI helper and static keys out of test configuration.",
                file=sys.stderr,
            )
            return 1
    except (OSError, UnicodeError, subprocess.CalledProcessError, ElementTree.ParseError):
        print("::error::Could not inspect the CI or test configuration.", file=sys.stderr)
        return 1

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
