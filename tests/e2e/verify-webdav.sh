#!/usr/bin/env bash
# End-to-end verification of the Restic Mount Nextcloud app over WebDAV.
set -u

NC="http://localhost:8080"
USER="admin"
PASS="admin-e2e-pass"
SNAP1="2026-12-13_17-14-14_7b0b2ded"
SNAP2="2026-12-13_17-14-16_a2f2b434"
BASE="$NC/remote.php/dav/files/admin/Restic"
SRC="/tmp/opencode/nc/source"
OUT="/tmp/opencode/nc/verify"
rm -rf "$OUT"; mkdir -p "$OUT"
PASSED=0; FAILED=0

urlenc() { python3 -c 'import sys,urllib.parse; print(urllib.parse.quote(sys.argv[1]))' "$1"; }
get() { # remote relative path, local output
  curl -sS -f -u "$USER:$PASS" "$BASE/$(urlenc "$1")" -o "$2" -w '%{http_code}'
}
check() { # label, condition
  if [ "$2" = "0" ]; then echo "PASS  $1"; PASSED=$((PASSED+1)); else echo "FAIL  $1"; FAILED=$((FAILED+1)); fi
}

echo "== Snapshot root listing =="
curl -sS -u "$USER:$PASS" -X PROPFIND -H 'Depth: 1' "$BASE/" -o "$OUT/root.xml" -w 'PROPFIND root: %{http_code}\n'
grep -o '<d:href>[^<]*</d:href>' "$OUT/root.xml" | sed 's/<[^>]*>//g' | tee "$OUT/root.txt"

echo
echo "== File content comparison (snapshot $SNAP1) =="
# path relative to the snapshot folder; mapped to the original source file
FILES=(
  "source/hello.txt|hello.txt"
  "source/docs/guide.md|docs/guide.md"
  "source/docs/deep/nested.json|docs/deep/nested.json"
  "source/space dir/space file.txt|space dir/space file.txt"
  "source/Ümlaut/grüße.txt|Ümlaut/grüße.txt"
  "source/.hidden|.hidden"
  "source/empty.txt|empty.txt"
  "source/executable.sh|executable.sh"
  "source/large.bin|large.bin"
  "source/media/picture.png|media/picture.png"
)
for entry in "${FILES[@]}"; do
  rel="${entry%%|*}"; orig="${entry#*|}"
  code=$(get "$SNAP1/$rel" "$OUT/file.bin") || true
  if [ "$code" != "200" ]; then
    echo "FAIL  $rel HTTP $code"; FAILED=$((FAILED+1)); continue
  fi
  remote_hash=$(sha256sum "$OUT/file.bin" | cut -d' ' -f1)
  orig_hash=$(sha256sum "$SRC/$orig" | cut -d' ' -f1)
  if [ "$remote_hash" = "$orig_hash" ]; then
    echo "PASS  $rel  sha256=$remote_hash"; PASSED=$((PASSED+1))
  else
    echo "FAIL  $rel  remote=$remote_hash original=$orig_hash"; FAILED=$((FAILED+1))
  fi
done

echo
echo "== Snapshot isolation =="
code=$(curl -sS -u "$USER:$PASS" -o /dev/null -w '%{http_code}' "$BASE/$(urlenc "$SNAP1/source/docs/added-later.txt")")
[ "$code" = "404" ]; check "first snapshot does NOT contain added-later.txt (HTTP $code)" "$([ "$code" = 404 ] && echo 0 || echo 1)"
code=$(get "$SNAP2/source/docs/added-later.txt" "$OUT/added.txt") || true
[ "$code" = "200" ] && [ "$(cat "$OUT/added.txt")" = "added in snapshot two" ]
check "second snapshot DOES contain added-later.txt with expected content" "$([ $? = 0 ] && echo 0 || echo 1)"

echo
echo "== Symlink handling =="
code=$(get "$SNAP1/source/symlink.txt" "$OUT/symlink.bin") || true
size=$(stat -c %s "$OUT/symlink.bin" 2>/dev/null || echo -1)
[ "$code" = "200" ] && [ "$size" = "0" ]
check "symlink is exposed as empty file (HTTP $code, size $size)" "$([ $? = 0 ] && echo 0 || echo 1)"

echo
echo "== Latest alias =="
code=$(get "Latest/source/docs/added-later.txt" "$OUT/latest.txt") || true
[ "$code" = "200" ] && [ "$(cat "$OUT/latest.txt")" = "added in snapshot two" ]
check "Latest/ resolves to newest snapshot (HTTP $code)" "$([ $? = 0 ] && echo 0 || echo 1)"

echo
echo "== Read-only enforcement (WebDAV) =="
put_code=$(curl -sS -u "$USER:$PASS" -X PUT --data-binary 'should not be written' "$BASE/$(urlenc "$SNAP1/source/new-file.txt")" -o /dev/null -w '%{http_code}')
[ "$put_code" = "403" ] || [ "$put_code" = "405" ]
check "PUT new file rejected (HTTP $put_code)" "$([ $? = 0 ] && echo 0 || echo 1)"
del_code=$(curl -sS -u "$USER:$PASS" -X DELETE "$BASE/$(urlenc "$SNAP1/source/hello.txt")" -o /dev/null -w '%{http_code}')
[ "$del_code" = "403" ] || [ "$del_code" = "405" ]
check "DELETE existing file rejected (HTTP $del_code)" "$([ $? = 0 ] && echo 0 || echo 1)"
mk_code=$(curl -sS -u "$USER:$PASS" -X MKCOL "$BASE/$(urlenc "$SNAP1/source/new-dir")" -o /dev/null -w '%{http_code}')
[ "$mk_code" = "403" ] || [ "$mk_code" = "405" ]
check "MKCOL rejected (HTTP $mk_code)" "$([ $? = 0 ] && echo 0 || echo 1)"

echo
echo "== Verify original untouched after rejected writes =="
[ ! -e "$SRC/new-file.txt" ] && [ ! -e "$SRC/new-dir" ]
check "no new files appeared in the restic source tree" "$([ $? = 0 ] && echo 0 || echo 1)"

echo
echo "RESULT: $PASSED passed, $FAILED failed"
[ "$FAILED" = "0" ]
