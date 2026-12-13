#!/usr/bin/env bash
#
# End-to-end test for Restic Mount.
#
# Starts a disposable Nextcloud container, mounts this app and a temporary
# restic repository, configures an external storage and exercises it over
# WebDAV: snapshot listing, file download, "Latest" shortcut and read-only
# enforcement.
#
# Requirements on the host:
#   - docker
#   - restic (>= 0.16)
#   - curl, python3
#
# Usage:
#   tests/e2e/run.sh
#
# Environment:
#   E2E_PORT=18089             host port for the Nextcloud container
#   E2E_NEXTCLOUD_IMAGE=...    Nextcloud image (default: nextcloud:35-apache)
#   E2E_KEEP=1                 keep the container and work directory for debugging
#
# SPDX-FileCopyrightText: 2026 Restic Mount contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

set -euo pipefail

ROOT=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
PORT=${E2E_PORT:-18089}
IMAGE=${E2E_NEXTCLOUD_IMAGE:-nextcloud:35-apache}
CONTAINER="restic-nc-e2e-$$"
WORK="${TMPDIR:-/tmp}/restic-nc-e2e.$$"
USER_NAME=admin
USER_PASS=e2e-admin-pass
RESTIC_PASSWORD=e2e-restic-password
BASE="http://127.0.0.1:${PORT}/remote.php/dav/files/${USER_NAME}"

RESTIC_BIN=$(command -v restic || true)
if [ -z "$RESTIC_BIN" ]; then
	echo "restic is required on the host" >&2
	exit 1
fi

cleanup() {
	if [ "${E2E_KEEP:-0}" = "1" ]; then
		echo "Keeping container ${CONTAINER} and ${WORK}"
		return
	fi
	docker rm -f "$CONTAINER" >/dev/null 2>&1 || true
	rm -rf "$WORK"
}
trap cleanup EXIT

mkdir -p "$WORK/repo" "$WORK/files/home/alice/docs" "$WORK/files/etc" "$WORK/files/empty"
printf 'hello from the first snapshot\n' > "$WORK/first.txt"
cp "$WORK/first.txt" "$WORK/files/home/alice/hello.txt"
printf 'first document\n' > "$WORK/files/home/alice/docs/one.txt"
head -c 65536 /dev/urandom > "$WORK/files/home/alice/docs/random.bin"
printf 'setting=1\n' > "$WORK/files/etc/app.conf"
ln -s hello.txt "$WORK/files/home/alice/link"

export RESTIC_REPOSITORY="$WORK/repo"
export RESTIC_PASSWORD
restic init >/dev/null
restic backup "$WORK/files" --tag first >/dev/null
# Ensure the two snapshots get distinct timestamps so the test can identify
# the older one by its folder name.
sleep 2
printf 'hello from the second snapshot\n' > "$WORK/files/home/alice/hello.txt"
restic backup "$WORK/files" --tag second >/dev/null

# The container runs as www-data, so the repository must be world-readable.
chmod -R a+rX "$WORK/repo"

echo "Starting ${IMAGE} on port ${PORT}..."
docker run -d --name "$CONTAINER" -p "${PORT}:80" \
	-e NEXTCLOUD_ADMIN_USER="$USER_NAME" \
	-e NEXTCLOUD_ADMIN_PASSWORD="$USER_PASS" \
	-e NEXTCLOUD_TRUSTED_DOMAINS="localhost 127.0.0.1" \
	-e SQLITE_DATABASE=nextcloud \
	-e OVERWRITEPROTOCOL=http \
	-v "$ROOT:/var/www/html/custom_apps/restic_mount:ro" \
	-v "$WORK/repo:/restic-repo:ro" \
	-v "$RESTIC_BIN:/usr/local/bin/restic:ro" \
	"$IMAGE" >/dev/null

for _ in $(seq 1 90); do
	if docker exec -u www-data "$CONTAINER" php occ status 2>/dev/null | grep -q 'installed: true'; then
		break
	fi
	sleep 2
done

if ! docker exec -u www-data "$CONTAINER" php occ status 2>/dev/null | grep -q 'installed: true'; then
	echo "Nextcloud did not finish installing" >&2
	docker logs --tail=50 "$CONTAINER" >&2 || true
	exit 1
