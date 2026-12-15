"""Check that CI workflows delegate Laravel key handling to the CI helper."""

from pathlib import Path
import re
import sys
from xml.etree import ElementTree


WORKFLOW_KEY_REFERENCE = re.compile(r"\bAPP_KEY\b")
DOTENV_KEY_ASSIGNMENT = re.compile(r"(?m)^[ \t]*(?:export[ \t]+)?APP_KEY[ \t]*=[ \t]*([^\r\n]*)")


def nonempty_assignment(value: str) -> bool:
    value = value.strip()

    return not value.startswith("#") and value.strip("'\"").strip() not in ("", "null", "~")


def has_inline_workflow_key() -> bool:
    workflows = Path(".github/workflows")

    if not workflows.is_dir():
        raise FileNotFoundError("GitHub workflow directory is missing")

    return any(
        WORKFLOW_KEY_REFERENCE.search(path.read_text(encoding="utf-8"))
        for pattern in ("*.yml", "*.yaml")
        for path in workflows.glob(pattern)
    )


def has_static_phpunit_key() -> bool:
    return any(
        entry.tag in ("env", "server")
        and entry.get("name") == "APP_KEY"
        and bool((entry.get("value") or "").strip())
        for path in Path(".").glob("phpunit*.xml")
        for entry in ElementTree.parse(path).iter()
    )


def has_static_dotenv_key() -> bool:
    return any(
        nonempty_assignment(value)
        for path in Path(".").glob(".env*") if path.is_file()
        for value in DOTENV_KEY_ASSIGNMENT.findall(path.read_text(encoding="utf-8"))
    )


def main() -> int:
    try:
        if has_inline_workflow_key() or has_static_phpunit_key() or has_static_dotenv_key():
            print(
                "::error::Keep application key generation in the CI helper and static keys out of test configuration.",
                file=sys.stderr,
            )
            return 1
    except (OSError, UnicodeError, ElementTree.ParseError):
        print("::error::Could not inspect the CI or test configuration.", file=sys.stderr)
        return 1

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
