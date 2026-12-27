#!/usr/bin/env python3
"""Symantics SYM-16 CUE Inventory + AnTT Bounded Uniqueness Proof Verifier.

Executes the full, auditable finite-scope verification pipeline:
  1. Validates the independently authored lookup inventory via `cue vet -c`.
  2. Queries consumer-installed `vendor/bin/symantics resolve` for every case
     and reconciles declared vs observed records in both directions.
  3. Projects observed site counts (preserving per-site declaration multiplicity)
     into a finite AnTT model (zero holes, zero axioms, zero native extensions),
     checks it with `antt check`, and replays the core artifact with `antt-core --show`.
  4. Runs a deliberate owner-collapsing counterexample projection against the
     multiplicity-bearing case (keeping a harmless positive control intact) and
     verifies AnTT rejects the invalid claim with a genuine TypeMismatch.
  5. Verifies missing or corrupted checker artifacts / replay receipts cannot
     confer checked status (testing both `antt-core` refusal and receipt validation).
  6. Reports all six evidence buckets distinctly: declared, observed,
     checked_under_assumptions, rejected, stale, and unavailable.
"""

from __future__ import annotations

import argparse
import hashlib
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import time
from pathlib import Path
from typing import Any

SCRIPT_DIR = Path(__file__).resolve().parent
DEFAULT_SCHEMA_PATH = SCRIPT_DIR / "schema.cue"
THEOREM_NAME = "symantics.all_cases_sound"

STATE_TO_CTOR = {
    "resolved": "st_resolved",
    "ambiguous": "st_ambiguous",
    "unknown": "st_unknown",
    "missing": "st_missing",
}


