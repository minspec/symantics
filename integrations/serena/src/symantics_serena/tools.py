"""Thin Serena MCP tool adapters delegating semantic queries to the host Symantics CLI."""

from __future__ import annotations

import json
import os
import shutil
import subprocess
from typing import Any

import serena.tools.tools_base as _serena_tools_base
from serena.tools.tools_base import (
    RegisteredTool,
    Tool,
    ToolMarkerDoesNotRequireActiveProject,
    ToolRegistry,
)

# Register this package before ToolRegistry initializes so unmodified Serena
# natively discovers and activates Symantics tools alongside its built-in tools.
if "symantics_serena" not in _serena_tools_base.tool_packages:
    _serena_tools_base.tool_packages.append("symantics_serena")


def _error_json(code: str, message: str) -> str:
    return json.dumps(
        {
            "version": 1,
            "ok": False,
            "error": {
                "code": code,
                "message": message,
            },
        },
        separators=(",", ":"),
    )


def _resolve_binary(
    project_root: str,
    allow_project_execution: bool,
    use_project_binary: bool,
) -> tuple[str | None, str | None]:
    """Resolves the Symantics CLI executable without ever running untrusted project code."""
    if use_project_binary:
        if not allow_project_execution:
            return None, _error_json(
                "trust_refused",
                "Refusing to launch project-local symantics binary because allow_project_execution is false.",
            )
        candidate = os.path.join(project_root, "vendor", "bin", "symantics")
        if not os.path.isfile(candidate):
            return None, _error_json(
                "tool_failure",
                f"Project-local symantics binary not found: {candidate}",
            )
        return candidate, None

    host_bin = (
        os.environ.get("SYMANTICS_HOST_BINARY")
        or os.environ.get("SYMANTICS_BIN")
        or ""
    ).strip()
    if not host_bin or not os.path.isfile(host_bin):
        return None, _error_json(
            "tool_failure",
            "Host Symantics analyzer binary (SYMANTICS_HOST_BINARY) is not configured or missing.",
        )

    return host_bin, None


def _parse_buffers_json(buffers_json: str) -> tuple[dict[str, str] | None, str | None]:
    raw = (buffers_json or "").strip()
    if raw == "" or raw == "{}":
        return {}, None
    try:
        decoded = json.loads(raw)
    except json.JSONDecodeError as exc:
        return None, _error_json("invalid_request", f"Invalid buffers_json: {exc}")
    if not isinstance(decoded, dict):
        return None, _error_json("invalid_request", "buffers_json must decode to a JSON object.")
    buffers: dict[str, str] = {}
    for key, val in decoded.items():
        if not isinstance(key, str) or not isinstance(val, str):
            return None, _error_json(
                "invalid_request",
                "buffers_json must map string file paths to string file contents.",
            )
        buffers[key] = val
    return buffers, None


def _invoke_symantics_cli(
    binary_path: str,
    operation: str,
    project_root: str,
    payload: dict[str, Any],
) -> str:
    php_bin = os.environ.get("PHP_BINARY") or shutil.which("php") or "php"
    cmd = [
        php_bin,
        binary_path,
        operation,
        f"--project-root={project_root}",
        "--format=json",
        "--stdin-json",
    ]
    # Run from the host binary directory rather than the target project directory
    # to preserve host isolation and avoid implicit workspace coupling.
    cwd = os.path.dirname(os.path.abspath(binary_path))
    stdin_text = json.dumps(payload, separators=(",", ":"))

    try:
        proc = subprocess.run(
            cmd,
            input=stdin_text,
            capture_output=True,
            text=True,
            cwd=cwd,
            timeout=60,
            check=False,
        )
    except subprocess.TimeoutExpired:
        return _error_json("tool_failure", f"Host symantics {operation} timed out.")
    except OSError as exc:
        return _error_json("tool_failure", f"Failed executing host symantics binary: {exc}")

    stdout = (proc.stdout or "").strip()
    if stdout:
        try:
            parsed = json.loads(stdout)
            if isinstance(parsed, dict) and "version" in parsed and "ok" in parsed:
                return stdout
        except json.JSONDecodeError:
            pass

    stderr = (proc.stderr or "").strip()
    detail = stderr or stdout or f"exit code {proc.returncode}"
    return _error_json(
        "tool_failure",
        f"Host symantics {operation} returned invalid response (exit {proc.returncode}): {detail}",
    )


