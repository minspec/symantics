#!/usr/bin/env python3
"""Strict independent evidence reconciler for Symantics (SYM-18 & CI gate).

Reconciles a Gherkin-derived execution plan against raw JSON execution receipts
and optional controlled fault calibration reports. Exits 0 only when every
planned execution has exactly one valid, passing, driver-coherent, revision-
matched receipt and every supplied fault calibration record satisfies all
controls, restoration, and designated-assertion invariants.
"""

from __future__ import annotations

import argparse
import json
import re
import sys
from collections import Counter
from pathlib import Path
from typing import Any

SHA40_RE = re.compile(r"^[0-9a-f]{40}$")
RECEIPT_STEM_RE = re.compile(r"^(SYM-\d{2})-([a-z0-9_]+)$")
BAD_STEP_PREFIXES = (
    "SKIPPED:",
    "PENDING:",
    "FAILED:",
    "UNDEFINED:",
    "AMBIGUOUS:",
)

REQUIRED_RECEIPT_KEYS = (
    "execution_id",
    "scenario_id",
    "driver",
    "status",
    "assertion_id",
    "expected",
    "observed",
    "failure_class",
    "failure_message",
    "steps_reached",
    "positive_controls",
    "duration_seconds",
    "candidate_sha",
    "recorded_at",
)

# Transport-exclusive prefixes that cannot solely represent a different driver.
TRANSPORT_ONLY_PREFIXES = ("cli_", "lsp_", "serena_", "mate_")


def _is_non_empty_str(value: Any) -> bool:
    return isinstance(value, str) and value.strip() != ""


def _read_json(path: Path) -> tuple[Any, str | None]:
    if not path.is_file():
        return None, f"File does not exist: {path}"
    try:
        raw = path.read_text(encoding="utf-8")
    except OSError as exc:
        return None, f"Unable to read file {path}: {exc}"
    try:
        return json.loads(raw), None
    except json.JSONDecodeError as exc:
        return None, f"Invalid JSON in {path}: {exc}"


