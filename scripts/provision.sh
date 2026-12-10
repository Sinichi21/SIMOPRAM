#!/usr/bin/env bash
set -euo pipefail

[[ "$(id -u)" == 0 ]] || { echo 'Run provisioning as root.' >&2; exit 1; }
script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
app_dir="${APP_DIR:-/var/www/simopram}"
deploy_user="${DEPLOY_USER:-simopram-deploy}"
server_name="${SERVER_NAME:?Set SERVER_NAME to the Nginx hostname}"
[[ "$app_dir" =~ ^/var/www/[a-zA-Z0-9_-]+$ && "$deploy_user" =~ ^[a-z_][a-z0-9_-]*$ &&
   "$server_name" =~ ^[a-zA-Z0-9.-]+$ ]] || exit 1

for command_name in nginx setfacl visudo php8.3 composer curl python3 flock; do
  command -v "$command_name" >/dev/null || { echo "Missing runtime command: $command_name" >&2; exit 1; }
done
for extension in pdo_mysql redis mbstring intl gd zip pcntl; do
  php8.3 -r 'exit(extension_loaded($argv[1]) ? 0 : 1);' "$extension" ||
    { echo "Missing PHP extension: $extension" >&2; exit 1; }
done

id "$deploy_user" >/dev/null 2>&1 || useradd --create-home --shell /bin/bash "$deploy_user"
[[ "$(id -u "$deploy_user")" != 0 && "$deploy_user" != www-data ]] || exit 1
usermod -aG www-data "$deploy_user"

for directory in "$app_dir" "$app_dir/releases" "$app_dir/shared" "$app_dir/incoming"; do
  [[ ! -L "$directory" ]] || { echo "Expected a provisioned directory: $directory" >&2; exit 1; }
done
install -d -o "$deploy_user" -g www-data -m 2755 "$app_dir" "$app_dir/releases"
install -d -o "$deploy_user" -g www-data -m 0700 "$app_dir/incoming"
install -d -o "$deploy_user" -g www-data -m 2750 "$app_dir/shared"
for path in storage storage/app storage/app/private storage/app/private/journal-uploads \
  storage/app/private/livewire-tmp storage/app/private/temporary-file-reviews storage/app/public storage/app/public/journals \
  storage/framework storage/framework/cache storage/framework/cache/data \
  storage/framework/sessions storage/fonts storage/logs; do
  directory="$app_dir/shared/$path"
  if [[ ! -d "$directory" ]]; then
    install -d -o "$deploy_user" -g www-data -m 2770 "$directory"
  fi
  setfacl -m "u:$deploy_user:rwx,g:www-data:rwx,d:u:$deploy_user:rwx,d:g:www-data:rwx" "$directory"
done
if [[ ! -e "$app_dir/shared/.env" ]]; then
  install -o "$deploy_user" -g www-data -m 0640 "$script_dir/../deploy/env.staging.example" "$app_dir/shared/.env"
fi

for unit in queue reverb; do
  case "$unit" in
    queue) arguments='queue:work --sleep=2 --timeout=60 --tries=3' ;;
    reverb) arguments='reverb:start --host=127.0.0.1' ;;
  esac
  cat > "/etc/systemd/system/simopram-$unit.service" <<UNIT
[Unit]
Description=SIMOPRAM $unit
After=network.target
ConditionPathExists=$app_dir/current/artisan

[Service]
User=www-data
Group=www-data
WorkingDirectory=$app_dir/current
ExecStart=/usr/bin/php8.3 $app_dir/current/artisan $arguments
Restart=always
RestartSec=2
TimeoutStopSec=75
UMask=0007
NoNewPrivileges=true

[Install]
WantedBy=multi-user.target
UNIT
done

sudoers="$(mktemp)"
trap 'rm -f -- "$sudoers"' EXIT
printf '%s ALL=(www-data:www-data) NOPASSWD: /usr/bin/php8.3 -r *\n' "$deploy_user" > "$sudoers"
printf '%s ALL=(root) NOPASSWD: /usr/bin/systemctl restart simopram-queue.service simopram-reverb.service, /usr/bin/systemctl stop simopram-queue.service simopram-reverb.service\n' "$deploy_user" >> "$sudoers"
visudo -cf "$sudoers"
install -m 0440 "$sudoers" /etc/sudoers.d/simopram-deploy

sed "s|/var/www/simopram|$app_dir|g" "$script_dir/../deploy/nginx-candidate.conf" > /etc/nginx/conf.d/simopram-candidate.conf
if [[ ! -e /etc/nginx/sites-available/simopram ]]; then
  sed -e "s|/var/www/simopram|$app_dir|g" -e "s|staging.simpram.example.com|$server_name|g" \
    "$script_dir/../deploy/nginx-simopram.conf" > /etc/nginx/sites-available/simopram
fi
ln -sfn /etc/nginx/sites-available/simopram /etc/nginx/sites-enabled/simopram
nginx -t
systemctl daemon-reload
systemctl enable simopram-queue.service simopram-reverb.service
systemctl reload nginx
