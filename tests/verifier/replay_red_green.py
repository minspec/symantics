#!/usr/bin/env python3
"""Historical RED -> GREEN ledger replayer for Symantics.

Reads docs/contracts/red-green-ledger.json while running strictly outside any
checked-out historical worktree. For each selected guarantee:
  1. Verifies strict git ancestry (prior_product_sha <= red_commit < green_commit <= HEAD).
  2. Checks out red_commit and green_commit via `git worktree add --detach` in a
     disposable temporary directory.
  3. Builds versioned package artifacts directly from each worktree's packages.
  4. Executes the exact recorded command against each worktree with isolated
     receipt and artifact directories.
  5. Verifies red_commit fails at the exact recorded `red_assertion` (unless
     explicitly marked `pre_existing_characterization`) and green_commit passes.
  6. Unconditionally removes all temporary detached worktrees in `finally:`.
"""

from __future__ import annotations

import argparse
import json
import os
import shutil
import subprocess
import sys
import tempfile
import time
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

REPO_ROOT = Path(__file__).resolve().parents[2]
DEFAULT_LEDGER = REPO_ROOT / "docs/contracts/red-green-ledger.json"


def run_cmd(
    cmd: list[str],
    *,
    cwd: Path,
    env: dict[str, str] | None = None,
    timeout: int = 300,
) -> subprocess.CompletedProcess[str]:
    merged = os.environ.copy()
    if env:
        merged.update(env)
    return subprocess.run(
        cmd,
        cwd=str(cwd),
        env=merged,
        capture_output=True,
        text=True,
        timeout=timeout,
    )


def git_rev_parse(repo_root: Path, ref: str) -> str | None:
    proc = run_cmd(["git", "-C", str(repo_root), "rev-parse", "--verify", f"{ref}^{{commit}}"], cwd=repo_root)
    if proc.returncode != 0:
        return None
    return proc.stdout.strip()


def git_is_ancestor(repo_root: Path, ancestor: str, descendant: str) -> bool:
    proc = run_cmd(
        ["git", "-C", str(repo_root), "merge-base", "--is-ancestor", ancestor, descendant],
        cwd=repo_root,
    )
    return proc.returncode == 0


def ensure_worktree_dependencies(
    worktree: Path,
    driver: str,
    composer_bin: str,
    prepared_flags: set[tuple[str, str]],
    commit_sha: str,
) -> None:
    """Installs gitignored test/harness dependencies inside a detached worktree."""
    # Acceptance harness (Behat + drivers)
    if (commit_sha, "tests") not in prepared_flags:
        tests_dir = worktree / "tests"
        if (tests_dir / "composer.json").is_file() and not (tests_dir / "vendor/bin/behat").is_file():
            install_cmd = (
                [composer_bin, "install", "--no-interaction", "--no-progress", "--prefer-dist"]
                if (tests_dir / "composer.lock").is_file()
                else [composer_bin, "update", "--no-interaction", "--no-progress", "--prefer-dist"]
            )
            proc = run_cmd(install_cmd, cwd=tests_dir, timeout=240)
            if proc.returncode != 0:
                raise RuntimeError(
                    f"Failed installing tests/ dependencies in worktree {commit_sha[:12]}:\n{proc.stdout}\n{proc.stderr}"
                )
        prepared_flags.add((commit_sha, "tests"))

    # Retrieval benchmark dependencies (SYM-15::search)
    if driver == "search" and (commit_sha, "retrieval") not in prepared_flags:
        ret_dir = worktree / "research/retrieval"
        if (ret_dir / "composer.json").is_file() and not (ret_dir / "vendor/autoload.php").is_file():
            install_cmd = (
                [composer_bin, "install", "--no-interaction", "--no-progress", "--prefer-dist"]
                if (ret_dir / "composer.lock").is_file()
                else [composer_bin, "update", "--no-interaction", "--no-progress", "--prefer-dist"]
            )
            proc = run_cmd(install_cmd, cwd=ret_dir, timeout=240)
            if proc.returncode != 0:
                raise RuntimeError(
                    f"Failed installing research/retrieval/ dependencies in worktree {commit_sha[:12]}:\n{proc.stdout}\n{proc.stderr}"
                )
        prepared_flags.add((commit_sha, "retrieval"))

    # Browser Playwright dependencies (SYM-13/14::browser)
    if driver == "browser" and (commit_sha, "browser") not in prepared_flags:
        browser_dir = worktree / "tests/browser"
        if (browser_dir / "package.json").is_file() and not (browser_dir / "node_modules").is_dir():
            npm_cmd = (
                ["npm", "ci", "--no-audit", "--no-fund"]
                if (browser_dir / "package-lock.json").is_file()
                else ["npm", "install", "--no-audit", "--no-fund"]
            )
            proc = run_cmd(npm_cmd, cwd=browser_dir, timeout=240)
            if proc.returncode != 0:
                raise RuntimeError(
                    f"Failed installing tests/browser/ node_modules in worktree {commit_sha[:12]}:\n{proc.stdout}\n{proc.stderr}"
                )
        prepared_flags.add((commit_sha, "browser"))


