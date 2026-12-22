#!/bin/sh
# Build the senior handover ZIP reproducibly.
#
# Usage:
#   scripts/build-senior-zip.sh [output.zip]
# Default output: ../HRMS-EEV-code-<YYYY-MM-DD>.zip (next to the repo).
#
# What goes in:
#   - Working-tree content of git TRACKED files only (`git ls-files`),
#     so uncommitted fixes are included but untracked junk is not
#     (in particular desktop/dist-backup-*/ can never leak in).
#   - Plus HOSTINGER-DEPLOY-NOTES.md from the repo root even before it
#     is committed (it is the deploy runbook the senior needs).
#   - .env.example AND .env.production.example (templates, no secrets)
#     are the only .env* files allowed in; every other .env* is excluded.
# What is excluded even if tracked:
#   - .env* (except .env.example), *.pem, *.key, node_modules/,
#     vendor/, dist/ (any level), backups/ and *dist-backup*/,
#     *.sql dumps, .phpunit.result.cache
# Verification before success is reported:
#   - Listing check: no excluded path pattern present, required files
#     present (HOSTINGER-DEPLOY-NOTES.md, both .env templates,
#     public/.htaccess, render.yaml, Dockerfile, config/session.php,
#     docker/entrypoint.sh, the Hostinger mail transport, and the
#     deploy/ queue + cron + nginx config). A required file that is
#     deleted or untracked fails the build and deletes the ZIP — the
#     handover must never silently ship without its worker/scheduler/
#     web-server config or the mail transport production depends on.
#   - Secret scan of every included file's contents for private keys,
#     cloud/GitHub token shapes and a real APP_KEY value. A hit fails
#     the build and deletes the ZIP.
# Executable bits are preserved from the git index (100755 stays 0755
# in the ZIP; verified before success) so cron can run
# scripts/backup-database.sh directly after unzip.
# Reproducible: entries sorted, fixed timestamp (SOURCE_DATE_EPOCH if
# set, else 2026-01-01), no extra zip metadata. Same tree in -> same
# SHA-256 out. Prints entries, size and SHA-256 at the end; publish
# that hash alongside the ZIP so the senior can verify the download.
set -eu