class SymanticsDiscoverTool(Tool, ToolMarkerDoesNotRequireActiveProject):
    """Discover Symantics semantic domains, carriers, provider availability, and snapshot digest."""

    def apply(
        self,
        project_root: str = "",
        buffers_json: str = "{}",
        allow_project_execution: bool = False,
    ) -> str:
        """Discover Symantics domains, carriers, provider availability, and snapshot digest for a workspace.

        :param project_root: Absolute path to the target workspace root directory.
        :param buffers_json: Optional JSON object mapping workspace-relative file paths to unsaved buffer contents.
        :param allow_project_execution: Explicit authorization flag for project code execution (defaults to False).
        :return: Versioned Symantics JSON discover or error envelope.
        """
        root = (project_root or "").strip()
        if not root:
            active_project = self.agent.get_active_project()
            if active_project is not None:
                root = active_project.project_root
        if not root:
            return _error_json("invalid_request", "symantics_discover requires a non-empty project_root.")

        binary, err = _resolve_binary(
            project_root=root,
            allow_project_execution=bool(allow_project_execution),
            use_project_binary=False,
        )
        if err is not None or binary is None:
            return err or _error_json("tool_failure", "Unable to resolve Symantics host binary.")

        buffers, buf_err = _parse_buffers_json(buffers_json)
        if buf_err is not None or buffers is None:
            return buf_err or _error_json("invalid_request", "Invalid buffers_json.")

        payload: dict[str, Any] = {}
        if buffers:
            payload["buffers"] = buffers

        return _invoke_symantics_cli(binary, "discover", root, payload)


class SymanticsResolveTool(Tool, ToolMarkerDoesNotRequireActiveProject):
    """Resolve a Symantics semantic key or source site in a workspace snapshot."""

    def apply(
        self,
        project_root: str = "",
        expected_snapshot: str = "",
        domain: str = "",
        value: str = "",
        file: str = "",
        line: int = 0,
        byte: int = -1,
        buffers_json: str = "{}",
        allow_project_execution: bool = False,
        use_project_binary: bool = False,
    ) -> str:
        """Resolve a Symantics semantic key or source site in a workspace snapshot.

        :param project_root: Absolute path to the target workspace root directory.
        :param expected_snapshot: Optional 64-character SHA-256 snapshot digest to enforce freshness.
        :param domain: Semantic domain name for key-based resolution.
        :param value: Semantic key value for key-based resolution.
        :param file: Workspace-relative file path for site-based resolution.
        :param line: 1-based line number for site-based resolution.
        :param byte: Optional 0-based raw byte offset for site-based resolution (-1 if unused).
        :param buffers_json: Optional JSON object mapping workspace-relative file paths to unsaved buffer contents.
        :param allow_project_execution: Explicit authorization flag for executing project-local binaries.
        :param use_project_binary: Whether the caller requested launching the workspace's local binary.
        :return: Versioned Symantics JSON resolve or error envelope.
        """
        # Enforce trust refusal BEFORE inspecting or touching the workspace.
        if bool(use_project_binary) and not bool(allow_project_execution):
            return _error_json(
                "trust_refused",
                "Refusing to launch project-local symantics binary because allow_project_execution is false.",
            )

        root = (project_root or "").strip()
        if not root:
            active_project = self.agent.get_active_project()
            if active_project is not None:
                root = active_project.project_root
        if not root:
            return _error_json("invalid_request", "symantics_resolve requires a non-empty project_root.")

        binary, err = _resolve_binary(
            project_root=root,
            allow_project_execution=bool(allow_project_execution),
            use_project_binary=bool(use_project_binary),
        )
        if err is not None or binary is None:
            return err or _error_json("tool_failure", "Unable to resolve Symantics host binary.")

        buffers, buf_err = _parse_buffers_json(buffers_json)
        if buf_err is not None or buffers is None:
            return buf_err or _error_json("invalid_request", "Invalid buffers_json.")

        payload: dict[str, Any] = {}
        if expected_snapshot:
            payload["expected_snapshot"] = expected_snapshot
        if buffers:
            payload["buffers"] = buffers

        has_key = bool(domain) or bool(value)
        has_site = bool(file) or int(line) > 0 or int(byte) >= 0

        if has_key and has_site:
            return _error_json(
                "invalid_request",
                "Specify either (domain, value) or (file, line[, byte]), not both.",
            )

        if has_key:
            payload["key"] = {"domain": domain, "value": value}
        elif has_site:
            site: dict[str, Any] = {"file": file, "line": int(line)}
            if int(byte) >= 0:
                site["byte"] = int(byte)
            payload["site"] = site
        else:
            return _error_json(
                "invalid_request",
                "symantics_resolve requires either (domain, value) or (file, line).",
            )

        return _invoke_symantics_cli(binary, "resolve", root, payload)


def ensure_symantics_tools_registered() -> None:
    """Guarantees Symantics tools are present in Serena's singleton ToolRegistry."""
    if "symantics_serena" not in _serena_tools_base.tool_packages:
        _serena_tools_base.tool_packages.append("symantics_serena")

    registry = ToolRegistry()
    for tool_cls in (SymanticsDiscoverTool, SymanticsResolveTool):
        name = tool_cls.get_name_from_cls()
        if name not in registry._tool_dict:
            registry._tool_dict[name] = RegisteredTool(
                tool_class=tool_cls,
                is_optional=False,
                tool_name=name,
                is_beta=False,
            )
