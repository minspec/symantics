# Symantics Architecture

## Package Boundaries

Symantics is organized as three independent Composer packages inside a single repository. Every package declares its own runtime dependencies (`require`), test dependencies (`require-dev`), autoloading, fixtures, and `composer test` command. No package test may depend on a root autoloader, sibling test helpers, or parent-directory fixtures.

```
minspec/symantics-attributes  (PHP >=8.4 only)
            ^
            | require
minspec/symantics-analysis    (php-parser, symfony/config|console|yaml; twig/twig suggested only)
            ^
            | require (public API only)
minspec/symantics-bundle      (symfony/config|dependency-injection|http-kernel|routing)
```

Architectural boundaries are enforced automatically by `tools/check-architecture.php` (`python3 tools/symantics-ci.py check-architecture`):

1. **`packages/attributes` (`minspec/symantics-attributes`)**
   - Exports `Minspec\Symantics\Attribute\Defines` and `Minspec\Symantics\Attribute\References`.
   - Zero runtime dependencies outside PHP `>=8.4`. Safe to require in production (`composer install --no-dev`) so packages can mark constructor parameters without pulling in static analysis or framework tooling.
2. **`packages/analysis` (`minspec/symantics-analysis`)**
   - Static workspace snapshotting (`Snapshot\`), AST/template/catalogue extraction (`Extraction\`), pure-domain resolution (`Domain\`), application orchestration (`Application\Analyzer`), standalone CLI (`Cli\`, `bin/symantics`), and stdio LSP (`Lsp\`).
   - Never requires `twig/twig`, `minspec/symantics-bundle`, or `symfony/framework-bundle` at runtime. When `twig/twig` is absent, PHP and YAML analysis succeeds cleanly and Twig extraction reports explicit `twig.unavailable` status.
3. **`packages/bundle` (`minspec/symantics-bundle`)**
   - `MinspecSymanticsBundle`, DI contributor registry (`SymanticsContributorInterface`, `SymanticsContributorPass`), trusted runtime observer (`Runtime\RuntimeObserver`, `Command\ObserveCommand`), and redirect obligation comparison (`Runtime\RedirectComparison`).
   - Consumes `minspec/symantics-analysis` exclusively through its public API and registers in `dev` and `test` environments only.

## Extraction Readiness & Resolver Rehearsal

Inside `packages/analysis`, facts and meaning are strictly separated:

- **Extractors** (`src/Extraction/`) parse PHP ASTs, routing configs, Twig templates, and XLIFF catalogues into immutable `Fact`, `Gap`, and `Site` records.
- **Pure Domain Resolver** (`src/Domain/`) computes deterministic `LookupResult` outcomes from `SnapshotFacts` and a `SemanticKey`. `src/Domain/` contains **zero imports** of `PhpParser\`, `Symfony\`, `Twig\`, `Extraction\`, `Cli\`, `Lsp\`, `Config\`, `Snapshot\`, `Application\`, or `MinspecSymanticsBundle\`.
- **Transports** (`src/Cli/`, `src/Lsp/`, `integrations/serena`, `integrations/mate`) translate protocol requests into `Analyzer` calls and render the identical versioned v1 payloads.

### Resolver Extraction Rehearsal

`python3 tools/symantics-ci.py rehearse-extraction` copies only the pure domain capability and its focused test into a fresh disposable directory with no access to the rest of the repository and executes PHPUnit:

- **Moved files (11)**:
  - `src/Domain/Fact.php`
  - `src/Domain/FactRole.php`
  - `src/Domain/Gap.php`
  - `src/Domain/LookupResult.php`
  - `src/Domain/LookupState.php`
  - `src/Domain/Resolver.php`
  - `src/Domain/Scope.php`
  - `src/Domain/SemanticKey.php`
  - `src/Domain/Site.php`
  - `src/Domain/SnapshotFacts.php`
  - `tests/Domain/ResolverTest.php`
- **Remaining runtime dependencies**: `php >=8.4` only.
- **Remaining dev dependencies**: `phpunit/phpunit ^13.5` only.
- **Excluded dependencies**: `nikic/php-parser`, `symfony/*`, `twig/twig`, `minspec/symantics-attributes`, `minspec/symantics-bundle`.
- **Replay command**:
  ```bash
  python3 tools/symantics-ci.py rehearse-extraction
  ```

## Semantic Resolution Model

Every lookup evaluates a `(domain, value)` `SemanticKey` within a content-addressed `SnapshotFacts` scope (`application`, `environment`, `view`) and produces one of four states:

| State | Condition | Guarantee |
|---|---|---|
| `resolved` | Zero definition gaps and exactly 1 distinct declaration `Site` | Unique target identity; reference gaps remain visible in `gaps.references` without demoting definition uniqueness |
| `ambiguous` | Zero definition gaps and 2+ distinct declaration `Site` records | All conflicting sites survive intact (including multiple declarations on the same owner or method) |
| `missing` | Zero definition gaps and 0 declaration `Site` records | Absence is asserted only on a complete scan; observed references are preserved |
| `unknown` | One or more definition gaps (`source.missing`, `domain.unavailable`, `route.name_unknown`, etc.) | Incomplete scans never claim absence or unique resolution; already-observed candidates are still returned |

Deduplication operates on full `Site` identity (`owner`, `file`, `rule`, `line`, `bytes`, `ordinal`), never collapsing distinct declarations by class or method owner.

## Trust Boundary, Freshness, and Workspace Isolation

- **Static analysis never executes project code**: `Analyzer` reads workspace and declared vendor PHP files strictly as bytes and ASTs. Untrusted workspaces cannot execute code through Symantics; host-installed binaries (`vendor/bin/symantics` outside the target workspace) analyze untrusted roots statically while refusing project-local execution.
- **Explicit runtime trust gate**: `bin/console symantics:observe` refuses to boot or report runtime router observations unless `--trust-runtime` is explicitly supplied (exiting with code `4` and `error.code = "trust_refused"` otherwise).
- **Content-addressed freshness**: Every `discover`, `resolve`, and `explain` operation computes a SHA-256 `snapshot` digest over effective inputs (including unsaved LSP/CLI overlay buffers). Passing an obsolete `expected_snapshot` fails with exit code `3` (`error.code = "stale_snapshot"`), reporting both expected and current digests and returning no target.
- **Workspace isolation**: Snapshots and LSP document overlays are keyed per workspace root and buffer set so identical relative paths in separate workspaces never share cached answers.

## Cross-Language Flow Extraction

`CrossLanguageFlowExtractor` connects PHP ASTs, Twig templates (via Twig's lexer and `DOMDocument`), and XLIFF catalogues (`DOMDocument`/`DOMXPath`) without regex parsing or fixture-specific logic:

- **Notification & fragment flows**: Traces event dispatch -> subscriber/listener registration -> `UrlGeneratorInterface` route + `_fragment` construction -> translation call + XLIFF unit -> controller route -> Twig anchor. Static source registration edges (`provenance: "static_source"`) are kept strictly distinct from request-level runtime observations (`provenance: "runtime_observation"`). Prefix disagreements emit structured `fragment.mismatch` findings with both producer and destination sites.
- **Live Component flows**: Traces Twig `data-model` bindings -> writable `#[LiveProp]` -> component getter -> repository term-length threshold predicates (handling both Yoda and non-Yoda comparisons).

## Evidence Categories & Verification

Verification tooling preserves six distinct evidence categories rather than collapsing everything into a single pass/fail flag:

- `declared` — obligations extracted from Gherkin specifications, schemas, or attributes.
- `observed` — raw outputs from live CLI, LSP, Serena MCP, Mate, HTTP, mail, or Playwright Chromium runs.
- `checked_under_assumptions` — finite-scope formal checks (CUE inventory validation + AnTT proof checking + `antt-core` slow-kernel replay) with explicit scope and toolchain provenance.
- `rejected` — negative controls, invalid counterexamples, stale snapshots, and bad-evidence audit mutations.
- `stale` — observations whose snapshot digest no longer matches current workspace bytes or buffers.
- `unavailable` — optional providers or inputs absent from the environment (e.g., `twig.unavailable`).

Versioned JSON schemas and examples for public envelopes live under [`docs/contracts/v1/`](contracts/v1/).
