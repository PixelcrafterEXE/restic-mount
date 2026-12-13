const { chromium } = require('playwright-core');
const fs = require('fs');
const crypto = require('crypto');

/*
 * Fixture-specific browser test for the per-user Files context menu.
 * See ../README.md for the fixture and environment variables.
 */
const NC = process.env.NC_URL || 'http://localhost:8080';
const USER = process.env.NC_USER || 'demo';
const PASS = process.env.NC_PASS || 'demo-e2e-pass';
const RESTIC_PASSWORD = process.env.RESTIC_PASSWORD || 'restic-e2e-password-42';
const REPO_PATH = process.env.REPO_PATH || '/Backups/restic-repo';
const MOUNT = process.env.MOUNT_PATH || `${REPO_PATH} (restic)`;
const SNAPSHOT = process.env.SNAPSHOT_FOLDER || '2026-12-13_17-14-16_a2f2b434';
const SOURCE_ROOT = process.env.SOURCE_ROOT || '/tmp/opencode/nc';
const OUT = process.env.EVIDENCE_DIR || '/tmp/opencode/nc';
const repoName = REPO_PATH.split('/').filter(Boolean).pop();
const mountName = MOUNT.split('/').filter(Boolean).pop();
const parent = REPO_PATH.slice(0, -repoName.length - 1) || '/';

