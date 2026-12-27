#!/usr/bin/env python3
"""Controlled fault calibration harness for Symantics.

Copies candidate packages into a disposable temporary workspace (never mutating
the live repository working tree) and runs a four-arm calibration protocol for
each registered fault:
  1. Clean baseline build -> must pass with healthy controls.
  2. Harmless comment-only build -> changed bytes verified in zip archive, must pass.
  3. Targeted fault build -> changed bytes verified in zip archive, must fail ONLY
     at the designated assertion while all positive controls stay green.
  4. Restored original bytes build -> exact clean SHA-256 verified on disk & zip,
     must pass again.

Emits a structured JSON report directly compatible with
`tests/verifier/reconcile.py --fault-report`.
"""

from __future__ import annotations

import argparse
import hashlib
import json
import os
import shutil
import subprocess
import sys
import tempfile
import time
import xml.etree.ElementTree as ET
import zipfile
from dataclasses import dataclass
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

REPO_ROOT = Path(__file__).resolve().parents[2]


@dataclass(frozen=True)
class FaultSpec:
    fault_id: str
    scenario_id: str
    driver: str
    target_file: str
    zip_package: str
    zip_entry: str
    search: str
    replace: str
    designated_assertion: str
    description: str
    rehearsal_designated_test: str | None = None

    @property
    def execution_id(self) -> str:
        return f"{self.scenario_id}::{self.driver}"


FAULT_SPECS: tuple[FaultSpec, ...] = (
    FaultSpec(
        fault_id="fault-drop-route-prefix",
        scenario_id="SYM-05",
        driver="cli",
        target_file="packages/analysis/src/Extraction/SymfonyRouteExtractor.php",
        zip_package="minspec-symantics-analysis",
        zip_entry="src/Extraction/SymfonyRouteExtractor.php",
        search="$fullRouteName = $importPrefix . $classPrefix . $methodRouteName;",
        replace="$fullRouteName = $classPrefix . $methodRouteName;",
        designated_assertion="SYM-05.show_route_resolved_with_3_refs",
        description="Drops routing import namePrefix concatenation when composing Symfony route names.",
    ),
    FaultSpec(
        fault_id="fault-ignore-stale-snapshot",
        scenario_id="SYM-07",
        driver="cli",
        target_file="packages/analysis/src/Application/Analyzer.php",
        zip_package="minspec-symantics-analysis",
        zip_entry="src/Application/Analyzer.php",
        search="throw new StaleSnapshotException($expectedSnapshot, $currentSnapshot);",
        replace="return; // calibration fault: stale snapshot mismatch ignored",
        designated_assertion="SYM-07.cli_stale_exit_code",
        description="Disables expected_snapshot mismatch rejection in Analyzer::assertSnapshotFresh().",
    ),
    FaultSpec(
        fault_id="fault-hide-fragment-mismatch",
        scenario_id="SYM-12",
        driver="mail",
        target_file="packages/analysis/src/Extraction/CrossLanguageFlowExtractor.php",
        zip_package="minspec-symantics-analysis",
        zip_entry="src/Extraction/CrossLanguageFlowExtractor.php",
        search="if ($prodPrefix !== $destPrefix) {",
        replace="if (false && $prodPrefix !== $destPrefix) {",
        designated_assertion="SYM-12.explain_fragment_mismatch_finding",
        description="Suppresses fragment.mismatch finding when URL fragment prefix disagrees with Twig anchor.",
    ),
    FaultSpec(
        fault_id="fault-owner-collapse-resolver",
        scenario_id="SYM-06",
        driver="runtime",
        target_file="packages/analysis/src/Domain/Resolver.php",
        zip_package="minspec-symantics-analysis",
        zip_entry="src/Domain/Resolver.php",
        search="$dedup = $fact->site->dedupKey();",
        replace="$dedup = explode('::', $fact->site->owner)[0];",
        designated_assertion="SYM-06.static_collision_ambiguous",
        description="Collapses distinct declaration sites sharing a class owner inside Domain\\Resolver.",
        rehearsal_designated_test="testIdenticalSiteDeduplicatesWhileDistinctSitesOnSameOwnerSurvive",
    ),
)


