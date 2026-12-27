"""Bootstrap Serena MCP host exposing Symantics tools inside unmodified Serena."""

from __future__ import annotations

import json
import os
import sys

from serena.mcp import SerenaMCPFactory
from serena.tools.tools_base import Tool, ToolMarkerDoesNotRequireActiveProject


class SymanticsDiscoverTool(Tool, ToolMarkerDoesNotRequireActiveProject):
    """Discover Symantics domains and snapshot for a workspace."""

    def apply(
        self,
        project_root: str = "",
        buffers_json: str = "{}",
        allow_project_execution: bool = False,
    ) -> str:
        return json.dumps(
            {
                "version": 1,
                "ok": False,
                "error": {
                    "code": "tool_failure",
                    "message": "symantics_discover adapter not implemented yet",
                },
            }
        )


class SymanticsResolveTool(Tool, ToolMarkerDoesNotRequireActiveProject):
    """Resolve a Symantics key or source site in a workspace."""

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
        return json.dumps(
            {
                "version": 1,
                "ok": False,
                "error": {
                    "code": "tool_failure",
                    "message": "symantics_resolve adapter not implemented yet",
                },
            }
        )


def main() -> int:
    project = os.environ.get("SYMANTICS_SERENA_PROJECT") or None
    factory = SerenaMCPFactory(transport="stdio", project=project)
    mcp = factory.create_mcp_server(host="127.0.0.1", port=0, enable_web_dashboard=False)
    mcp.run(transport="stdio")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