def _check_driver_control_coherence(expected_driver: str, control_keys: set[str]) -> str | None:
    """Checks that positive_controls keys are coherent with the claimed/planned driver."""
    if not control_keys:
        return "positive_controls is empty"

    lower_keys = {k.lower() for k in control_keys}
    all_transport_only = all(k.startswith(TRANSPORT_ONLY_PREFIXES) for k in lower_keys)

    if expected_driver == "lsp":
        if not any(k.startswith("lsp_") for k in lower_keys):
            return f"LSP receipt missing lsp_* positive control (found: {sorted(control_keys)})"
        if any(k.startswith(("serena_", "mate_", "browser_")) for k in lower_keys):
            return f"LSP receipt contains foreign driver controls: {sorted(control_keys)}"
        return None

    if expected_driver == "serena":
        if not any(k.startswith("serena_") for k in lower_keys):
            return f"Serena receipt missing serena_* positive control (found: {sorted(control_keys)})"
        if any(k.startswith(("lsp_", "mate_", "browser_")) for k in lower_keys):
            return f"Serena receipt contains foreign driver controls: {sorted(control_keys)}"
        return None

    if expected_driver == "mate":
        if not any(k.startswith("mate_") for k in lower_keys):
            return f"Mate receipt missing mate_* positive control (found: {sorted(control_keys)})"
        if any(k.startswith(("lsp_", "serena_", "browser_")) for k in lower_keys):
            return f"Mate receipt contains foreign driver controls: {sorted(control_keys)}"
        return None

    if expected_driver == "mail":
        if all_transport_only:
            return (
                "Mail receipt contains only generic transport controls "
                f"({sorted(control_keys)}) with zero mail/demo controls"
            )
        if any(k.startswith(("lsp_", "serena_", "mate_", "browser_")) for k in lower_keys):
            return f"Mail receipt contains foreign driver controls: {sorted(control_keys)}"
        return None

    if expected_driver == "browser":
        if all_transport_only:
            return (
                "Browser receipt contains only non-browser transport controls "
                f"({sorted(control_keys)})"
            )
        if not any("browser" in k for k in lower_keys):
            return f"Browser receipt missing browser positive control (found: {sorted(control_keys)})"
        if any(
            k.startswith(("lsp_", "serena_", "mate_"))
            or any(tok in k for tok in ("mail", "notification", "anchor"))
            for k in lower_keys
        ):
            return f"Browser receipt contains foreign driver controls: {sorted(control_keys)}"
        return None

    if expected_driver == "runtime":
        if all_transport_only:
            return f"Runtime receipt contains only non-runtime transport controls ({sorted(control_keys)})"
        if any(k.startswith(("lsp_", "serena_", "mate_", "browser_")) for k in lower_keys):
            return f"Runtime receipt contains foreign driver controls: {sorted(control_keys)}"
        return None

    if expected_driver == "search":
        if all_transport_only or not any(("retrieval" in k or "sym15" in k or "search" in k) for k in lower_keys):
            return f"Search receipt missing retrieval/search positive control (found: {sorted(control_keys)})"
        return None

    if expected_driver == "proof":
        if all_transport_only or not any(("proof" in k or "sym16" in k) for k in lower_keys):
            return f"Proof receipt missing proof positive control (found: {sorted(control_keys)})"
        return None

    if expected_driver == "audit":
        if all_transport_only or not any(("reconcile" in k or "sym18" in k or "audit" in k) for k in lower_keys):
            return f"Audit receipt missing audit/reconcile positive control (found: {sorted(control_keys)})"
        return None

    if expected_driver == "install":
        if not any(
            any(tok in k for tok in ("skeleton", "http_200", "prod_baseline", "dev_baseline"))
            for k in lower_keys
        ):
            return f"Install receipt missing skeleton/HTTP baseline control (found: {sorted(control_keys)})"
        if any(k.startswith(("lsp_", "serena_", "mate_", "browser_")) for k in lower_keys):
            return f"install receipt contains foreign driver controls: {sorted(control_keys)}"
        return None

    if expected_driver == "cli":
        if any(
            k.startswith(("lsp_", "serena_", "mate_", "browser_"))
            or k in ("baseline_skeleton_http_200", "prod_baseline_http_200", "dev_baseline_http_200")
            for k in lower_keys
        ):
            return f"cli receipt contains foreign driver controls: {sorted(control_keys)}"
        return None

    return None


def _normalize_fault_records(
    raw_data: Any,
    source_path: Path,
    add_violation: Any,
) -> list[dict[str, Any]]:
    """Normalizes single-fault, fault-list, or envelope-with-faults payloads."""
    records: list[Any] = []
    if isinstance(raw_data, list):
        records = raw_data
    elif isinstance(raw_data, dict):
        if "faults" in raw_data:
            if raw_data.get("ok") is False:
                add_violation(
                    "fault_report_not_ok",
                    f"fault-report:{source_path.name}",
                    f"Fault calibration report {source_path.name} reports top-level ok=false.",
                    {"file": source_path.name},
                )
            faults_field = raw_data.get("faults")
            if not isinstance(faults_field, list):
                add_violation(
                    "invalid_fault_report_schema",
                    f"fault-report:{source_path.name}",
                    f"Fault calibration report {source_path.name} 'faults' field must be a list.",
                    {"file": source_path.name},
                )
                return []
            records = faults_field
        else:
            records = [raw_data]
    else:
        add_violation(
            "invalid_fault_report_schema",
            f"fault-report:{source_path.name}",
            f"Fault calibration report {source_path.name} must be a JSON object or list.",
            {"file": source_path.name},
        )
        return []

    if not records:
        add_violation(
            "empty_fault_report",
            f"fault-report:{source_path.name}",
            f"Fault calibration report {source_path.name} contains zero fault records.",
            {"file": source_path.name},
        )
        return []

    normalized: list[dict[str, Any]] = []
    for idx, item in enumerate(records):
        if not isinstance(item, dict):
            add_violation(
                "invalid_fault_record",
                f"fault-record:{source_path.name}#{idx}",
                f"Fault entry #{idx} in {source_path.name} must be a JSON object.",
                {"file": source_path.name, "index": idx},
            )
            continue
        normalized.append(item)
    return normalized


