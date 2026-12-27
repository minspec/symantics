#!/usr/bin/env node

import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { chromium } from 'playwright-core';

function parseArgs(argv) {
  const args = {
    baseUrl: null,
    queries: ['lorem', 'l', 'lo'],
    artifactDir: null,
  };

  for (const raw of argv) {
    if (raw.startsWith('--base-url=')) {
      args.baseUrl = raw.slice('--base-url='.length).replace(/\/+$/, '');
    } else if (raw.startsWith('--queries=')) {
      args.queries = JSON.parse(raw.slice('--queries='.length));
    } else if (raw.startsWith('--artifact-dir=')) {
      args.artifactDir = raw.slice('--artifact-dir='.length);
    }
  }

  if (!args.baseUrl) {
    throw new Error('Missing required --base-url=<url> argument');
  }
  if (!Array.isArray(args.queries) || args.queries.length === 0) {
    throw new Error('--queries must be a non-empty JSON array of strings');
  }

  return args;
}

function detectChromiumExecutable() {
  const envPath = process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH;
  if (envPath && fs.existsSync(envPath)) {
    return envPath;
  }

  for (const sysCandidate of ['/usr/bin/chromium', '/usr/bin/chromium-browser']) {
    if (fs.existsSync(sysCandidate)) {
      return sysCandidate;
    }
  }

  const cacheRoots = [];
  if (process.env.PLAYWRIGHT_BROWSERS_PATH && fs.existsSync(process.env.PLAYWRIGHT_BROWSERS_PATH)) {
    cacheRoots.push(process.env.PLAYWRIGHT_BROWSERS_PATH);
  }
  const homeCache = path.join(os.homedir(), '.cache', 'ms-playwright');
  if (fs.existsSync(homeCache)) {
    cacheRoots.push(homeCache);
  }

  for (const root of cacheRoots) {
    const entries = fs
      .readdirSync(root, { withFileTypes: true })
      .filter((d) => d.isDirectory() && /^chromium-\d+$/.test(d.name))
      .sort((a, b) => {
        const revA = Number.parseInt(a.name.slice('chromium-'.length), 10);
        const revB = Number.parseInt(b.name.slice('chromium-'.length), 10);
        return revB - revA;
      });

    for (const entry of entries) {
      for (const relBin of [
        path.join('chrome-linux64', 'chrome'),
        path.join('chrome-linux', 'chrome'),
        path.join('chrome-mac', 'Chromium.app', 'Contents', 'MacOS', 'Chromium'),
      ]) {
        const candidate = path.join(root, entry.name, relBin);
        if (fs.existsSync(candidate)) {
          return candidate;
        }
      }
    }
  }

  const fallback = chromium.executablePath();
  if (fallback && fs.existsSync(fallback)) {
    return fallback;
  }

  throw new Error(
    'Unable to locate a Chromium executable. Checked PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH, /usr/bin/chromium, and ~/.cache/ms-playwright/chromium-*/chrome-linux*/chrome.'
  );
}

function responseMatchesQuery(res, expectedQuery) {
  if (!res.url().includes('/_components/BlogSearch')) {
    return false;
  }

  try {
    const parsedUrl = new URL(res.url());
    const updatedParam = parsedUrl.searchParams.get('updated');
    if (updatedParam) {
      const updated = JSON.parse(updatedParam);
      if (Object.prototype.hasOwnProperty.call(updated, 'query')) {
        return updated.query === expectedQuery;
      }
    }
  } catch {
    // Fall through to POST body check.
  }

  const postData = res.request().postData();
  if (typeof postData === 'string' && postData.length > 0) {
    // FormData multipart body includes JSON payload for "data".
    const match = postData.match(/name="data"\r?\n\r?\n([\s\S]*?)\r?\n--/);
    const jsonCandidate = match ? match[1].trim() : postData.trim();
    try {
      const parsed = JSON.parse(jsonCandidate);
      if (parsed && parsed.updated && Object.prototype.hasOwnProperty.call(parsed.updated, 'query')) {
        return parsed.updated.query === expectedQuery;
      }
    } catch {
      // Fallback: check substring presence for expected query.
      return postData.includes(JSON.stringify(expectedQuery));
    }
  }

  return true;
}

