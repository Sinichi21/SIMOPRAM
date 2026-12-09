#!/usr/bin/env bash
set -euo pipefail

archive="$(realpath "${1:?Pass the CI artifact}")"
[[ "${GITHUB_ACTIONS:-}" == true && "${RUNNER_ENVIRONMENT:-}" == github-hosted && -n "${RUNNER_TEMP:-}" ]] ||
  { echo 'This test provisions a disposable GitHub-hosted runner.' >&2; exit 1; }
app=/var/www/simopram-ci
origin=http://simopram-ci.test
revision="$(git rev-parse HEAD)"
fixture="$(mktemp -d "$RUNNER_TEMP/simopram-runtime-XXXXXX")"
trap 'rm -rf -- "$fixture"' EXIT
sudo env APP_DIR="$app" SERVER_NAME=simopram-ci.test bash scripts/provision.sh
mysql_ci() { MYSQL_PWD=root mysql -u root "$@"; }
mysql_ci <<'SQL'
CREATE DATABASE simopram_deploy_ci;
CREATE USER 'simopram_ci'@'127.0.0.1' IDENTIFIED BY 'isolated-runner';
GRANT ALL ON simopram_deploy_ci.* TO 'simopram_ci'@'127.0.0.1';
SQL
sudo tee "$app/shared/.env" >/dev/null <<ENV
APP_NAME=SIMPRAM
APP_ENV=staging
APP_URL=$origin
APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=
APP_DEBUG=false
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_DATABASE=simopram_deploy_ci
DB_USERNAME=simopram_ci
DB_PASSWORD=isolated-runner
REDIS_CLIENT=phpredis
CACHE_STORE=redis
SESSION_DRIVER=redis
QUEUE_CONNECTION=redis
MAIL_MAILER=array
DEPLOY_SMOKE_USER_ID=1
BROADCAST_CONNECTION=reverb
REVERB_APP_ID=ci
REVERB_APP_KEY=ci-key
REVERB_APP_SECRET=ci-secret
REVERB_HOST=simopram-ci.test
REVERB_SCHEME=http
REVERB_PORT=80
REVERB_ALLOWED_ORIGINS=simopram-ci.test
ENV
tar -xzf "$archive" -C "$fixture"
ln -s "$app/shared/.env" "$fixture/.env"
ln -s "$app/shared/storage" "$fixture/storage"
sudo -u simopram-deploy cp "$app/shared/.env" "$app/shared/integration-preserve"
sudo -u simopram-deploy touch "$app/shared/storage/app/private/preserved-upload"
(
  cd "$fixture"
  # The isolated fixture reads the same values as the FPM and worker processes.
  sudo -u simopram-deploy cat "$app/shared/.env" > "$fixture/fixture.env"
  rm .env
  mv fixture.env .env
  mkdir -p storage-local/framework/views storage-local/logs
  rm storage
  ln -s storage-local storage
  php8.3 artisan migrate --force --no-interaction
  php8.3 artisan tinker --no-interaction --execute '
      App\Models\User::create(["name" => "Deployment Probe", "email" => "smoke@simopram-ci.test", "is_active" => true, "password" => Illuminate\Support\Str::random(64)]);
  '
)

deploy() {
  local release=$1 artifact=${2:-$archive} hash
  hash="$(sha256sum "$artifact" | cut -d ' ' -f1)" || return 1
  sudo install -o simopram-deploy -g www-data -m 0600 "$artifact" "$app/incoming/$release.tar.gz" || return 1
  sudo -Hu simopram-deploy env APP_DIR="$app" ARCHIVE="$app/incoming/$release.tar.gz" RELEASE_ID="$release" \
    HEALTH_BASE_URL="$origin" EXPECTED_SHA="$revision" EXPECTED_ARCHIVE_HASH="$hash" \
    MIGRATION_APPROVED_SHA="${APPROVAL:-}" bash -s < scripts/deploy.sh
}

expect_failed_deploy() {
  local release="$1" artifact="$2" log="$3" expected
  shift 3
  if deploy "$release" "$artifact" > "$log" 2>&1; then
    echo "[$release] Expected deployment to fail." >&2
    cat "$log" >&2
    return 1
  fi
  for expected in "$@"; do
    if ! grep -F -- "$expected" "$log"; then
      echo "[$release] Missing expected diagnostic: $expected" >&2
      cat "$log" >&2
      return 1
    fi
  done
}

expect_current() {
  local expected="$1" actual
  actual="$(readlink "$app/current")" || {
    echo "Expected current to be a symlink to $expected." >&2
    return 1
  }
  if [[ "$actual" != "$expected" ]]; then
    echo "Expected current to point to $expected, received $actual." >&2
    return 1
  fi
}

