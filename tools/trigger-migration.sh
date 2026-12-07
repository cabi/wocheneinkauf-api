#!/usr/bin/env bash

# Triggers the database migration of a Wocheneinkauf server, the way
# `make release-stage` does it: POST {base}{prefix}/setup/migrate with the setup
# token, then GET {base}{prefix}/healthz. Run it after the upload of a release.
#
# Usage: tools/trigger-migration.sh [--dry-run]
#
# Environment:
#   WOCHENEINKAUF_BASE_URL     required. Scheme and host of the server, for
#                              example https://www.example.org, without a
#                              trailing slash.
#   WOCHENEINKAUF_API_PREFIX   optional. The API prefix of the server's env
#                              file, default /.
#   WOCHENEINKAUF_SETUP_TOKEN  required. The setup token of the server's env
#                              file.
#
# The token never appears on a command line: curl reads the request body from
# standard input. A failure prints the status and the body of the answer, with
# the token replaced by <token>.
#
# --dry-run prints both requests with the token masked, without sending them.
#
# Exit codes: 0 success, 1 on any error.

set -euo pipefail

name=${0##*/}
dry_run=false

usage() {
    sed -n '3,/^set -euo/p' "$0" | sed '$d' | sed -E 's/^# ?//'
}

fail() {
    printf '%s: %s\n' "$name" "$1" >&2
    exit 1
}

for argument in "$@"; do
    case "$argument" in
        --dry-run) dry_run=true ;;
        -h | --help)
            usage
            exit 0
            ;;
        *) fail "unknown argument \"$argument\". See $name --help." ;;
    esac
done

for variable in WOCHENEINKAUF_BASE_URL WOCHENEINKAUF_SETUP_TOKEN; do
    if [[ -z "${!variable:-}" ]]; then
        fail "$variable is not set. See $name --help."
    fi
done

base_url=$WOCHENEINKAUF_BASE_URL
while [[ $base_url == */ ]]; do
    base_url=${base_url%/}
done
if [[ $base_url != *://* ]]; then
    fail "WOCHENEINKAUF_BASE_URL must be the scheme and host of the server, for example https://www.example.org."
fi

# The server reads the prefix the same way, see SettingsFactory::normalizePrefix().
prefix=${WOCHENEINKAUF_API_PREFIX:-/}
prefix=${prefix#/}
prefix=${prefix%/}
if [[ -n $prefix ]]; then
    prefix="/$prefix"
fi

token=$WOCHENEINKAUF_SETUP_TOKEN
if [[ $token =~ [[:cntrl:]] ]]; then
    fail "WOCHENEINKAUF_SETUP_TOKEN contains control characters."
fi

migrate_url="$base_url$prefix/setup/migrate"
health_url="$base_url$prefix/healthz"

# JSON string of the token. Only the characters that JSON escapes need care,
# the check above keeps control characters out of the other escapes.
json=${token//\\/\\\\}
json=${json//\"/\\\"}
json=${json//$'\n'/\\n}
json=${json//$'\r'/\\r}
json=${json//$'\t'/\\t}
body='{"token":"'$json'"}'

tmp_dir=$(mktemp -d)
trap 'rm -rf "$tmp_dir"' EXIT
migrate_body_file="$tmp_dir/migrate"
health_body_file="$tmp_dir/health"

# request URL FILE [curl arguments...]
# Runs one request, stores the answer body in FILE and prints the status code.
request() {
    local url=$1 file=$2
    shift 2
    curl -sS --max-time 120 -o "$file" -w '%{http_code}' "$@" "$url"
}

# Prints the body of a file, with the token masked and cut to a readable length.
# The masks cover the token as it was sent and as it looks when an answer echoes
# the request body, plainly or inside its own JSON.
show_body() {
    local text double
    text=$(head -c 20000 "$1")
    double=${json//\\/\\\\}
    double=${double//\"/\\\"}
    text=${text//"$double"/<token>}
    text=${text//"$json"/<token>}
    text=${text//"$token"/<token>}
    printf '%s' "${text:0:2000}"
}

if [[ $dry_run == true ]]; then
    printf 'Dry run: nothing is sent.\n'
    printf "  curl -sS --max-time 120 -o %q -w '%%{http_code}' -X POST -H 'Content-Type: application/json' -d @- %q\n" "$migrate_body_file" "$migrate_url"
    printf '    body: {"token":"******"}\n'
    printf "  curl -sS --max-time 120 -o %q -w '%%{http_code}' %q\n" "$health_body_file" "$health_url"
    exit 0
fi

curl_status=0
status=$(printf '%s' "$body" | request "$migrate_url" "$migrate_body_file" -X POST -H 'Content-Type: application/json' -d @-) || curl_status=$?
if [[ $curl_status -ne 0 ]]; then
    fail "curl could not reach $migrate_url (curl exit code $curl_status). Is the server online, and does a trailing slash or prefix belong in WOCHENEINKAUF_BASE_URL?"
fi
if [[ $status != 200 ]]; then
    fail "POST $migrate_url answered $status: $(show_body "$migrate_body_file")"
fi
if ! grep -Eq '"ok"[[:space:]]*:[[:space:]]*true' "$migrate_body_file"; then
    fail "POST $migrate_url answered 200 without \"ok\": true: $(show_body "$migrate_body_file")"
fi
printf 'POST %s answered 200: %s\n' "$migrate_url" "$(show_body "$migrate_body_file")"

curl_status=0
status=$(request "$health_url" "$health_body_file" </dev/null) || curl_status=$?
if [[ $curl_status -ne 0 ]]; then
    fail "curl could not reach $health_url (curl exit code $curl_status). The migration is done, but the server did not answer."
fi
if [[ $status != 200 ]]; then
    fail "GET $health_url answered $status: $(show_body "$health_body_file"). The migration is done, but the server is not healthy."
fi
printf 'GET %s answered 200.\n' "$health_url"
