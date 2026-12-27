"""Unmodified Serena MCP host exposing thin Symantics CLI tools alongside native tools."""

from __future__ import annotations

import os

# Import Symantics tools first so their package is registered in Serena's
# tool_packages before ToolRegistry or SerenaMCPFactory initializes.
from symantics_serena.tools import (
    SymanticsDiscoverTool,
    SymanticsResolveTool,
    ensure_symantics_tools_registered,
)
from serena.mcp import SerenaMCPFactory

__all__ = ["SymanticsDiscoverTool", "SymanticsResolveTool", "main"]


def main() -> int:
    ensure_symantics_tools_registered()
    project = os.environ.get("SYMANTICS_SERENA_PROJECT") or None
    factory = SerenaMCPFactory(transport="stdio", project=project)
    mcp = factory.create_mcp_server(host="127.0.0.1", port=0, enable_web_dashboard=False)
    mcp.run(transport="stdio")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