assert_pdf_runtime() {
  local release="$1" actual expected
  bash scripts/http-health.sh "$app/releases/$release" "$origin" runtime

  echo "[$release] Check canonical shared font directory as www-data"
  actual="$(sudo -u www-data realpath -e "$app/current/storage/fonts")" || {
    echo "[$release] www-data cannot resolve $app/current/storage/fonts." >&2
    return 1
  }
  expected="$(sudo -u www-data realpath -e "$app/shared/storage/fonts")" || {
    echo "[$release] www-data cannot resolve $app/shared/storage/fonts." >&2
    return 1
  }
  if [[ "$actual" != "$expected" ]]; then
    echo "[$release] Shared font path mismatch (expected $expected, received $actual)." >&2
    return 1
  fi

  echo "[$release] Check font cache permission for www-data and simopram-deploy"
  local runtime_user
  for runtime_user in www-data simopram-deploy; do
    if ! sudo -u "$runtime_user" test -w "$actual"; then
      echo "[$release] Expected $runtime_user to have write access to $actual, but access was denied." >&2
      return 1
    fi
  done
}

APPROVAL="$revision" deploy acceptance-1
echo '[acceptance-1] Verify canonical font path is private to runtime users'
if sudo -u nobody readlink -f "$app/current/storage/fonts" >/dev/null 2>&1; then
  echo '[acceptance-1] An unrelated local user unexpectedly resolved the shared font cache.' >&2
  exit 1
fi
assert_pdf_runtime acceptance-1
echo '[acceptance-1] Check that the public origin denies the internal PDF probe'
public_status="$(curl --silent --show-error --max-time 20 --noproxy '*' --connect-to '::127.0.0.1:' \
  --output /dev/null --write-out '%{http_code}' "$origin/_deploy/runtime")" || {
  echo '[acceptance-1] Public origin request failed while checking the internal probe.' >&2
  exit 1
}
[[ "$public_status" == 404 ]] || {
  echo "[acceptance-1] Public runtime probe expected HTTP 404, received $public_status." >&2
  exit 1
}
sudo -u www-data touch "$app/shared/storage/fonts/.acceptance-persist"
deploy acceptance-1
assert_pdf_runtime acceptance-1
printf '\n<!-- deployment acceptance Blade change -->\n' >> "$fixture/resources/views/landing/index.blade.php"
printf '\n/* deployment acceptance frontend change */\n' >> "$(find "$fixture/public/build/assets" -name '*.css' -print -quit)"
package_variant() {
  tar -czf "$fixture.$1.tar.gz" -C "$fixture" --exclude='.env' --exclude='storage*' --exclude='*.log' --exclude='bootstrap/cache/*.php' .
}
package_variant blade
trap 'rm -rf -- "$fixture"; rm -f -- "$fixture".*.tar.gz' EXIT
deploy acceptance-2 "$fixture.blade.tar.gz"
assert_pdf_runtime acceptance-2
sudo -u www-data test -x "$app/current"

cat > "$fixture/database/migrations/2099_01_01_000000_add_deployment_probe_table.php" <<'PHP'
<?php

return new class extends Illuminate\Database\Migrations\Migration
{
    public function up(): void
    {
        Illuminate\Support\Facades\Schema::create('deployment_acceptance_probe', function (Illuminate\Database\Schema\Blueprint $table): void {
            $table->id();
        });
    }
};
PHP
printf '\n// Deployment acceptance backend edit.\n' >> "$fixture/app/Services/BlogService.php"
printf '\n<!-- deployment acceptance Livewire change -->\n' >> "$fixture/resources/views/livewire/dashboard/index.blade.php"
package_variant migration
if deploy migration-unapproved "$fixture.migration.tar.gz"; then exit 1; fi
[[ "$(readlink "$app/current")" == "$app/releases/acceptance-2" ]]
APPROVAL="$revision" deploy acceptance-3 "$fixture.migration.tar.gz"
assert_pdf_runtime acceptance-3
mysql_ci -N simopram_deploy_ci -e "SHOW TABLES LIKE 'deployment_acceptance_probe'" | grep -Fx deployment_acceptance_probe

with_fpm_write_denied() (
  local directory="$1" backup="$2"
  shift 2
  sudo getfacl -p -- "$directory" > "$backup"
  trap '
    status=$?
    if ! sudo setfacl --restore="$backup"; then
      echo "Failed to restore original ACL for $directory." >&2
      exit 1
    fi
    exit "$status"
  ' EXIT
  trap 'exit 130' INT
  trap 'exit 143' TERM
  sudo setfacl -m u:www-data:rx "$directory"
  if sudo -u www-data test -w "$directory"; then
    echo "Expected www-data write access to be denied for $directory." >&2
    exit 1
  fi
  "$@"
)

