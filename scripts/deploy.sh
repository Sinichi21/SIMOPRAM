#!/usr/bin/env bash
set -Eeuo pipefail

# Application files remain readable by Nginx. Runtime cache permissions are explicit.
umask 0022

: "${APP_DIR:?APP_DIR is required}"
ARCHIVE="${ARCHIVE:-/tmp/simopram-release.tar.gz}"
RELEASE_ID="${RELEASE_ID:-$(date -u +%Y%m%d%H%M%S)}"
FPM_USER="${FPM_USER:-www-data}"
PHP_BIN="${PHP_BIN:-/usr/bin/php8.3}"
HEALTH_BASE_URL="${HEALTH_BASE_URL:-}"
MIGRATION_APPROVED_SHA="${MIGRATION_APPROVED_SHA:-}"
EXPECTED_SHA="${EXPECTED_SHA:?EXPECTED_SHA is required}"
[[ "$EXPECTED_SHA" =~ ^[0-9a-f]{40}$ ]] || exit 1

if [[ "$(id -u)" == 0 || "$(id -u "$FPM_USER")" == 0 ]]; then
  echo 'Deployment and PHP-FPM must both use non-root accounts.' >&2
  exit 1
fi
FPM_GROUP="${FPM_GROUP:-$(id -gn "$FPM_USER")}"
if [[ "${PREFLIGHT_ONLY:-0}" != 1 && ! "$HEALTH_BASE_URL" =~ ^https?://[a-zA-Z0-9.-]+(:[0-9]+)?/?$ ]]; then
  echo 'Set HEALTH_BASE_URL to the canonical Nginx origin, with no path.' >&2
  exit 1
fi

[[ "$APP_DIR" == /* && "$APP_DIR" != "/" ]] || {
  echo "APP_DIR must be an absolute application directory."
  exit 1
}

[[ "$RELEASE_ID" =~ ^[a-zA-Z0-9_-]+$ && "$RELEASE_ID" != current ]] || {
  echo "Invalid RELEASE_ID."
  exit 1
}

[[ -f "$ARCHIVE" ]] || {
  echo "Release archive is missing."
  exit 1
}
ARCHIVE="$(realpath "$ARCHIVE")"
ARCHIVE_HASH="$(sha256sum "$ARCHIVE" | cut -d ' ' -f1)"
[[ "$ARCHIVE_HASH" == "${EXPECTED_ARCHIVE_HASH:?EXPECTED_ARCHIVE_HASH is required}" ]] || {
  echo 'Release archive failed SHA-256 verification.' >&2
  exit 1
}

[[ -f "$APP_DIR/shared/.env" ]] || {
  echo "Create $APP_DIR/shared/.env before deployment."
  exit 1
}

APP_DIR="$(cd "$APP_DIR" && pwd -P)"
[[ "$APP_DIR" != "/" ]] || {
  echo "APP_DIR cannot resolve to root."
  exit 1
}

RELEASES_DIR="$APP_DIR/releases"
SHARED_DIR="$APP_DIR/shared"
CURRENT_LINK="$APP_DIR/current"
RELEASE_DIR="$RELEASES_DIR/$RELEASE_ID"
NEXT_LINK="$APP_DIR/.current-$RELEASE_ID"
exec 9>"$APP_DIR/.deploy.lock"
flock -n 9 || { echo 'Another deployment holds the application lock.' >&2; exit 1; }
PREVIOUS_RELEASE=""
ACTIVATED=0
CREATED=0
STAGE="Prepare release"

run_stage() {
  STAGE="$1"
  shift
  echo "[$RELEASE_ID] $STAGE"
  "$@"
}

http_health() {
  local route status
  for route in /up / /login; do
    status="$(curl --silent --show-error --max-time 15 --output /dev/null --write-out '%{http_code}' \
      --noproxy '*' --connect-to '::127.0.0.1:' --header 'Cache-Control: no-cache' \
      "${HEALTH_BASE_URL%/}$route?deploy=$RELEASE_ID-$RANDOM")" || return 1
    echo "[$RELEASE_ID] GET $route returned HTTP $status"
    [[ "$status" == 200 ]] || return 1
  done
}

full_health() {
  bash "$1/scripts/http-health.sh" "$1" "$HEALTH_BASE_URL" "$2"
}

restart_services() {
  sudo -n /usr/bin/systemctl restart simopram-queue.service simopram-reverb.service
}

verify_services() {
  (
    local attempt queue_pid confirmed_pid
    cd "$1" || exit 1
    for attempt in {1..5}; do
      if "$PHP_BIN" scripts/runtime-health.php reverb; then
        echo "[$RELEASE_ID] Reverb WebSocket ready on attempt $attempt."
        break
      fi
      if [[ "$attempt" == 5 ]]; then
        echo "[$RELEASE_ID] Reverb WebSocket remained unavailable after $attempt attempts." >&2
        exit 1
      fi
      echo "[$RELEASE_ID] Reverb WebSocket probe failed on attempt $attempt; retrying." >&2
      sleep 1
    done
    queue_pid="$(systemctl show --property=MainPID --value simopram-queue.service)" || exit 1
    if [[ ! "$queue_pid" =~ ^[1-9][0-9]*$ ]]; then
      echo "[$RELEASE_ID] simopram-queue.service has no active MainPID." >&2
      exit 1
    fi
    "$PHP_BIN" scripts/runtime-health.php queue "$queue_pid" || exit 1
    confirmed_pid="$(systemctl show --property=MainPID --value simopram-queue.service)" || exit 1
    if [[ "$confirmed_pid" != "$queue_pid" ]]; then
      echo "[$RELEASE_ID] simopram-queue.service changed MainPID during heartbeat verification." >&2
      exit 1
    fi
  )
}

as_fpm() {
  if [[ "$(id -un)" == "$FPM_USER" && "$(id -gn)" == "$FPM_GROUP" ]]; then
    "$@"
  else
    sudo -n -u "$FPM_USER" -g "$FPM_GROUP" -- "$@"
  fi
}

if [[ -e "$CURRENT_LINK" && ! -L "$CURRENT_LINK" ]]; then
  echo "$CURRENT_LINK must be a symlink, not a directory."
  exit 1
fi

if [[ -L "$CURRENT_LINK" ]]; then
  PREVIOUS_RELEASE="$(readlink -f "$CURRENT_LINK")"
  [[ "$(dirname "$PREVIOUS_RELEASE")" == "$RELEASES_DIR" && -f "$PREVIOUS_RELEASE/artisan" ]] || {
    echo "Current release is invalid."
    exit 1
  }
  if [[ "${PREFLIGHT_ONLY:-0}" != 1 ]]; then
    if [[ -f "$PREVIOUS_RELEASE/scripts/http-health.sh" ]]; then
      run_stage 'Verify current release HTTP health' full_health "$PREVIOUS_RELEASE" active
      run_stage 'Verify current release services' verify_services "$PREVIOUS_RELEASE"
    else
      run_stage 'Verify existing release during initial migration to the deployment contract' http_health
    fi
  fi
fi

if [[ "$PREVIOUS_RELEASE" == "$RELEASE_DIR" ]] && [[ "$(cat "$RELEASE_DIR/.archive-sha256")" == "$ARCHIVE_HASH" ]]; then
  rm -f -- "$ARCHIVE"
  echo "[$RELEASE_ID] Identical artifact already active and healthy."
  exit 0
fi

[[ ! -e "$RELEASE_DIR" && ! -L "$RELEASE_DIR" ]] || {
  echo "Release already exists: $RELEASE_ID"
  exit 1
}

rollback() {
  local status=$1

  trap - ERR INT TERM EXIT

  echo "[$RELEASE_ID] Failed during $STAGE (exit $status). Database migrations are not reversed." >&2

  if [[ "$ACTIVATED" == 1 ]]; then
    if [[ -n "$PREVIOUS_RELEASE" ]]; then
      if ln -sfn "$PREVIOUS_RELEASE" "$NEXT_LINK" && mv -Tf "$NEXT_LINK" "$CURRENT_LINK"; then
        echo "[$RELEASE_ID] Application rollback restored $PREVIOUS_RELEASE."
      else
        echo "[$RELEASE_ID] Application rollback failed to restore $PREVIOUS_RELEASE." >&2
      fi
    else
      sudo -n /usr/bin/systemctl stop simopram-queue.service simopram-reverb.service || true
      rm -f "$CURRENT_LINK"
      echo "[$RELEASE_ID] Application rollback removed the first release link."
    fi
  else
    echo "[$RELEASE_ID] Release was never activated; current application link is intact."
  fi

  if [[ "$ACTIVATED" == 1 && -n "$PREVIOUS_RELEASE" && "$(readlink -f "$CURRENT_LINK")" == "$PREVIOUS_RELEASE" ]]; then
    if restart_services && {
      if [[ -f "$PREVIOUS_RELEASE/scripts/http-health.sh" ]]; then
        full_health "$PREVIOUS_RELEASE" active && verify_services "$PREVIOUS_RELEASE"
      else
        http_health
      fi
    }; then
      echo "[$RELEASE_ID] Restored release passed HTTP checks."
    else
      echo "[$RELEASE_ID] Restored release failed HTTP checks; inspect the database and server logs." >&2
    fi
  fi

  rm -f "$NEXT_LINK"
  rm -f -- "$ARCHIVE"
  if [[ "$CREATED" == 1 && "$(readlink -f "$CURRENT_LINK" || true)" != "$RELEASE_DIR" ]]; then
    rm -rf -- "$RELEASE_DIR" || echo 'Failed release retained for inspection.' >&2
  fi
  exit "$status"
}

trap 'exit 130' INT
trap 'exit 143' TERM
trap 'status=$?; if [[ $status -ne 0 ]]; then rollback "$status"; fi' EXIT

# -----------------------------------------------------------------------------
# Prepare release + persistent shared runtime storage.
#
# IMPORTANT:
# - shared/storage survives every release switch.
# - Livewire temporary uploads use storage/app/private/livewire-tmp.
# - New journal attachments use private/journal-uploads; older files use public/journals.
# -----------------------------------------------------------------------------
STAGE='Check release disk and inode capacity'
mkdir -p "$RELEASES_DIR"
archive_size="$(stat --format=%s "$ARCHIVE")"
free_space="$(df -PB1 "$RELEASES_DIR" | awk 'NR == 2 {print $4}')"
free_inodes="$(df -Pi "$RELEASES_DIR" | awk 'NR == 2 {print $4}')"
[[ "$free_space" =~ ^[0-9]+$ && "$free_inodes" =~ ^[0-9]+$ ]] &&
  (( free_space > archive_size * 6 + 268435456 && free_inodes > 30000 )) || {
  echo 'Insufficient space or inodes for the release.' >&2
  exit 1
}
mkdir "$RELEASE_DIR"
CREATED=1
STAGE='Check shared storage access'

(umask 0002; mkdir -p \
  "$SHARED_DIR/storage/app/private/journal-uploads" \
  "$SHARED_DIR/storage/app/private/livewire-tmp" \
  "$SHARED_DIR/storage/app/private/temporary-file-reviews" \
  "$SHARED_DIR/storage/app/public/journals" \
  "$SHARED_DIR/storage/framework/cache/data" \
  "$SHARED_DIR/storage/framework/sessions" \
  "$SHARED_DIR/storage/fonts" \
  "$SHARED_DIR/storage/logs")

# Fail before maintenance/migrations if the deployment user cannot write to
# runtime storage. Server provisioning must ensure PHP-FPM/queue workers share
# compatible group/ACL access to these same directories.
shared_runtime_directories=(
  "$SHARED_DIR/storage/app/private" \
  "$SHARED_DIR/storage/app/private/journal-uploads" \
  "$SHARED_DIR/storage/app/private/livewire-tmp" \
  "$SHARED_DIR/storage/app/private/temporary-file-reviews" \
  "$SHARED_DIR/storage/app/public" \
  "$SHARED_DIR/storage/app/public/journals" \
  "$SHARED_DIR/storage/framework" \
  "$SHARED_DIR/storage/framework/cache/data" \
  "$SHARED_DIR/storage/framework/sessions" \
  "$SHARED_DIR/storage/fonts" \
  "$SHARED_DIR/storage/logs"
)
for runtime_directory in "${shared_runtime_directories[@]}"; do
  if ! write_probe="$(mktemp "$runtime_directory/.deploy-write-XXXXXX")"; then
    echo "Deployment user cannot write to $runtime_directory."
    echo "Ask the VPS administrator to grant the deployment user and web/worker users shared group or ACL access to this directory."
    exit 1
  fi

  rm -f -- "$write_probe"
done

# -----------------------------------------------------------------------------
# Extract and validate the immutable release artifact.
# -----------------------------------------------------------------------------
STAGE='Extract and verify release artifact'
echo "Preparing release $RELEASE_ID"
tar --no-same-owner --no-same-permissions -xzf "$ARCHIVE" -C "$RELEASE_DIR"
chmod 0755 "$RELEASE_DIR"
[[ "$(cat "$RELEASE_DIR/.release-revision")" == "$EXPECTED_SHA" ]] || {
  echo 'Artifact revision differs from the validated revision.' >&2
  exit 1
}
printf '%s\n' "$ARCHIVE_HASH" > "$RELEASE_DIR/.archive-sha256"
printf '%s\n' "$RELEASE_ID" > "$RELEASE_DIR/public/deploy-release.txt"

[[ -f "$RELEASE_DIR/artisan" ]] || {
  echo "Invalid release: artisan is missing."
  exit 1
}

[[ -f "$RELEASE_DIR/vendor/autoload.php" ]] || {
  echo "Invalid release: vendor/autoload.php is missing."
  exit 1
}

[[ -f "$RELEASE_DIR/public/build/manifest.json" ]] || {
  echo "Invalid release: public/build/manifest.json is missing."
  exit 1
}

[[ ! -e "$RELEASE_DIR/.env" && ! -L "$RELEASE_DIR/.env" ]] || {
  echo "Invalid release: .env must not be packaged in the release artifact."
  exit 1
}

[[ ! -e "$RELEASE_DIR/storage" && ! -L "$RELEASE_DIR/storage" ]] || {
  echo "Invalid release: storage must not be packaged in the release artifact."
  exit 1
}

# Every release points to the same persistent storage and environment file.
ln -s "$SHARED_DIR/storage" "$RELEASE_DIR/storage"
ln -s "$SHARED_DIR/.env" "$RELEASE_DIR/.env"

cache_directory="$RELEASE_DIR/bootstrap/cache"
VIEW_COMPILED_PATH="$cache_directory/views"
[[ ! -L "$cache_directory" && ! -e "$VIEW_COMPILED_PATH" && ! -L "$VIEW_COMPILED_PATH" ]] || {
  echo 'The release must ship without a compiled Blade cache.' >&2
  exit 1
}
mkdir -p "$VIEW_COMPILED_PATH/livewire"
chgrp "$FPM_GROUP" "$cache_directory" "$VIEW_COMPILED_PATH" "$VIEW_COMPILED_PATH/livewire"
chmod 2770 "$cache_directory" "$VIEW_COMPILED_PATH" "$VIEW_COMPILED_PATH/livewire"
setfacl -m "d:g:$FPM_GROUP:rwx,d:u:$(id -un):rwx" "$VIEW_COMPILED_PATH" "$VIEW_COMPILED_PATH/livewire"
export VIEW_COMPILED_PATH

cd "$RELEASE_DIR"

probe_runtime() {
  as_fpm "$PHP_BIN" -r '
    foreach (array_slice($argv, 1) as $directory) {
        try {
            $file = @tempnam($directory, ".fpm-probe-");
            if ($file === false) {
                throw new RuntimeException("PHP cannot create a temporary file");
            }
            try {
                if (dirname($file) !== realpath($directory)) {
                    throw new RuntimeException("PHP used a fallback temp directory");
                }
                if (file_put_contents($file, "runtime write check") === false || !rename($file, $file . ".renamed")) {
                    throw new RuntimeException("PHP cannot write and rename a runtime file");
                }
                $file .= ".renamed";
            } finally {
                unlink($file);
            }
        } catch (Throwable $exception) {
            fwrite(STDERR, "FPM runtime path {$directory}: {$exception->getMessage()}\n");
            exit(1);
        }
    }
  ' -- "$@"
}

verify_cache_paths() {
  "$PHP_BIN" -r '
    require "vendor/autoload.php";
    $app = require "bootstrap/app.php";
    (new Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables)->bootstrap($app);
    foreach (["Config", "Routes", "Events", "Packages", "Services"] as $name) {
        if (dirname($app->{"getCached" . $name . "Path"}()) !== $argv[1]) {
            fwrite(STDERR, "Laravel {$name} cache must stay in the release bootstrap/cache directory.\n");
            exit(1);
        }
    }
  ' -- "$cache_directory"
}

run_stage "Check PHP platform requirements" "$PHP_BIN" "$(command -v composer)" check-platform-reqs --no-dev
run_stage 'Verify release-local Laravel cache paths' verify_cache_paths
run_stage 'Check runtime write access as PHP-FPM user' probe_runtime \
  "${shared_runtime_directories[@]}" "$cache_directory" "$VIEW_COMPILED_PATH" "$VIEW_COMPILED_PATH/livewire"

# Laravel uses the caller's umask when publishing compiled files via rename.
umask 0007
run_stage "Discover packages" "$PHP_BIN" artisan package:discover --no-interaction
run_stage "Cache configuration" "$PHP_BIN" artisan config:cache --no-interaction
run_stage "Cache routes" "$PHP_BIN" artisan route:cache --no-interaction
run_stage "Compile Blade views" "$PHP_BIN" artisan view:cache -vvv --no-interaction || {
  status=$?
  "$PHP_BIN" artisan view:diagnose --no-interaction || true
  exit "$status"
}
mkdir -p "$VIEW_COMPILED_PATH/livewire"
chgrp "$FPM_GROUP" "$VIEW_COMPILED_PATH/livewire"
chmod 2770 "$VIEW_COMPILED_PATH/livewire"
setfacl -m "d:g:$FPM_GROUP:rwx,d:u:$(id -un):rwx" "$VIEW_COMPILED_PATH/livewire"
run_stage 'Verify cached configuration and compiled views as PHP-FPM user' as_fpm "$PHP_BIN" -r '
  require "vendor/autoload.php";
  $config = require $argv[1] . "/config.php";
  if (($config["view"]["compiled"] ?? null) !== $argv[1] . "/views" || ($config["app"]["debug"] ?? true)) {
      fwrite(STDERR, "The release has an invalid compiled view path or APP_DEBUG is enabled.\n");
      exit(1);
  }
  $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($argv[1], FilesystemIterator::SKIP_DOTS));
  foreach ($files as $file) {
      if (!$file->isReadable()) {
          fwrite(STDERR, "PHP-FPM cannot read {$file->getPathname()}\n");
          exit(1);
      }
  }
' -- "$cache_directory"
run_stage 'Recheck Livewire compiled directory after view:cache' probe_runtime "$VIEW_COMPILED_PATH/livewire"
umask 0022
run_stage "Link persistent uploads" "$PHP_BIN" artisan storage:link --no-interaction
[[ -L public/storage && "$(readlink -f public/storage)" == "$(readlink -f "$SHARED_DIR/storage/app/public")" ]] || {
  echo 'public/storage must point to persistent public uploads.' >&2
  exit 1
}

if [[ "${PREFLIGHT_ONLY:-0}" == 1 ]]; then
  echo "[$RELEASE_ID] Preflight completed in $RELEASE_DIR."
  cd "$APP_DIR"
  rm -rf -- "$RELEASE_DIR"
  exit 0
fi

# -----------------------------------------------------------------------------
# Database preparation. Every approved migration must support the live release.
# -----------------------------------------------------------------------------
if [[ -n "$PREVIOUS_RELEASE" ]]; then
  migration_status=0
  run_stage 'Check pending migrations before maintenance' "$PHP_BIN" artisan migrate:status --pending=42 --no-interaction || migration_status=$?
  if [[ "$migration_status" == 42 && "$MIGRATION_APPROVED_SHA" != "$EXPECTED_SHA" ]]; then
    echo 'Pending migrations require expand-contract approval for this exact commit.' >&2
    exit 1
  elif [[ "$migration_status" != 0 && "$migration_status" != 42 ]]; then
    exit "$migration_status"
  fi
elif [[ "$MIGRATION_APPROVED_SHA" != "$EXPECTED_SHA" ]]; then
  echo 'Initial deployment requires migration approval for this exact commit.' >&2
  exit 1
fi
run_stage "Run database migrations" "$PHP_BIN" artisan migrate --force --no-interaction
run_stage 'Check candidate through Nginx and PHP-FPM' full_health "$RELEASE_DIR" candidate

# -----------------------------------------------------------------------------
# Atomic release activation.
# -----------------------------------------------------------------------------
STAGE="Activate release"
echo "[$RELEASE_ID] $STAGE"
ln -s "$RELEASE_DIR" "$NEXT_LINK"
ACTIVATED=1
mv -Tf "$NEXT_LINK" "$CURRENT_LINK"

# Sanity check: current/storage must still resolve to shared/storage.
CURRENT_STORAGE="$(readlink -f "$CURRENT_LINK/storage")"
SHARED_STORAGE="$(readlink -f "$SHARED_DIR/storage")"

if [[ "$CURRENT_STORAGE" != "$SHARED_STORAGE" ]]; then
  echo "Activated release is not using shared storage."
  echo "Current storage: $CURRENT_STORAGE"
  echo "Shared storage:  $SHARED_STORAGE"
  exit 1
fi

run_stage 'Confirm the public origin serves the new release' full_health "$RELEASE_DIR" active
run_stage 'Restart queue and Reverb services' restart_services
run_stage 'Check queue execution and Reverb WebSocket' verify_services "$RELEASE_DIR"

trap - ERR INT TERM EXIT
rm -f "$ARCHIVE"

# -----------------------------------------------------------------------------
# Retain recent releases. Never delete the active or immediate previous release.
# -----------------------------------------------------------------------------
echo "Removing old releases (keeping the current and previous releases)"
mapfile -t old_releases < <(
  find "$RELEASES_DIR" \
    -mindepth 1 \
    -maxdepth 1 \
    -type d \
    -printf '%T@ %p\n' \
    | sort -nr \
    | tail -n +6 \
    | cut -d ' ' -f2-
)

for old_release in "${old_releases[@]}"; do
  [[ "$old_release" == "$RELEASES_DIR/"* \
    && "$old_release" != "$RELEASE_DIR" \
    && "$old_release" != "$PREVIOUS_RELEASE" ]] || continue

  rm -rf -- "$old_release" || echo "Could not prune $old_release" >&2
done

echo "Deployment completed: release=$RELEASE_ID commit=$EXPECTED_SHA previous=${PREVIOUS_RELEASE:-none}"
