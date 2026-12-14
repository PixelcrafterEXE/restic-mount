# End-to-end tests

Five complementary end-to-end checks live here:

| Test | Scope | Entry point |
| --- | --- | --- |
| WebDAV harness | Disposable Docker Nextcloud, two restic snapshots, snapshot listing, `Latest`, symlink handling, read-only enforcement | `./run.sh` |
| Recorded WebDAV script | Full file-by-file SHA-256 comparison against the archived fixture | `./verify-webdav.sh` |
| Browser evidence | Real Chromium session, UI navigation, text preview, in-browser SHA-256 of every archived file | `browser/e2e.js` |
| Per-user context menu | Non-admin UI flow: repository-only Mount action, password dialog, sibling personal mount, content hashes and read-only enforcement | `browser/context-mount.js` |
| Writable workspace | Permission denial, admin group grant, writable dialog, snapshot restore, WebDAV writes and immutable snapshots | `browser/writable-mount.js` |

The recorded results are in [`evidence/`](evidence) and [`screenshots/`](screenshots). `run.sh` is the
generic harness; `verify-webdav.sh` and `browser/e2e.js` are the fixture-specific scripts used for the
recorded run and expect the paths described below.

## Disposable WebDAV harness

```bash
tests/e2e/run.sh
```

Requirements: Docker, `restic` 0.16+, `curl`, `python3`.

The script creates a temporary repository with two snapshots, starts `nextcloud:35-apache` on
port 18089, enables `files_external` and `restic_mount`, creates a personal external mount, scans it and
then verifies:

* two snapshot folders plus `Latest` appear in the root,
* a file from the first snapshot downloads with the expected bytes,
* `Latest` resolves to the second snapshot,
* `PUT`, `MKCOL` and `DELETE` return `403`,
* a symlink is exposed as a zero-byte file.

Set `E2E_KEEP=1` to keep the container and work directory for debugging.

## Recorded WebDAV script

`./verify-webdav.sh` is the fixture-specific script that produced
[`evidence/webdav-verification.log`](evidence/webdav-verification.log). It walks the known fixture
paths, downloads every regular file, compares SHA-256 with the originals, checks snapshot isolation,
the `Latest` alias, symlink handling and read-only enforcement over WebDAV. It writes downloads and
PROPFIND XML to `/tmp/opencode/nc/verify`.

## Browser evidence run

The recorded run used Nextcloud 35.0.4.3 (`nextcloud:35-apache`), restic 0.20.0 and Chromium
with `playwright-core`. The archived fixture was:

```
/tmp/opencode/nc/source
├── .hidden
├── empty.txt
├── executable.sh
├── hello.txt
├── large.bin                     (2 MiB random data)
├── symlink.txt -> hello.txt
├── docs/
│   ├── guide.md
│   ├── added-later.txt           (only in the newer snapshot)
│   └── deep/nested.json
├── media/picture.png
├── space dir/space file.txt
└── Ümlaut/grüße.txt
```

Reproduce the browser checks against a running instance that has this fixture mounted:

```bash
cd tests/e2e/browser
npm install
NC_URL=http://localhost:8080 \
NC_USER=admin \
NC_PASS=admin-e2e-pass \
SNAPSHOT_FOLDER=2026-12-13_17-14-16_a2f2b434 \
OLDER_SNAPSHOT_FOLDER=2026-12-13_17-14-14_7b0b2ded \
SOURCE_ROOT=/tmp/opencode/nc \
FILE_LIST=../evidence/files-snapshot2.json \
node e2e.js
```

The script logs in through the web form, opens **Files → Restic**, walks into the snapshot,
`source` and `docs` folders by clicking, opens `guide.md` in the Nextcloud text viewer, then uses
the authenticated browser session to download every regular file in the snapshot and compute its
SHA-256 with WebCrypto. Finally it attempts `PUT`, `DELETE` and `MKCOL` with the page's CSRF token
and expects `403`.

`FILE_LIST` must be a JSON array of `{ "path": "/source/..." }` entries created from
`restic ls --json <snapshot>`. `evidence/files-snapshot2.json` is the list used for the recorded run.

## Per-user context-menu evidence run

The context-menu run uses the non-admin user `demo`. That user's Files tree contains
`/Backups/restic-repo` (the fixture repository), `/Backups/Plain folder` and `notes.txt`.
The test confirms that the Mount action is absent on the ordinary folder and present on the
repository, then creates `/Backups/restic-repo (restic)` as a personal external storage.

