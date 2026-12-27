#!/usr/bin/env python3
"""Unified local and CI entrypoint for Symantics verification.

Provides the exact same commands locally and inside GitHub Actions:
- list-stories          List parsed Gherkin scenarios and driver pairs
- check-architecture    Validate package dependency boundaries & domain purity
- check-attribution     Verify zero AI/agent attribution in commits & tracked files
- build-artifacts       Build versioned zip distributions + local Composer repo
- test-packages         Copy each package to an isolated dir, install deps + sibling
                        artifacts, and run its own composer test command
- rehearse-extraction   Copy only packages/analysis/src/Domain + its focused ResolverTest
                        into a disposable dir and run PHPUnit with no other checkout access
- run-scenario          Run one scenario through one selected driver via Behat
- run-driver            Run every planned scenario for one driver tag via Behat
- reconcile             Reconcile a Gherkin execution plan against raw receipts & fault reports
- calibrate-faults      Run the controlled four-arm fault calibration suite
- replay-red-green      Replay historical RED -> GREEN ledger commits in detached worktrees
"""

from __future__ import annotations

import argparse
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import time
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parents[1]

FORBIDDEN_ATTRIBUTION_RE = re.compile(
    r"(?i)(co-authored-by\s*:.*\b(claude|gemini|gpt|openai|anthropic|copilot|cursor|bot|ai|assistant|grok|antigravity)\b"
    r"|generated\s+(with|by)\s+(claude|gemini|gpt|openai|anthropic|copilot|ai|grok|antigravity)"
    r"|assisted\s+by\s+(claude|gemini|gpt|openai|anthropic|copilot|ai|grok|antigravity))"
)


def run_cmd(
    cmd: list[str],
    *,
    cwd: Path | None = None,
    env: dict[str, str] | None = None,
    check: bool = True,
) -> subprocess.CompletedProcess[str]:
    merged_env = os.environ.copy()
    if env:
        merged_env.update(env)
    proc = subprocess.run(
        cmd,
        cwd=str(cwd) if cwd else None,
        env=merged_env,
        capture_output=True,
        text=True,
    )
    if check and proc.returncode != 0:
        sys.stderr.write(f"Command failed ({proc.returncode}): {' '.join(cmd)}\n")
        if proc.stdout:
            sys.stderr.write(f"--- stdout ---\n{proc.stdout}\n")
        if proc.stderr:
            sys.stderr.write(f"--- stderr ---\n{proc.stderr}\n")
        raise SystemExit(proc.returncode)
    return proc


def cmd_list_stories(args: argparse.Namespace) -> int:
    plan_cmd = [sys.executable, str(REPO_ROOT / "tests/verifier/plan.py")]
    if args.driver:
        plan_cmd.extend(["--driver", args.driver])
    if args.scenario:
        plan_cmd.extend(["--scenario", args.scenario])
    proc = run_cmd(plan_cmd, check=False)
    sys.stdout.write(proc.stdout)
    if proc.stderr:
        sys.stderr.write(proc.stderr)
    return proc.returncode


def cmd_check_architecture(args: argparse.Namespace) -> int:
    php_bin = args.php or "php"
    proc = run_cmd([php_bin, str(REPO_ROOT / "tools/check-architecture.php")], check=False)
    sys.stdout.write(proc.stdout)
    if proc.stderr:
        sys.stderr.write(proc.stderr)
    return proc.returncode


