#!/usr/bin/env bash
set -euo pipefail

release_dir="$1"
origin="${2%/}"
mode="$3"
host="${origin#*://}"
release="$(basename "$release_dir")"
temporary="$(mktemp -d)"
trap 'rm -rf -- "$temporary"' EXIT

public_origin="$origin"
public_options=(--connect-to '::127.0.0.1:')
internal_origin="http://127.0.0.1:9083"
selector=current
if [[ "$mode" == candidate ]]; then
  selector="$release"
  public_origin="$internal_origin"
  public_options=(-H "Host: $host" -H "X-Simopram-Release: $selector" -H "X-Simopram-Scheme: ${origin%%:*}")
fi

request() {
  local url="$1" output="$2" status
  shift 2
  if ! status="$(curl --silent --show-error --max-time 20 --noproxy '*' \
    --header 'Cache-Control: no-cache' --dump-header "$temporary/headers" \
    --output "$output" --write-out '%{http_code}' "$@" "$url")"; then
    echo "HTTP request failed for $url (expected status 200, received ${status:-none})." >&2
    return 1
  fi
  [[ "$status" == 200 ]] || { echo "Expected HTTP 200, received $status for $url." >&2; return 1; }
}

if [[ "$mode" == runtime ]]; then
  echo "[$release] Check PDF runtime HTTP status (expected 200)"
fi
request "$internal_origin/_deploy/runtime" "$temporary/runtime" -H "Host: $host" -H "X-Simopram-Release: $selector"
runtime_release="$(cat "$temporary/runtime")"
if [[ "$mode" == runtime ]]; then
  echo "[$release] Check PDF runtime response header (expected rendered)"
  pdf_header="$(awk 'tolower($0) ~ /^x-simopram-pdf:/ { sub(/^[^:]+:[[:blank:]]*/, ""); sub(/\r$/, ""); print }' "$temporary/headers")"
  if [[ "$pdf_header" != rendered ]]; then
    echo "Expected X-Simopram-PDF: rendered, received $([[ -z "$pdf_header" ]] && echo missing || echo 'an unexpected value')." >&2
    exit 1
  fi
  echo "[$release] Check expected PDF runtime release ID"
fi
if [[ "$runtime_release" != "$release" ]]; then
  if [[ ! "$runtime_release" =~ ^[a-zA-Z0-9_-]{1,100}$ ]]; then
    runtime_release='<invalid release ID>'
  fi
  echo "PHP-FPM served the wrong release (expected $release, received $runtime_release)." >&2
  exit 1
fi
if [[ "$mode" == runtime ]]; then
  exit 0
fi
request "$public_origin/deploy-release.txt" "$temporary/release" "${public_options[@]}"
[[ "$(cat "$temporary/release")" == "$release" ]] || { echo 'Nginx served the wrong release' >&2; exit 1; }
request "$public_origin/" "$temporary/landing" "${public_options[@]}"
grep -Fixq "X-Simopram-Release: $release" <(tr -d '\r' < "$temporary/headers") ||
  { echo 'Public PHP response came from a different release.' >&2; exit 1; }
grep -Fq 'simpram-app' "$temporary/landing"
grep -Fq '<main' "$temporary/landing"
request "$public_origin/login" "$temporary/login" "${public_options[@]}"
grep -Eq 'type="password"|name="password"' "$temporary/login"
grep -Fq 'data-test="login-button"' "$temporary/login"

python3 - "$release_dir/public/build/manifest.json" > "$temporary/assets" <<'PY'
import json
import re
import sys

with open(sys.argv[1]) as manifest:
    entries = json.load(manifest)
assets = {entry["file"] for entry in entries.values()}
assets.update(asset for entry in entries.values() for asset in entry.get("css", []))
if not any(entry.get("isEntry") for entry in entries.values()) or any(
    not re.fullmatch(r"assets/[A-Za-z0-9._-]+", asset) for asset in assets
):
    sys.exit("Invalid Vite entry paths")
print(*sorted(assets), sep="\n")
PY
while IFS= read -r asset; do
  request "$public_origin/build/$asset" "$temporary/asset" "${public_options[@]}"
  cmp "$temporary/asset" "$release_dir/public/build/$asset"
done < "$temporary/assets"
