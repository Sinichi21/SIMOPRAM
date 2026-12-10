#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
TEST_DIR="$(mktemp -d)"
TEST_DIR="$(cd "$TEST_DIR" && pwd -P)"
trap 'rm -rf -- "$TEST_DIR"' EXIT

fail() { echo "FAIL: $*" >&2; exit 1; }

mkdir -p "$TEST_DIR/project/scripts" "$TEST_DIR/bin"
for directory in app bootstrap/cache config database public/build resources routes vendor; do
  mkdir -p "$TEST_DIR/project/$directory"
done
for file in artisan composer.json composer.lock package.json package-lock.json vendor/autoload.php public/build/manifest.json; do
  printf '{}\n' > "$TEST_DIR/project/$file"
done
touch "$TEST_DIR/project/.env" "$TEST_DIR/project/database/database.sqlite"
touch "$TEST_DIR/project/bootstrap/cache/config.php" "$TEST_DIR/project/public/hot"
mkdir -p "$TEST_DIR/project/storage/app/private" "$TEST_DIR/project/public/storage"
touch "$TEST_DIR/project/storage/app/private/secret.txt" "$TEST_DIR/project/public/storage/upload.txt"
mkdir -p "$TEST_DIR/project/bootstrap/cache/views"
touch "$TEST_DIR/project/bootstrap/cache/views/compiled.php"
cp "$SCRIPT_DIR/package-release.sh" "$SCRIPT_DIR/runtime-health.php" "$TEST_DIR/project/scripts/"
git -C "$TEST_DIR/project" init -q
git -C "$TEST_DIR/project" -c user.name=Test -c user.email=test@example.test commit --allow-empty -qm fixture
revision="$(git -C "$TEST_DIR/project" rev-parse HEAD)"
cat > "$TEST_DIR/project/scripts/http-health.sh" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
printf '%s:%s/login:%s\n' "$1" "$2" "$3" >> "$COMMAND_LOG"
case "${FAIL_COMMAND:-}:$3:$1" in
  candidate-500:candidate:*/new|health-500:active:*/new|wrong-origin:active:*/new) exit 42 ;;
esac
SH
bash "$TEST_DIR/project/scripts/package-release.sh" "$TEST_DIR/release.tar.gz"
tar -tzf "$TEST_DIR/release.tar.gz" > "$TEST_DIR/archive-files"
grep -Fxq 'public/build/manifest.json' "$TEST_DIR/archive-files" || fail 'Build missing from archive'
if grep -Eq '(^\.env$|database\.sqlite|bootstrap/cache/(config\.php|views)|public/hot|public/storage|^storage/)' "$TEST_DIR/archive-files"; then
  fail 'Archive contains environment, runtime data, or cached configuration'
fi
if bash "$TEST_DIR/project/scripts/package-release.sh" "$TEST_DIR/project/release.tar.gz"; then
  fail 'Packaging inside repository should be rejected'
fi

cat > "$TEST_DIR/bin/composer" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
[[ "$*" == 'check-platform-reqs --no-dev' ]]
SH
cat > "$TEST_DIR/bin/php" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
if [[ "$1" == -r ]]; then
  if [[ "$2" == *getCached* && "${FAIL_COMMAND:-}" == wrong-cache ]]; then exit 43; fi
  if [[ "$2" == *tempnam* ]]; then
    [[ "${AS_FPM:-}" == 1 ]] || exit 43
    if [[ "${FAIL_COMMAND:-}" == fpm-unwritable ]]; then
      echo 'FPM runtime path: Permission denied' >&2
      exit 43
    fi
    for directory in "${@:4}"; do
      [[ -d "$directory" ]] || exit 43
    done
  elif [[ "$2" == *RecursiveDirectoryIterator* ]]; then
    [[ "${AS_FPM:-}" == 1 ]] || exit 43
  fi
  exit 0
fi
if [[ "$1" == */composer ]]; then
  exec "$@"
fi
if [[ "$1" == scripts/runtime-health.php ]]; then
  [[ "${FAIL_COMMAND:-}:$2:$PWD" != queue:restart:queue:*/new ]]
  exit