def cmd_check_attribution(args: argparse.Namespace) -> int:
    issues: list[str] = []
    # Check git commit messages and authors on current branch since base
    log_proc = run_cmd(
        ["git", "-C", str(REPO_ROOT), "log", "--no-merges", "--format=%H%x1f%an%x1f%ae%x1f%B%x1e"],
        check=True,
    )
    for record in log_proc.stdout.split("\x1e"):
        record = record.strip()
        if not record:
            continue
        parts = record.split("\x1f", 3)
        if len(parts) < 4:
            continue
        sha, author, email, body = parts
        if author not in ("xormania", "xor"):
            issues.append(f"Commit {sha[:12]} has unexpected author {author!r}")
        if email != "127287135+xormania@users.noreply.github.com":
            issues.append(f"Commit {sha[:12]} has unexpected email {email!r}")
        if FORBIDDEN_ATTRIBUTION_RE.search(body):
            issues.append(f"Commit {sha[:12]} contains forbidden attribution trailer/phrase")

    # Check tracked files (excluding AGENTS.md and this checker script itself)
    ls_proc = run_cmd(["git", "-C", str(REPO_ROOT), "ls-files"], check=True)
    for rel in ls_proc.stdout.splitlines():
        if rel in ("AGENTS.md", "tools/symantics-ci.py"):
            continue
        fpath = REPO_ROOT / rel
        if not fpath.is_file():
            continue
        try:
            text = fpath.read_text(encoding="utf-8")
        except UnicodeDecodeError:
            continue
        if FORBIDDEN_ATTRIBUTION_RE.search(text):
            issues.append(f"Tracked file {rel} contains forbidden attribution phrase")

    if issues:
        print(json.dumps({"ok": False, "issues": issues}, indent=2))
        return 1
    print(json.dumps({"ok": True, "checked": "commits_and_tracked_files"}))
    return 0


def cmd_build_artifacts(args: argparse.Namespace) -> int:
    php_bin = args.php or "php"
    cmd = [
        php_bin,
        str(REPO_ROOT / "tools/build-artifacts.php"),
        f"--out={args.out}",
        f"--version={args.version}",
    ]
    if args.include_mate:
        cmd.append("--include-mate")
    proc = run_cmd(cmd, check=False)
    sys.stdout.write(proc.stdout)
    if proc.stderr:
        sys.stderr.write(proc.stderr)
    return proc.returncode


def cmd_test_packages(args: argparse.Namespace) -> int:
    php_bin = args.php or "php"
    composer_bin = args.composer or "composer"
    packages = args.packages or ["attributes", "analysis", "bundle"]
    started = time.monotonic()

    with tempfile.TemporaryDirectory(prefix="symantics-pkg-iso-") as tmp:
        tmp_path = Path(tmp)
        repo_dir = tmp_path / "composer-repo"
        run_cmd(
            [
                php_bin,
                str(REPO_ROOT / "tools/build-artifacts.php"),
                f"--out={repo_dir}",
                "--version=0.1.0",
            ]
        )

        results: dict[str, dict[str, object]] = {}
        for pkg in packages:
            pkg_src = REPO_ROOT / "packages" / pkg
            pkg_iso = tmp_path / f"isolated-{pkg}"
            shutil.copytree(
                pkg_src,
                pkg_iso,
                ignore=shutil.ignore_patterns("vendor", "composer.lock", ".phpunit*"),
            )

            composer_json_path = pkg_iso / "composer.json"
            meta = json.loads(composer_json_path.read_text(encoding="utf-8"))
            if pkg in ("analysis", "bundle"):
                repos = meta.get("repositories", [])
                if not isinstance(repos, list):
                    repos = []
                repos.insert(0, {"type": "composer", "url": f"file://{repo_dir}"})
                meta["repositories"] = repos
                composer_json_path.write_text(
                    json.dumps(meta, indent=4, sort_keys=False) + "\n",
                    encoding="utf-8",
                )

            t0 = time.monotonic()
            install_args = [
                composer_bin,
                "update",
                "--no-interaction",
                "--no-progress",
                "--prefer-dist",
            ]
            if args.prefer_lowest:
                install_args.append("--prefer-lowest")
            run_cmd(install_args, cwd=pkg_iso)
            test_proc = run_cmd([composer_bin, "test"], cwd=pkg_iso, check=False)
            duration = round(time.monotonic() - t0, 3)

            results[pkg] = {
                "ok": test_proc.returncode == 0,
                "exit_code": test_proc.returncode,
                "duration_seconds": duration,
                "prefer_lowest": bool(args.prefer_lowest),
                "stdout": test_proc.stdout,
                "stderr": test_proc.stderr,
            }
            if test_proc.returncode != 0:
                print(json.dumps({"ok": False, "packages": results}, indent=2))
                return test_proc.returncode

        summary = {
            "ok": True,
            "php": run_cmd([php_bin, "-r", "echo PHP_VERSION;"]).stdout.strip(),
            "prefer_lowest": bool(args.prefer_lowest),
            "total_duration_seconds": round(time.monotonic() - started, 3),
            "packages": {
                k: {
                    "ok": v["ok"],
                    "duration_seconds": v["duration_seconds"],
                }
                for k, v in results.items()
            },
        }
        print(json.dumps(summary, indent=2))
        return 0