def build_worktree_artifacts(
    worktree: Path,
    out_dir: Path,
    version: str,
    php_bin: str,
    include_mate: bool,
) -> Path:
    cmd = [
        php_bin,
        str(worktree / "tools/build-artifacts.php"),
        f"--out={out_dir}",
        f"--version={version}",
        f"--repo-root={worktree}",
    ]
    if include_mate and (worktree / "integrations/mate/composer.json").is_file():
        cmd.append("--include-mate")
    proc = run_cmd(cmd, cwd=worktree, timeout=120)
    if proc.returncode != 0:
        raise RuntimeError(
            f"tools/build-artifacts.php failed in {worktree} (exit {proc.returncode}):\n{proc.stdout}\n{proc.stderr}"
        )
    return out_dir


def adapt_recorded_command(
    raw_command: list[str],
    php_bin: str,
    composer_bin: str,
    receipt_dir: Path | None,
    artifacts_dir: Path | None,
) -> list[str]:
    """Preserves the exact recorded command while binding python/php/composer and receipt/artifact dirs."""
    cmd = list(raw_command)
    if cmd and cmd[0] in ("python", "python3"):
        cmd[0] = sys.executable

    is_symantics_ci = len(cmd) >= 3 and cmd[1] == "tools/symantics-ci.py"
    if is_symantics_ci:
        # Insert global --php / --composer overrides right before subcommand.
        cmd = [cmd[0], cmd[1], "--php", php_bin, "--composer", composer_bin, *cmd[2:]]
        if "run-scenario" in cmd:
            if receipt_dir is not None and "--receipt-dir" not in cmd:
                cmd.extend(["--receipt-dir", str(receipt_dir)])
            if artifacts_dir is not None and "--artifacts-repo" not in cmd:
                cmd.extend(["--artifacts-repo", str(artifacts_dir)])
    return cmd


def positive_controls_ok(receipt: dict[str, Any] | None) -> bool:
    if not isinstance(receipt, dict):
        return False
    controls = receipt.get("positive_controls")
    if not isinstance(controls, dict) or len(controls) == 0:
        return False
    return all(isinstance(v, dict) and v.get("passed") is True for v in controls.values())