async function saveFailureArtifacts(context, page, artifactDir) {
  const saved = { screenshot: null, trace: null };
  if (!artifactDir) {
    return saved;
  }
  fs.mkdirSync(artifactDir, { recursive: true });
  try {
    const screenshotPath = path.join(artifactDir, 'failure.png');
    await page.screenshot({ path: screenshotPath, fullPage: true });
    saved.screenshot = screenshotPath;
  } catch {
    // Ignore screenshot capture failure if page already closed.
  }
  try {
    const tracePath = path.join(artifactDir, 'trace.zip');
    await context.tracing.stop({ path: tracePath });
    saved.trace = tracePath;
  } catch {
    // Ignore trace capture failure.
  }
  return saved;
}

async function main() {
  const args = parseArgs(process.argv.slice(2));
  const executablePath = detectChromiumExecutable();
  const browser = await chromium.launch({
    executablePath,
    headless: true,
    args: ['--no-sandbox', '--disable-dev-shm-usage'],
  });

  const context = await browser.newContext();
  await context.tracing.start({ screenshots: true, snapshots: true });
  const page = await context.newPage();

  const consoleErrors = [];
  const pageErrors = [];
  const failedAssetRequests = [];

  page.on('console', (msg) => {
    if (msg.type() === 'error') {
      consoleErrors.push(msg.text());
    }
  });
  page.on('pageerror', (err) => {
    pageErrors.push(err instanceof Error ? `${err.name}: ${err.message}` : String(err));
  });
  page.on('response', (res) => {
    if (res.status() >= 400 && !res.url().endsWith('/favicon.ico')) {
      failedAssetRequests.push({ url: res.url(), status: res.status() });
    }
  });

  let succeeded = false;
  try {
    const searchUrl = `${args.baseUrl}/en/blog/search`;
    const navResponse = await page.goto(searchUrl, {
      waitUntil: 'networkidle',
      timeout: 30000,
    });
    if (!navResponse || navResponse.status() !== 200) {
      throw new Error(`GET ${searchUrl} returned status ${navResponse ? navResponse.status() : 'null'}`);
    }

    const docToken = crypto.randomBytes(12).toString('hex');
    await page.evaluate((token) => {
      window.__symanticsDocToken = token;
      document.documentElement.dataset.symanticsDocToken = token;
    }, docToken);

    const liveRoot = page.locator('[data-controller~="live"]').first();
    await liveRoot.waitFor({ state: 'visible', timeout: 15000 });

    // Wait deterministically for Symfony UX LiveComponent Stimulus controller hydration.
    await page.waitForFunction(
      () => {
        const el = document.querySelector('[data-controller~="live"]');
        return Boolean(el && '__component' in el && el.__component);
      },
      { timeout: 15000 }
    );

    // Prefer accessible searchbox locator and verify data-model="query" binding.
    const searchInput = page.getByRole('searchbox');
    await searchInput.waitFor({ state: 'visible', timeout: 10000 });
    const dataModel = await searchInput.getAttribute('data-model');
    if (dataModel !== 'query') {
      throw new Error(`Accessible searchbox missing data-model="query" (found: ${String(dataModel)})`);
    }

    const observations = [];

    for (const query of args.queries) {
      const consoleStart = consoleErrors.length;
      const pageErrorStart = pageErrors.length;

      const responsePromise = page.waitForResponse(
        (res) => responseMatchesQuery(res, query),
        { timeout: 20000 }
      );

      await searchInput.fill(query);
      const liveResponse = await responsePromise;
      const liveStatus = liveResponse.status();
      const liveUrl = liveResponse.url();

      // Wait for LiveComponent DOM update reflecting the exact submitted query and non-busy state.
      await page.waitForFunction(
        (expectedQuery) => {
          const el = document.querySelector('[data-controller~="live"]');
          if (!el) {
            return false;
          }
          if (el.getAttribute('aria-busy') === 'true') {
            return false;
          }
          const rawProps = el.getAttribute('data-live-props-value');
          if (!rawProps) {
            return false;
          }
          try {
            const props = JSON.parse(rawProps);
            return props.query === expectedQuery;
          } catch {
            return false;
          }
        },
        query,
        { timeout: 20000 }
      );

      const snapshot = await page.evaluate((expectedToken) => {
        const root = document.querySelector('[data-controller~="live"]');
        const rawProps = root ? root.getAttribute('data-live-props-value') : null;
        let propsQuery = null;
        if (rawProps) {
          try {
            propsQuery = JSON.parse(rawProps).query ?? null;
          } catch {
            propsQuery = null;
          }
        }

        const titles = Array.from(document.querySelectorAll('article.post h2'))
          .filter((el) => {
            const style = window.getComputedStyle(el);
            return style.display !== 'none' && style.visibility !== 'hidden';
          })
          .map((el) => (el.textContent || '').replace(/\s+/g, ' ').trim())
          .filter((t) => t.length > 0);

        const rootText = root ? (root.textContent || '').replace(/\s+/g, ' ').trim() : '';
        const noResultsMatch = rootText.match(/\b(No results found|No posts found\.?)\b/i);

        const sameDocument =
          window.__symanticsDocToken === expectedToken &&
          document.documentElement.dataset.symanticsDocToken === expectedToken;

        return {
          sameDocument,
          propsQuery,
          titles,
          rootText,
          noResultsText: noResultsMatch ? noResultsMatch[0] : null,
        };
      }, docToken);

      const stepConsoleErrors = consoleErrors.slice(consoleStart);
      const stepPageErrors = pageErrors.slice(pageErrorStart);
      const hasKnownLorem = snapshot.titles.some((t) =>
        t.toLowerCase().startsWith('lorem ipsum dolor sit amet')
      );
      const hasNoResultsState = snapshot.titles.length === 0 && snapshot.noResultsText !== null;

      observations.push({
        query,
        live_request_status: liveStatus,
        live_request_url: liveUrl,
        live_props_query: snapshot.propsQuery,
        same_document: snapshot.sameDocument,
        titles: snapshot.titles,
        has_known_lorem_post: hasKnownLorem,
        has_no_results_state: hasNoResultsState,
        no_results_text: snapshot.noResultsText,
        console_errors: stepConsoleErrors,
        page_errors: stepPageErrors,
      });
    }

    if (consoleErrors.length > 0 || pageErrors.length > 0 || failedAssetRequests.length > 0) {
      const saved = await saveFailureArtifacts(context, page, args.artifactDir);
      process.stdout.write(
        `${JSON.stringify({
          ok: false,
          error: 'Unexpected browser console, page, or network errors observed.',
          base_url: args.baseUrl,
          chromium_executable: executablePath,
          console_errors: consoleErrors,
          page_errors: pageErrors,
          failed_requests: failedAssetRequests,
          observations,
          artifacts: saved,
        })}\n`
      );
      process.exitCode = 1;
      return;
    }

    succeeded = true;
    await context.tracing.stop();

    process.stdout.write(
      `${JSON.stringify({
        ok: true,
        base_url: args.baseUrl,
        initial_status: navResponse.status(),
        chromium_executable: executablePath,
        document_token: docToken,
        console_errors: consoleErrors,
        page_errors: pageErrors,
        failed_requests: failedAssetRequests,
        observations,
      })}\n`
    );
  } catch (err) {
    const saved = await saveFailureArtifacts(context, page, args.artifactDir);
    process.stdout.write(
      `${JSON.stringify({
        ok: false,
        error: err instanceof Error ? err.message : String(err),
        base_url: args.baseUrl,
        chromium_executable: executablePath,
        console_errors: consoleErrors,
        page_errors: pageErrors,
        failed_requests: failedAssetRequests,
        artifacts: saved,
      })}\n`
    );
    process.exitCode = 1;
  } finally {
    if (!succeeded) {
      // Trace already stopped inside error handler or saveFailureArtifacts.
    }
    await context.close().catch(() => {});
    await browser.close().catch(() => {});
  }
}

main().catch((err) => {
  process.stderr.write(`${err instanceof Error ? err.stack : String(err)}\n`);
  process.exit(1);
});