def cmd_rehearse_extraction(args: argparse.Namespace) -> int:
    """Copy ONLY packages/analysis/src/Domain and packages/analysis/tests/Domain/ResolverTest.php
    into a disposable directory with a fresh PHP-only composer.json (phpunit dev dep only),
    ensuring zero checkout, PHP-Parser, Symfony, Twig, CLI, or LSP dependencies.
    """
    php_bin = args.php or "php"
    composer_bin = args.composer or "composer"

    domain_src = REPO_ROOT / "packages/analysis/src/Domain"
    resolver_test = REPO_ROOT / "packages/analysis/tests/Domain/ResolverTest.php"
    if not domain_src.is_dir() or not resolver_test.is_file():
        print(
            json.dumps(
                {
                    "ok": False,
                    "error": "Resolver domain or focused ResolverTest.php missing",
                }
            ),
            file=sys.stderr,
        )
        return 2

    with tempfile.TemporaryDirectory(prefix="symantics-extract-resolver-") as tmp:
        tmp_path = Path(tmp)
        shutil.copytree(domain_src, tmp_path / "src/Domain")
        (tmp_path / "tests/Domain").mkdir(parents=True, exist_ok=True)
        shutil.copy2(resolver_test, tmp_path / "tests/Domain/ResolverTest.php")

        moved_files = sorted(
            p.relative_to(tmp_path).as_posix()
            for p in tmp_path.rglob("*.php")
        )

        minimal_composer = {
            "name": "disposable/resolver-extraction-rehearsal",
            "type": "project",
            "require": {"php": ">=8.4"},
            "require-dev": {"phpunit/phpunit": "^13.5"},
            "autoload": {
                "psr-4": {"Minspec\\Symantics\\Analysis\\Domain\\": "src/Domain/"}
            },
            "autoload-dev": {
                "psr-4": {
                    "Minspec\\Symantics\\Analysis\\Tests\\Domain\\": "tests/Domain/"
                }
            },
        }
        (tmp_path / "composer.json").write_text(
            json.dumps(minimal_composer, indent=4) + "\n",
            encoding="utf-8",
        )

        t0 = time.monotonic()
        run_cmd(
            [composer_bin, "update", "--no-interaction", "--no-progress", "--prefer-dist"],
            cwd=tmp_path,
        )
        test_proc = run_cmd(
            [php_bin, "vendor/bin/phpunit", "tests/Domain/ResolverTest.php"],
            cwd=tmp_path,
            check=False,
        )
        duration = round(time.monotonic() - t0, 3)

        report = {
            "ok": test_proc.returncode == 0,
            "capability": "resolver",
            "moved_files": moved_files,
            "runtime_dependencies": ["php >=8.4"],
            "dev_dependencies": ["phpunit/phpunit ^13.5"],
            "excluded_dependencies": [
                "nikic/php-parser",
                "symfony/*",
                "twig/twig",
                "minspec/symantics-attributes",
                "minspec/symantics-bundle",
            ],
            "duration_seconds": duration,
            "replay_command": "python3 tools/symantics-ci.py rehearse-extraction",
            "phpunit_output": test_proc.stdout.strip(),
        }
        print(json.dumps(report, indent=2))
        return test_proc.returncode