def execute_in_worktree(
    worktree: Path,
    commit_sha: str,
    entry: dict[str, Any],
    phase: str,
    version: str,
    tmp_root: Path,
    php_bin: str,
    composer_bin: str,
    prepared_flags: set[tuple[str, str]],
) -> dict[str, Any]:
    scenario_id = str(entry["scenario_id"])
    driver = str(entry["driver"])
    raw_command = [str(x) for x in entry["command"]]
    is_run_scenario = "run-scenario" in raw_command

    started = time.monotonic()
    ensure_worktree_dependencies(worktree, driver, composer_bin, prepared_flags, commit_sha)

    artifacts_dir: Path | None = None
    receipt_dir: Path | None = None
    if is_run_scenario:
        safe_tag = f"{scenario_id}-{driver}-{phase}-{commit_sha[:8]}"
        artifacts_dir = build_worktree_artifacts(
            worktree=worktree,
            out_dir=tmp_root / f"artifacts-{safe_tag}",
            version=version,
            php_bin=php_bin,
            include_mate=(driver == "mate"),
        )
        receipt_dir = tmp_root / f"receipts-{safe_tag}"
        receipt_dir.mkdir(parents=True, exist_ok=True)

    cmd = adapt_recorded_command(raw_command, php_bin, composer_bin, receipt_dir, artifacts_dir)
    proc = run_cmd(cmd, cwd=worktree, timeout=300)

    receipt: dict[str, Any] | None = None
    if receipt_dir is not None:
        rpath = receipt_dir / f"{scenario_id}-{driver}.json"
        if rpath.is_file():
            try:
                receipt = json.loads(rpath.read_text(encoding="utf-8"))
            except json.JSONDecodeError:
                receipt = None

    return {
        "phase": phase,
        "commit": commit_sha,
        "command": cmd,
        "exit_code": proc.returncode,
        "duration_seconds": round(time.monotonic() - started, 3),
        "receipt": receipt,
        "observed_status": receipt.get("status") if isinstance(receipt, dict) else ("passed" if proc.returncode == 0 else "failed"),
        "observed_assertion": receipt.get("assertion_id") if isinstance(receipt, dict) else None,
        "receipt_candidate_sha": receipt.get("candidate_sha") if isinstance(receipt, dict) else None,
        "controls_passed": positive_controls_ok(receipt) if is_run_scenario else (proc.returncode == 0),
        "stderr_tail": proc.stderr[-800:] if proc.stderr else "",
    }


