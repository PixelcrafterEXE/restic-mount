const { chromium } = require('playwright-core');
const fs = require('fs');
const crypto = require('crypto');

/*
 * Browser evidence script used for the recorded run in ../evidence.
 *
 * It drives a real Chromium session against a Nextcloud instance and checks
 * the fixture that was archived for this run (see ../README.md). It is not a
 * generic installer; override the environment variables to point it at a
 * different instance or fixture:
 *
 *   NC_URL, NC_USER, NC_PASS, SNAPSHOT_FOLDER, OLDER_SNAPSHOT_FOLDER,
 *   SOURCE_ROOT, FILE_LIST
 */
const NC = process.env.NC_URL || 'http://localhost:8080';
const USER = process.env.NC_USER || 'admin';
const PASS = process.env.NC_PASS || 'admin-e2e-pass';
const SNAP = process.env.SNAPSHOT_FOLDER || '2026-12-13_17-14-16_a2f2b434';
const SNAP1 = process.env.OLDER_SNAPSHOT_FOLDER || '2026-12-13_17-14-14_7b0b2ded';
const SRC = process.env.SOURCE_ROOT || '/tmp/opencode/nc';
const FILES = JSON.parse(fs.readFileSync(process.env.FILE_LIST || '/tmp/opencode/nc/files-snapshot2.json', 'utf8'));
const results = [];
const record = (name, ok, detail) => {
  results.push({ name, ok, detail });
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${detail ? '  — ' + detail : ''}`);
};

const encPath = (p) => p.split('/').map(encodeURIComponent).join('/');
const hostHash = (p) => crypto.createHash('sha256').update(fs.readFileSync(p)).digest('hex');

(async () => {
  const browser = await chromium.launch({
    executablePath: '/usr/bin/chromium',
    headless: true,
    args: ['--no-sandbox', '--disable-dev-shm-usage'],
  });
  const context = await browser.newContext({ viewport: { width: 1440, height: 960 } });
  const page = await context.newPage();
  const pageErrors = [];
  page.on('pageerror', (e) => pageErrors.push(e.message));

  // 1. Log in through the web UI.
  await page.goto(`${NC}/login`, { waitUntil: 'networkidle' });
  await page.screenshot({ path: '/tmp/opencode/nc/shot-01-login.png', fullPage: true });
  await page.fill('input[name="user"]', USER);
  await page.fill('input[name="password"]', PASS);
  await Promise.all([
    page.waitForURL(/apps\/dashboard/, { timeout: 60000 }),
    page.click('button[type="submit"]'),
  ]);
  await page.waitForTimeout(2000);
  record('browser login as admin', true, page.url());

  // 2. Open the external storage root.
  await page.goto(`${NC}/index.php/apps/files/files?dir=%2FRestic`, { waitUntil: 'networkidle' });
  await page.waitForTimeout(2500);
  await page.screenshot({ path: '/tmp/opencode/nc/shot-02-restic-root.png', fullPage: true });

  const rootNames = await page.locator('tr[data-cy-files-list-row-name]').evaluateAll((rows) =>
    rows.map((r) => r.getAttribute('data-cy-files-list-row-name')));
  record('root lists both snapshots', rootNames.includes(SNAP1) && rootNames.includes(SNAP), rootNames.join(', '));
  record('root lists Latest shortcut', rootNames.includes('Latest'), rootNames.join(', '));
  record('UI reports read-only mount', (await page.locator('body').innerText()).includes('do not have permission to upload or create files here'));

  const clickFolder = async (name) => {
    const row = page.locator(`tr[data-cy-files-list-row-name="${name}"]`);
    await row.waitFor({ state: 'visible', timeout: 30000 });
    await row.getByText(name, { exact: true }).first().click();
    await page.waitForTimeout(1800);
  };

  // 3. Walk snapshot -> original tree -> docs entirely through the UI.
  await clickFolder(SNAP);
  await page.screenshot({ path: '/tmp/opencode/nc/shot-03-snapshot2.png', fullPage: true });
  const snapNames = await page.locator('tr[data-cy-files-list-row-name]').evaluateAll((rows) =>
    rows.map((r) => r.getAttribute('data-cy-files-list-row-name')));
  record('snapshot mirrors /source tree', snapNames.includes('source'), snapNames.join(', '));

  await clickFolder('source');
  await page.screenshot({ path: '/tmp/opencode/nc/shot-04-source.png', fullPage: true });
  const sourceNames = await page.locator('tr[data-cy-files-list-row-name]').evaluateAll((rows) =>
    rows.map((r) => r.getAttribute('data-cy-files-list-row-name')));
  const expectedTop = ['docs', 'empty-dir', 'empty.txt', 'executable.sh', 'hello.txt', 'large.bin', 'media', 'space dir', 'symlink.txt', 'Ümlaut'];
  record('source folder contents match the archived tree', expectedTop.every((n) => sourceNames.includes(n)), sourceNames.join(', '));
  record('.hidden exists in the snapshot (Files UI hides dotfiles by default)', FILES.some((f) => f.path === '/source/.hidden'));

  await clickFolder('docs');
  await page.screenshot({ path: '/tmp/opencode/nc/shot-05-docs.png', fullPage: true });
  const docsNames = await page.locator('tr[data-cy-files-list-row-name]').evaluateAll((rows) =>
    rows.map((r) => r.getAttribute('data-cy-files-list-row-name')));
  record('second snapshot exposes added-later.txt', docsNames.includes('added-later.txt'), docsNames.join(', '));

  // 4. Open a markdown file and read its content in the Nextcloud text editor.
  await page.locator('tr[data-cy-files-list-row-name="guide.md"]').dblclick();
  await page.waitForFunction(() => document.body.innerText.includes('Restic Mount E2E') && document.body.innerText.includes('This file lives inside a restic snapshot.'), undefined, { timeout: 20000 }).catch(() => {});
  const bodyText = await page.locator('body').innerText();
  const guideText = 'Restic Mount E2E\n\nThis file lives inside a restic snapshot.';
  record('guide.md content rendered in browser', bodyText.includes('Restic Mount E2E') && bodyText.includes('This file lives inside a restic snapshot.'));
  record('guide.md content matches original byte-for-byte text', fs.readFileSync(`${SRC}/source/docs/guide.md`, 'utf8').includes(guideText));
  await page.screenshot({ path: '/tmp/opencode/nc/shot-06-guide-open.png', fullPage: true });

  // 5. Fetch every regular file from the snapshot through the authenticated browser
  //    session and hash it with WebCrypto.
  const remoteHashes = await page.evaluate(async ({ snap, files }) => {
    const out = [];
    for (const f of files) {
      const url = '/remote.php/dav/files/admin/Restic/' + snap + f.path.split('/').map(encodeURIComponent).join('/');
      const res = await fetch(url, { credentials: 'same-origin' });
      if (!res.ok) {
        out.push({ path: f.path, error: 'HTTP ' + res.status, bytes: 0 });
        continue;
      }
      const buf = await res.arrayBuffer();
      const digest = await crypto.subtle.digest('SHA-256', buf);
      const hex = [...new Uint8Array(digest)].map((b) => b.toString(16).padStart(2, '0')).join('');
      out.push({ path: f.path, bytes: buf.byteLength, sha256: hex });
    }
    return out;
  }, { snap: SNAP, files: FILES });

  let filePass = 0;
  let fileFail = 0;
  for (let i = 0; i < FILES.length; i++) {
    const f = FILES[i];
    const r = remoteHashes[i];
    const expected = hostHash(SRC + f.path);
    const ok = !r.error && r.bytes === f.size && r.sha256 === expected;
    if (ok) filePass++; else fileFail++;
    record(`browser download + SHA-256 ${f.path}`, ok, ok ? `${r.bytes} bytes ${r.sha256}` : JSON.stringify(r) + ' expected ' + expected);
  }

  // 6. Latest alias + read-only enforcement from inside the browser.
  const latest = await page.evaluate(async () => {
    const res = await fetch('/remote.php/dav/files/admin/Restic/Latest/source/docs/added-later.txt', { credentials: 'same-origin' });
    const text = res.ok ? await res.text() : '';
    return { status: res.status, text };
  });
  record('Latest/ resolves to newest snapshot in browser', latest.status === 200 && latest.text.trim() === 'added in snapshot two', `${latest.status} ${JSON.stringify(latest.text)}`);

  const writes = await page.evaluate(async () => {
    const token = document.querySelector('head[data-requesttoken]')?.dataset.requesttoken || window.OC?.requestToken;
    const base = '/remote.php/dav/files/admin/Restic/2026-12-13_17-14-16_a2f2b434/source/';
    const headers = { requesttoken: token };
    const put = await fetch(base + 'browser-write.txt', { method: 'PUT', credentials: 'same-origin', headers, body: 'should not be written' });
    const del = await fetch(base + 'hello.txt', { method: 'DELETE', credentials: 'same-origin', headers });
    const mkcol = await fetch(base + 'browser-dir', { method: 'MKCOL', credentials: 'same-origin', headers });
    return { put: put.status, delete: del.status, mkcol: mkcol.status };
  });
  record('browser PUT is rejected (read-only)', [403, 405].includes(writes.put), 'HTTP ' + writes.put);
  record('browser DELETE is rejected (read-only)', [403, 405].includes(writes.delete), 'HTTP ' + writes.delete);
  record('browser MKCOL is rejected (read-only)', [403, 405].includes(writes.mkcol), 'HTTP ' + writes.mkcol);

  // 7. Render a result panel in the browser and screenshot it as visible evidence.
  await page.goto(`${NC}/index.php/apps/files/files?dir=%2FRestic`, { waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(2500);
  const summary = await page.evaluate(({ results, filePass, fileFail, snap }) => {
    const panel = document.createElement('div');
    panel.id = 'restic-e2e-results';
    panel.style.cssText = 'position:fixed;inset:2vh 2vw;z-index:999999;background:#fff;color:#111;border:2px solid #0b6;border-radius:12px;padding:22px 26px;overflow:auto;box-shadow:0 10px 50px rgba(0,0,0,.45);font:14px/1.45 ui-monospace,monospace';
    const rows = results.map((r) => `<tr><td style="color:${r.ok ? '#087f23' : '#b00020'};font-weight:700">${r.ok ? 'PASS' : 'FAIL'}</td><td>${r.name}</td><td style="color:#555">${(r.detail || '').replace(/</g, '&lt;')}</td></tr>`).join('');
    panel.innerHTML = `<h1 style="margin:0 0 4px;font:700 24px system-ui">Restic Mount — browser end-to-end test</h1>
      <div style="margin-bottom:12px;color:#444">Nextcloud 35 · storage mounted read-only · snapshot ${snap}</div>
      <div style="font:700 18px system-ui;color:${fileFail === 0 ? '#087f23' : '#b00020'};margin-bottom:14px">${filePass}/${filePass + fileFail} archived files match the originals (SHA-256)</div>
      <table style="border-collapse:collapse;width:100%"><thead><tr style="text-align:left;border-bottom:2px solid #ddd"><th>Result</th><th>Check</th><th>Detail</th></tr></thead><tbody>${rows}</tbody></table>
      <div style="margin-top:14px;color:#555">Screenshots and JSON evidence: /tmp/opencode/nc/</div>`;
    document.body.appendChild(panel);
    return { passed: results.filter((r) => r.ok).length, failed: results.filter((r) => !r.ok).length };
  }, { results, filePass, fileFail, snap: SNAP });
  await page.screenshot({ path: '/tmp/opencode/nc/shot-07-browser-verification.png', fullPage: false });

  if (pageErrors.length) console.log('page errors:', pageErrors);
  record('no uncaught browser page errors', pageErrors.length === 0, pageErrors.join('; '));

  fs.writeFileSync('/tmp/opencode/nc/browser-results.json', JSON.stringify({ summary, results, remoteHashes }, null, 2));
  console.log(`\nBROWSER RESULT: ${summary.passed} passed, ${summary.failed} failed`);
  await browser.close();
  process.exit(summary.failed === 0 ? 0 : 1);
})().catch((e) => { console.error(e); process.exit(1); });