def cmd_run_scenario(args: argparse.Namespace) -> int:
    # Validate scenario/driver pair against the parsed Gherkin plan first
    plan_proc = run_cmd(
        [
            sys.executable,
            str(REPO_ROOT / "tests/verifier/plan.py"),
            "--scenario",
            args.scenario,
            "--driver",
            args.driver,
        ],
        check=False,
    )
    if plan_proc.returncode != 0:
        sys.stderr.write(plan_proc.stderr)
        return plan_proc.returncode

    behat_bin = REPO_ROOT / "tests/vendor/bin/behat"
    if not behat_bin.is_file():
        sys.stderr.write("Missing tests/vendor/bin/behat. Run composer install in tests/.\n")
        return 5

    env = {
        "SYMANTICS_DRIVER": args.driver,
        "SYMANTICS_SCENARIO": args.scenario,
        "SYMANTICS_REPO_ROOT": str(REPO_ROOT),
    }
    if args.receipt_dir:
        env["SYMANTICS_RECEIPT_DIR"] = str(Path(args.receipt_dir).resolve())
    if args.artifacts_repo:
        env["SYMANTICS_ARTIFACTS_REPO"] = str(Path(args.artifacts_repo).resolve())

    tag_expr = f"@{args.scenario}&&@{args.driver}"
    cmd = [
        args.php or "php",
        str(behat_bin),
        "--config",
        str(REPO_ROOT / "tests/behat.php"),
        "--strict",
        "--tags",
        tag_expr,
    ]
    proc = run_cmd(cmd, cwd=REPO_ROOT, env=env, check=False)
    sys.stdout.write(proc.stdout)
    if proc.stderr:
        sys.stderr.write(proc.stderr)
    return proc.returncode


def cmd_run_driver(args: argparse.Namespace) -> int:
    plan_proc = run_cmd(
        [
            sys.executable,
            str(REPO_ROOT / "tests/verifier/plan.py"),
            "--driver",
            args.driver,
        ],
        check=False,
    )
    if plan_proc.returncode != 0:
        sys.stderr.write(plan_proc.stderr)
        return plan_proc.returncode

    plan_data = json.loads(plan_proc.stdout)
    selected = plan_data.get("selected_executions", [])
    if not isinstance(selected, list) or not selected:
        sys.stderr.write(f"No planned executions found for driver {args.driver!r}.\n")
        return 2

    failures: list[str] = []
    results: list[dict[str, object]] = []
    for ex in selected:
        scenario_id = str(ex["scenario_id"])
        driver = str(ex["driver"])
        exec_id = str(ex["execution_id"])
        sys.stdout.write(f"=== Running {exec_id} ===\n")
        sys.stdout.flush()

        sc_args = argparse.Namespace(
            php=args.php,
            composer=args.composer,
            scenario=scenario_id,
            driver=driver,
            receipt_dir=args.receipt_dir,
            artifacts_repo=args.artifacts_repo,
        )
        rc = cmd_run_scenario(sc_args)
        results.append({"execution_id": exec_id, "exit_code": rc, "ok": rc == 0})
        if rc != 0:
            failures.append(exec_id)

    summary = {
        "driver": args.driver,
        "planned_count": len(selected),
        "passed_count": len(selected) - len(failures),
        "failed_ids": failures,
        "ok": len(failures) == 0,
        "executions": results,
    }
    sys.stdout.write(json.dumps(summary, indent=2) + "\n")
    return 0 if not failures else 1


def cmd_reconcile(args: argparse.Namespace) -> int:
    cmd = [
        sys.executable,
        str(REPO_ROOT / "tests/verifier/reconcile.py"),
        "--plan",
        str(args.plan),
        "--receipts-dir",
        str(args.receipts_dir),
    ]
    if args.candidate_sha:
        cmd.extend(["--candidate-sha", args.candidate_sha])
    for fpath in args.fault_report or []:
        cmd.extend(["--fault-report", str(fpath)])
    if args.out:
        cmd.extend(["--out", str(args.out)])

    proc = run_cmd(cmd, cwd=REPO_ROOT, check=False)
    sys.stdout.write(proc.stdout)
    if proc.stderr:
        sys.stderr.write(proc.stderr)
    return proc.returncode


def cmd_calibrate_faults(args: argparse.Namespace) -> int:
    cmd = [
        sys.executable,
        str(REPO_ROOT / "tests/verifier/calibrate_faults.py"),
        "--php",
        args.php or "php",
        "--composer",
        args.composer or "composer",
    ]
    if args.faults:
        cmd.append("--faults")
        cmd.extend(args.faults)
    if args.out:
        cmd.extend(["--out", str(args.out)])

    proc = run_cmd(cmd, cwd=REPO_ROOT, check=False)
    sys.stdout.write(proc.stdout)
    if proc.stderr:
        sys.stderr.write(proc.stderr)
    return proc.returncode