fi
if [[ "${1:-}" == -d ]]; then
  shift 2
fi
printf '%s:%s\n' "$PWD" "$*" >> "$COMMAND_LOG"
if [[ "${2:-}" == 'view:cache' || "${2:-}" == 'view:diagnose' ]]; then
  [[ "${VIEW_COMPILED_PATH:-}" == "$PWD/bootstrap/cache/views" && -d "$VIEW_COMPILED_PATH" ]] || exit 41
fi
if [[ "${2:-}" == 'view:diagnose' ]]; then
  echo 'Blade compilation failed: fake-failing-view.blade.php'
  exit 1
fi
if [[ "${FAIL_COMMAND:-}" == "$2" && "$PWD" == */new ]]; then
  exit 42
fi
case "$2" in
  down) touch storage/framework/down ;;
  up) rm -f storage/framework/down ;;
  storage:link) ln -s "$PWD/storage/app/public" public/storage ;;
  migrate:status)
    if [[ "${FAIL_COMMAND:-}" == pending-* ]]; then exit 42; fi ;;
esac
SH
cat > "$TEST_DIR/bin/sudo" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
if [[ "$*" == '-n /usr/bin/systemctl '* ]]; then
  printf 'systemctl:%s\n' "$*" >> "$COMMAND_LOG"
  exit 0
fi
[[ "$1 $2 $3 $4 $5 $6" == '-n -u simopram-web -g simopram-web --' ]]
shift 6
AS_FPM=1 exec "$@"
SH
cat > "$TEST_DIR/bin/id" <<'SH'
#!/usr/bin/env bash
case "$1" in
  -u) echo 1234 ;;
  -un|-gn) echo simopram-deploy ;;
  *) exit 1 ;;
esac
SH
cat > "$TEST_DIR/bin/chgrp" <<'SH'
#!/usr/bin/env bash
[[ "$1" == simopram-web ]]
SH
cat > "$TEST_DIR/bin/setfacl" <<'SH'
#!/usr/bin/env bash
exit 0
SH
cat > "$TEST_DIR/bin/systemctl" <<'SH'
#!/usr/bin/env bash
[[ "$*" == 'show --property=MainPID --value simopram-queue.service' ]] || exit 1
echo 12345
SH
if [[ "$(uname -s)" == MINGW* || "$(uname -s)" == MSYS* ]]; then
  cat > "$TEST_DIR/bin/df" <<'SH'
#!/usr/bin/env bash
printf 'Filesystem Field Field Available\nfixture - - 99999999999\n'
SH
fi
if ! command -v flock >/dev/null; then
  cat > "$TEST_DIR/bin/flock" <<'SH'
#!/usr/bin/env bash
[[ "$*" == '-n 9' ]]
SH
fi
cat > "$TEST_DIR/bin/curl" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
active="$(readlink "$APP_DIR/current")"
url="${*: -1}"
printf '%s:%s\n' "$active" "${url%%\?*}" >> "$COMMAND_LOG"
if [[ "$url" == */deploy-health-*.txt ]]; then
  if [[ "${FAIL_COMMAND:-}" == wrong-origin ]]; then printf 'other-release'; exit 0; fi
  cat "$active/public/${url##*/}"
  exit 0
fi
if [[ "$url" == */\?deploy=* ]] && { [[ "${FAIL_COMMAND:-}" == unhealthy-current ]] || [[ "$active" == */new && "${FAIL_COMMAND:-}" == health-500 ]]; }; then
  printf 500
else
  printf 200
fi
SH
export REAL_CHMOD="$(command -v chmod)"
export REAL_MKTEMP="$(command -v mktemp)"
cat > "$TEST_DIR/bin/chmod" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
for argument in "$@"; do
  if [[ "$argument" == */shared/storage* ]]; then
    echo 'chmod: runtime files belong to the web process: Operation not permitted' >&2
    exit 1
  fi