fs.mkdirSync(OUT, { recursive: true });
const results = [];
const record = (name, ok, detail = '') => {
  results.push({ name, ok, detail });
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${detail ? '  — ' + detail : ''}`);
};

(async () => {
  const browser = await chromium.launch({
    executablePath: process.env.CHROMIUM_PATH || '/usr/bin/chromium',
    headless: process.env.HEADED !== '1',
    args: ['--no-sandbox', '--disable-dev-shm-usage'],
  });
  const context = await browser.newContext({ viewport: { width: 1440, height: 960 }, acceptDownloads: true });
  const page = await context.newPage();
  const pageErrors = [];
  page.on('pageerror', (error) => pageErrors.push(error.message));

  await page.goto(`${NC}/login`, { waitUntil: 'networkidle' });
  await page.fill('input[name="user"]', USER);
  await page.fill('input[name="password"]', PASS);
  await Promise.all([page.waitForURL(/apps\/dashboard/, { timeout: 60000 }), page.click('button[type="submit"]')]);
  record(`logged in as non-admin user ${USER}`, page.url().includes('/apps/dashboard'));

  await page.goto(`${NC}/apps/files/?dir=${encodeURIComponent(parent)}`, { waitUntil: 'networkidle' });
  await page.waitForTimeout(4000);
  const rows = await page.locator('tr[data-cy-files-list-row-name]').evaluateAll((elements) => elements.map((element) => element.getAttribute('data-cy-files-list-row-name')));
  record('repository and plain folder are visible', rows.includes(repoName) && rows.includes('Plain folder'), rows.join(', '));

  const registration = await page.evaluate(() => ({
    property: window._nc_files_scope?.v4_0?.davProperties?.includes('nc:restic-repository'),
    action: window._nc_files_scope?.v4_0?.fileActions?.has('restic-mount-repository'),
  }));
  record('DAV property and Files action are registered', registration.property && registration.action, JSON.stringify(registration));

  const openActions = async (name) => {
    const row = page.locator(`tr[data-cy-files-list-row-name="${name}"]`);
    await row.locator('button[aria-label="Actions"]').click();
    await page.waitForTimeout(500);
  };
  const mountMenuItem = () => page.locator('button[role="menuitem"]:visible').filter({ hasText: 'Mount restic repository' });

  await openActions('Plain folder');
  record('ordinary folder does not offer Mount', await mountMenuItem().count() === 0);
  await page.keyboard.press('Escape');
  await page.locator('[role="menu"]').waitFor({ state: 'hidden', timeout: 5000 }).catch(() => {});
  await page.waitForTimeout(700);

  await openActions(repoName);
  record('detected repository offers Mount', await mountMenuItem().count() === 1);
  await page.screenshot({ path: `${OUT}/context-01-menu.png` });
  await mountMenuItem().click();
  const dialog = page.locator('dialog.restic-mount-dialog');
  await dialog.waitFor({ state: 'visible', timeout: 10000 });
  record('mount dialog opens', await dialog.isVisible());
  const mountPoint = await dialog.locator('#restic-mount-point').inputValue();
  record('mount point is next to the repository', mountPoint === MOUNT, mountPoint);
  await dialog.locator('#restic-mount-password').fill(RESTIC_PASSWORD);
  await page.screenshot({ path: `${OUT}/context-02-dialog.png` });

  const responsePromise = page.waitForResponse((response) => response.url().includes('/apps/restic_mount/mount'), { timeout: 30000 });
  await dialog.locator('button[type="submit"]').click();
  const response = await responsePromise;
  const responseBody = await response.text();
  record('personal mount API succeeds', response.status() === 200, `HTTP ${response.status()} ${responseBody}`);
  if (response.status() !== 200) throw new Error(responseBody);

  await page.waitForTimeout(5000);
  const mountedRow = page.locator(`tr[data-cy-files-list-row-name="${mountName}"]`);
  await mountedRow.waitFor({ state: 'visible', timeout: 30000 });
  record('read-only mount appears next to repository', await mountedRow.isVisible());
  await page.screenshot({ path: `${OUT}/context-03-mounted.png` });

  await mountedRow.locator('.files-list__row-name-link').click();
  await page.waitForTimeout(3500);
  const snapshotRows = await page.locator('tr[data-cy-files-list-row-name]').evaluateAll((elements) => elements.map((element) => element.getAttribute('data-cy-files-list-row-name')));
  record('mounted repository lists snapshots and Latest', snapshotRows.includes(SNAPSHOT) && snapshotRows.includes('Latest'), snapshotRows.join(', '));
  await page.screenshot({ path: `${OUT}/context-04-snapshots.png` });

  const davPath = (path) => `/remote.php/dav/files/${USER}` + path.split('/').map(encodeURIComponent).join('/');
  const downloaded = await page.evaluate(async ({ helloUrl, largeUrl }) => {
    const hash = async (url) => {
      const response = await fetch(url, { credentials: 'same-origin' });
      const buffer = await response.arrayBuffer();
      const digest = await crypto.subtle.digest('SHA-256', buffer);
      return {
        status: response.status,
        bytes: buffer.byteLength,
        sha256: [...new Uint8Array(digest)].map((byte) => byte.toString(16).padStart(2, '0')).join(''),
      };
    };
    return { hello: await hash(helloUrl), large: await hash(largeUrl) };
  }, {
    helloUrl: davPath(`${MOUNT}/${SNAPSHOT}/source/hello.txt`),
    largeUrl: davPath(`${MOUNT}/${SNAPSHOT}/source/large.bin`),
  });
  const expectedHello = crypto.createHash('sha256').update(fs.readFileSync(`${SOURCE_ROOT}/source/hello.txt`)).digest('hex');
  const expectedLarge = crypto.createHash('sha256').update(fs.readFileSync(`${SOURCE_ROOT}/source/large.bin`)).digest('hex');
  record('hello.txt matches the archived original', downloaded.hello.status === 200 && downloaded.hello.sha256 === expectedHello, JSON.stringify(downloaded.hello));
  record('2 MiB large.bin matches the archived original', downloaded.large.status === 200 && downloaded.large.bytes === 2097152 && downloaded.large.sha256 === expectedLarge, JSON.stringify(downloaded.large));

  const writeStatus = await page.evaluate(async (url) => {
    const token = document.querySelector('head[data-requesttoken]')?.dataset.requesttoken || window.OC?.requestToken;
    const response = await fetch(url, { method: 'PUT', credentials: 'same-origin', headers: { requesttoken: token }, body: 'must not be written' });
    return response.status;
  }, davPath(`${MOUNT}/${SNAPSHOT}/source/forbidden.txt`));
  record('personal mount remains read-only', writeStatus === 403, `PUT HTTP ${writeStatus}`);
  record('no uncaught browser page errors', pageErrors.length === 0, pageErrors.join('; '));

  const passed = results.filter((result) => result.ok).length;
  const failed = results.length - passed;
  console.log(`\nCONTEXT MENU RESULT: ${passed} passed, ${failed} failed`);
  fs.writeFileSync(`${OUT}/context-results.json`, JSON.stringify({ results, downloaded, pageErrors }, null, 2));
  await browser.close();
  if (failed) process.exit(1);
})().catch((error) => {
  console.error(error);
  fs.writeFileSync(`${OUT}/context-results.json`, JSON.stringify({ results, fatal: String(error) }, null, 2));
  process.exit(1);
});
