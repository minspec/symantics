# Symantics

Static semantic indexing, resolution, and cross-language flow explanation for PHP and Symfony applications.

Symantics derives semantic definitions and references from package-authored PHP attributes (`#[Defines]` and `#[References]`), Symfony routing definitions and calls, optional Twig templates, and XLIFF translation catalogues—without booting or autoloading untrusted application code. It exposes identical deterministic answers over a standalone CLI, a stdio Language Server (LSP), optional agent adapters (Serena MCP and Symfony AI Mate), and an explicitly opt-in Symfony runtime observer.

## Packages

Symantics ships three independent Composer packages in one repository. Each package owns its source, declared dependencies, tests, and fixtures, and passes its own test suite when copied out of the repository in isolation.

| Package | Path | Role | Runtime Dependencies |
|---|---|---|---|
| `minspec/symantics-attributes` | `packages/attributes` | `#[Defines]` and `#[References]` constructor-parameter markers for vocabulary authors | `php >=8.4` only |
| `minspec/symantics-analysis` | `packages/analysis` | Static extractors, pure-domain `Resolver`, standalone CLI (`vendor/bin/symantics`), and stdio LSP (`vendor/bin/symantics lsp`) | `php >=8.4`, `minspec/symantics-attributes`, `nikic/php-parser`, `symfony/config`, `symfony/console`, `symfony/yaml` (`twig/twig` optional via `suggest`) |
| `minspec/symantics-bundle` | `packages/bundle` | `MinspecSymanticsBundle` DI wiring and explicit `--trust-runtime` observation (`bin/console symantics:observe`) | `php >=8.4`, `minspec/symantics-analysis`, `symfony/config`, `symfony/dependency-injection`, `symfony/http-kernel`, `symfony/routing` |

Optional client integrations and verification harnesses live outside the three core packages:

- `integrations/serena` — thin MCP adapter exposing Symantics tools inside an unmodified Serena session.
- `integrations/mate` — `minspec/symantics-mate-extension` for isolated Symfony AI Mate clients.
- `research/retrieval` — blinded four-arm SQLite FTS5/vector/hybrid/graph retrieval benchmark (`SYM-15`).
- `research/proof` — CUE inventory validation and AnTT bounded uniqueness model with `antt-core` replay (`SYM-16`).

## Consumer Installation Lifecycle

Vocabulary authors and applications keep production installs minimal by separating runtime markers from dev/test analysis tools:

```bash
# Runtime dependency when your code declares #[Defines] or #[References] attributes:
composer require minspec/symantics-attributes

# Development/test analyzer and Symfony bundle:
composer require --dev minspec/symantics-bundle
```

- **Development and test (`dev`/`test`)**: Symfony Flex registers `MinspecSymanticsBundle` only in `dev` and `test` environments. `vendor/bin/symantics` works statically even when `twig/twig` is absent (reporting `twig.unavailable` explicitly rather than crashing).
- **Production (`composer install --no-dev`)**: Only `minspec/symantics-attributes` remains installed. Application code can instantiate and reflect `#[Defines]` and `#[References]` with zero analyzer or bundle packages present.
- **Clean removal (`composer remove --dev minspec/symantics-bundle`)**: Removes the dev/test bundle registration and binaries cleanly without breaking the application or leaving stale configuration.

## Quick Verification Commands

The same CLI (`tools/symantics-ci.py`) drives local runs and GitHub Actions:

```bash
# 1. Install acceptance harness dependencies once (PHP >=8.4, Composer 2, Python 3)
composer --working-dir=tests install --no-interaction

# 2. List all 18 Gherkin stories and 25 scenario/driver execution pairs
python3 tools/symantics-ci.py list-stories

# 3. Run fast architecture, attribution, package isolation, lowest-dep, and extraction checks
python3 tools/symantics-ci.py check-architecture
python3 tools/symantics-ci.py test-packages
python3 tools/symantics-ci.py test-packages --prefer-lowest
python3 tools/symantics-ci.py rehearse-extraction

# 4. Single-command examples (grammar edit + stale snapshot, and Symfony Demo anchor break)
python3 tools/symantics-ci.py run-scenario --scenario SYM-07 --driver cli
python3 tools/symantics-ci.py run-scenario --scenario SYM-12 --driver mail

# 5. Controlled fault calibration and historical RED -> GREEN ledger replay
python3 tools/symantics-ci.py calibrate-faults --out /tmp/symantics-fault-report.json
python3 tools/symantics-ci.py replay-red-green --scenarios SYM-03::cli SYM-06::runtime SYM-15::search
```

## Documentation

- [Architecture & Package Boundaries](docs/architecture.md) — package dependency graph, pure-domain resolver extraction rehearsal, semantic state model, and cross-language extraction design.
- [Developer & Verification Guide](docs/developer-guide.md) — clean-checkout setup, unified CLI commands, Debian Trixie CI containers, fault calibration, historical replay, and independent evidence reconciliation.
- [Versioned JSON Contracts](docs/contracts/v1/) — JSON schemas and examples for `discover`, `resolve`, `explain`, `observe`, and error envelopes.