def select_entries(
    entries: list[dict[str, Any]],
    scenarios: list[str] | None,
    joins: list[str] | None,
) -> list[dict[str, Any]]:
    selected = entries
    if joins:
        join_set = set(joins)
        selected = [e for e in selected if e.get("join") in join_set]
    if scenarios:
        wanted = set(scenarios)
        filtered = []
        matched_tokens: set[str] = set()
        for e in selected:
            exec_id = f"{e['scenario_id']}::{e['driver']}"
            sc_id = str(e["scenario_id"])
            if exec_id in wanted:
                filtered.append(e)
                matched_tokens.add(exec_id)
            elif sc_id in wanted:
                filtered.append(e)
                matched_tokens.add(sc_id)
        missing = sorted(wanted - matched_tokens)
        if missing:
            raise ValueError(f"Requested scenario/execution ID(s) not found in ledger: {missing}")
        selected = filtered
    return selected


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Replay historical RED -> GREEN ledger entries in detached worktrees.")
    parser.add_argument("--repo-root", type=Path, default=REPO_ROOT)
    parser.add_argument("--ledger", type=Path, default=DEFAULT_LEDGER)
    parser.add_argument("--php", default="php", help="PHP binary override")
    parser.add_argument("--composer", default="composer", help="Composer binary override")
    parser.add_argument(
        "--scenarios",
        nargs="*",
        default=None,
        help="Execution IDs (e.g. SYM-03::cli) or scenario IDs (e.g. SYM-03) to replay",
    )
    parser.add_argument(
        "--join",
        nargs="*",
        default=None,
        help="Filter ledger entries by join name (e.g. join-1 join-2)",
    )
    parser.add_argument("--out", type=Path, default=None, help="Write JSON replay report to path")
    args = parser.parse_args(argv)

    repo_root = args.repo_root.resolve()
    ledger_path = args.ledger.resolve()
    if not ledger_path.is_file():
        sys.stderr.write(f"Ledger file not found: {ledger_path}\n")
        return 2

    ledger_data = json.loads(ledger_path.read_text(encoding="utf-8"))
    all_entries = ledger_data.get("entries", [])
    if not isinstance(all_entries, list) or not all_entries:
        sys.stderr.write("Ledger contains zero entries.\n")
        return 2

    try:
        entries = select_entries(all_entries, args.scenarios, args.join)
    except ValueError as exc:
        sys.stderr.write(f"{exc}\n")
        return 2

    if not entries:
        sys.stderr.write("Selection matched zero ledger entries.\n")
        return 2

    head_sha = git_rev_parse(repo_root, "HEAD")
    if head_sha is None:
        sys.stderr.write("Unable to resolve HEAD commit.\n")
        return 2

    started = time.monotonic()
    created_worktrees: dict[str, Path] = {}
    prepared_flags: set[tuple[str, str]] = set()
    results: list[dict[str, Any]] = []

    with tempfile.TemporaryDirectory(prefix="symantics-replay-") as tmp:
        tmp_path = Path(tmp)
        try:
            def checkout_worktree(commit_sha: str) -> Path:
                if commit_sha in created_worktrees:
                    return created_worktrees[commit_sha]
                wt_dir = tmp_path / f"wt-{commit_sha[:12]}"
                proc = run_cmd(
                    ["git", "-C", str(repo_root), "worktree", "add", "--detach", str(wt_dir), commit_sha],
                    cwd=repo_root,
                    timeout=120,
                )
                if proc.returncode != 0:
                    raise RuntimeError(
                        f"git worktree add failed for {commit_sha}:\n{proc.stdout}\n{proc.stderr}"
                    )
                created_worktrees[commit_sha] = wt_dir
                return wt_dir

            for idx, entry in enumerate(entries):
                exec_id = f"{entry['scenario_id']}::{entry['driver']}"
                red_ref = str(entry["red_commit"])
                green_ref = str(entry["green_commit"])
                prior_ref = entry.get("prior_product_sha")
                expected_red_assertion = str(entry["red_assertion"])
                is_characterization = expected_red_assertion == "pre_existing_characterization"
                is_run_scenario = "run-scenario" in [str(x) for x in entry["command"]]

                red_sha = git_rev_parse(repo_root, red_ref)
                green_sha = git_rev_parse(repo_root, green_ref)
                prior_sha = git_rev_parse(repo_root, str(prior_ref)) if prior_ref else None

                ancestry_issues: list[str] = []
                if red_sha is None:
                    ancestry_issues.append(f"Unresolvable red_commit {red_ref}")
                if green_sha is None:
                    ancestry_issues.append(f"Unresolvable green_commit {green_ref}")
                if red_sha and green_sha:
                    if red_sha == green_sha:
                        ancestry_issues.append("red_commit and green_commit must be distinct commits")
                    if not git_is_ancestor(repo_root, red_sha, green_sha):
                        ancestry_issues.append(f"red_commit {red_sha[:12]} is not an ancestor of green_commit {green_sha[:12]}")
                    if not git_is_ancestor(repo_root, green_sha, head_sha):
                        ancestry_issues.append(f"green_commit {green_sha[:12]} is not an ancestor of HEAD {head_sha[:12]}")
                    if not git_is_ancestor(repo_root, red_sha, head_sha):
                        ancestry_issues.append(f"red_commit {red_sha[:12]} is not an ancestor of HEAD {head_sha[:12]}")
                if prior_ref and (prior_sha is None or (red_sha and not git_is_ancestor(repo_root, prior_sha, red_sha))):
                    ancestry_issues.append(f"prior_product_sha {prior_ref} is not an ancestor of red_commit")

                if ancestry_issues or red_sha is None or green_sha is None:
                    results.append(
                        {
                            "execution_id": exec_id,
                            "join": entry.get("join"),
                            "ok": False,
                            "ancestry_ok": False,
                            "ancestry_issues": ancestry_issues,
                            "red_commit": red_ref,
                            "green_commit": green_ref,
                            "expected_red_assertion": expected_red_assertion,
                        }
                    )
                    continue

                red_wt = checkout_worktree(red_sha)
                green_wt = checkout_worktree(green_sha)

                base_ver = 200 + idx * 4
                red_run = execute_in_worktree(
                    worktree=red_wt,
                    commit_sha=red_sha,
                    entry=entry,
                    phase="red",
                    version=f"0.1.{base_ver + 1}",
                    tmp_root=tmp_path,
                    php_bin=args.php,
                    composer_bin=args.composer,
                    prepared_flags=prepared_flags,
                )
                green_run = execute_in_worktree(
                    worktree=green_wt,
                    commit_sha=green_sha,
                    entry=entry,
                    phase="green",
                    version=f"0.1.{base_ver + 2}",
                    tmp_root=tmp_path,
                    php_bin=args.php,
                    composer_bin=args.composer,
                    prepared_flags=prepared_flags,
                )

                issues: list[str] = []
                if is_run_scenario:
                    if red_run["receipt_candidate_sha"] != red_sha:
                        issues.append(
                            f"RED receipt candidate_sha {red_run['receipt_candidate_sha']!r} != {red_sha!r}"
                        )
                    if green_run["receipt_candidate_sha"] != green_sha:
                        issues.append(
                            f"GREEN receipt candidate_sha {green_run['receipt_candidate_sha']!r} != {green_sha!r}"
                        )

                if is_characterization:
                    red_verified = red_run["exit_code"] == 0 and red_run["observed_status"] == "passed"
                    if not red_verified:
                        issues.append(
                            f"pre_existing_characterization failed on red_commit (exit={red_run['exit_code']})"
                        )
                else:
                    if is_run_scenario:
                        red_verified = (
                            red_run["exit_code"] != 0
                            and red_run["observed_status"] == "failed"
                            and red_run["observed_assertion"] == expected_red_assertion
                        )
                        if not red_verified:
                            issues.append(
                                f"RED mismatch: exit={red_run['exit_code']}, status={red_run['observed_status']!r}, "
                                f"observed_assertion={red_run['observed_assertion']!r}, expected={expected_red_assertion!r}"
                            )
                    else:
                        red_verified = red_run["exit_code"] != 0
                        if not red_verified:
                            issues.append(f"RED non-scenario command unexpectedly passed on {red_sha[:12]}")

                green_verified = (
                    green_run["exit_code"] == 0
                    and green_run["observed_status"] == "passed"
                    and green_run["controls_passed"] is True
                )
                if not green_verified:
                    issues.append(
                        f"GREEN failed: exit={green_run['exit_code']}, status={green_run['observed_status']!r}, "
                        f"controls_passed={green_run['controls_passed']!r}, assertion={green_run['observed_assertion']!r}"
                    )

                entry_ok = len(issues) == 0 and red_verified and green_verified
                results.append(
                    {
                        "execution_id": exec_id,
                        "join": entry.get("join"),
                        "guarantee": entry.get("guarantee"),
                        "ok": entry_ok,
                        "ancestry_ok": True,
                        "characterization": is_characterization,
                        "red_commit": red_sha,
                        "green_commit": green_sha,
                        "expected_red_assertion": expected_red_assertion,
                        "observed_red_assertion": red_run["observed_assertion"],
                        "red_exit_code": red_run["exit_code"],
                        "red_controls_passed": red_run["controls_passed"],
                        "red_duration_seconds": red_run["duration_seconds"],
                        "green_exit_code": green_run["exit_code"],
                        "green_controls_passed": green_run["controls_passed"],
                        "green_duration_seconds": green_run["duration_seconds"],
                        "issues": issues,
                    }
                )
        finally:
            for wt_dir in created_worktrees.values():
                run_cmd(
                    ["git", "-C", str(repo_root), "worktree", "remove", "--force", str(wt_dir)],
                    cwd=repo_root,
                    timeout=60,
                )
                if wt_dir.exists():
                    shutil.rmtree(wt_dir, ignore_errors=True)
            run_cmd(["git", "-C", str(repo_root), "worktree", "prune"], cwd=repo_root, timeout=60)

    verified_count = sum(1 for r in results if r.get("ok") is True)
    ok = len(results) > 0 and verified_count == len(results)

    report = {
        "schema_version": 1,
        "ok": ok,
        "head_sha": head_sha,
        "ledger": str(ledger_path.relative_to(repo_root)) if ledger_path.is_relative_to(repo_root) else str(ledger_path),
        "replayed_count": len(results),
        "verified_count": verified_count,
        "duration_seconds": round(time.monotonic() - started, 3),
        "recorded_at": datetime.now(timezone.utc).isoformat(timespec="seconds"),
        "entries": results,
    }

    rendered = json.dumps(report, indent=2) + "\n"
    if args.out is not None:
        args.out.parent.mkdir(parents=True, exist_ok=True)
        args.out.write_text(rendered, encoding="utf-8")
    sys.stdout.write(rendered)
    return 0 if ok else 1


if __name__ == "__main__":
    raise SystemExit(main())