def cmd_replay_red_green(args: argparse.Namespace) -> int:
    cmd = [
        sys.executable,
        str(REPO_ROOT / "tests/verifier/replay_red_green.py"),
        "--php",
        args.php or "php",
        "--composer",
        args.composer or "composer",
    ]
    if args.ledger:
        cmd.extend(["--ledger", str(args.ledger)])
    if args.scenarios:
        cmd.append("--scenarios")
        cmd.extend(args.scenarios)
    if args.join:
        cmd.append("--join")
        cmd.extend(args.join)
    if args.out:
        cmd.extend(["--out", str(args.out)])

    proc = run_cmd(cmd, cwd=REPO_ROOT, check=False)
    sys.stdout.write(proc.stdout)
    if proc.stderr:
        sys.stderr.write(proc.stderr)
    return proc.returncode


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Symantics CI & developer CLI")
    parser.add_argument("--php", default=None, help="PHP binary override")
    parser.add_argument("--composer", default=None, help="Composer binary override")
    sub = parser.add_subparsers(dest="command", required=True)

    p_list = sub.add_parser("list-stories")
    p_list.add_argument("--driver", default=None)
    p_list.add_argument("--scenario", default=None)
    p_list.set_defaults(func=cmd_list_stories)

    p_arch = sub.add_parser("check-architecture")
    p_arch.set_defaults(func=cmd_check_architecture)

    p_attr = sub.add_parser("check-attribution")
    p_attr.set_defaults(func=cmd_check_attribution)

    p_build = sub.add_parser("build-artifacts")
    p_build.add_argument("--out", required=True)
    p_build.add_argument("--version", default="0.1.0")
    p_build.add_argument("--include-mate", action="store_true")
    p_build.set_defaults(func=cmd_build_artifacts)

    p_pkgs = sub.add_parser("test-packages")
    p_pkgs.add_argument("--packages", nargs="*", default=None)
    p_pkgs.add_argument("--prefer-lowest", action="store_true")
    p_pkgs.set_defaults(func=cmd_test_packages)

    p_ext = sub.add_parser("rehearse-extraction")
    p_ext.set_defaults(func=cmd_rehearse_extraction)

    p_run = sub.add_parser("run-scenario")
    p_run.add_argument("--scenario", required=True)
    p_run.add_argument("--driver", required=True)
    p_run.add_argument("--receipt-dir", default=None)
    p_run.add_argument("--artifacts-repo", default=None)
    p_run.set_defaults(func=cmd_run_scenario)

    p_drv = sub.add_parser("run-driver")
    p_drv.add_argument("--driver", required=True)
    p_drv.add_argument("--receipt-dir", default=None)
    p_drv.add_argument("--artifacts-repo", default=None)
    p_drv.set_defaults(func=cmd_run_driver)

    p_rec = sub.add_parser("reconcile")
    p_rec.add_argument("--plan", required=True)
    p_rec.add_argument("--receipts-dir", required=True)
    p_rec.add_argument("--candidate-sha", default=None)
    p_rec.add_argument("--fault-report", action="append", default=None)
    p_rec.add_argument("--out", default=None)
    p_rec.set_defaults(func=cmd_reconcile)

    p_cal = sub.add_parser("calibrate-faults")
    p_cal.add_argument("--faults", nargs="*", default=None)
    p_cal.add_argument("--out", default=None)
    p_cal.set_defaults(func=cmd_calibrate_faults)

    p_rep = sub.add_parser("replay-red-green")
    p_rep.add_argument("--ledger", default=None)
    p_rep.add_argument("--scenarios", nargs="*", default=None)
    p_rep.add_argument("--join", nargs="*", default=None)
    p_rep.add_argument("--out", default=None)
    p_rep.set_defaults(func=cmd_replay_red_green)

    args = parser.parse_args(argv)
    return int(args.func(args))


if __name__ == "__main__":
    raise SystemExit(main())