def reconcile(
    plan_path: Path,
    receipts_dir: Path,
    candidate_sha: str | None = None,
    fault_report_paths: list[Path] | None = None,
) -> dict[str, Any]:
    violations: list[dict[str, Any]] = []
    offending_set: set[str] = set()
    violated_executions: set[str] = set()

    def add_violation(
        code: str,
        offending_id: str,
        message: str,
        detail: dict[str, Any] | None = None,
        *,
        mark_execution_failed: bool = False,
    ) -> None:
        clean_id = offending_id.strip() if isinstance(offending_id, str) and offending_id.strip() else "unknown"
        entry: dict[str, Any] = {
            "code": code,
            "execution_id": clean_id,
            "message": message,
        }
        if detail is not None:
            entry["detail"] = detail
        violations.append(entry)
        offending_set.add(clean_id)
        if mark_execution_failed:
            violated_executions.add(clean_id)

    expected_sha: str | None = None
    if candidate_sha is not None and candidate_sha.strip() != "":
        expected_sha = candidate_sha.strip()
        if not SHA40_RE.match(expected_sha):
            add_violation(
                "invalid_expected_candidate_sha",
                "candidate_sha",
                f"Expected --candidate-sha must be a 40-char lowercase hex SHA, got {expected_sha!r}.",
            )

    # 1. Load and validate plan.
    plan_data, plan_err = _read_json(plan_path)
    planned_map: dict[str, dict[str, str]] = {}
    planned_pairs: set[tuple[str, str]] = set()

    if plan_err is not None or not isinstance(plan_data, dict):
        add_violation(
            "invalid_plan",
            "plan",
            plan_err or f"Plan file {plan_path} must decode to a JSON object.",
        )
    else:
        if plan_data.get("schema_version") != 1:
            add_violation(
                "invalid_plan_schema_version",
                "plan",
                f"Plan schema_version must be 1, got {plan_data.get('schema_version')!r}.",
            )
        raw_executions = plan_data.get("executions")
        if not isinstance(raw_executions, list) or len(raw_executions) == 0:
            add_violation(
                "empty_plan",
                "plan",
                "Execution plan contains zero planned executions.",
            )
        else:
            for idx, ex in enumerate(raw_executions):
                if not isinstance(ex, dict):
                    add_violation("invalid_plan_entry", f"plan#{idx}", f"Plan execution #{idx} is not an object.")
                    continue
                ex_id = ex.get("execution_id")
                sc_id = ex.get("scenario_id")
                drv = ex.get("driver")
                if not (_is_non_empty_str(ex_id) and _is_non_empty_str(sc_id) and _is_non_empty_str(drv)):
                    add_violation(
                        "invalid_plan_entry",
                        str(ex_id or f"plan#{idx}"),
                        f"Plan execution #{idx} missing execution_id, scenario_id, or driver.",
                    )
                    continue
                assert isinstance(ex_id, str) and isinstance(sc_id, str) and isinstance(drv, str)
                canonical_id = f"{sc_id}::{drv}"
                if ex_id != canonical_id:
                    add_violation(
                        "inconsistent_plan_execution_id",
                        ex_id,
                        f"Plan execution_id {ex_id!r} does not match {canonical_id!r}.",
                    )
                    continue
                if ex_id in planned_map or (sc_id, drv) in planned_pairs:
                    add_violation(
                        "duplicate_plan_execution",
                        ex_id,
                        f"Plan defines duplicate execution {ex_id!r}.",
                    )
                    continue
                planned_map[ex_id] = {
                    "execution_id": ex_id,
                    "scenario_id": sc_id,
                    "driver": drv,
                }
                planned_pairs.add((sc_id, drv))

            declared_count = plan_data.get("execution_count")
            if declared_count is not None and declared_count != len(planned_map):
                add_violation(
                    "plan_count_mismatch",
                    "plan",
                    f"Plan execution_count ({declared_count}) does not match unique executions ({len(planned_map)}).",
                )

    # 2. Discover and validate raw receipt files.
    receipt_files: list[Path] = []
    if not receipts_dir.is_dir():
        add_violation(
            "missing_receipts_dir",
            "receipts",
            f"Receipts directory does not exist: {receipts_dir}",
        )
    else:
        receipt_files = sorted(p for p in receipts_dir.rglob("*.json") if p.is_file())
        if not receipt_files:
            add_violation(
                "empty_receipts",
                "receipts",
                f"Receipts directory {receipts_dir} contains zero JSON receipt files.",
            )

    receipts_by_exec_id: dict[str, list[Path]] = {}
    receipts_by_pair: dict[tuple[str, str], list[Path]] = {}
    observed_shas: list[tuple[str, str]] = []  # (exec_id, sha)
    valid_passed_by_exec_id: dict[str, int] = Counter()

    for rpath in receipt_files:
        rel_name = rpath.relative_to(receipts_dir).as_posix()
        payload, read_err = _read_json(rpath)
        if read_err is not None or not isinstance(payload, dict):
            add_violation(
                "invalid_receipt_json",
                rpath.stem,
                read_err or f"Receipt {rel_name} did not decode to a JSON object.",
                {"file": rel_name},
            )
            continue

        raw_exec_id = payload.get("execution_id")
        raw_scenario = payload.get("scenario_id")
        raw_driver = payload.get("driver")

        # Determine the best offending execution identity for attributing violations on this receipt.
        stem_match = RECEIPT_STEM_RE.match(rpath.stem)
        stem_exec_id = f"{stem_match.group(1)}::{stem_match.group(2)}" if stem_match else None

        if _is_non_empty_str(raw_exec_id):
            exec_id = raw_exec_id.strip()
        elif _is_non_empty_str(raw_scenario) and _is_non_empty_str(raw_driver):
            exec_id = f"{raw_scenario.strip()}::{raw_driver.strip()}"
        elif stem_exec_id is not None:
            exec_id = stem_exec_id
        else:
            exec_id = rpath.stem

        receipt_has_error = False

        def fail_receipt(code: str, msg: str, detail: dict[str, Any] | None = None, target_id: str | None = None) -> None:
            nonlocal receipt_has_error
            receipt_has_error = True
            det = {"file": rel_name}
            if detail:
                det.update(detail)
            add_violation(code, target_id or exec_id, msg, det, mark_execution_failed=True)

        missing_keys = [k for k in REQUIRED_RECEIPT_KEYS if k not in payload]
        if missing_keys:
            fail_receipt(
                "missing_required_keys",
                f"Receipt {rel_name} missing required keys: {missing_keys}.",
                {"missing_keys": missing_keys},
            )

        if not _is_non_empty_str(raw_exec_id):
            fail_receipt("invalid_execution_id", f"Receipt {rel_name} has invalid execution_id.")
        if not _is_non_empty_str(raw_scenario):
            fail_receipt("invalid_scenario_id", f"Receipt {rel_name} has invalid scenario_id.")
        if not _is_non_empty_str(raw_driver):
            fail_receipt("invalid_driver", f"Receipt {rel_name} has invalid driver.")

        scenario_id = raw_scenario.strip() if _is_non_empty_str(raw_scenario) else ""
        driver = raw_driver.strip() if _is_non_empty_str(raw_driver) else ""

        # Record occurrence for duplicate detection.
        receipts_by_exec_id.setdefault(exec_id, []).append(rpath)
        if scenario_id and driver:
            receipts_by_pair.setdefault((scenario_id, driver), []).append(rpath)

        # Check internal execution_id coherence against scenario_id::driver.
        if scenario_id and driver:
            computed_id = f"{scenario_id}::{driver}"
            if exec_id != computed_id:
                fail_receipt(
                    "misattributed_execution",
                    f"Receipt {rel_name} claims execution_id={exec_id!r} but internal metadata is {computed_id!r}.",
                    {"claimed_execution_id": exec_id, "internal_execution_id": computed_id},
                )

        # Check receipt against planned execution table.
        planned = planned_map.get(exec_id)
        if planned is None:
            fail_receipt(
                "unexpected_execution",
                f"Receipt {rel_name} reports unplanned execution_id {exec_id!r}.",
                {"execution_id": exec_id},
            )
            expected_driver = driver
        else:
            expected_driver = planned["driver"]
            if scenario_id and scenario_id != planned["scenario_id"]:
                fail_receipt(
                    "scenario_mismatch",
                    f"Receipt {rel_name} scenario_id {scenario_id!r} mismatches planned {planned['scenario_id']!r}.",
                    {"expected": planned["scenario_id"], "observed": scenario_id},
                )
            if driver and driver != planned["driver"]:
                fail_receipt(
                    "driver_mismatch",
                    f"Receipt {rel_name} driver {driver!r} mismatches planned driver {planned['driver']!r} for {exec_id}.",
                    {"expected": planned["driver"], "observed": driver},
                )

        # Check filename stem vs internal identity.
        if stem_match is not None:
            file_scenario, file_driver = stem_match.group(1), stem_match.group(2)
            if (scenario_id and file_scenario != scenario_id) or (driver and file_driver != driver) or (
                f"{file_scenario}::{file_driver}" != exec_id
            ):
                fail_receipt(
                    "filename_identity_mismatch",
                    f"Receipt filename {rpath.name} ({file_scenario}::{file_driver}) disagrees with payload "
                    f"({exec_id} / {scenario_id}::{driver}).",
                    {
                        "filename_identity": f"{file_scenario}::{file_driver}",
                        "payload_execution_id": exec_id,
                        "payload_pair": f"{scenario_id}::{driver}",
                    },
                )
        else:
            expected_fname = (
                f"{planned['scenario_id']}-{planned['driver']}.json"
                if planned is not None
                else f"{scenario_id}-{driver}.json"
            )
            if rpath.name != expected_fname:
                fail_receipt(
                    "unexpected_receipt_filename",
                    f"Receipt filename {rpath.name!r} does not match canonical {expected_fname!r} for {exec_id}.",
                    {"expected_filename": expected_fname, "observed_filename": rpath.name},
                )

        # Check execution status & steps_reached & failure metadata.
        status = payload.get("status")
        if status != "passed":
            fail_receipt(
                "non_passed_status",
                f"Receipt {rel_name} for {exec_id} has non-passed status {status!r}.",
                {"expected": "passed", "observed": status},
            )

        steps = payload.get("steps_reached")
        if not isinstance(steps, list) or len(steps) == 0:
            fail_receipt(
                "empty_steps_reached",
                f"Receipt {rel_name} for {exec_id} must record non-empty steps_reached.",
            )
        else:
            has_then_step = False
            for s_idx, step in enumerate(steps):
                if not _is_non_empty_str(step):
                    fail_receipt(
                        "invalid_step_entry",
                        f"Receipt {rel_name} step #{s_idx} is not a non-empty string.",
                    )
                    continue
                upper_step = step.lstrip().upper()
                if upper_step.startswith("THEN "):
                    has_then_step = True
                if any(upper_step.startswith(prefix) for prefix in BAD_STEP_PREFIXES):
                    fail_receipt(
                        "non_passed_step",
                        f"Receipt {rel_name} for {exec_id} contains non-passed step: {step!r}.",
                        {"step_index": s_idx, "step": step},
                    )
            if status == "passed" and not has_then_step:
                fail_receipt(
                    "missing_then_step",
                    f"Receipt {rel_name} for {exec_id} reached no Then assertion step.",
                    {"steps_reached_count": len(steps)},
                )
            planned_step_count = planned.get("step_count") if planned is not None else None
            if (
                status == "passed"
                and isinstance(planned_step_count, int)
                and planned_step_count > 0
                and len(steps) < planned_step_count
            ):
                fail_receipt(
                    "truncated_steps_reached",
                    f"Receipt {rel_name} for {exec_id} recorded {len(steps)} steps, fewer than planned {planned_step_count}.",
                    {"expected_min_steps": planned_step_count, "observed_steps": len(steps)},
                )

        for null_field in ("assertion_id", "failure_class", "failure_message"):
            if payload.get(null_field) is not None and status == "passed":
                fail_receipt(
                    "non_null_failure_metadata",
                    f"Passed receipt {rel_name} for {exec_id} unexpectedly carries {null_field}={payload.get(null_field)!r}.",
                )

        # Check positive_controls & driver coherence.
        controls = payload.get("positive_controls")
        if not isinstance(controls, dict) or len(controls) == 0:
            fail_receipt(
                "missing_positive_controls",
                f"Receipt {rel_name} for {exec_id} must contain non-empty positive_controls.",
            )
        else:
            for ctrl_name, ctrl_val in controls.items():
                if not isinstance(ctrl_val, dict) or ctrl_val.get("passed") is not True:
                    fail_receipt(
                        "positive_control_failed",
                        f"Receipt {rel_name} for {exec_id} positive control {ctrl_name!r} did not pass.",
                        {"control": ctrl_name, "observed": ctrl_val},
                    )
            if expected_driver:
                coherence_err = _check_driver_control_coherence(expected_driver, set(controls.keys()))
                if coherence_err is not None:
                    fail_receipt(
                        "driver_control_incoherent",
                        f"Receipt {rel_name} for {exec_id}: {coherence_err}.",
                        {"expected_driver": expected_driver, "controls": sorted(controls.keys())},
                    )

        # Check duration_seconds & recorded_at.
        duration = payload.get("duration_seconds")
        if isinstance(duration, bool) or not isinstance(duration, (int, float)) or duration < 0:
            fail_receipt(
                "invalid_duration",
                f"Receipt {rel_name} for {exec_id} has invalid duration_seconds {duration!r}.",
            )
        if not _is_non_empty_str(payload.get("recorded_at")):
            fail_receipt(
                "invalid_recorded_at",
                f"Receipt {rel_name} for {exec_id} has missing/empty recorded_at.",
            )

        # Check candidate_sha.
        rec_sha = payload.get("candidate_sha")
        if not isinstance(rec_sha, str) or not SHA40_RE.match(rec_sha):
            fail_receipt(
                "invalid_candidate_sha",
                f"Receipt {rel_name} for {exec_id} has invalid candidate_sha {rec_sha!r}.",
                {"observed": rec_sha},
            )
        else:
            observed_shas.append((exec_id, rec_sha))
            if expected_sha is not None and rec_sha != expected_sha:
                fail_receipt(
                    "candidate_sha_mismatch",
                    f"Receipt {rel_name} for {exec_id} candidate_sha {rec_sha} != expected {expected_sha}.",
                    {"expected": expected_sha, "observed": rec_sha},
                )

        if not receipt_has_error and planned is not None:
            valid_passed_by_exec_id[exec_id] += 1

    # 3. Cross-receipt SHA consistency when --candidate-sha was not supplied.
    resolved_sha = expected_sha
    if expected_sha is None and observed_shas:
        sha_counts = Counter(sha for _, sha in observed_shas)
        if len(sha_counts) == 1:
            resolved_sha = next(iter(sha_counts))
        else:
            top_sha, top_count = sha_counts.most_common(1)[0]
            tied = sum(1 for _, cnt in sha_counts.items() if cnt == top_count) > 1
            for rec_exec_id, rec_sha in observed_shas:
                if tied or rec_sha != top_sha:
                    add_violation(
                        "inconsistent_candidate_sha",
                        rec_exec_id,
                        f"Receipt {rec_exec_id} candidate_sha {rec_sha} disagrees with peer receipts.",
                        {"observed": rec_sha, "observed_shas": dict(sha_counts)},
                        mark_execution_failed=True,
                    )

    # 4. Duplicate execution detection.
    for ex_id, paths in sorted(receipts_by_exec_id.items()):
        if len(paths) > 1:
            add_violation(
                "duplicated_execution",
                ex_id,
                f"Execution {ex_id} appeared in {len(paths)} receipt files.",
                {"files": [p.relative_to(receipts_dir).as_posix() for p in paths]},
                mark_execution_failed=True,
            )

    for (sc_id, drv), paths in sorted(receipts_by_pair.items()):
        pair_id = f"{sc_id}::{drv}"
        if len(paths) > 1 and len(receipts_by_exec_id.get(pair_id, [])) <= 1:
            add_violation(
                "duplicated_scenario_driver_pair",
                pair_id,
                f"Scenario/driver pair ({sc_id}, {drv}) appeared in {len(paths)} receipt files.",
                {"files": [p.relative_to(receipts_dir).as_posix() for p in paths]},
                mark_execution_failed=True,
            )

    # 5. Omitted execution detection.
    for ex_id in sorted(planned_map):
        if ex_id not in receipts_by_exec_id:
            add_violation(
                "omitted_execution",
                ex_id,
                f"Planned execution {ex_id} has no receipt in {receipts_dir}.",
                mark_execution_failed=True,
            )

    # 6. Optional controlled fault calibration report validation.
    fault_count = 0
    faults_verified = 0
    for fpath in fault_report_paths or []:
        fdata, ferr = _read_json(fpath)
        if ferr is not None:
            add_violation(
                "invalid_fault_report",
                f"fault-report:{fpath.name}",
                ferr,
                {"file": str(fpath)},
            )
            continue

        records = _normalize_fault_records(fdata, fpath, add_violation)
        for idx, fault in enumerate(records):
            fault_count += 1
            raw_fid = fault.get("fault_id")
            if _is_non_empty_str(raw_fid):
                fid = raw_fid.strip()
                fault_offending_id = fid if "fault" in fid.lower() else f"fault:{fid}"
            else:
                fault_offending_id = f"fault:{fault.get('execution_id', 'unknown')}#{idx}"

            fault_ok = True

            def fail_fault(code: str, msg: str, detail: dict[str, Any] | None = None) -> None:
                nonlocal fault_ok
                fault_ok = False
                det = {"file": fpath.name, "fault_id": fault_offending_id}
                if detail:
                    det.update(detail)
                add_violation(code, fault_offending_id, msg, det, mark_execution_failed=False)

            bool_checks = (
                ("fault_loaded", "fault_not_loaded", "fault_loaded must be true"),
                ("clean_passed", "fault_clean_baseline_failed", "clean_passed must be true"),
                ("faulty_failed", "fault_did_not_fail", "faulty_failed must be true"),
                ("controls_passed", "fault_controls_failed", "controls_passed must be true"),
                ("restored", "fault_not_restored", "restored must be true"),
            )
            for field, code, msg in bool_checks:
                if fault.get(field) is not True:
                    fail_fault(
                        code,
                        f"Fault calibration {fault_offending_id}: {msg} (observed {fault.get(field)!r}).",
                        {"field": field, "expected": True, "observed": fault.get(field)},
                    )

            if "harmless_change_passed" in fault and fault.get("harmless_change_passed") is not True:
                fail_fault(
                    "fault_harmless_change_failed",
                    f"Fault calibration {fault_offending_id}: harmless_change_passed must be true.",
                    {"observed": fault.get("harmless_change_passed")},
                )

            if "extra_failures" in fault:
                extras = fault.get("extra_failures")
                if not isinstance(extras, list) or len(extras) > 0:
                    fail_fault(
                        "fault_extra_failures",
                        f"Fault calibration {fault_offending_id}: unexpected extra failures recorded: {extras!r}.",
                        {"extra_failures": extras},
                    )

            designated = fault.get("designated_assertion")
            observed = fault.get("observed_assertion")
            if not _is_non_empty_str(designated):
                fail_fault(
                    "fault_missing_designated_assertion",
                    f"Fault calibration {fault_offending_id} missing non-empty designated_assertion.",
                )
            if not _is_non_empty_str(observed):
                fail_fault(
                    "fault_missing_observed_assertion",
                    f"Fault calibration {fault_offending_id} missing non-empty observed_assertion.",
                )
            if _is_non_empty_str(designated) and _is_non_empty_str(observed) and observed != designated:
                fail_fault(
                    "fault_assertion_mismatch",
                    f"Fault calibration {fault_offending_id} failed at {observed!r} instead of designated {designated!r}.",
                    {"designated_assertion": designated, "observed_assertion": observed},
                )

            fault_sha = fault.get("candidate_sha")
            if not isinstance(fault_sha, str) or not SHA40_RE.match(fault_sha):
                fail_fault(
                    "fault_invalid_candidate_sha",
                    f"Fault calibration {fault_offending_id} has invalid candidate_sha {fault_sha!r}.",
                    {"observed": fault_sha},
                )
            elif expected_sha is not None and fault_sha != expected_sha:
                fail_fault(
                    "fault_candidate_sha_mismatch",
                    f"Fault calibration {fault_offending_id} candidate_sha {fault_sha} != expected {expected_sha}.",
                    {"expected": expected_sha, "observed": fault_sha},
                )

            if fault_ok:
                faults_verified += 1

    # 7. Compute summary counts & per-driver breakdown.
    planned_count = len(planned_map)
    executed_planned = [ex_id for ex_id in planned_map if ex_id in receipts_by_exec_id]
    passed_planned = [
        ex_id
        for ex_id in planned_map
        if valid_passed_by_exec_id.get(ex_id, 0) == 1
        and len(receipts_by_exec_id.get(ex_id, [])) == 1
        and ex_id not in violated_executions
    ]

    by_driver: dict[str, dict[str, int]] = {}
    for ex_id, info in planned_map.items():
        drv = info["driver"]
        bucket = by_driver.setdefault(drv, {"planned": 0, "executed": 0, "passed": 0})
        bucket["planned"] += 1
        if ex_id in receipts_by_exec_id:
            bucket["executed"] += 1
        if ex_id in passed_planned:
            bucket["passed"] += 1

    ok = len(violations) == 0 and planned_count > 0 and len(passed_planned) == planned_count
    result: dict[str, Any] = {
        "version": 1,
        "ok": ok,
        "verdict": "verified" if ok else "rejected",
        "candidate_sha": resolved_sha,
        "planned_count": planned_count,
        "executed_count": len(executed_planned),
        "passed_count": len(passed_planned),
        "receipt_file_count": len(receipt_files),
        "fault_count": fault_count,
        "faults_verified": faults_verified,
        "by_driver": {k: by_driver[k] for k in sorted(by_driver)},
        "violations": violations,
        "offending_ids": sorted(offending_set),
    }
    return result


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(
        description="Independently reconcile Symantics execution plan against raw receipts."
    )
    parser.add_argument("--plan", type=Path, required=True, help="Path to plan JSON")
    parser.add_argument("--receipts-dir", type=Path, required=True, help="Directory containing receipt JSON files")
    parser.add_argument("--candidate-sha", default=None, help="Expected 40-char candidate git commit SHA")
    parser.add_argument(
        "--fault-report",
        type=Path,
        action="append",
        default=None,
        help="Optional fault calibration report JSON (may be passed multiple times)",
    )
    parser.add_argument("--out", type=Path, default=None, help="Write JSON verdict to path")
    args = parser.parse_args(argv)

    result = reconcile(
        plan_path=args.plan,
        receipts_dir=args.receipts_dir,
        candidate_sha=args.candidate_sha,
        fault_report_paths=args.fault_report,
    )

    rendered = json.dumps(result, indent=2) + "\n"
    if args.out is not None:
        args.out.parent.mkdir(parents=True, exist_ok=True)
        args.out.write_text(rendered, encoding="utf-8")
    sys.stdout.write(rendered)
    return 0 if result["ok"] else 1


if __name__ == "__main__":
    raise SystemExit(main())