fi

echo "Enabling app and configuring the Restic mount..."
docker exec -u www-data "$CONTAINER" php occ app:enable files_external >/dev/null
docker exec -u www-data "$CONTAINER" php occ app:enable restic_mount >/dev/null
docker exec -u www-data "$CONTAINER" php occ files_external:create "Restic backups" restic null::null \
	--config repo=/restic-repo \
	--config password="$RESTIC_PASSWORD" \
	--config binary=/usr/local/bin/restic \
	--config cache_ttl=60 \
	--config show_latest=true >/dev/null
docker exec -u www-data "$CONTAINER" php occ files_external:verify 1 >/dev/null
docker exec -u www-data "$CONTAINER" php occ files:scan --all >/dev/null

echo "Checking WebDAV..."
curl -fsS -u "$USER_NAME:$USER_PASS" -X PROPFIND -H 'Depth: 1' \
	"$BASE/Restic%20backups/" -o "$WORK/mount.xml"

python3 - "$WORK/mount.xml" <<'PY'
import re
import sys
import xml.etree.ElementTree as ET

tree = ET.parse(sys.argv[1])
hrefs = [element.text for element in tree.iter('{DAV:}href')]
names = [href.rstrip('/').rsplit('/', 1)[-1] for href in hrefs]
snapshots = sorted(name for name in names if re.fullmatch(r'\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}_[0-9a-f]+', name))
if len(snapshots) != 2:
    raise SystemExit(f'expected 2 snapshots, got {names!r}')
if 'Latest' not in names:
    raise SystemExit(f'missing Latest shortcut: {names!r}')
open(sys.argv[1] + '.snapshot', 'w').write(snapshots[0])
PY

SNAP=$(cat "$WORK/mount.xml.snapshot")
SNAPSHOT_PATH="${SNAP}${WORK}/files/home/alice"

echo "Downloading a file from snapshot ${SNAP}..."
STATUS=$(curl -sS -u "$USER_NAME:$USER_PASS" \
	"$BASE/Restic%20backups/${SNAPSHOT_PATH}/hello.txt" \
	-o "$WORK/downloaded.txt" -w '%{http_code}')
if [ "$STATUS" != "200" ]; then
	echo "download failed with HTTP ${STATUS}" >&2
	exit 1
fi
cmp "$WORK/first.txt" "$WORK/downloaded.txt"

echo "Checking the Latest shortcut..."
curl -fsS -u "$USER_NAME:$USER_PASS" \
	"$BASE/Restic%20backups/Latest${WORK}/files/home/alice/hello.txt" \
	-o "$WORK/latest.txt"
grep -q 'second snapshot' "$WORK/latest.txt"

echo "Checking read-only enforcement..."
if [ "$(curl -sS -u "$USER_NAME:$USER_PASS" -T "$WORK/first.txt" \
	"$BASE/Restic%20backups/${SNAPSHOT_PATH}/new.txt" -o /dev/null -w '%{http_code}')" != "403" ]; then
	echo "PUT was not rejected" >&2
	exit 1
fi
if [ "$(curl -sS -u "$USER_NAME:$USER_PASS" -X MKCOL \
	"$BASE/Restic%20backups/${SNAPSHOT_PATH}/newdir/" -o /dev/null -w '%{http_code}')" != "403" ]; then
	echo "MKCOL was not rejected" >&2
	exit 1
fi
if [ "$(curl -sS -u "$USER_NAME:$USER_PASS" -X DELETE \
	"$BASE/Restic%20backups/${SNAPSHOT_PATH}/hello.txt" -o /dev/null -w '%{http_code}')" != "403" ]; then
	echo "DELETE was not rejected" >&2
	exit 1
fi

echo "Checking symlink handling..."
SYMLINK_STATUS=$(curl -sS -u "$USER_NAME:$USER_PASS" \
	"$BASE/Restic%20backups/${SNAPSHOT_PATH}/link" \
	-o "$WORK/link" -w '%{http_code}:%{size_download}')
if [ "$SYMLINK_STATUS" != "200:0" ]; then
	echo "unexpected symlink response ${SYMLINK_STATUS}" >&2
	exit 1
fi

echo "OK: Restic Mount is working"