done
exec "$REAL_CHMOD" "$@"
SH
cat > "$TEST_DIR/bin/mktemp" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
if [[ "${FAIL_COMMAND:-}" == storage-unwritable && "$*" == */framework/sessions/* ]]; then
  echo 'mktemp: Permission denied' >&2
  exit 1
fi
exec "$REAL_MKTEMP" "$@"
SH
chmod +x "$TEST_DIR/bin/"*
export PATH="$TEST_DIR/bin:$PATH"

for scenario in success preflight-only config:cache route:cache view:cache migrate queue:restart missing-env storage-unwritable fpm-unwritable wrong-cache unhealthy-current candidate-500 health-500 wrong-origin pending-unsafe pending-safe; do
  case_dir="$TEST_DIR/$scenario"
  mkdir -p "$case_dir/shared/storage/framework/views" "$case_dir/releases/old"
  touch "$case_dir/shared/storage/framework/views/active-release.php"
  printf 'preserve this environment\n' > "$case_dir/shared/.env"
  touch "$case_dir/releases/old/artisan"
  ln -s "$case_dir/shared/storage" "$case_dir/releases/old/storage"
  ln -s "$case_dir/releases/old" "$case_dir/current"
  cp "$TEST_DIR/release.tar.gz" "$case_dir/archive.tar.gz"
  touch "$case_dir/commands.log"
  if [[ "$scenario" == missing-env ]]; then
    rm "$case_dir/shared/.env"
  fi

  status=0
  archive_hash="$(sha256sum "$case_dir/archive.tar.gz" | cut -d ' ' -f1)"
  APP_DIR="$case_dir" ARCHIVE="$case_dir/archive.tar.gz" RELEASE_ID=new \
    PHP_BIN=php FPM_USER=simopram-web FPM_GROUP=simopram-web HEALTH_BASE_URL=https://simopram.example.test \
    EXPECTED_SHA="$revision" EXPECTED_ARCHIVE_HASH="$archive_hash" \
    MIGRATION_APPROVED_SHA="$( [[ "$scenario" == pending-safe ]] && echo "$revision" || true )" \
    PREFLIGHT_ONLY="$( [[ "$scenario" == preflight-only ]] && echo 1 || echo 0 )" \
    FAIL_COMMAND="$scenario" COMMAND_LOG="$case_dir/commands.log" \
    bash "$SCRIPT_DIR/deploy.sh" > "$case_dir/output.log" 2>&1 || status=$?

  if [[ "$scenario" == success || "$scenario" == pending-safe ]]; then
    [[ "$status" == 0 ]] || { cat "$case_dir/output.log"; fail 'Successful deploy rejected'; }
    [[ "$(readlink "$case_dir/current")" == "$case_dir/releases/new" ]] || fail 'New release not activated'
    [[ -L "$case_dir/current/.env" && -L "$case_dir/current/storage" ]] || fail 'Shared data links missing'
    [[ ! -f "$case_dir/archive.tar.gz" ]] || fail 'Uploaded archive not cleaned up'
    view_line=$(grep -n 'artisan view:cache' "$case_dir/commands.log" | cut -d: -f1)
    migrate_line=$(grep -n 'artisan migrate ' "$case_dir/commands.log" | cut -d: -f1)
    candidate_line=$(grep -n '/login:candidate' "$case_dir/commands.log" | cut -d: -f1)
    active_line=$(grep -n '/login:active' "$case_dir/commands.log" | cut -d: -f1)
    (( view_line < migrate_line && migrate_line < candidate_line && candidate_line < active_line )) || fail 'Cache, migration and HTTP checks ran out of order'
    grep -Fq '/new:https://simopram.example.test/login' "$case_dir/commands.log" || fail 'New release was not checked through HTTP'
  elif [[ "$scenario" == preflight-only ]]; then
    [[ "$status" == 0 ]] || { cat "$case_dir/output.log"; fail 'Preflight-only rejected'; }
    [[ "$(readlink "$case_dir/current")" == "$case_dir/releases/old" ]] || fail 'Preflight-only activated release'
    grep -Fq 'Preflight completed' "$case_dir/output.log" || fail 'Missing preflight status'
  else
    [[ "$status" != 0 ]] || fail "Failure hidden: $scenario"
    [[ "$(readlink "$case_dir/current")" == "$case_dir/releases/old" ]] || fail "Old release not restored: $scenario"
  fi
  if [[ "$scenario" == storage-unwritable ]]; then
    grep -Fq 'Deployment user cannot write to' "$case_dir/output.log" || fail 'Missing actionable storage error'
    if grep -Fq 'artisan ' "$case_dir/commands.log"; then fail 'Artisan ran before checking storage access'; fi
  fi
  if [[ "$scenario" == preflight-only || "$scenario" == config:cache || "$scenario" == route:cache || "$scenario" == view:cache ]]; then
    if grep -Eq 'artisan (down|migrate) ' "$case_dir/commands.log"; then
      fail "Maintenance or migrations ran after a failing preflight: $scenario"
    fi
    if [[ "$scenario" != preflight-only ]]; then
      grep -Fq 'current application link is intact' "$case_dir/output.log" || fail 'Missing preflight rollback status'
    fi
  fi
  if [[ "$scenario" == view:cache ]]; then
    grep -Fq 'fake-failing-view.blade.php' "$case_dir/output.log" || fail 'Missing failing Blade file'
    [[ "$status" == 42 ]] || fail 'Blade diagnostic masked the original exit status'
  fi
  if [[ "$scenario" == queue:restart || "$scenario" == health-500 || "$scenario" == wrong-origin ]]; then
    grep -Fq 'Application rollback restored' "$case_dir/output.log" || fail 'Missing activation rollback status'
    grep -Fq 'Restored release passed HTTP checks' "$case_dir/output.log" || fail 'Rollback release was not checked through HTTP'
  fi
  if [[ "$scenario" == fpm-unwritable || "$scenario" == unhealthy-current || "$scenario" == pending-unsafe ]]; then
    if grep -Eq 'artisan (down|migrate) ' "$case_dir/commands.log"; then fail "Deployment mutated runtime before passing $scenario"; fi
  fi
  [[ ! -f "$case_dir/shared/storage/framework/down" ]] || fail "Application left in maintenance: $scenario"
  if grep -Eq 'artisan (down|up)( |$)' "$case_dir/commands.log"; then
    fail "Routine deployment changed application maintenance mode: $scenario"
  fi
  if compgen -G "$case_dir/releases/new/public/deploy-health-*.txt" > /dev/null; then
    fail "HTTP release marker left behind: $scenario"
  fi
  [[ -f "$case_dir/shared/storage/framework/views/active-release.php" ]] || fail 'Current compiled views were modified'
  [[ -f "$case_dir/releases/old/artisan" ]] || fail "Previous release deleted: $scenario"
  if [[ "$scenario" != missing-env ]]; then
    grep -Fxq 'preserve this environment' "$case_dir/shared/.env" || fail 'Server environment overwritten'
  fi
  echo "PASS: $scenario"
done

case_dir="$TEST_DIR/success"
archive_hash="$(sha256sum "$TEST_DIR/release.tar.gz" | cut -d ' ' -f1)"
for release in new next final; do
  cp "$TEST_DIR/release.tar.gz" "$case_dir/archive.tar.gz"
  APP_DIR="$case_dir" ARCHIVE="$case_dir/archive.tar.gz" RELEASE_ID="$release" \
    PHP_BIN=php FPM_USER=simopram-web FPM_GROUP=simopram-web HEALTH_BASE_URL=https://simopram.example.test \
    EXPECTED_SHA="$revision" EXPECTED_ARCHIVE_HASH="$archive_hash" COMMAND_LOG="$case_dir/commands.log" \
    bash "$SCRIPT_DIR/deploy.sh" > "$case_dir/repeat.log" 2>&1 ||
    { cat "$case_dir/repeat.log"; fail "Rerun or consecutive release failed: $release"; }
  [[ "$(readlink "$case_dir/current")" == "$case_dir/releases/$release" ]] || fail "Unexpected active release: $release"
  [[ -f "$case_dir/shared/storage/framework/views/active-release.php" ]] || fail 'Shared storage changed on rerun'
done
echo 'PASS: same-artifact rerun and three consecutive simulated activations'
echo 'Deployment packaging, activation, and rollback tests passed.'