with_fpm_write_denied "$app/shared/storage/app/private/journal-uploads" "$fixture/journal.acl" \
  expect_failed_deploy denied-cache "$archive" "$fixture/permission.log" \
    'Failed during Check runtime write access as PHP-FPM user' 'PHP used a fallback temp directory'
expect_current "$app/releases/acceptance-3"

assert_font_permission_failure() {
  local status
  expect_failed_deploy denied-font-cache "$archive" "$fixture/font-permission.log" \
    '[denied-font-cache] Verify current release HTTP health' 'Expected HTTP 200, received 503 for http://127.0.0.1:9083/_deploy/runtime'
  status="$(curl --silent --show-error --max-time 20 --noproxy '*' \
    -H 'Host: simopram-ci.test' -H 'X-Simopram-Release: current' \
    --output "$fixture/font-probe.body" --write-out '%{http_code}' http://127.0.0.1:9083/_deploy/runtime)" || {
    echo 'Could not reach the active PDF probe while font cache write access was denied.' >&2
    cat "$fixture/font-permission.log" >&2
    return 1
  }
  if [[ "$status" != 503 ]] || ! grep -Fxq 'Deploy probe failed at DomPDF runtime' "$fixture/font-probe.body"; then
    echo "Expected the active PDF probe to fail at DomPDF runtime with HTTP 503, received HTTP $status." >&2
    cat "$fixture/font-permission.log" >&2
    return 1
  fi
  expect_current "$app/releases/acceptance-3" || {
    cat "$fixture/font-permission.log" >&2
    return 1
  }
}

font_directory="$app/shared/storage/fonts"
with_fpm_write_denied "$font_directory" "$fixture/fonts.acl" assert_font_permission_failure
expect_current "$app/releases/acceptance-3"
assert_pdf_runtime acceptance-3

mv "$fixture/public/index.php" "$fixture/public/application.php"
cat > "$fixture/public/index.php" <<'PHP'
<?php
if (($_SERVER['SERVER_PORT'] ?? '') !== '9083') {
    http_response_code(500);
    exit;
}
require __DIR__.'/application.php';
PHP
package_variant failure
expect_failed_deploy rollback-probe "$fixture.failure.tar.gz" "$fixture/http-rollback.log" \
  'Failed during Confirm the public origin serves the new release' 'Restored release passed HTTP checks'
assert_pdf_runtime acceptance-3
echo '[acceptance-3] Check shared font cache persistence after rollback'
sudo -u www-data test -f "$app/current/storage/fonts/.acceptance-persist" || {
  echo '[acceptance-3] Font cache persistence marker is missing after rollback.' >&2
  exit 1
}
expect_current "$app/releases/acceptance-3"
sudo -u simopram-deploy cmp "$app/shared/.env" "$app/shared/integration-preserve"
sudo -u simopram-deploy test -f "$app/shared/storage/app/private/preserved-upload"

(
  exec 8<"$app/.deploy.lock"
  flock -n 8
  expect_failed_deploy concurrent-probe "$archive" "$fixture/concurrent.log" \
    'Another deployment holds the application lock.'
  expect_current "$app/releases/acceptance-3"
)

sed -i "s/!== '9083'/=== '9083'/" "$fixture/public/index.php"
package_variant candidate
expect_failed_deploy candidate-probe "$fixture.candidate.tar.gz" "$fixture/candidate.log" \
  'Failed during Check candidate through Nginx and PHP-FPM'
expect_current "$app/releases/acceptance-3"

mv "$fixture/public/application.php" "$fixture/public/index.php"
sudo mkdir -p /etc/systemd/system/simopram-queue.service.d
sudo tee /etc/systemd/system/simopram-queue.service.d/acceptance.conf >/dev/null <<UNIT
[Service]
ExecCondition=/usr/bin/test ! -f $app/current/.fail-queue
UNIT
sudo systemctl daemon-reload
touch "$fixture/.fail-queue"
package_variant queue
expect_failed_deploy queue-probe "$fixture.queue.tar.gz" "$fixture/queue-rollback.log" \
  'Failed during Check queue execution and Reverb WebSocket' 'Restored release passed HTTP checks'
expect_current "$app/releases/acceptance-3"
systemctl is-active --quiet simopram-queue.service || {
  echo 'Expected the queue service to be active after rollback.' >&2
  exit 1
}
assert_pdf_runtime acceptance-3
echo 'PASS: three consecutive releases, same-artifact rerun, expand migration approval, FPM permissions, lock, HTTP and queue rollback'
