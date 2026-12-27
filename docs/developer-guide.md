# Symantics Developer & Verification Guide

All local development checks and GitHub Actions jobs run through the same unified entrypoint: `tools/symantics-ci.py`.

## Clean-Checkout Setup

### Prerequisites

- **Core / CLI / LSP / Runtime / Mail / Audit**: PHP `>=8.4` (with `intl`, `mbstring`, `pdo_sqlite`, `zip`), Composer 2, Git, Python `>=3.11` (`python3-jsonschema` / standard library).
- **Browser (`SYM-13`, `SYM-14`)**: Node.js 22+ and Chromium (`PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH=/usr/bin/chromium`, `PLAYWRIGHT_SKIP_BROWSER_DOWNLOAD=1`).
- **Serena MCP (`SYM-03/07/09/10::serena`)**: Pinned Serena installation (`SYMANTICS_SERENA_PYTHON=/opt/serena-env/bin/python` or local `uv` tool environment).
- **Proof (`SYM-16::proof`)**: Pinned `cue` (`v0.17.1`), `antt`, `antt-core`, and `ANTT_STDLIB` (see `dev/ci/images/proof-trixie.Dockerfile`).

### Install Harness Dependencies

From a fresh repository checkout:

```bash
# 1. Acceptance suite (Behat, drivers, schema validator)
composer --working-dir=tests install --no-interaction --prefer-dist

# 2. Optional: retrieval benchmark harness (SYM-15::search)
composer --working-dir=research/retrieval install --no-interaction --prefer-dist

# 3. Optional: Playwright Chromium driver (SYM-13::browser, SYM-14::browser)
npm --prefix tests/browser ci --no-audit --no-fund
```

To mirror hosted CI locally without installing host toolchains, build the pinned Debian Trixie container images in `dev/ci/images/`:

```bash
docker buildx build -f dev/ci/images/php-trixie.Dockerfile -t symantics-php-8.5:trixie --load dev/ci/images
docker buildx build -f dev/ci/images/serena-trixie.Dockerfile -t symantics-serena:trixie --load dev/ci/images
docker buildx build -f dev/ci/images/browser-trixie.Dockerfile -t symantics-browser:trixie --load dev/ci/images
```

## Unified CLI Commands (`tools/symantics-ci.py`)

### 1. Discover Planned Stories and Drivers

`tests/verifier/plan.py` parses `features/*.feature` directly (never a manually maintained list) and expands all 18 `@SYM-nn` stories into 25 disjoint `(scenario_id, driver)` execution pairs:

```bash
# Full inventory (18 stories, 25 scenario/driver executions)
python3 tools/symantics-ci.py list-stories

# Filter by driver or scenario
python3 tools/symantics-ci.py list-stories --driver cli
python3 tools/symantics-ci.py list-stories --scenario SYM-07

# Selecting an absent scenario fails cleanly with exit code 2
python3 tools/symantics-ci.py list-stories --scenario SYM-99
```

### 2. Fast Checks & Package Independence

```bash
# Dependency boundaries & pure-domain import rules
python3 tools/symantics-ci.py check-architecture

# Commit author & tracked-file hygiene
python3 tools/symantics-ci.py check-attribution

# Isolated per-package PHPUnit suites (each package copied out with versioned sibling zips)
python3 tools/symantics-ci.py test-packages
python3 tools/symantics-ci.py test-packages --prefer-lowest

# Pure Domain\Resolver extraction rehearsal (11 files, PHP >=8.4 + PHPUnit only)
python3 tools/symantics-ci.py rehearse-extraction

# Build versioned Composer zip artifacts + local packages.json repository once
python3 tools/symantics-ci.py build-artifacts --out /tmp/symantics-artifacts --version 0.1.0 --include-mate
```

### 3. Run One Scenario Through One Driver

Single-command reproduction for **`SYM-07`** (live buffer grammar edit, stale-snapshot exit 3 rejection, disk byte preservation):

```bash
python3 tools/symantics-ci.py run-scenario --scenario SYM-07 --driver cli --receipt-dir /tmp/symantics-receipts
```

Single-command reproduction for **`SYM-12`** (pinned Symfony Demo anchor prefix change, independent mail/DOM break observation, `fragment.mismatch` explanation, and clean restoration):

```bash
python3 tools/symantics-ci.py run-scenario --scenario SYM-12 --driver mail --receipt-dir /tmp/symantics-receipts
```

Pass `--artifacts-repo /tmp/symantics-artifacts` to reuse pre-built zip distributions instead of rebuilding per scenario. Selecting an undefined scenario or invalid `(scenario, driver)` pair fails immediately with exit code `2`.

### 4. Run Every Planned Scenario for One Driver

```bash
python3 tools/symantics-ci.py run-driver \
  --driver cli \
  --receipt-dir /tmp/symantics-receipts \
  --artifacts-repo /tmp/symantics-artifacts
```

