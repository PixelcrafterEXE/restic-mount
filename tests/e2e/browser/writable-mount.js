const { chromium } = require('playwright-core');
const fs = require('fs');
const crypto = require('crypto');

const NC = 'http://localhost:8080';
const REPO = '/Backups/writable-repo';
const MOUNT = '/Backups/writable-repo (restic)';
const SNAP = '2026-12-13_17-14-16_a2f2b434';
const results = [];
const record = (name, ok, detail = '') => {
  results.push({ name, ok, detail });
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${detail ? '  — ' + detail : ''}`);
};

async function login(browser, user, password) {
  const context = await browser.newContext({ viewport: { width: 1440, height: 960 } });
  const page = await context.newPage();
  await page.goto(`${NC}/login`, { waitUntil: 'networkidle' });
  await page.fill('input[name="user"]', user);
  await page.fill('input[name="password"]', password);
  await Promise.all([page.waitForURL(/apps\/dashboard/, { timeout: 60000 }), page.click('button[type="submit"]')]);
  return { context, page };
}

(async () => {
  const browser = await chromium.launch({ executablePath: '/usr/bin/chromium', headless: true, args: ['--no-sandbox', '--disable-dev-shm-usage'] });

  // Before the admin grants the group, the server and UI must deny writability.
  {
    const { context, page } = await login(browser, 'demo', 'demo-e2e-pass');
    await page.goto(`${NC}/apps/files/?dir=/Backups`, { waitUntil: 'networkidle' });
    await page.waitForTimeout(3500);
    const status = await page.evaluate(async ({ path }) => {
      const token = document.querySelector('head[data-requesttoken]')?.dataset.requesttoken || window.OC?.requestToken;
      const response = await fetch('/apps/restic_mount/mount', {
        method: 'POST', credentials: 'same-origin',
        headers: { requesttoken: token, 'Content-Type': 'application/json' },
        body: JSON.stringify({ path, password: 'restic-e2e-password-42', writable: true }),
      });
      return response.status;
    }, { path: REPO });
    record('writable mount is forbidden before permission is granted', status === 403, `HTTP ${status}`);

    const row = page.locator('tr[data-cy-files-list-row-name="writable-repo"]');
    await row.locator('button[aria-label="Actions"]').click();
    await page.locator('button[role="menuitem"]:visible').filter({ hasText: 'Mount restic repository' }).click();
    await page.locator('dialog.restic-mount-dialog').waitFor({ state: 'visible' });
    record('writable checkbox is hidden without permission', await page.locator('#restic-mount-writable').count() === 0);
    await page.locator('[data-action="cancel"]').click();
    await context.close();
  }

  // Grant the permission through the real admin settings page.
  {
    const { context, page } = await login(browser, 'admin', 'admin-e2e-pass');
    await page.goto(`${NC}/settings/admin/restic_mount`, { waitUntil: 'networkidle' });
    await page.waitForTimeout(2500);
    const body = await page.locator('body').innerText();
    record('admin settings page loads', body.includes('Automatic unmounting') && body.includes('Writable workspace permission'));
    await page.locator('#restic-auto-unmount').fill('0');
    await page.locator('#restic-writable-groups').selectOption(['restic-writers']);
    await page.screenshot({ path: '/tmp/opencode/nc/admin-settings.png', fullPage: true });
    await Promise.all([
      page.waitForURL(/settings\/admin\/restic_mount/, { timeout: 30000 }),
      page.locator('button[type="submit"]').click(),
    ]);
    await page.waitForTimeout(1500);
    record('admin settings save successfully', (await page.locator('body').innerText()).includes('Restic Mount settings saved.'));
    await context.close();
  }

  // Mount again as the non-admin user, now with the group permission.
  {
    const { context, page } = await login(browser, 'demo', 'demo-e2e-pass');
    await page.goto(`${NC}/apps/files/?dir=/Backups`, { waitUntil: 'networkidle' });
    await page.waitForTimeout(3500);
    const row = page.locator('tr[data-cy-files-list-row-name="writable-repo"]');
    await row.locator('button[aria-label="Actions"]').click();
    await page.locator('button[role="menuitem"]:visible').filter({ hasText: 'Mount restic repository' }).click();
    const dialog = page.locator('dialog.restic-mount-dialog');
    await dialog.waitFor({ state: 'visible' });
    const writable = dialog.locator('#restic-mount-writable');
    record('writable checkbox is visible after permission is granted', await writable.count() === 1);
    await writable.check();
    await dialog.locator('#restic-mount-password').fill('restic-e2e-password-42');
    await page.screenshot({ path: '/tmp/opencode/nc/writable-dialog.png' });
    const responsePromise = page.waitForResponse((response) => response.url().includes('/apps/restic_mount/mount'), { timeout: 30000 });
    await dialog.locator('button[type="submit"]').click();
    const response = await responsePromise;
    const responseBody = await response.text();
    record('writable personal mount is created', response.status() === 200 && JSON.parse(responseBody).writable === true, `HTTP ${response.status()} ${responseBody}`);
    if (response.status() !== 200) throw new Error(responseBody);
    await page.waitForTimeout(5000);

    const mountRow = page.locator('tr[data-cy-files-list-row-name="writable-repo (restic)"]');
    await mountRow.locator('.files-list__row-name-link').click();
    await page.waitForTimeout(3500);
    const rootRows = await page.locator('tr[data-cy-files-list-row-name]').evaluateAll((rows) => rows.map((row) => row.getAttribute('data-cy-files-list-row-name')));
    record('mount root contains Writable and archived snapshots', rootRows.includes('Writable') && rootRows.includes(SNAP), rootRows.join(', '));
    await page.locator('tr[data-cy-files-list-row-name="Writable"] .files-list__row-name-link').click();
    await page.waitForTimeout(5000);
    const workspaceRows = await page.locator('tr[data-cy-files-list-row-name]').evaluateAll((rows) => rows.map((row) => row.getAttribute('data-cy-files-list-row-name')));
    record('Writable restores the newest snapshot tree', workspaceRows.includes('source'), workspaceRows.join(', '));
    await page.screenshot({ path: '/tmp/opencode/nc/writable-workspace.png' });

    const dav = (path) => '/remote.php/dav/files/demo' + path.split('/').map(encodeURIComponent).join('/');
    const webdav = await page.evaluate(async ({ helloUrl, newFileUrl, dirUrl, nestedUrl, forbiddenUrl }) => {
      const token = document.querySelector('head[data-requesttoken]')?.dataset.requesttoken || window.OC?.requestToken;
      const headers = { requesttoken: token };
      const hello = await fetch(helloUrl, { credentials: 'same-origin' });
      const helloBuffer = await hello.arrayBuffer();
      const digest = await crypto.subtle.digest('SHA-256', helloBuffer);
      const put = await fetch(newFileUrl, { method: 'PUT', credentials: 'same-origin', headers, body: 'writable workspace test\n' });
      const readBack = await fetch(newFileUrl, { credentials: 'same-origin' });
      const readBackText = await readBack.text();
      const mkcol = await fetch(dirUrl, { method: 'MKCOL', credentials: 'same-origin', headers });
      const nested = await fetch(nestedUrl, { method: 'PUT', credentials: 'same-origin', headers, body: 'nested\n' });
      const del = await fetch(newFileUrl, { method: 'DELETE', credentials: 'same-origin', headers });
      const forbidden = await fetch(forbiddenUrl, { method: 'PUT', credentials: 'same-origin', headers, body: 'no\n' });
      return {
        helloStatus: hello.status,
        helloSha256: [...new Uint8Array(digest)].map((byte) => byte.toString(16).padStart(2, '0')).join(''),
        put: put.status,
        readBack: { status: readBack.status, text: readBackText },
        mkcol: mkcol.status,
        nested: nested.status,
        delete: del.status,
        snapshotPut: forbidden.status,
      };
    }, {
      helloUrl: dav(`${MOUNT}/Writable/source/hello.txt`),
      newFileUrl: dav(`${MOUNT}/Writable/source/new-file.txt`),
      dirUrl: dav(`${MOUNT}/Writable/source/new-dir`),
      nestedUrl: dav(`${MOUNT}/Writable/source/new-dir/note.txt`),
      forbiddenUrl: dav(`${MOUNT}/${SNAP}/source/forbidden.txt`),
    });
    const expectedHello = crypto.createHash('sha256').update(fs.readFileSync('/tmp/opencode/nc/source/hello.txt')).digest('hex');
    record('restored hello.txt matches the original', webdav.helloStatus === 200 && webdav.helloSha256 === expectedHello, JSON.stringify(webdav.helloSha256));
    record('PUT creates a workspace file', [200, 201, 204].includes(webdav.put), `HTTP ${webdav.put}`);
    record('workspace file reads back correctly', webdav.readBack.status === 200 && webdav.readBack.text === 'writable workspace test\n', JSON.stringify(webdav.readBack));
    record('MKCOL creates a workspace directory', webdav.mkcol === 201, `HTTP ${webdav.mkcol}`);
    record('nested workspace PUT succeeds', [200, 201, 204].includes(webdav.nested), `HTTP ${webdav.nested}`);
    record('workspace DELETE succeeds', webdav.delete === 204, `HTTP ${webdav.delete}`);
    record('archived snapshot remains read-only', webdav.snapshotPut === 403, `HTTP ${webdav.snapshotPut}`);

    fs.writeFileSync('/tmp/opencode/nc/writable-results.json', JSON.stringify({ results, webdav }, null, 2));
    await context.close();
  }

  await browser.close();
  const passed = results.filter((result) => result.ok).length;
  const failed = results.length - passed;
  console.log(`\nWRITABLE RESULT: ${passed} passed, ${failed} failed`);
  if (failed) process.exit(1);
})().catch((error) => {
  console.error(error);
  fs.writeFileSync('/tmp/opencode/nc/writable-results.json', JSON.stringify({ results, fatal: String(error) }, null, 2));
  process.exit(1);
});