def sha256_bytes(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def sha256_file(path: Path) -> str:
    return sha256_bytes(path.read_bytes())


def git_head_sha(repo_root: Path) -> str:
    proc = subprocess.run(
        ["git", "-C", str(repo_root), "rev-parse", "HEAD"],
        capture_output=True,
        text=True,
        check=True,
    )
    return proc.stdout.strip()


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


def copy_candidate_packages(repo_root: Path, dest: Path) -> None:
    """Copies only package/build inputs into a disposable candidate root."""
    ignore = shutil.ignore_patterns("vendor", "composer.lock", ".phpunit*", ".git", "node_modules")
    shutil.copytree(repo_root / "packages", dest / "packages", ignore=ignore)
    if (repo_root / "integrations").is_dir():
        shutil.copytree(repo_root / "integrations", dest / "integrations", ignore=ignore)
    if (repo_root / "LICENSE").is_file():
        shutil.copy2(repo_root / "LICENSE", dest / "LICENSE")


def build_candidate_artifacts(
    repo_root: Path,
    candidate_root: Path,
    out_dir: Path,
    version: str,
    php_bin: str,
) -> dict[str, Any]:
    proc = run_cmd(
        [
            php_bin,
            str(repo_root / "tools/build-artifacts.php"),
            f"--out={out_dir}",
            f"--version={version}",
            f"--repo-root={candidate_root}",
        ],
        cwd=repo_root,
        timeout=120,
    )
    if proc.returncode != 0:
        raise RuntimeError(
            f"build-artifacts.php failed (exit {proc.returncode}):\n{proc.stdout}\n{proc.stderr}"
        )
    return json.loads(proc.stdout)


def read_zip_entry_sha256(artifacts_dir: Path, zip_package: str, version: str, entry: str) -> str:
    zip_path = artifacts_dir / "dist" / f"{zip_package}-{version}.zip"
    if not zip_path.is_file():
        raise FileNotFoundError(f"Built package archive not found: {zip_path}")
    with zipfile.ZipFile(zip_path, "r") as zf:
        data = zf.read(entry)
    return sha256_bytes(data)


def run_scenario_arm(
    repo_root: Path,
    scenario_id: str,
    driver: str,
    artifacts_repo: Path,
    receipt_dir: Path,
    php_bin: str,
) -> tuple[int, dict[str, Any] | None, str, str]:
    receipt_dir.mkdir(parents=True, exist_ok=True)
    cmd = [
        sys.executable,
        str(repo_root / "tools/symantics-ci.py"),
        "--php",
        php_bin,
        "run-scenario",
        "--scenario",
        scenario_id,
        "--driver",
        driver,
        "--receipt-dir",
        str(receipt_dir),
        "--artifacts-repo",
        str(artifacts_repo),
    ]
    proc = run_cmd(cmd, cwd=repo_root, timeout=300)
    receipt_path = receipt_dir / f"{scenario_id}-{driver}.json"
    receipt: dict[str, Any] | None = None
    if receipt_path.is_file():
        try:
            receipt = json.loads(receipt_path.read_text(encoding="utf-8"))
        except json.JSONDecodeError:
            receipt = None
    return proc.returncode, receipt, proc.stdout, proc.stderr


def controls_all_passed(receipt: dict[str, Any] | None) -> bool:
    if not isinstance(receipt, dict):
        return False
    controls = receipt.get("positive_controls")
    if not isinstance(controls, dict) or len(controls) == 0:
        return False
    return all(isinstance(v, dict) and v.get("passed") is True for v in controls.values())


class ResolverRehearsalHarness:
    """Isolated PHP-only extraction rehearsal environment for Domain\\Resolver."""

    def __init__(self, tmp_root: Path, php_bin: str, composer_bin: str) -> None:
        self.dir = tmp_root / "rehearsal-resolver"
        self.dir.mkdir(parents=True, exist_ok=True)
        self.php_bin = php_bin
        self.composer_bin = composer_bin
        self._initialized = False

    def _ensure_installed(self) -> None:
        if self._initialized:
            return
        minimal_composer = {
            "name": "disposable/calibration-resolver-rehearsal",
            "type": "project",
            "require": {"php": ">=8.4"},
            "require-dev": {"phpunit/phpunit": "^13.5"},
            "autoload": {
                "psr-4": {"Minspec\\Symantics\\Analysis\\Domain\\": "src/Domain/"}
            },
            "autoload-dev": {
                "psr-4": {"Minspec\\Symantics\\Analysis\\Tests\\Domain\\": "tests/Domain/"}
            },
        }
        (self.dir / "composer.json").write_text(
            json.dumps(minimal_composer, indent=4) + "\n", encoding="utf-8"
        )
        proc = run_cmd(
            [self.composer_bin, "update", "--no-interaction", "--no-progress", "--prefer-dist"],
            cwd=self.dir,
            timeout=180,
        )
        if proc.returncode != 0:
            raise RuntimeError(
                f"Failed to install PHPUnit for resolver rehearsal:\n{proc.stdout}\n{proc.stderr}"
            )
        self._initialized = True

    def run_arm(self, candidate_root: Path, arm_label: str) -> dict[str, Any]:
        self._ensure_installed()
        src_dest = self.dir / "src/Domain"
        tests_dest = self.dir / "tests/Domain"
        if src_dest.exists():
            shutil.rmtree(src_dest)
        if tests_dest.exists():
            shutil.rmtree(tests_dest)
        shutil.copytree(candidate_root / "packages/analysis/src/Domain", src_dest)
        tests_dest.mkdir(parents=True, exist_ok=True)
        shutil.copy2(
            candidate_root / "packages/analysis/tests/Domain/ResolverTest.php",
            tests_dest / "ResolverTest.php",
        )

        junit_path = self.dir / f"junit-{arm_label}.xml"
        if junit_path.exists():
            junit_path.unlink()

        proc = run_cmd(
            [
                self.php_bin,
                "vendor/bin/phpunit",
                "--log-junit",
                str(junit_path),
                "tests/Domain/ResolverTest.php",
            ],
            cwd=self.dir,
            timeout=60,
        )

        passed_tests: list[str] = []
        failed_tests: list[str] = []
        if junit_path.is_file():
            tree = ET.parse(junit_path)
            for tc in tree.iter("testcase"):
                name = tc.attrib.get("name", "")
                if tc.find("failure") is not None or tc.find("error") is not None:
                    failed_tests.append(name)
                else:
                    passed_tests.append(name)

        return {
            "exit_code": proc.returncode,
            "ok": proc.returncode == 0 and len(failed_tests) == 0 and len(passed_tests) > 0,
            "passed_tests": sorted(passed_tests),
            "failed_tests": sorted(failed_tests),
        }


def apply_harmless_comment(original_text: str, fault_id: str) -> str:
    anchor = "declare(strict_types=1);"
    if anchor not in original_text:
        raise RuntimeError(f"Expected {anchor!r} in target PHP file for harmless comment injection")
    return original_text.replace(
        anchor,
        f"{anchor}\n// calibration harmless comment control ({fault_id})",
        1,
    )


def apply_fault_mutation(original_text: str, spec: FaultSpec) -> str:
    occurrences = original_text.count(spec.search)
    if occurrences != 1:
        raise RuntimeError(
            f"Fault {spec.fault_id} anchor expected exactly 1 occurrence in {spec.target_file}, found {occurrences}."
        )
    mutated = original_text.replace(spec.search, spec.replace, 1)
    if mutated == original_text:
        raise RuntimeError(f"Fault {spec.fault_id} produced no content change in {spec.target_file}.")
    return mutated


def calibrate_single_fault(
    spec: FaultSpec,
    fault_index: int,
    repo_root: Path,
    candidate_sha: str,
    php_bin: str,
    composer_bin: str,
    rehearsal: ResolverRehearsalHarness | None,
) -> dict[str, Any]:
    started = time.monotonic()
    # Distinct semantic versions per fault & arm ensure Composer never serves a cached dist zip.
    base_patch = 100 + fault_index * 10
    versions = {
        "clean": f"0.1.{base_patch + 1}",
        "harmless": f"0.1.{base_patch + 2}",
        "faulty": f"0.1.{base_patch + 3}",
        "restored": f"0.1.{base_patch + 4}",
    }

    with tempfile.TemporaryDirectory(prefix=f"symantics-cal-{spec.fault_id}-") as tmp:
        tmp_path = Path(tmp)
        candidate_root = tmp_path / "candidate"
        copy_candidate_packages(repo_root, candidate_root)

        target_path = candidate_root / spec.target_file
        original_bytes = target_path.read_bytes()
        original_text = original_bytes.decode("utf-8")
        clean_sha = sha256_bytes(original_bytes)

        extra_failures: list[str] = []

        # --- Arm 1: Clean baseline ---
        clean_repo = tmp_path / "repo-clean"
        build_candidate_artifacts(repo_root, candidate_root, clean_repo, versions["clean"], php_bin)
        clean_zip_sha = read_zip_entry_sha256(clean_repo, spec.zip_package, versions["clean"], spec.zip_entry)
        clean_exit, clean_receipt, _, _ = run_scenario_arm(
            repo_root, spec.scenario_id, spec.driver, clean_repo, tmp_path / "receipts-clean", php_bin
        )
        clean_passed = (
            clean_exit == 0
            and isinstance(clean_receipt, dict)
            and clean_receipt.get("status") == "passed"
            and controls_all_passed(clean_receipt)
            and clean_zip_sha == clean_sha
        )
        rehearsal_report: dict[str, Any] | None = None
        if spec.rehearsal_designated_test is not None and rehearsal is not None:
            r_clean = rehearsal.run_arm(candidate_root, f"{spec.fault_id}-clean")
            clean_passed = clean_passed and bool(r_clean["ok"])
            rehearsal_report = {"designated_test": spec.rehearsal_designated_test, "clean": r_clean}

        # --- Arm 2: Harmless comment-only change control ---
        harmless_text = apply_harmless_comment(original_text, spec.fault_id)
        harmless_bytes = harmless_text.encode("utf-8")
        target_path.write_bytes(harmless_bytes)
        harmless_sha = sha256_file(target_path)

        harmless_repo = tmp_path / "repo-harmless"
        build_candidate_artifacts(repo_root, candidate_root, harmless_repo, versions["harmless"], php_bin)
        harmless_zip_sha = read_zip_entry_sha256(
            harmless_repo, spec.zip_package, versions["harmless"], spec.zip_entry
        )
        harmless_loaded = harmless_sha != clean_sha and harmless_zip_sha == harmless_sha
        harmless_exit, harmless_receipt, _, _ = run_scenario_arm(
            repo_root, spec.scenario_id, spec.driver, harmless_repo, tmp_path / "receipts-harmless", php_bin
        )
        harmless_passed = (
            harmless_loaded
            and harmless_exit == 0
            and isinstance(harmless_receipt, dict)
            and harmless_receipt.get("status") == "passed"
            and controls_all_passed(harmless_receipt)
        )
        if spec.rehearsal_designated_test is not None and rehearsal is not None and rehearsal_report is not None:
            r_harmless = rehearsal.run_arm(candidate_root, f"{spec.fault_id}-harmless")
            harmless_passed = harmless_passed and bool(r_harmless["ok"])
            rehearsal_report["harmless"] = r_harmless

        # --- Arm 3: Targeted fault ---
        faulty_text = apply_fault_mutation(original_text, spec)
        faulty_bytes = faulty_text.encode("utf-8")
        target_path.write_bytes(faulty_bytes)
        faulty_sha = sha256_file(target_path)

        faulty_repo = tmp_path / "repo-faulty"
        build_candidate_artifacts(repo_root, candidate_root, faulty_repo, versions["faulty"], php_bin)
        faulty_zip_sha = read_zip_entry_sha256(
            faulty_repo, spec.zip_package, versions["faulty"], spec.zip_entry
        )
        fault_loaded = faulty_sha != clean_sha and faulty_zip_sha == faulty_sha

        faulty_exit, faulty_receipt, _, _ = run_scenario_arm(
            repo_root, spec.scenario_id, spec.driver, faulty_repo, tmp_path / "receipts-faulty", php_bin
        )
        observed_assertion = (
            faulty_receipt.get("assertion_id") if isinstance(faulty_receipt, dict) else None
        )
        faulty_failed = (
            faulty_exit != 0
            and isinstance(faulty_receipt, dict)
            and faulty_receipt.get("status") == "failed"
        )
        scenario_controls_ok = controls_all_passed(faulty_receipt)
        controls_passed = scenario_controls_ok

        if observed_assertion != spec.designated_assertion:
            extra_failures.append(
                f"scenario {spec.execution_id} failed at {observed_assertion!r} instead of {spec.designated_assertion!r}"
            )

        if spec.rehearsal_designated_test is not None and rehearsal is not None and rehearsal_report is not None:
            r_faulty = rehearsal.run_arm(candidate_root, f"{spec.fault_id}-faulty")
            rehearsal_report["faulty"] = r_faulty
            rehearsal_failed_only_designated = (
                r_faulty["exit_code"] != 0
                and r_faulty["failed_tests"] == [spec.rehearsal_designated_test]
                and len(r_faulty["passed_tests"]) >= 4
            )
            faulty_failed = faulty_failed and (r_faulty["exit_code"] != 0)
            controls_passed = controls_passed and len(r_faulty["passed_tests"]) >= 4
            if not rehearsal_failed_only_designated:
                extra_failures.append(
                    f"rehearsal failed_tests={r_faulty['failed_tests']!r} expected [{spec.rehearsal_designated_test!r}]"
                )

        # --- Arm 4: Restoration ---
        target_path.write_bytes(original_bytes)
        restored_sha = sha256_file(target_path)

        restored_repo = tmp_path / "repo-restored"
        build_candidate_artifacts(repo_root, candidate_root, restored_repo, versions["restored"], php_bin)
        restored_zip_sha = read_zip_entry_sha256(
            restored_repo, spec.zip_package, versions["restored"], spec.zip_entry
        )
        restored_bytes_match = restored_sha == clean_sha and restored_zip_sha == clean_sha

        restored_exit, restored_receipt, _, _ = run_scenario_arm(
            repo_root, spec.scenario_id, spec.driver, restored_repo, tmp_path / "receipts-restored", php_bin
        )
        restored_ok = (
            restored_bytes_match
            and restored_exit == 0
            and isinstance(restored_receipt, dict)
            and restored_receipt.get("status") == "passed"
            and controls_all_passed(restored_receipt)
        )
        if spec.rehearsal_designated_test is not None and rehearsal is not None and rehearsal_report is not None:
            r_restored = rehearsal.run_arm(candidate_root, f"{spec.fault_id}-restored")
            restored_ok = restored_ok and bool(r_restored["ok"])
            rehearsal_report["restored"] = r_restored

        record: dict[str, Any] = {
            "schema_version": 1,
            "fault_id": spec.fault_id,
            "description": spec.description,
            "execution_id": spec.execution_id,
            "scenario_id": spec.scenario_id,
            "driver": spec.driver,
            "candidate_sha": candidate_sha,
            "target_file": spec.target_file,
            "designated_assertion": spec.designated_assertion,
            "observed_assertion": observed_assertion,
            "clean_file_sha256": clean_sha,
            "harmless_file_sha256": harmless_sha,
            "faulty_file_sha256": faulty_sha,
            "restored_file_sha256": restored_sha,
            "fault_artifact_sha256": faulty_zip_sha,
            "fault_loaded": fault_loaded,
            "clean_passed": clean_passed,
            "harmless_change_passed": harmless_passed,
            "faulty_failed": faulty_failed,
            "controls_passed": controls_passed,
            "restored": restored_ok,
            "extra_failures": extra_failures,
            "positive_controls": faulty_receipt.get("positive_controls", {}) if isinstance(faulty_receipt, dict) else {},
            "duration_seconds": round(time.monotonic() - started, 3),
            "recorded_at": datetime.now(timezone.utc).isoformat(timespec="seconds"),
        }
        if rehearsal_report is not None:
            record["extraction_rehearsal"] = rehearsal_report
        return record


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Run Symantics controlled fault calibration suite.")
    parser.add_argument("--repo-root", type=Path, default=REPO_ROOT)
    parser.add_argument("--php", default="php", help="PHP binary override")
    parser.add_argument("--composer", default="composer", help="Composer binary override")
    parser.add_argument(
        "--faults",
        nargs="*",
        default=None,
        help="Optional subset of fault_ids to execute (default: all registered faults)",
    )
    parser.add_argument("--out", type=Path, default=None, help="Write JSON report to path")
    args = parser.parse_args(argv)

    repo_root = args.repo_root.resolve()
    candidate_sha = git_head_sha(repo_root)

    spec_by_id = {s.fault_id: s for s in FAULT_SPECS}
    if args.faults:
        unknown = [f for f in args.faults if f not in spec_by_id]
        if unknown:
            sys.stderr.write(f"Unknown fault_id(s): {unknown}. Available: {sorted(spec_by_id)}\n")
            return 2
        selected = [spec_by_id[f] for f in args.faults]
    else:
        selected = list(FAULT_SPECS)

    # Snapshot live working tree hashes for all target files to prove zero mutation.
    before_hashes = {s.target_file: sha256_file(repo_root / s.target_file) for s in selected}

    started = time.monotonic()
    fault_records: list[dict[str, Any]] = []
    with tempfile.TemporaryDirectory(prefix="symantics-cal-rehearsal-") as rehearsal_tmp:
        rehearsal = ResolverRehearsalHarness(Path(rehearsal_tmp), args.php, args.composer)
        for idx, spec in enumerate(selected):
            rec = calibrate_single_fault(
                spec=spec,
                fault_index=idx,
                repo_root=repo_root,
                candidate_sha=candidate_sha,
                php_bin=args.php,
                composer_bin=args.composer,
                rehearsal=rehearsal if spec.rehearsal_designated_test is not None else None,
            )
            fault_records.append(rec)

    after_hashes = {s.target_file: sha256_file(repo_root / s.target_file) for s in selected}
    working_tree_untouched = before_hashes == after_hashes

    def fault_passed(rec: dict[str, Any]) -> bool:
        return (
            rec.get("fault_loaded") is True
            and rec.get("clean_passed") is True
            and rec.get("harmless_change_passed") is True
            and rec.get("faulty_failed") is True
            and rec.get("controls_passed") is True
            and rec.get("restored") is True
            and rec.get("extra_failures") == []
            and rec.get("observed_assertion") == rec.get("designated_assertion")
            and isinstance(rec.get("designated_assertion"), str)
            and rec.get("designated_assertion", "").strip() != ""
        )

    passed_count = sum(1 for r in fault_records if fault_passed(r))
    ok = working_tree_untouched and len(fault_records) > 0 and passed_count == len(fault_records)

    report = {
        "schema_version": 1,
        "ok": ok,
        "candidate_sha": candidate_sha,
        "working_tree_untouched": working_tree_untouched,
        "fault_count": len(fault_records),
        "faults_passed": passed_count,
        "duration_seconds": round(time.monotonic() - started, 3),
        "recorded_at": datetime.now(timezone.utc).isoformat(timespec="seconds"),
        "faults": fault_records,
    }

    rendered = json.dumps(report, indent=2) + "\n"
    if args.out is not None:
        args.out.parent.mkdir(parents=True, exist_ok=True)
        args.out.write_text(rendered, encoding="utf-8")
    sys.stdout.write(rendered)
    return 0 if ok else 1


if __name__ == "__main__":
    raise SystemExit(main())