REPO="$(git rev-parse --show-toplevel)"
cd "$REPO"
OUT="${1:-$REPO/../HRMS-EEV-code-$(date +%Y-%m-%d).zip}"
case "$OUT" in
    /*) ;;
    *) OUT="$PWD/$OUT" ;;
esac
mkdir -p "$(dirname "$OUT")"

[ -f HOSTINGER-DEPLOY-NOTES.md ] || {
    echo "HOSTINGER-DEPLOY-NOTES.md missing at repo root — refusing to build." >&2
    exit 1
}

# Warn (do not fail) when the tree is dirty: the ZIP then contains
# uncommitted work, which is sometimes exactly what a handover needs,
# but the receiver should know it does not match a git SHA.
if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
    echo "[zip] WARNING: tracked files have uncommitted changes; ZIP includes working-tree content (HEAD $(git rev-parse --short HEAD))." >&2
fi

OUT="$OUT" python3 - <<'PY'
import os, re, subprocess, sys, zipfile
from datetime import datetime, timezone

out = os.environ["OUT"]
tracked = subprocess.check_output(["git", "ls-files", "-z"]).decode().split("\0")
files = [f for f in tracked if f]
# Git index modes (100644/100755): the ZIP must preserve the executable
# bit — scripts/backup-database.sh is run directly by cron, and a 0644
# copy fails "Permission denied" after unzip (D10, 2026-12-16).
git_modes = {}
for line in subprocess.check_output(["git", "ls-files", "-s", "-z"]).decode().split("\0"):
    if not line:
        continue
    meta, _, path = line.partition("\t")
    git_modes[path] = int(meta.split()[0], 8)

EXCLUDE = [
    re.compile(r"(^|/)\.env($|\.)"),          # .env, .env.local, ... (.env.example re-added below)
    re.compile(r"\.(pem|key)$"),
    re.compile(r"(^|/)node_modules(/|$)"),
    re.compile(r"(^|/)vendor/"),
    re.compile(r"(^|/)dist/"),
    re.compile(r"(^|/)backups?/"),
    re.compile(r"dist-backup"),
    re.compile(r"\.sql(\.gz)?$"),
    re.compile(r"^\.phpunit\.result\.cache$"),
]

def excluded(path):
    if path in (".env.example", ".env.production.example"):
        return False
    return any(p.search(path) for p in EXCLUDE)

included = sorted({f for f in files if not excluded(f) and os.path.isfile(f) and not os.path.islink(f)})
if "HOSTINGER-DEPLOY-NOTES.md" not in included:
    included.append("HOSTINGER-DEPLOY-NOTES.md")
    included.sort()

SECRET_PATTERNS = [
    re.compile(rb"-----BEGIN [A-Z ]*PRIVATE KEY-----"),
    re.compile(rb"AKIA[0-9A-Z]{16}"),
    re.compile(rb"gh[pousr]_[A-Za-z0-9]{30,}"),
    re.compile(rb"xox[baprs]-[A-Za-z0-9-]{10,}"),
    re.compile(rb"APP_KEY=base64:[A-Za-z0-9+/=]{20,}"),
]
hits = []
for path in included:
    with open(path, "rb") as fh:
        data = fh.read()
    for pat in SECRET_PATTERNS:
        if pat.search(data):
            hits.append((path, pat.pattern.decode()))
if hits:
    for path, pat in hits:
        print(f"[zip] SECRET SCAN HIT: {path} matches /{pat}/", file=sys.stderr)
    sys.exit("Refusing to build ZIP with possible secrets.")

epoch = int(os.environ.get("SOURCE_DATE_EPOCH", "1767225600"))  # 2026-01-01 UTC
stamp = datetime.fromtimestamp(epoch, tz=timezone.utc).timetuple()[:6]

tmp = out + ".tmp"
with zipfile.ZipFile(tmp, "w", zipfile.ZIP_DEFLATED, compresslevel=9) as zf:
    for path in included:
        info = zipfile.ZipInfo(path, date_time=stamp)
        info.compress_type = zipfile.ZIP_DEFLATED
        mode = git_modes.get(path)
        if mode is None:  # untracked-but-required file (deploy notes)
            mode = 0o100755 if os.access(path, os.X_OK) else 0o100644
        info.external_attr = mode << 16
        with open(path, "rb") as fh:
            zf.writestr(info, fh.read())
os.replace(tmp, out)

# Verify the finished listing.
with zipfile.ZipFile(out) as zf:
    names = zf.namelist()
    bad = [n for n in names if excluded(n)]
    required = ["HOSTINGER-DEPLOY-NOTES.md", ".env.example",
                ".env.production.example", "public/.htaccess",
                "deploy/nginx-eev.conf", "deploy/README.md",
                "deploy/eev-queue.service",
                "deploy/eev-queue.supervisor.conf",
                "deploy/eev-scheduler.cron",
                "app/Mail/Transport/HostingerMailApiTransport.php",
                "render.yaml",
                "Dockerfile", "config/session.php", "docker/entrypoint.sh"]
    missing = [r for r in required if r not in names]
    corrupt = zf.testzip()
    # Every git-executable file must still be executable in the ZIP.
    not_executable = [
        info.filename for info in zf.infolist()
        if git_modes.get(info.filename) == 0o100755
        and (info.external_attr >> 16) != 0o100755
    ]
    if not_executable:
        os.unlink(out)
        sys.exit(f"ZIP verification failed: executable bit lost for {not_executable}")
if bad or missing or corrupt:
    os.unlink(out)
    sys.exit(f"ZIP verification failed: excluded-present={bad} missing={missing} corrupt={corrupt}")

import hashlib
digest = hashlib.sha256(open(out, "rb").read()).hexdigest()
print(f"[zip] OK: {out}")
print(f"[zip] entries: {len(names)}")
print(f"[zip] size: {os.path.getsize(out)} bytes")
print(f"[zip] sha256: {digest}")
PY
