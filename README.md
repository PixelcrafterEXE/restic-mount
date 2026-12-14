# Restic Mount for Nextcloud

Restic Mount exposes the snapshots of one or more [restic](https://restic.net/) repositories as a **personal** external storage inside Nextcloud. Archived snapshots are read-only. Users with the optional writable-mount permission can also enable a **Writable** restored workspace.

The mount root contains one folder per snapshot. Each folder reproduces the original directory hierarchy of the backup. An optional `Latest` folder always points at the newest snapshot. Archived files can be browsed, searched, shared and downloaded through Files and WebDAV; snapshot writes are rejected. Only the optional `Writable/` restored workspace accepts changes.

```
Restic backups/
├── 2026-12-13_03-00-01_1a2b3c4d/
│   └── home/alice/...
├── 2026-12-13_03-00-02_5e6f7a8b/
│   └── home/alice/...
├── Latest -> newest snapshot
└── Writable/ -> optional restored working tree (not a snapshot)
```

## Screenshots

### Repository-only Mount action

![Mount restic repository in the Files context menu](tests/e2e/screenshots/10-context-menu.png)

### Password, mount point and optional writable workspace

![Mount dialog with writable workspace option](tests/e2e/screenshots/15-writable-dialog.png)

### Personal mount created next to the repository

![Read-only sibling mount](tests/e2e/screenshots/12-sibling-mount.png)

### Restored writable working tree

![Writable restored workspace](tests/e2e/screenshots/16-writable-workspace.png)

### Admin cleanup and permission settings

![Restic Mount admin settings](tests/e2e/screenshots/14-admin-settings.png)

## Requirements

* Nextcloud 31–35 with the `files_external` app enabled.
* PHP 8.1 or newer.
* `restic` 0.16 or newer, executable by the web server user.
* Read access for the web server user to the repository.
* A writable temporary directory for downloads. Downloads are spooled through a temporary file so that large files do not have to fit into PHP memory.
* Enough free appdata space for any writable workspace you choose to restore.

Repository commands are non-mutating:

* `restic snapshots --json`
* `restic ls --json`
* `restic dump`

It passes `--no-lock` and never runs `backup`, `forget`, `prune`, `check` or `unlock`.
When writable mode is enabled, `restic restore` is used once to materialize the newest snapshot into
the local workspace; it does not modify the repository.

## Installation

Copy or clone this directory into a Nextcloud app directory, for example:

```bash
cd /var/www/nextcloud/apps
git clone <this-repository> restic_mount
chown -R www-data:www-data restic_mount
```

The directory name must be `restic_mount`; the app id is `restic_mount`.

Then enable it:

```bash
sudo -u www-data php occ app:enable files_external
sudo -u www-data php occ app:enable restic_mount
```

Verify that the web server user can run restic and read the repository:

```bash
sudo -u www-data restic --repo /srv/backup snapshots
```

## Configuration

### Files context menu — for every user

A user can mount a restic repository directly from their own Files view; no administrator and no
global mount folder are involved.

1. Put the repository folder in Files on a storage backed by the server's local file system.
2. Open the folder's **⋯** context menu. If the folder is a restic repository, the menu contains
   **Mount restic repository**.
3. Enter the repository password. The suggested mount point is `<repository name> (restic)` in the
   same parent folder, so the read-only mount appears **next to the repository**.
4. Open the new mount to browse its snapshots and the optional `Latest` shortcut.

The mount is a **personal external storage**: it belongs to the user who created it and is not
visible to other users. The action does not create a global mount. Administration settings are
limited to inactivity cleanup and writable-workspace permission.

Detection uses the restic layout markers: a readable `config` file plus `keys/` and `data/`
directories. The config is encrypted, so detection does not need or ask for the password. A custom
WebDAV property (`nc:restic-repository`) lets the Files app show the action only on matching folders.
Ordinary folders do not get the menu entry.

The context-menu flow requires a folder backed by local storage because the restic binary must be
able to read the repository through the file system. Administrators can still configure remote
repository URLs through the generic external storage settings or the command line.

### Command line

Create a personal mount for a user:

```bash
sudo -u www-data php occ restic-mount:mount /srv/backup "Restic backups" \
  --user=alice \
  --password='repository password' \
  --cache-dir=/var/cache/restic-nc
```

Add the optional writable workspace only if the user has the permission:

```bash
sudo -u www-data php occ restic-mount:mount /srv/backup "Restic backups" \
  --user=alice \
  --password='repository password' \
  --cache-dir=/var/cache/restic-nc \
  --writable
```

Global mounts are not supported. The generic `files_external` application may expose its own
compatibility controls, but Restic Mount's CLI and UI create personal mounts only.

To scan well-known server directories for repository folders from the CLI:

```bash
sudo -u www-data php occ restic-mount:discover
sudo -u www-data php occ restic-mount:discover --output=json
```

The scanner checks `/var/backups`, `/srv/backup`, `/srv/backups`, `/backup`, `/backups`, `/mnt`,
`/media`, `/opt/backups`, `/data` and `/home` by default. Set the comma-separated `scan_paths` app
config value to change the list.

### Writable restored workspace

**Administration settings → Restic Mount → Writable workspace permission** controls which groups
may enable writable mode. Administrators are always allowed; other users must belong to one of the
selected groups. The permission is checked both by the mount API and by the CLI, not only hidden in
the web interface.

An allowed user sees **Enable a writable restored workspace** in the mount dialog. Their mount then
contains a `Writable/` folder next to the archived snapshots:

* `Writable/` is materialized from the newest snapshot on first access with `restic restore`.
* Files and folders inside it can be created, changed, renamed and deleted through Files or WebDAV.
* The working tree is stored in Nextcloud's appdata directory and is removed when its mount expires.
* **Changes are not written back to restic.** Existing snapshots remain immutable. Create a new
  backup with restic separately if you want to preserve workspace changes as a snapshot.
* Restored symlinks are exposed as zero-byte files and are never followed outside the workspace.

Restoring a large snapshot can take time and requires enough free disk space for its contents.

### Automatic unmounting

**Administration settings → Restic Mount → Automatic unmounting** removes inactive personal mounts
after a configurable number of minutes. Set it to `0` to disable cleanup (the default), `1440` for
one day or `10080` for one week. Browsing or downloading updates the last-used timestamp, which is
written at most once every five minutes. A background job checks mounts every 15 minutes and also
deletes their restored workspaces. Global mounts are never removed.

### restic executable

The restic executable is an administrator-only setting and cannot be chosen per mount, so users
cannot make the web server run arbitrary programs. It defaults to `restic` from the web server's
`PATH`; to use another location:

```bash
sudo -u www-data php occ config:app:set restic_mount restic_binary --value=/opt/restic/restic
```

### Parameters

| Parameter | Required | Description |
| --- | --- | --- |
| `repo` | yes | Any repository accepted by restic: `/srv/backup`, `sftp:host:/srv/backup`, `rest:https://host/`, `s3:...`, etc. |
| `password` | no | Repository password. Stored encrypted by Nextcloud (`files_external` encrypts the `password` option at rest). Leave empty only for repositories without a password. |
| `cache_ttl` | no | Seconds to cache snapshot metadata and directory listings in Nextcloud. Default `60`, `0` disables the metadata cache. |
| `cache_dir` | no | Writable directory for restic's own repository cache. Strongly recommended for remote repositories. When empty, restic runs with `--no-cache`. |
| `show_latest` | no | Add the virtual `Latest` folder. Default `true`. |
| `writable` | no | Add the writable restored workspace. Requires the writable-mount permission. Default `false`. |

For remote repositories, set `cache_dir` to a persistent directory owned by the web server user, for example:

```bash
sudo install -d -o www-data -g www-data -m 700 /var/cache/restic-nc
```

Restic credentials for cloud backends are read from the environment of the PHP process (`AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AZURE_ACCOUNT_NAME`, `B2_ACCOUNT_ID`, …). Configure them in the web server or PHP-FPM service, not in the app. For SFTP repositories, make sure the SSH key and `known_hosts` of the web server user are available.

## Publishing

The repository ships with two GitHub Actions workflows:

| Workflow | Trigger | Purpose |
| --- | --- | --- |
| `.github/workflows/ci.yml` | push, pull request, manual | PHP lint, unit tests and app store package build |
| `.github/workflows/appstore-build-publish.yml` | published release, manual | Builds `restic_mount.tar.gz`, attaches it to the release and — only when explicitly enabled — pushes it to apps.nextcloud.com |

Publishing to the Nextcloud app store is **disabled by default**. The `publish` job only runs when
all of the following are true:

1. the repository is public (`github.event.repository.visibility == 'public'`),
2. the repository variable `APPSTORE_PUBLISH_ENABLED` is set to `true`,
3. the secrets `APPSTORE_TOKEN` and `APP_PRIVATE_KEY` are configured,
4. the workflow runs in the `release` environment (can be used for manual approvals).

Until those conditions are met, a release only produces the tarball as a release asset and nothing
is sent to the app store. To enable publishing later:

```bash
# 1. request the code signing certificate and create the app store token
#    (see https://docs.nextcloud.com/server/latest/developer_manual/app_publishing_maintenance/)
# 2. store the secrets
gh secret set APPSTORE_TOKEN --repo <owner>/<repo>
gh secret set APP_PRIVATE_KEY --repo <owner>/<repo>
# 3. enable the publish job
gh variable set APPSTORE_PUBLISH_ENABLED --body true --repo <owner>/<repo>
# 4. tag and release
git tag v0.1.0 && git push origin v0.1.0
gh release create v0.1.0 --notes "Initial release"
```

Build the package locally with:

```bash
make appstore    # -> build/artifacts/appstore/restic_mount.tar.gz
```

## How it works

* The mount is a Nextcloud external storage backend (`OCP\Files\Storage\IStorage`) implemented by `OCA\ResticMount\Storage\ResticStorage`.
* `restic snapshots --json` supplies the snapshot folders.
* `restic ls --json <snapshot> <path>` supplies directory listings. Listings are cached per snapshot and path.
* `restic dump <snapshot> <path>` supplies file contents. The output is written to a temporary file and then returned as a normal read-only stream.
* Snapshot folders are named `<UTC timestamp>_<short snapshot id>`, for example `2026-12-13_03-00-01_1a2b3c4d`. The short id keeps snapshots with the same timestamp distinct.
* The storage reports only `READ` and `SHARE` permissions. All mutating storage methods return `false`; Nextcloud and WebDAV additionally reject `PUT`, `MKCOL`, `MOVE`, `COPY` and `DELETE` with `403 Forbidden`.
* `Latest` is resolved from the cached snapshot list. New snapshots appear after `cache_ttl` seconds (or immediately with `cache_ttl=0`).

## Performance notes

A restic repository is a content-addressed archive, not a normal filesystem. Listing a directory requires a `restic ls` call, and opening a file requires a `restic dump` call. Expect the first browse or the initial `occ files:scan` to be slower than a local filesystem, especially for remote repositories.

Recommendations:

* Set a persistent `cache_dir` so restic does not download repository indexes for every operation.
* Keep `cache_ttl` at a reasonable value (60 seconds by default).
* Add the mount only for users who need it; use the files_external "available for" user/group restrictions.
* If a snapshot is enormous, initial scanning of the whole tree can take a long time. Browsing lazily also scans directories, so the same caveat applies.

## Limitations

* **Symlinks** are exposed as zero-byte files. Nextcloud's storage API has no symlink type; presenting them as files keeps directory listings usable. Their targets are not followed.
* Restic extended attributes, ownership and mode bits are not exposed through Nextcloud; only name, type, size and modification time are mapped.
* Downloads are spooled through Nextcloud's temporary directory. Ensure enough free space there for the largest file you intend to download.
* The app does not implement restic repository management (creating repositories, backups, snapshots, pruning, restoring). Use restic itself for that.
* File names are whatever restic reports. Nextcloud may hide or reject paths that violate its filename rules.
* Archived snapshots are read-only by design. The optional `Writable/` folder is a restored working copy, not a write-back or snapshot-management feature.

## Troubleshooting

Check the Nextcloud log and run the built-in verification:

```bash
sudo -u www-data php occ files_external:verify <mount_id>
sudo -u www-data php occ files_external:list
```

Common causes:

* `permission denied` on the repository: the web server user cannot read the repository files.
* `restic command failed (exit code 12)`: wrong repository password.
* `unable to locate cache directory`: set `cache_dir` to a writable directory.
* `Could not run restic`: wrong `restic_binary` app setting or `proc_open` disabled.
* A new snapshot is missing: wait for `cache_ttl`, or set it to `0` and reload.

## Development

Lint the PHP files:

```bash
find lib tests -name '*.php' -print0 | xargs -0 -n1 php -l
```

Run the standalone metadata tests:

```bash
php tests/unit/run.php
```

Run the disposable Docker end-to-end test (requires Docker, restic, curl and python3 on the host):

```bash
tests/e2e/run.sh
```

The end-to-end test starts `nextcloud:35-apache`, creates a temporary restic repository with two snapshots, configures the external storage, and checks snapshot listing, file download, the `Latest` shortcut, symlink handling and read-only enforcement over WebDAV. Set `E2E_KEEP=1` to keep the container for debugging.

## End-to-end verification

The app was tested against a real Nextcloud installation in Docker, with a repository created by
restic 0.20.0 and browsed in a Chromium session driven by Playwright. Full details and reproduction
steps are in [`tests/e2e/README.md`](tests/e2e/README.md).

| Check | Result |
| --- | --- |
| Disposable fresh-install harness (`tests/e2e/run.sh`) | passed |
| Standalone metadata unit tests | 30 passed |
| WebDAV checks (listing, downloads, `Latest`, symlinks, read-only) | 18 passed, 0 failed |
| Browser checks (UI navigation, text preview, SHA-256, read-only) | 25 passed, 0 failed |
| Per-user repository detection + Files context-menu mount | 14 passed, 0 failed |
| Permission-gated writable workspace (admin grant, restore, PUT/MKCOL/DELETE) | 15 passed, 0 failed |
| Automatic inactivity unmount and workspace cleanup | passed |

All 11 regular files in the newer snapshot matched the archived originals byte for byte:

| File in snapshot | SHA-256 |
| --- | --- |
| `/source/.hidden` | `f63b81cdf17fec918bb17b80e4067d2539576fec05650c3fba433d3d6b408f42` |
| `/source/docs/added-later.txt` | `ddd561a4ddb7e1c8ce929f4cdec97bcb15165b7ace492db40a4a0fcf65d754ba` |
| `/source/docs/deep/nested.json` | `544367e4ac497e41be6bf689eae9868f42defbf4381c80eedc182cb1aa5e16ec` |
| `/source/docs/guide.md` | `b959b082972b35ae606fa67e9024b16acdf923020b2043bee57f3168bae08cc3` |
| `/source/empty.txt` | `e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855` |
| `/source/executable.sh` | `32a4f2673bca1ea8697ca9102fb8c005995517cafda8c11e91f4d79f04b6f707` |
| `/source/hello.txt` | `b718dcd659c04afda5d8a4a3fdab7b47f48fe21d2483a3cbf45c663c4b1118e7` |
| `/source/large.bin` (2 MiB) | `d3dc1722f590f59302aa110a87b360800d70abcf4998af5a0f260949ab16177d` |
| `/source/media/picture.png` | `fecec7412e87ba38b5168b3162c13be0e22d0d7fc7e0c3a656ef34889124a23d` |
| `/source/space dir/space file.txt` | `564492ba5474bba946358aa96a23f964c6639ab161b5cf792cbe23379f1d3205` |
| `/source/Ümlaut/grüße.txt` | `969adcc4c5ac075bafdcf3fe410f26393d88abb51f874c35f421ea4595dda83f` |

Recorded evidence, including logs and screenshots, is committed under
[`tests/e2e/evidence`](tests/e2e/evidence) and [`tests/e2e/screenshots`](tests/e2e/screenshots):

* [Mount root with two snapshots and `Latest`](tests/e2e/screenshots/02-restic-root.png)
* [Archived source tree](tests/e2e/screenshots/04-source-tree.png)
* [guide.md rendered in the Nextcloud viewer](tests/e2e/screenshots/06-guide-open.png)
* [Browser result panel](tests/e2e/screenshots/07-browser-verification.png)
* [Repository context menu for a non-admin user](tests/e2e/screenshots/10-context-menu.png)
* [Password and sibling mount-point dialog](tests/e2e/screenshots/11-mount-dialog.png)
* [Personal mount created next to the repository](tests/e2e/screenshots/12-sibling-mount.png)
* [Snapshots in the new personal mount](tests/e2e/screenshots/13-personal-snapshots.png)
* [Admin cleanup and writable-permission settings](tests/e2e/screenshots/14-admin-settings.png)
* [Writable option in the mount dialog](tests/e2e/screenshots/15-writable-dialog.png)
* [Writable restored workspace](tests/e2e/screenshots/16-writable-workspace.png)

The per-user detection flow was verified end to end in Chromium as the non-admin user `demo`.
An ordinary folder did not show the action, the detected repository did, and the context menu
created `/Backups/restic-repo (restic)` next to `/Backups/restic-repo`. `hello.txt` and the 2 MiB
`large.bin` downloaded from that new mount matched the archived originals by SHA-256, and `PUT`
returned `403`. See `tests/e2e/evidence/context-menu-browser.log` and
`tests/e2e/evidence/context-menu-results.json`.

Read-only behaviour was verified at three levels: the storage returns only `READ | SHARE`, the Files
UI states that uploading/creating is not permitted, and WebDAV `PUT`, `DELETE` and `MKCOL` requests
return `403`. The repository password was confirmed to be stored as ciphertext in
`oc_external_config`, not as plain text.

## License

AGPL-3.0-or-later. See `LICENSE`.