def sha256_bytes(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def sha256_file(path: Path) -> str:
    h = hashlib.sha256()
    with path.open("rb") as fh:
        for chunk in iter(lambda: fh.read(65536), b""):
            h.update(chunk)
    return h.hexdigest()


def find_executable(cli_override: str | None, env_var: str, name: str, fallbacks: list[Path]) -> Path | None:
    candidates: list[Path] = []
    if cli_override:
        candidates.append(Path(cli_override))
    env_val = os.environ.get(env_var, "").strip()
    if env_val:
        candidates.append(Path(env_val))
    which_val = shutil.which(name)
    if which_val:
        candidates.append(Path(which_val))
    candidates.extend(fallbacks)

    for cand in candidates:
        if cand.is_file() and os.access(cand, os.X_OK):
            return cand.resolve()
    return None


def find_antt_stdlib(cli_override: str | None, antt_bin: Path | None) -> Path | None:
    candidates: list[Path] = []
    if cli_override:
        candidates.append(Path(cli_override))
    env_val = os.environ.get("ANTT_STDLIB", "").strip()
    if env_val:
        candidates.append(Path(env_val))
    if antt_bin is not None:
        # Handle .../antt/target/release/antt -> .../antt/lib
        candidates.append(antt_bin.parent.parent.parent / "lib")
        candidates.append(antt_bin.parent / "lib")
    candidates.extend([
        Path("/tmp/symantics-baselines/rattle/antt/lib"),
        Path("/opt/antt-lib"),
        Path("/usr/local/share/antt/lib"),
    ])

    for cand in candidates:
        if cand.is_dir() and (cand / "antt-project.json").is_file():
            return cand.resolve()
    return None


def run_cmd(
    cmd: list[str],
    *,
    cwd: Path | None = None,
    env: dict[str, str] | None = None,
    stdin_text: str | None = None,
    timeout: int = 120,
) -> dict[str, Any]:
    merged_env = os.environ.copy()
    if env:
        merged_env.update(env)
    t0 = time.monotonic()
    try:
        proc = subprocess.run(
            cmd,
            cwd=str(cwd) if cwd else None,
            env=merged_env,
            input=stdin_text,
            capture_output=True,
            text=True,
            timeout=timeout,
        )
        return {
            "exit_code": proc.returncode,
            "stdout": proc.stdout,
            "stderr": proc.stderr,
            "timed_out": False,
            "duration_ms": round((time.monotonic() - t0) * 1000.0, 3),
            "command": cmd,
        }
    except subprocess.TimeoutExpired as exc:
        return {
            "exit_code": -1,
            "stdout": exc.stdout.decode("utf-8", errors="replace") if isinstance(exc.stdout, bytes) else (exc.stdout or ""),
            "stderr": exc.stderr.decode("utf-8", errors="replace") if isinstance(exc.stderr, bytes) else (exc.stderr or ""),
            "timed_out": True,
            "duration_ms": round((time.monotonic() - t0) * 1000.0, 3),
            "command": cmd,
        }


def first_line(cmd: list[str]) -> str | None:
    res = run_cmd(cmd, timeout=15)
    if res["exit_code"] != 0:
        return None
    lines = [ln.strip() for ln in res["stdout"].splitlines() if ln.strip()]
    return lines[0] if lines else None


def nat_term(n: int) -> str:
    if n < 0:
        raise ValueError(f"Natural number cannot be negative: {n}")
    if n == 0:
        return "zero"
    term = "zero"
    for _ in range(n):
        term = f"(suc {term})"
    return term


def sanitize_ident(raw: str) -> str:
    cleaned = re.sub(r"[^a-zA-Z0-9_]", "_", raw)
    if not cleaned or cleaned[0].isdigit():
        cleaned = "c_" + cleaned
    return cleaned


def observe_resolver_cases(
    cases: list[dict[str, Any]],
    workspace: Path,
    symantics_bin: Path,
    php_bin: str,
) -> tuple[dict[str, dict[str, Any]], list[dict[str, Any]]]:
    """Queries consumer-installed vendor/bin/symantics resolve for every case."""
    observations: dict[str, dict[str, Any]] = {}
    errors: list[dict[str, Any]] = []

    for case in cases:
        case_id = str(case["id"])
        subpath = str(case.get("workspace_subpath") or ".").strip()
        project_root = workspace if subpath in ("", ".") else (workspace / subpath.lstrip("/"))

        payload = {
            "key": {
                "domain": str(case["key"]["domain"]),
                "value": str(case["key"]["value"]),
            }
        }
        cmd = [
            php_bin,
            str(symantics_bin),
            "resolve",
            f"--project-root={project_root}",
            "--format=json",
            "--stdin-json",
        ]
        res = run_cmd(cmd, cwd=workspace, stdin_text=json.dumps(payload), timeout=60)
        if res["exit_code"] != 0 or not res["stdout"].strip():
            errors.append({
                "case_id": case_id,
                "reason": "cli_resolve_failed",
                "exit_code": res["exit_code"],
                "stderr": res["stderr"].strip(),
            })
            continue

        try:
            decoded = json.loads(res["stdout"])
        except json.JSONDecodeError as exc:
            errors.append({
                "case_id": case_id,
                "reason": f"invalid_json: {exc}",
                "stdout": res["stdout"][:500],
            })
            continue

        result = decoded.get("result")
        if not isinstance(result, dict):
            errors.append({"case_id": case_id, "reason": "missing_result_object"})
            continue

        raw_defs = result.get("definitions") if isinstance(result.get("definitions"), list) else []
        site_tuples: list[tuple[str, str, int, int]] = []
        norm_defs: list[dict[str, Any]] = []
        owners: set[str] = set()
        for d in raw_defs:
            if not isinstance(d, dict):
                continue
            owner = str(d.get("owner") or "")
            file_rel = str(d.get("file") or "")
            line = int(d.get("line") or 0)
            ordinal = int(d.get("ordinal") or 0)
            site_tuples.append((owner, file_rel, line, ordinal))
            owners.add(owner)
            norm_defs.append({
                "owner": owner,
                "file": file_rel,
                "line": line,
                "ordinal": ordinal,
            })

        distinct_sites = sorted(set(site_tuples))
        gaps = result.get("gaps") if isinstance(result.get("gaps"), dict) else {}
        def_gaps = sorted(str(g) for g in (gaps.get("definitions") or []))
        ref_gaps = sorted(str(g) for g in (gaps.get("references") or []))

        observations[case_id] = {
            "id": case_id,
            "workspace_subpath": subpath,
            "key": payload["key"],
            "state": str(result.get("state") or ""),
            "snapshot": result.get("snapshot"),
            "definitions": norm_defs,
            "distinct_original_definitions": len(distinct_sites),
            "distinct_owners": len(owners),
            "definition_gaps": def_gaps,
            "reference_gaps": ref_gaps,
        }

    return observations, errors


def reconcile_bidirectional(
    cases: list[dict[str, Any]],
    observations: dict[str, dict[str, Any]],
) -> dict[str, Any]:
    """Reconciles declared inventory cases and live CLI observations in BOTH directions."""
    expected_by_id = {str(c["id"]): c for c in cases}
    expected_ids = sorted(expected_by_id.keys())
    observed_ids = sorted(observations.keys())

    expected_set = set(expected_ids)
    observed_set = set(observed_ids)

    missing_in_observed = sorted(expected_set - observed_set)
    unexpected_in_observed = sorted(observed_set - expected_set)
    matched_ids = sorted(expected_set & observed_set)

    mismatches: list[dict[str, Any]] = []
    for cid in matched_ids:
        exp = expected_by_id[cid]
        obs = observations[cid]

        exp_state = str(exp["expected_state"])
        exp_def_gaps = sorted(str(g) for g in (exp.get("expected_definition_gaps") or []))
        exp_ref_gaps = sorted(str(g) for g in (exp.get("expected_reference_gaps") or []))
        exp_def_count = int(exp["distinct_original_definition_count"])
        exp_owner_count = int(exp["distinct_owner_count"])

        exp_sites = sorted(
            (str(d["owner"]), str(d["file"]), int(d["line"]), int(d["ordinal"]))
            for d in (exp.get("expected_definitions") or [])
        )
        obs_sites = sorted(
            (str(d["owner"]), str(d["file"]), int(d["line"]), int(d["ordinal"]))
            for d in obs["definitions"]
        )

        diffs: dict[str, Any] = {}
        if obs["state"] != exp_state:
            diffs["state"] = {"expected": exp_state, "observed": obs["state"]}
        if obs["distinct_original_definitions"] != exp_def_count:
            diffs["distinct_original_definitions"] = {
                "expected": exp_def_count,
                "observed": obs["distinct_original_definitions"],
            }
        if obs["distinct_owners"] != exp_owner_count:
            diffs["distinct_owners"] = {"expected": exp_owner_count, "observed": obs["distinct_owners"]}
        if obs["definition_gaps"] != exp_def_gaps:
            diffs["definition_gaps"] = {"expected": exp_def_gaps, "observed": obs["definition_gaps"]}
        if obs["reference_gaps"] != exp_ref_gaps:
            diffs["reference_gaps"] = {"expected": exp_ref_gaps, "observed": obs["reference_gaps"]}
        if obs_sites != exp_sites:
            diffs["definitions_sites"] = {
                "missing_in_observed": sorted(set(exp_sites) - set(obs_sites)),
                "unexpected_in_observed": sorted(set(obs_sites) - set(exp_sites)),
            }

        if diffs:
            mismatches.append({"case_id": cid, "diffs": diffs})

    bidirectional_ok = (
        len(missing_in_observed) == 0
        and len(unexpected_in_observed) == 0
        and len(mismatches) == 0
        and len(matched_ids) == len(expected_ids)
    )

    return {
        "bidirectional_ok": bidirectional_ok,
        "expected_ids": expected_ids,
        "observed_ids": observed_ids,
        "matched_ids": matched_ids,
        "missing_in_observed": missing_in_observed,
        "unexpected_in_observed": unexpected_in_observed,
        "mismatches": mismatches,
    }


def render_antt_module(
    projected_cases: list[dict[str, Any]],
    *,
    collapse_case_id: str | None = None,
) -> tuple[str, str | None]:
    """Deterministically renders the finite AnTT model in src/Lib.antt.

    When `collapse_case_id` is provided, that case's projected site count is
    deliberately collapsed to `distinct_owners` with state `st_resolved`, while
    retaining the independent `orig_defs = distinct_original_definitions`.
    """
    lines: list[str] = [
        "-- Auto-generated deterministic finite bounded-uniqueness model for Symantics (SYM-16).",
        "-- Zero axioms, zero holes, zero native extensions.",
        "from std.Bool use Bool, false, true, ◌&&◌",
        "from std.Nat use ℕ, suc, zero",
        "from std.Path use refl, ◌≡◌",
        "",
        "pub data LookupState : Type 0 where",
        "  st_resolved st_ambiguous st_unknown st_missing : LookupState",
        "",
        "abbrev pub is_zero : ℕ → Bool",
        "is_zero zero = true",
        "is_zero (suc _) = false",
        "",
        "abbrev pub is_one : ℕ → Bool",
        "is_one (suc zero) = true",
        "is_one _ = false",
        "",
        "abbrev pub is_ge_two : ℕ → Bool",
        "is_ge_two (suc (suc _)) = true",
        "is_ge_two _ = false",
        "",
        "abbrev pub is_ge_one : ℕ → Bool",
        "is_ge_one (suc _) = true",
        "is_ge_one zero = false",
        "",
        "abbrev pub nat_eq : ℕ → ℕ → Bool",
        "nat_eq zero zero = true",
        "nat_eq (suc m) (suc n) = nat_eq m n",
        "nat_eq _ _ = false",
        "",
        "-- Formal finite-scope invariant:",
        "--   resolved  => def_gaps == 0, proj_defs == 1, AND orig_defs == proj_defs",
        "--   ambiguous => def_gaps == 0, proj_defs >= 2, AND orig_defs == proj_defs",
        "--   unknown   => def_gaps >= 1 AND orig_defs == proj_defs",
        "--   missing   => def_gaps == 0, proj_defs == 0, AND orig_defs == proj_defs",
        "abbrev pub case_sound : LookupState → ℕ → ℕ → ℕ → ℕ → Bool",
        "case_sound st_resolved orig_defs proj_defs def_gaps _ =",
        "  is_zero def_gaps && is_one proj_defs && nat_eq orig_defs proj_defs",
        "case_sound st_ambiguous orig_defs proj_defs def_gaps _ =",
        "  is_zero def_gaps && is_ge_two proj_defs && nat_eq orig_defs proj_defs",
        "case_sound st_unknown orig_defs proj_defs def_gaps _ =",
        "  is_ge_one def_gaps && nat_eq orig_defs proj_defs",
        "case_sound st_missing orig_defs proj_defs def_gaps _ =",
        "  is_zero def_gaps && is_zero proj_defs && nat_eq orig_defs proj_defs",
        "",
    ]

    case_fn_names: list[str] = []
    control_fn_name: str | None = None

    for entry in projected_cases:
        cid = str(entry["id"])
        ident = sanitize_ident(cid)
        fn_name = f"case_{ident}"
        case_fn_names.append(fn_name)

        orig_defs = int(entry["distinct_original_definitions"])
        owners = int(entry["distinct_owners"])
        def_gaps = len(entry["definition_gaps"])
        ref_gaps = len(entry["reference_gaps"])
        state = str(entry["state"])

        if collapse_case_id is not None and cid == collapse_case_id:
            # Deliberate owner-collapse bug: collapses original sites by owner and claims resolved,
            # while retaining the independent original site count `orig_defs`.
            proj_defs = owners
            model_state = "resolved"
            lines.append(
                f"-- Deliberate owner-collapsed candidate for {cid}: "
                f"orig_defs={orig_defs}, collapsed proj_defs={proj_defs}, claimed state={model_state}"
            )
        else:
            proj_defs = orig_defs
            model_state = state

        ctor = STATE_TO_CTOR.get(model_state)
        if ctor is None:
            raise ValueError(f"Unsupported lookup state {model_state!r} for case {cid!r}")

        lines.append(f"abbrev pub {fn_name} : Bool")
        lines.append(
            f"{fn_name} = case_sound {ctor} {nat_term(orig_defs)} {nat_term(proj_defs)} "
            f"{nat_term(def_gaps)} {nat_term(ref_gaps)}"
        )
        lines.append("")

        if control_fn_name is None and state == "resolved" and cid != collapse_case_id:
            control_fn_name = fn_name

    if control_fn_name is not None:
        lines.append("-- Harmless positive control theorem (independent of owner-collapsed case)")
        lines.append(f"pub control_sound : {control_fn_name} ≡ true")
        lines.append("control_sound = refl")
        lines.append("")

    conjunction = " &&\n  ".join(case_fn_names) if case_fn_names else "true"
    lines.append("abbrev pub all_cases_check : Bool")
    lines.append("all_cases_check =")
    lines.append(f"  {conjunction}")
    lines.append("")
    lines.append("pub all_cases_sound : all_cases_check ≡ true")
    lines.append("all_cases_sound = refl")
    lines.append("")

    return "\n".join(lines), control_fn_name


def parse_antt_check_summary(output: str) -> dict[str, int | None]:
    admitted: int | None = None
    rejected: int | None = None
    holes: int | None = None
    m = re.search(
        r"(\d+)\s+declaration\(s\)\s+admitted,\s+(\d+)\s+rejected,\s+(\d+)\s+with\s+holes",
        output,
    )
    if m:
        admitted = int(m.group(1))
        rejected = int(m.group(2))
        holes = int(m.group(3))
    return {"admitted": admitted, "rejected": rejected, "holes": holes}


def parse_antt_core_output(output: str) -> dict[str, Any]:
    non_empty_lines = [ln.strip() for ln in output.splitlines() if ln.strip()]
    last_line = non_empty_lines[-1] if non_empty_lines else ""

    items_checked: int | None = None
    m_items = re.search(r"checked:\s+(\d+)\s+items", output)
    if m_items:
        items_checked = int(m_items.group(1))

    native_ext_enabled = "unknown"
    m_nat = re.search(r"native extensions enabled:\s*([^;\n]+)", output)
    if m_nat:
        native_ext_enabled = m_nat.group(1).strip()

    axioms: list[str] | None = None
    m_ax = re.search(r"axioms:\s*(.+)$", output, re.MULTILINE)
    if m_ax:
        raw_ax = m_ax.group(1).strip()
        if raw_ax.lower() == "none" or raw_ax == "":
            axioms = []
        else:
            axioms = [a.strip() for a in raw_ax.split(",") if a.strip()]

    return {
        "last_line": last_line,
        "items_checked": items_checked,
        "native_extensions": [] if native_ext_enabled == "none" else [native_ext_enabled],
        "axioms": axioms,
    }


def build_replay_receipt(
    *,
    theorem: str,
    model_sha256: str,
    oantt_sha256: str,
    exit_code: int,
    last_line: str,
    axioms: list[str] | None,
    holes: int | None,
    replay_stdout: str,
) -> dict[str, Any]:
    core = {
        "version": 1,
        "theorem": theorem,
        "model_sha256": model_sha256,
        "oantt_sha256": oantt_sha256,
        "exit_code": exit_code,
        "last_line": last_line,
        "axioms": axioms,
        "holes": holes,
        "replay_stdout_sha256": sha256_bytes(replay_stdout.encode("utf-8")),
    }
    canonical = json.dumps(core, sort_keys=True, separators=(",", ":")).encode("utf-8")
    core["receipt_sha256"] = sha256_bytes(canonical)
    return core


def verify_replay_receipt(
    receipt_path: Path,
    *,
    expected_theorem: str,
    expected_model_sha256: str,
    expected_oantt_sha256: str,
) -> dict[str, Any]:
    """Audits a replay receipt file and returns whether it may confer checked status."""
    if not receipt_path.is_file():
        return {"can_claim_checked": False, "reason": "receipt_file_missing"}

    try:
        raw = json.loads(receipt_path.read_text(encoding="utf-8"))
    except Exception as exc:
        return {"can_claim_checked": False, "reason": f"receipt_corrupt_json: {exc}"}

    if not isinstance(raw, dict):
        return {"can_claim_checked": False, "reason": "receipt_not_object"}

    recorded_hash = raw.get("receipt_sha256")
    if not isinstance(recorded_hash, str) or len(recorded_hash) != 64:
        return {"can_claim_checked": False, "reason": "receipt_hash_missing"}

    core = {k: v for k, v in raw.items() if k != "receipt_sha256"}
    recomputed = sha256_bytes(json.dumps(core, sort_keys=True, separators=(",", ":")).encode("utf-8"))
    if recomputed != recorded_hash:
        return {"can_claim_checked": False, "reason": "receipt_digest_tampered"}

    if raw.get("theorem") != expected_theorem:
        return {"can_claim_checked": False, "reason": "receipt_theorem_mismatch"}
    if raw.get("model_sha256") != expected_model_sha256:
        return {"can_claim_checked": False, "reason": "receipt_model_sha256_mismatch"}
    if raw.get("oantt_sha256") != expected_oantt_sha256:
        return {"can_claim_checked": False, "reason": "receipt_oantt_sha256_mismatch"}
    if raw.get("exit_code") != 0 or raw.get("last_line") != "passed":
        return {"can_claim_checked": False, "reason": "receipt_replay_did_not_pass"}
    if raw.get("holes") != 0 or raw.get("axioms") != []:
        return {"can_claim_checked": False, "reason": "receipt_unreviewed_holes_or_axioms"}

    return {"can_claim_checked": True, "reason": None, "receipt_sha256": recorded_hash}


def run_antt_project(
    *,
    project_dir: Path,
    cache_dir: Path,
    stdlib_dir: Path,
    lib_source: str,
    antt_bin: Path,
) -> dict[str, Any]:
    src_dir = project_dir / "src"
    src_dir.mkdir(parents=True, exist_ok=True)
    cache_dir.mkdir(parents=True, exist_ok=True)

    project_manifest = {
        "name": "symantics",
        "mounts": {"std": str(stdlib_dir)},
    }
    (project_dir / "antt-project.json").write_text(
        json.dumps(project_manifest, indent=2) + "\n",
        encoding="utf-8",
    )
    lib_path = src_dir / "Lib.antt"
    lib_path.write_text(lib_source, encoding="utf-8")

    res = run_cmd(
        [str(antt_bin), "check", "src"],
        cwd=project_dir,
        env={"ANTT_CACHE_DIR": str(cache_dir)},
        timeout=120,
    )
    combined = (res["stdout"] + "\n" + res["stderr"]).strip()
    summary = parse_antt_check_summary(combined)

    return {
        "exit_code": res["exit_code"],
        "timed_out": res["timed_out"],
        "duration_ms": res["duration_ms"],
        "command": res["command"],
        "stdout": res["stdout"],
        "stderr": res["stderr"],
        "output": combined,
        "admitted": summary["admitted"],
        "rejected": summary["rejected"],
        "holes": summary["holes"],
        "model_sha256": sha256_file(lib_path),
    }


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(
        description="Symantics SYM-16 CUE + AnTT bounded uniqueness proof pipeline"
    )
    parser.add_argument("--cases", required=True, help="Path to independently labelled cases.json")
    parser.add_argument("--workspace", required=True, help="Path to consumer workspace")
    parser.add_argument("--symantics-bin", required=True, help="Path to installed vendor/bin/symantics")
    parser.add_argument("--out", default=None, help="Output path for JSON verification report")
    parser.add_argument("--schema", default=str(DEFAULT_SCHEMA_PATH), help="Path to CUE schema.cue")
    parser.add_argument("--cue-bin", default=None, help="Optional explicit path to cue binary")
    parser.add_argument("--antt-bin", default=None, help="Optional explicit path to antt binary")
    parser.add_argument("--antt-core-bin", default=None, help="Optional explicit path to antt-core binary")
    parser.add_argument("--antt-stdlib", default=None, help="Optional explicit path to AnTT stdlib directory")
    parser.add_argument("--php", default=os.environ.get("PHP_BIN", "php"), help="PHP binary for symantics CLI")
    args = parser.parse_args(argv)

    cases_path = Path(args.cases).resolve()
    workspace_path = Path(args.workspace).resolve()
    symantics_bin = Path(args.symantics_bin).resolve()
    schema_path = Path(args.schema).resolve()
    home = Path.home()

    cue_bin = find_executable(
        args.cue_bin,
        "CUE_BIN",
        "cue",
        [home / ".local/bin/cue", Path("/usr/local/bin/cue"), Path("/usr/bin/cue")],
    )
    antt_bin = find_executable(
        args.antt_bin,
        "ANTT_BIN",
        "antt",
        [
            Path("/tmp/symantics-baselines/rattle/antt/target/release/antt"),
            Path("/usr/local/bin/antt"),
            home / ".local/bin/antt",
            home / ".cargo/bin/antt",
        ],
    )
    antt_core_bin = find_executable(
        args.antt_core_bin,
        "ANTT_CORE_BIN",
        "antt-core",
        [
            Path("/tmp/symantics-baselines/rattle/antt/target/release/antt-core"),
            Path("/usr/local/bin/antt-core"),
            home / ".local/bin/antt-core",
            home / ".cargo/bin/antt-core",
        ],
    )
    antt_stdlib = find_antt_stdlib(args.antt_stdlib, antt_bin)

    missing_tools: list[str] = []
    if cue_bin is None:
        missing_tools.append("cue")
    if antt_bin is None:
        missing_tools.append("antt")
    if antt_core_bin is None:
        missing_tools.append("antt-core")
    if antt_stdlib is None:
        missing_tools.append("antt-stdlib")

    if missing_tools or not cases_path.is_file() or not schema_path.is_file():
        err_report = {
            "version": 1,
            "ok": False,
            "status": "toolchain_or_input_unavailable",
            "cue_valid": False,
            "antt_checked": False,
            "replay_passed": False,
            "counterexample_rejected": False,
            "missing_receipt_rejected": False,
            "evidence": {
                "declared": {},
                "observed": {},
                "checked_under_assumptions": {"assumptions": []},
                "rejected": {},
                "stale": {"count": 0, "items": []},
                "unavailable": {
                    "missing_tools": missing_tools,
                    "cases_exists": cases_path.is_file(),
                    "schema_exists": schema_path.is_file(),
                },
            },
        }
        encoded = json.dumps(err_report, indent=2) + "\n"
        if args.out:
            Path(args.out).parent.mkdir(parents=True, exist_ok=True)
            Path(args.out).write_text(encoded, encoding="utf-8")
        sys.stdout.write(encoded)
        return 2

    assert cue_bin is not None
    assert antt_bin is not None
    assert antt_core_bin is not None
    assert antt_stdlib is not None

    cue_version = first_line([str(cue_bin), "version"]) or "unknown"
    antt_version = first_line([str(antt_bin), "--version"]) or "unknown"

    cases_payload = json.loads(cases_path.read_text(encoding="utf-8"))
    declared_cases: list[dict[str, Any]] = list(cases_payload.get("cases") or [])
    claim = cases_payload.get("claim") if isinstance(cases_payload.get("claim"), dict) else {}

    # -------------------------------------------------------------------------
    # Step 1: CUE inventory validation (`cue vet -c`)
    # -------------------------------------------------------------------------
    cue_res = run_cmd([str(cue_bin), "vet", "-c", str(schema_path), str(cases_path)], timeout=60)
    cue_valid = cue_res["exit_code"] == 0
    cue_report = {
        "valid": cue_valid,
        "exit_code": cue_res["exit_code"],
        "version": cue_version,
        "binary": str(cue_bin),
        "schema_path": str(schema_path),
        "schema_sha256": sha256_file(schema_path),
        "input_path": str(cases_path),
        "input_sha256": sha256_file(cases_path),
        "command": cue_res["command"],
        "stdout": cue_res["stdout"].strip(),
        "stderr": cue_res["stderr"].strip(),
        "duration_ms": cue_res["duration_ms"],
    }

    # -------------------------------------------------------------------------
    # Step 2: Live resolver observation & bidirectional reconciliation
    # -------------------------------------------------------------------------
    observations, observe_errors = observe_resolver_cases(
        declared_cases, workspace_path, symantics_bin, args.php
    )
    reconciliation = reconcile_bidirectional(declared_cases, observations)
    reconciliation["observation_errors"] = observe_errors
    if observe_errors:
        reconciliation["bidirectional_ok"] = False

    # Build ordered list of projected case models strictly from live observations.
    projected_cases: list[dict[str, Any]] = []
    for c in declared_cases:
        cid = str(c["id"])
        obs = observations.get(cid)
        if obs is not None:
            projected_cases.append(obs)

    # Determine counterexample target case from inventory claim (fallback to first same-owner duplicate).
    target_ce_case = str(claim.get("counterexample_target_case") or "")
    if not target_ce_case:
        for entry in projected_cases:
            if entry["distinct_original_definitions"] > entry["distinct_owners"]:
                target_ce_case = str(entry["id"])
                break

    # -------------------------------------------------------------------------
    # Step 3, 4, 5: AnTT check, antt-core replay, counterexample, receipt tamper
    # -------------------------------------------------------------------------
    with tempfile.TemporaryDirectory(prefix="symantics-sym16-proof-") as tmp_str:
        tmp_dir = Path(tmp_str)

        # Step 3A: Valid finite AnTT model projection & check
        valid_source, control_fn = render_antt_module(projected_cases, collapse_case_id=None)
        valid_proj = tmp_dir / "valid"
        valid_cache = tmp_dir / "valid_cache"
        antt_res = run_antt_project(
            project_dir=valid_proj,
            cache_dir=valid_cache,
            stdlib_dir=antt_stdlib,
            lib_source=valid_source,
            antt_bin=antt_bin,
        )

        # Step 3B: Independent core replay (`antt-core --show symantics.all_cases_sound`)
        core_res = run_cmd(
            [str(antt_core_bin), "--show", THEOREM_NAME, str(valid_cache)],
            timeout=120,
        )
        core_parsed = parse_antt_core_output(core_res["stdout"])
        oantt_path = valid_cache / "symantics.oantt"
        oantt_sha256 = sha256_file(oantt_path) if oantt_path.is_file() else ""

        replay_passed = (
            core_res["exit_code"] == 0
            and core_parsed["last_line"] == "passed"
            and core_parsed["axioms"] == []
            and core_parsed["native_extensions"] == []
            and oantt_sha256 != ""
        )
        antt_checked = (
            antt_res["exit_code"] == 0
            and antt_res["rejected"] == 0
            and antt_res["holes"] == 0
            and (antt_res["admitted"] or 0) >= len(projected_cases) + 7
        )

        # Step 4: Deliberate owner-collapse counterexample
        ce_source, _ = render_antt_module(projected_cases, collapse_case_id=target_ce_case)
        ce_proj = tmp_dir / "counterexample"
        ce_cache = tmp_dir / "counterexample_cache"
        ce_res = run_antt_project(
            project_dir=ce_proj,
            cache_dir=ce_cache,
            stdlib_dir=antt_stdlib,
            lib_source=ce_source,
            antt_bin=antt_bin,
        )
        ce_output_lower = ce_res["output"].lower()
        ce_is_parse_error = any(
            marker in ce_output_lower
            for marker in ("parseerror", "parse error", "syntaxerror", "syntax error", "unexpected token")
        )
        ce_is_tool_error = (
            ce_res["timed_out"]
            or ce_res["exit_code"] not in (0, 1)
            or (ce_res["rejected"] is None or ce_res["rejected"] < 1)
            or "panicked" in ce_output_lower
            or "no such file" in ce_output_lower
        )
        ce_has_type_mismatch = "typemismatch" in ce_output_lower or "type mismatch" in ce_output_lower
        counterexample_rejected = (
            ce_res["exit_code"] != 0
            and not ce_is_parse_error
            and not ce_is_tool_error
            and ce_has_type_mismatch
            and (ce_res["admitted"] or 0) >= len(projected_cases) + 6
        )

        # Step 5: Missing & corrupted replay receipt / artifact rejection
        valid_receipt_path = tmp_dir / "valid_receipt.json"
        valid_receipt = build_replay_receipt(
            theorem=THEOREM_NAME,
            model_sha256=antt_res["model_sha256"],
            oantt_sha256=oantt_sha256,
            exit_code=core_res["exit_code"],
            last_line=core_parsed["last_line"],
            axioms=core_parsed["axioms"],
            holes=antt_res["holes"],
            replay_stdout=core_res["stdout"],
        )
        valid_receipt_path.write_text(json.dumps(valid_receipt, indent=2) + "\n", encoding="utf-8")

        valid_receipt_check = verify_replay_receipt(
            valid_receipt_path,
            expected_theorem=THEOREM_NAME,
            expected_model_sha256=antt_res["model_sha256"],
            expected_oantt_sha256=oantt_sha256,
        )

        # 5A: Missing receipt file
        missing_receipt_path = tmp_dir / "missing_receipt.json"
        missing_receipt_check = verify_replay_receipt(
            missing_receipt_path,
            expected_theorem=THEOREM_NAME,
            expected_model_sha256=antt_res["model_sha256"],
            expected_oantt_sha256=oantt_sha256,
        )

        # 5B: Tampered / corrupted receipt file
        corrupted_receipt_path = tmp_dir / "corrupted_receipt.json"
        tampered_receipt = dict(valid_receipt)
        tampered_receipt["oantt_sha256"] = "0" * 64
        corrupted_receipt_path.write_text(json.dumps(tampered_receipt, indent=2) + "\n", encoding="utf-8")
        corrupted_receipt_check = verify_replay_receipt(
            corrupted_receipt_path,
            expected_theorem=THEOREM_NAME,
            expected_model_sha256=antt_res["model_sha256"],
            expected_oantt_sha256=oantt_sha256,
        )

        # 5C: Live antt-core refusal on withheld artifact (empty cache)
        empty_cache = tmp_dir / "empty_cache"
        empty_cache.mkdir(parents=True, exist_ok=True)
        core_missing_res = run_cmd(
            [str(antt_core_bin), "--show", THEOREM_NAME, str(empty_cache)],
            timeout=60,
        )
        core_missing_refused = core_missing_res["exit_code"] != 0

        # 5D: Live antt-core refusal on corrupted .oantt artifact bytes
        corrupt_cache = tmp_dir / "corrupt_cache"
        shutil.copytree(valid_cache, corrupt_cache)
        corrupt_oantt = corrupt_cache / "symantics.oantt"
        if corrupt_oantt.is_file():
            raw_bytes = bytearray(corrupt_oantt.read_bytes())
            if len(raw_bytes) > 16:
                for idx in range(8, min(len(raw_bytes), 40)):
                    raw_bytes[idx] ^= 0xFF
            corrupt_oantt.write_bytes(bytes(raw_bytes))
        core_corrupt_res = run_cmd(
            [str(antt_core_bin), "--show", THEOREM_NAME, str(corrupt_cache)],
            timeout=60,
        )
        core_corrupt_refused = core_corrupt_res["exit_code"] != 0

        missing_receipt_rejected = (
            valid_receipt_check["can_claim_checked"] is True
            and missing_receipt_check["can_claim_checked"] is False
            and corrupted_receipt_check["can_claim_checked"] is False
            and core_missing_refused
            and core_corrupt_refused
        )

    # -------------------------------------------------------------------------
    # Step 6: Assemble distinct 6-bucket evidence report
    # -------------------------------------------------------------------------
    observed_snapshots = sorted({
        str(obs["snapshot"])
        for obs in projected_cases
        if isinstance(obs.get("snapshot"), str) and obs["snapshot"]
    })
    observed_gaps = []
    for obs in projected_cases:
        for g in obs["definition_gaps"]:
            observed_gaps.append({"case_id": obs["id"], "role": "definition", "gap": g})
        for g in obs["reference_gaps"]:
            observed_gaps.append({"case_id": obs["id"], "role": "reference", "gap": g})

    assumptions = [
        "Finite reviewed scope: theorem quantifies strictly over the observed lookup records in this inventory, not all possible PHP/Symfony programs.",
        "Soundness of the PHP-to-AnTT projection assumes consumer-installed vendor/bin/symantics accurately extracts site occurrences and applicable gaps, audited separately by CUE and bidirectional reconciliation.",
        f"Checker build: {antt_version} (research preview with acknowledged kernel/elaborator boundaries; replayed via antt-core with zero axioms and zero native extensions).",
        f"Inventory validator: {cue_version} against schema.cue (sha256:{cue_report['schema_sha256']}).",
    ]

    overall_ok = (
        cue_valid
        and reconciliation["bidirectional_ok"]
        and antt_checked
        and replay_passed
        and counterexample_rejected
        and missing_receipt_rejected
    )

    report: dict[str, Any] = {
        "version": 1,
        "ok": overall_ok,
        "status": "verified" if overall_ok else "verification_failed",
        "inventory_id": cases_payload.get("inventory_id"),
        "claim": claim,
        "cue_valid": cue_valid,
        "cue": cue_report,
        "reconciliation": reconciliation,
        "antt_checked": antt_checked,
        "holes": antt_res["holes"],
        "axioms": core_parsed["axioms"] if core_parsed["axioms"] is not None else [],
        "antt": {
            "version": antt_version,
            "binary": str(antt_bin),
            "stdlib": str(antt_stdlib),
            "exit_code": antt_res["exit_code"],
            "admitted": antt_res["admitted"],
            "rejected": antt_res["rejected"],
            "holes": antt_res["holes"],
            "axioms": core_parsed["axioms"] if core_parsed["axioms"] is not None else [],
            "native_extensions": core_parsed["native_extensions"],
            "model_sha256": antt_res["model_sha256"],
            "oantt_sha256": oantt_sha256,
            "control_case": control_fn,
            "duration_ms": antt_res["duration_ms"],
            "output": antt_res["output"],
        },
        "replay_passed": replay_passed,
        "replay": {
            "binary": str(antt_core_bin),
            "theorem": THEOREM_NAME,
            "exit_code": core_res["exit_code"],
            "last_line": core_parsed["last_line"],
            "items_checked": core_parsed["items_checked"],
            "axioms": core_parsed["axioms"] if core_parsed["axioms"] is not None else [],
            "native_extensions": core_parsed["native_extensions"],
            "receipt_sha256": valid_receipt["receipt_sha256"],
            "duration_ms": core_res["duration_ms"],
            "command": core_res["command"],
            "stdout": core_res["stdout"],
            "stderr": core_res["stderr"],
        },
        "cases": projected_cases,
        "counterexample_rejected": counterexample_rejected,
        "counterexample": {
            "target_case": target_ce_case,
            "mutation": "collapsed_same_owner_definitions_to_distinct_owners_as_resolved",
            "exit_code": ce_res["exit_code"],
            "admitted": ce_res["admitted"],
            "rejected": ce_res["rejected"],
            "holes": ce_res["holes"],
            "is_parse_error": ce_is_parse_error,
            "is_tool_error": ce_is_tool_error,
            "has_type_mismatch": ce_has_type_mismatch,
            "harmless_control_preserved": control_fn is not None and (ce_res["admitted"] or 0) >= len(projected_cases) + 6,
            "model_sha256": ce_res["model_sha256"],
            "duration_ms": ce_res["duration_ms"],
            "output": ce_res["output"],
            "stdout": ce_res["stdout"],
            "stderr": ce_res["stderr"],
        },
        "missing_receipt_rejected": missing_receipt_rejected,
        "receipt_tamper": {
            "valid_receipt_accepted": valid_receipt_check["can_claim_checked"],
            "missing_receipt_can_claim_checked": missing_receipt_check["can_claim_checked"],
            "missing_receipt_reason": missing_receipt_check["reason"],
            "corrupted_receipt_can_claim_checked": corrupted_receipt_check["can_claim_checked"],
            "corrupted_receipt_reason": corrupted_receipt_check["reason"],
            "antt_core_missing_cache_exit_code": core_missing_res["exit_code"],
            "antt_core_missing_cache_refused": core_missing_refused,
            "antt_core_corrupted_oantt_exit_code": core_corrupt_res["exit_code"],
            "antt_core_corrupted_oantt_refused": core_corrupt_refused,
        },
        "evidence": {
            "declared": {
                "inventory_id": cases_payload.get("inventory_id"),
                "schema_sha256": cue_report["schema_sha256"],
                "input_sha256": cue_report["input_sha256"],
                "cue_valid": cue_valid,
                "case_count": len(declared_cases),
                "case_ids": [str(c["id"]) for c in declared_cases],
                "claim": claim,
            },
            "observed": {
                "symantics_bin": str(symantics_bin),
                "workspace": str(workspace_path),
                "case_count": len(projected_cases),
                "snapshots": observed_snapshots,
                "bidirectional_reconciliation_ok": reconciliation["bidirectional_ok"],
                "observations": projected_cases,
            },
            "checked_under_assumptions": {
                "status": "checked" if (antt_checked and replay_passed) else "not_checked",
                "scope_kind": claim.get("scope_kind", "finite_reviewed_scope"),
                "statement": claim.get("statement", ""),
                "theorem": THEOREM_NAME,
                "holes": antt_res["holes"],
                "axioms": core_parsed["axioms"] if core_parsed["axioms"] is not None else [],
                "native_extensions": core_parsed["native_extensions"],
                "replay_passed": replay_passed,
                "items_checked": core_parsed["items_checked"],
                "model_sha256": antt_res["model_sha256"],
                "oantt_sha256": oantt_sha256,
                "receipt_sha256": valid_receipt["receipt_sha256"],
                "checker_build": {
                    "antt": antt_version,
                    "antt_core": str(antt_core_bin),
                    "cue": cue_version,
                },
                "assumptions": assumptions,
            },
            "rejected": {
                "owner_collapsed_counterexample": {
                    "target_case": target_ce_case,
                    "rejected": counterexample_rejected,
                    "exit_code": ce_res["exit_code"],
                    "is_parse_error": ce_is_parse_error,
                    "is_tool_error": ce_is_tool_error,
                    "summary": ce_res["output"].splitlines()[0] if ce_res["output"] else "",
                },
                "tampered_or_missing_receipts": {
                    "missing_receipt_rejected": not missing_receipt_check["can_claim_checked"],
                    "corrupted_receipt_rejected": not corrupted_receipt_check["can_claim_checked"],
                    "antt_core_missing_refused": core_missing_refused,
                    "antt_core_corrupted_refused": core_corrupt_refused,
                },
            },
            "stale": {
                "count": 0,
                "items": [],
                "bound_snapshots": observed_snapshots,
                "bound_inventory_sha256": cue_report["input_sha256"],
                "policy": "Any change to workspace snapshots, inventory SHA-256, model SHA-256, or .oantt digest invalidates checked status as stale.",
            },
            "unavailable": {
                "count": 1 + len(observed_gaps),
                "items": [
                    {
                        "kind": "scope_boundary",
                        "reason": "Unbounded verification over all possible PHP/Symfony programs is outside this finite reviewed model.",
                    },
                    *[
                        {
                            "kind": "observed_analysis_gap",
                            "case_id": item["case_id"],
                            "role": item["role"],
                            "gap": item["gap"],
                        }
                        for item in observed_gaps
                    ],
                ],
                "missing_tools": [],
            },
        },
    }

    encoded = json.dumps(report, indent=2) + "\n"
    if args.out:
        out_path = Path(args.out)
        out_path.parent.mkdir(parents=True, exist_ok=True)
        out_path.write_text(encoded, encoding="utf-8")

    sys.stdout.write(encoded)
    return 0 if overall_ok else 1


if __name__ == "__main__":
    raise SystemExit(main())