```bash
cd tests/e2e/browser
npm install
NC_URL=http://localhost:8080 \
NC_USER=demo \
NC_PASS=demo-e2e-pass \
RESTIC_PASSWORD=restic-e2e-password-42 \
SOURCE_ROOT=/tmp/opencode/nc \
node context-mount.js
```

Environment overrides: `REPO_PATH`, `MOUNT_PATH`, `SNAPSHOT_FOLDER`, `EVIDENCE_DIR`,
`CHROMIUM_PATH` and `HEADED=1`. The script writes screenshots and `context-results.json` to
`EVIDENCE_DIR` (default `/tmp/opencode/nc`). Remove an existing personal mount before rerunning.

## Writable workspace and expiry evidence

`browser/writable-mount.js` uses a second fixture at `/Backups/writable-repo`. It first verifies
that the demo user gets HTTP 403 and no writable checkbox, then grants the `restic-writers` group
through **Administration settings → Restic Mount**, creates the writable mount and checks restore,
`PUT`, `MKCOL`, nested `PUT`, `DELETE` and snapshot write rejection.

The automatic-unmount check set the mount's last-used value into the past, configured a one-minute
timeout and executed `OCA\ResticMount\BackgroundJob\ExpireMounts`. It verified that the personal
mount and its appdata workspace were removed while global mounts were untouched. See
[`evidence/auto-unmount.log`](evidence/auto-unmount.log).

## Recorded results

* Fresh disposable harness: **passed** — [`evidence/disposable-harness.log`](evidence/disposable-harness.log).
* Unit metadata checks: **30 passed** (`php tests/unit/run.php`).
* WebDAV checks: **18 passed, 0 failed** — [`evidence/webdav-verification.log`](evidence/webdav-verification.log).
* Browser checks: **25 passed, 0 failed** — [`evidence/browser-e2e.log`](evidence/browser-e2e.log),
  machine-readable details in [`evidence/browser-results.json`](evidence/browser-results.json).
* Non-admin context-menu checks: **14 passed, 0 failed** —
  [`evidence/context-menu-browser.log`](evidence/context-menu-browser.log), machine-readable details
  in [`evidence/context-menu-results.json`](evidence/context-menu-results.json).
* Writable permission and workspace checks: **15 passed, 0 failed** —
  [`evidence/writable-mount-browser.log`](evidence/writable-mount-browser.log).
* Automatic inactivity expiry: **passed** — [`evidence/auto-unmount.log`](evidence/auto-unmount.log).
* All 11 regular files in the newer snapshot matched the archived originals byte for byte,
  including the 2 MiB binary, the PNG, the filename with spaces and the umlaut path.

Restic snapshot metadata captured during the run: [`evidence/snapshots.json`](evidence/snapshots.json).

Screenshots:

1. [Login](screenshots/01-login.png)
2. [Mount root with snapshots and Latest](screenshots/02-restic-root.png)
3. [Inside a snapshot](screenshots/03-snapshot.png)
4. [Archived source tree](screenshots/04-source-tree.png)
5. [docs folder, including added-later.txt](screenshots/05-docs.png)
6. [guide.md opened in the Nextcloud viewer](screenshots/06-guide-open.png)
7. [Result panel with all checks](screenshots/07-browser-verification.png)
8. [Repository context menu](screenshots/10-context-menu.png)
9. [Mount dialog](screenshots/11-mount-dialog.png)
10. [Sibling personal mount](screenshots/12-sibling-mount.png)
11. [Personal snapshots](screenshots/13-personal-snapshots.png)
12. [Admin cleanup and permission settings](screenshots/14-admin-settings.png)
13. [Writable mount dialog](screenshots/15-writable-dialog.png)
14. [Writable restored workspace](screenshots/16-writable-workspace.png)

## Notes

* Nextcloud's Files UI hides dotfiles by default. `.hidden` is still present in the snapshot and is
  covered by the browser download/SHA-256 check.
* The browser write checks send the page's `requesttoken` header; without it Nextcloud's WebDAV
  endpoint rejects the request with `401` (CSRF check) before the read-only storage is consulted.
* The browser script is tailored to the fixture above. `run.sh` is the generic, self-contained
  WebDAV harness.