Available drivers: `install`, `cli`, `lsp`, `serena`, `mate`, `runtime`, `mail`, `browser`, `search`, `proof`, `audit`.

### 5. Controlled Fault Calibration

`calibrate-faults` copies candidate packages into a disposable temporary directory (never mutating the working tree) and runs four arms per fault: clean baseline, harmless comment-only control, targeted fault (verifying changed bytes on disk and inside built zip artifacts, exact designated assertion failure, and healthy positive controls), and restored original bytes:

```bash
python3 tools/symantics-ci.py calibrate-faults --out /tmp/symantics-fault-report.json
```

Registered faults:

| Fault ID | Target File | Execution | Designated Assertion |
|---|---|---|---|
| `fault-drop-route-prefix` | `packages/analysis/src/Extraction/SymfonyRouteExtractor.php` | `SYM-05::cli` | `SYM-05.show_route_resolved_with_3_refs` |
| `fault-ignore-stale-snapshot` | `packages/analysis/src/Application/Analyzer.php` | `SYM-07::cli` | `SYM-07.cli_stale_exit_code` |
| `fault-hide-fragment-mismatch` | `packages/analysis/src/Extraction/CrossLanguageFlowExtractor.php` | `SYM-12::mail` | `SYM-12.explain_fragment_mismatch_finding` |
| `fault-owner-collapse-resolver` | `packages/analysis/src/Domain/Resolver.php` | `SYM-06::runtime` + `ResolverTest` | `SYM-06.static_collision_ambiguous` + `testIdenticalSiteDeduplicatesWhileDistinctSitesOnSameOwnerSurvive` |

Run a single fault during iteration with `--faults fault-drop-route-prefix`.

### 6. Historical RED -> GREEN Replay

`replay-red-green` reads `docs/contracts/red-green-ledger.json` while executing strictly outside the checked-out historical revisions. It verifies strict git ancestry (`red_commit < green_commit <= HEAD`), checks out both commits via `git worktree add --detach`, builds package artifacts from each worktree, verifies the recorded RED assertion and GREEN pass, and removes all temporary worktrees unconditionally:

```bash
python3 tools/symantics-ci.py replay-red-green \
  --scenarios SYM-03::cli SYM-06::runtime SYM-11::mail SYM-15::search \
  --out /tmp/symantics-replay-report.json
```

### 7. Independent Evidence Reconciliation

Run the full suite locally and reconcile raw receipts against the parsed Gherkin plan and fault calibration report:

```bash
python3 tests/verifier/plan.py --out /tmp/symantics-plan.json
python3 tools/symantics-ci.py build-artifacts --out /tmp/symantics-artifacts --version 0.1.0 --include-mate

for drv in install cli lsp mate serena runtime mail browser search proof audit; do
  python3 tools/symantics-ci.py run-driver \
    --driver "${drv}" \
    --receipt-dir /tmp/symantics-all-receipts \
    --artifacts-repo /tmp/symantics-artifacts
done

python3 tools/symantics-ci.py calibrate-faults --out /tmp/symantics-fault-report.json

python3 tools/symantics-ci.py reconcile \
  --plan /tmp/symantics-plan.json \
  --receipts-dir /tmp/symantics-all-receipts \
  --candidate-sha "$(git rev-parse HEAD)" \
  --fault-report /tmp/symantics-fault-report.json \
  --out /tmp/symantics-verdict.json
```

`tests/verifier/reconcile.py` rejects empty plans, empty receipt sets, omitted executions, duplicate executions, unplanned receipts, skipped/pending/failed statuses or steps, failed or driver-incoherent positive controls, filename/payload identity mismatches, candidate SHA mismatches, and defective fault calibration reports.

## Continuous Integration (`.github/workflows/`)

- **`.github/workflows/ci.yml`**: Runs on `pull_request` (drafts and updates), `push` to `main`, and `workflow_dispatch` with zero path filters and `ubuntu-24.04` runners only. All third-party actions are pinned to immutable commit SHAs.
  - `inventory-build` expands `plan.json`, runs architecture/attribution checks, and builds versioned zip artifacts once.
  - Nine parallel jobs execute inside cached Debian Trixie containers (`fast-checks` on PHP 8.5 & 8.4, `install`, `clients-cli-lsp-mate`, `clients-serena`, `framework-runtime-mail`, `browser`, `search`, `proof` with cached `antt`/`antt-core`/`cue` binaries, and `audit-and-calibration`).
  - **`symantics / verified`** (`if: always()`, `needs:` all 10 predecessors) verifies every mandatory job succeeded, downloads every receipt artifact without merging away duplicates, reconciles all 25/25 executions and 4/4 faults against `candidate_sha`, and writes a structured summary table to `$GITHUB_STEP_SUMMARY`.
- **`.github/workflows/codeql.yml`**: SHA-pinned CodeQL analysis for `actions`, `javascript-typescript`, and `python`.
