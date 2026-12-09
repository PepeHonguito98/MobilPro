---
name: entorno-herramientas-claude
description: "Claude Code tooling installed 2026-12-06 for MobilPro (RTK, Context Mode, Caveman manual, Graphify, Serena, skills); where things live and the limits chosen"
metadata:
  node_type: memory
  type: project
  originSessionId: f4252be5-fc34-404c-8c89-5eff6823dc16
  modified: 2026-12-06T23:22:25.168Z
---

Tooling set up 2026-12-06, with config backups in `C:/Users/Usuario/Desktop/MobilPro-respaldos/claude-config-20261206/`.

- **RTK 1.3.0** (winget). Global Bash hook `rtk hook claude`, plus `~/.claude/RTK.md` and `~/.claude/CLAUDE.md`. Telemetry is off ("never asked"). It does not cover PowerShell, Read or Grep. `rtk bypass <cmd>` gets raw output.
- **Context Mode 2.2.7**: plugin plus an MCP server, data kept in `~/.context-mode`. It knows about RTK, so they don't conflict.
- **Caveman 5.1.0**: plugin only, starts inactive (`defaultMode: manual` in `%APPDATA%/caveman/config.json`).
  - No CLI, telemetry, proxy, Auto or account.
  - It brings generic skills (migration, safe-refactor, surgical-patch, …) that can fire on their own.
- **Graphify 0.9.127** (uv, Python 3.13). Code-only offline graph in `graphify-out/`.
  - Rebuild with `GRAPHIFY_BACKEND=none graphify update .`.
  - `graphify-out/` and `.serena/` are listed in `.git/info/exclude`.
- **Serena 2.1.0** (uv). Local MCP for MobilPro only (PHP via Intelephense, TS), REPL interface (`s.lsp.*`). The dashboard does not open on launch.
- **Skills** in `~/.claude/skills`: frontend-design, anti-ui-slop (no paid UIZZE MCP), agent-browser (CLI 0.45.0 + Chrome for Testing 158), find-skill (copy adapted to `python`), pricing-strategy (from phuryn/pm-skills).
- Graphify misses PHP static calls; Serena finds them (e.g. `PagosOrden::registrar` from `RegistroOrden.php:130`).

**Why:** the user asked for local, reversible tools that never send private code outside, with Caveman limited and one pricing skill only.

**How to apply:**
- Graphify for an overview, Serena for exact references and edits.
- Agent Browser only with test data and no commercial form submits.
- Never install skills found by find-skill without the user's confirmation.
- To open MobilPro without writing to the DB: `SESSION_DRIVER=array CACHE_STORE=array`.
