#!/usr/bin/env python3
"""Independent Gherkin inventory planner for Symantics experience specifications.

Parses features/*.feature directly from Gherkin syntax (never from a manually
maintained list) and expands every @SYM-nn scenario across its promised driver
tags into disjoint (scenario_id, driver) execution units.
"""

from __future__ import annotations

import argparse
import hashlib
import json
import re
import sys
from pathlib import Path

SCENARIO_TAG_RE = re.compile(r"^SYM-\d{2}$")
KNOWN_DRIVERS = frozenset(
    {
        "install",
        "cli",
        "lsp",
        "serena",
        "mate",
        "runtime",
        "mail",
        "browser",
        "search",
        "proof",
        "audit",
    }
)


def parse_feature_file(path: Path, repo_root: Path) -> list[dict[str, object]]:
    rel_path = path.relative_to(repo_root).as_posix()
    raw = path.read_bytes()
    digest = hashlib.sha256(raw).hexdigest()
    lines = raw.decode("utf-8").splitlines()

    feature_tags: list[str] = []
    pending_tags: list[str] = []
    seen_feature = False
    feature_title = ""
    scenarios: list[dict[str, object]] = []

    for lineno, line in enumerate(lines, start=1):
        stripped = line.strip()
        if not stripped or stripped.startswith("#"):
            continue
        if stripped.startswith("@"):
            tags = [t.lstrip("@") for t in stripped.split() if t.startswith("@")]
            pending_tags.extend(tags)
            continue
        if stripped.startswith("Feature:"):
            feature_title = stripped[len("Feature:") :].strip()
            feature_tags = list(pending_tags)
            pending_tags.clear()
            seen_feature = True
            continue
        if stripped.startswith(("Scenario:", "Scenario Outline:", "Example:")):
            if not seen_feature:
                raise ValueError(f"{rel_path}:{lineno}: Scenario before Feature header")
            title = stripped.split(":", 1)[1].strip()
            all_tags = feature_tags + pending_tags
            pending_tags.clear()

            sym_ids = [t for t in all_tags if SCENARIO_TAG_RE.match(t)]
            drivers = [t for t in all_tags if not SCENARIO_TAG_RE.match(t)]
            if len(sym_ids) != 1:
                raise ValueError(
                    f"{rel_path}:{lineno}: Expected exactly 1 @SYM-nn tag, found {sym_ids!r}"
                )
            if not drivers:
                raise ValueError(
                    f"{rel_path}:{lineno}: Scenario {sym_ids[0]} has no driver tags"
                )
            unknown = [d for d in drivers if d not in KNOWN_DRIVERS]
            if unknown:
                raise ValueError(
                    f"{rel_path}:{lineno}: Scenario {sym_ids[0]} has unknown driver tags: {unknown!r}"
                )
            if len(set(drivers)) != len(drivers):
                raise ValueError(
                    f"{rel_path}:{lineno}: Scenario {sym_ids[0]} has duplicate driver tags"
                )

            scenarios.append(
                {
                    "scenario_id": sym_ids[0],
                    "title": title,
                    "feature": feature_title,
                    "file": rel_path,
                    "file_sha256": digest,
                    "line": lineno,
                    "drivers": drivers,
                    "step_count": 0,
                }
            )
            continue
        # Count Gherkin step lines on the current scenario
        if scenarios and stripped.startswith(("Given ", "When ", "Then ", "And ", "But ", "* ")):
            scenarios[-1]["step_count"] = int(scenarios[-1]["step_count"]) + 1
        # Other Gherkin lines (Given/When/Then/And/But/Background/description)
        if pending_tags:
            # Tags not followed by Feature or Scenario are invalid unless Background/Rule
            if not stripped.startswith(("Rule:", "Examples:")):
                raise ValueError(
                    f"{rel_path}:{lineno}: Stray tags {pending_tags!r} before {stripped!r}"
                )

    return scenarios


def build_plan(repo_root: Path) -> dict[str, object]:
    features_dir = repo_root / "features"
    if not features_dir.is_dir():
        raise FileNotFoundError(f"Missing features directory: {features_dir}")

    feature_files = sorted(features_dir.glob("*.feature"))
    if not feature_files:
        raise ValueError(f"No .feature files found in {features_dir}")

    scenarios: list[dict[str, object]] = []
    seen_ids: set[str] = set()
    executions: list[dict[str, object]] = []

    for fpath in feature_files:
        for sc in parse_feature_file(fpath, repo_root):
            sid = str(sc["scenario_id"])
            if sid in seen_ids:
                raise ValueError(f"Duplicate scenario ID: {sid}")
            seen_ids.add(sid)
            scenarios.append(sc)
            for driver in sc["drivers"]:  # type: ignore[union-attr]
                executions.append(
                    {
                        "execution_id": f"{sid}::{driver}",
                        "scenario_id": sid,
                        "driver": driver,
                        "title": sc["title"],
                        "file": sc["file"],
                        "line": sc["line"],
                        "step_count": sc["step_count"],
                    }
                )

    by_driver: dict[str, list[str]] = {}
    for ex in executions:
        drv = str(ex["driver"])
        by_driver.setdefault(drv, []).append(str(ex["execution_id"]))

    return {
        "schema_version": 1,
        "scenario_count": len(scenarios),
        "execution_count": len(executions),
        "scenarios": scenarios,
        "executions": executions,
        "by_driver": {k: sorted(v) for k, v in sorted(by_driver.items())},
    }


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Expand Symantics Gherkin execution plan.")
    parser.add_argument(
        "--repo-root",
        type=Path,
        default=Path(__file__).resolve().parents[2],
    )
    parser.add_argument("--driver", default=None, help="Filter planned executions by driver")
    parser.add_argument("--scenario", default=None, help="Filter planned executions by @SYM-nn")
    parser.add_argument("--out", type=Path, default=None, help="Write JSON plan to path")
    args = parser.parse_args(argv)

    plan = build_plan(args.repo_root.resolve())

    if args.driver or args.scenario:
        filtered = [
            ex
            for ex in plan["executions"]  # type: ignore[index]
            if (args.driver is None or ex["driver"] == args.driver)
            and (args.scenario is None or ex["scenario_id"] == args.scenario)
        ]
        if not filtered:
            print(
                json.dumps(
                    {
                        "ok": False,
                        "error": "empty_selection",
                        "driver": args.driver,
                        "scenario": args.scenario,
                    }
                ),
                file=sys.stderr,
            )
            return 2
        plan["selected_executions"] = filtered

    rendered = json.dumps(plan, indent=2) + "\n"
    if args.out is not None:
        args.out.parent.mkdir(parents=True, exist_ok=True)
        args.out.write_text(rendered, encoding="utf-8")
    else:
        sys.stdout.write(rendered)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
