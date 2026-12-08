#!/usr/bin/env bash
set -euo pipefail

script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
fixture="$(mktemp -d)"
trap 'rm -rf -- "$fixture"' EXIT

cat > "$fixture/curl" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
[[ " $* " == *' --noproxy * '* ]]
[[ "${*: -1}" == http://127.0.0.1:9083/_deploy/runtime ]]
while (( $# )); do
  case "$1" in
    --dump-header) headers="$2"; shift ;;
    --output) body="$2"; shift ;;
  esac
  shift
done
printf 'HTTP/1.1 %s\r\n' "$PROBE_STATUS" > "$headers"
if [[ -n "$PROBE_PDF_HEADER" ]]; then
  printf 'x-simopram-pdf: %s\r\n' "$PROBE_PDF_HEADER" >> "$headers"
fi
printf '\r\n' >> "$headers"
printf '%s' "$PROBE_RELEASE" > "$body"
printf '%s' "$PROBE_STATUS"
SH
chmod +x "$fixture/curl"

check() {
  PATH="$fixture:$PATH" PROBE_STATUS="$1" PROBE_PDF_HEADER="$2" PROBE_RELEASE="$3" \
    bash "$script_dir/http-health.sh" "$fixture/acceptance-1" http://simopram-ci.test runtime
}

reject() {
  local output
  if output="$(check "$1" "$2" "$3" 2>&1)"; then
    echo "Runtime probe unexpectedly accepted invalid response." >&2
    exit 1
  fi
  grep -Fq "$4" <<< "$output" || { printf '%s\n' "$output" >&2; exit 1; }
}

check 200 rendered acceptance-1
reject 503 rendered acceptance-1 'Expected HTTP 200, received 503'
reject 200 '' acceptance-1 'Expected X-Simopram-PDF: rendered, received missing'
reject 200 rendered:invalid acceptance-1 'received an unexpected value'
reject 200 rendered acceptance-2 'expected acceptance-1, received acceptance-2'
reject 200 '' rendered 'Expected X-Simopram-PDF: rendered, received missing'
echo 'PASS: PDF runtime HTTP status, header, and release identity'
