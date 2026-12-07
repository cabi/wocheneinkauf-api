#!/usr/bin/env bash

# Uploads a release to the server with lftp. The mirror command is the one from
# docs/08-deployment.md, section "Upload by hand".
#
# Usage: tools/deploy-ftp.sh [--dry-run]
#
# Environment:
#   FTP_HOST         required. ftp://HOST, ftps://HOST or sftp://HOST. A host
#                    without a scheme is reached over plain FTP.
#   FTP_USER         required.
#   FTP_PASSWORD     required. lftp reads it from the environment, so it never
#                    appears on a command line.
#   FTP_REMOTE_DIR   optional. The installation directory on the server, the
#                    directory that holds public/, config/ and app/. Default /.
#   RELEASE_DIR      optional. The release to upload, default var/release.
#
# The upload replaces the files in FTP_REMOTE_DIR, so the directory is usually
# the one the document root points into. After the upload, the script deletes
# var/cache/prod there: the compiled cache belongs to the files of the previous
# release. The first request builds the cache again.
# --dry-run prints the command and the number and size of the files, without
# connecting. The script needs lftp for a real run and GNU find in both cases.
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

for variable in FTP_HOST FTP_USER FTP_PASSWORD; do
    if [[ -z "${!variable:-}" ]]; then
        fail "$variable is not set. See $name --help."
    fi
done

host=$FTP_HOST
if [[ $host != *://* ]]; then
    host="ftp://$host"
fi
case "$host" in
    ftp://* | ftps://* | sftp://*) ;;
    *) fail "FTP_HOST must start with ftp://, ftps:// or sftp://." ;;
esac

remote_dir=${FTP_REMOTE_DIR:-/}
release_dir=${RELEASE_DIR:-var/release}
release_dir=${release_dir%/}
if [[ ! -d $release_dir ]]; then
    fail "RELEASE_DIR is not a directory: $release_dir. Build the release first, see docs/08-deployment.md, section \"Build the release\"."
fi

# Timeouts and retries are short so that an unreachable server fails the job in
# about half a minute instead of lftp's default of 5 minutes per attempt.
settings=(
    'set cmd:fail-exit yes'
    'set net:timeout 30'
    'set net:max-retries 3'
    'set net:reconnect-interval-base 5'
    'set net:reconnect-interval-max 30'
    'set xfer:timeout 5m'
    'set sftp:auto-confirm yes'
)
# lftp splits the -e argument at semicolons, and a double quote ends a quoted
# path, so backslashes and double quotes in the paths need an escape.
escape() {
    local text=$1
    text=${text//\\/\\\\}
    printf '%s' "${text//\"/\\\"}"
}
mirror="mirror -R --delete --exclude var/cache/ --exclude var/images/ --exclude var/log/ -- \"$(escape "$release_dir")\" \"$(escape "$remote_dir")\""
# The cache goes after the upload, so that the previous release keeps its cache
# while its files are replaced.
remove_cache="rm -rf \"$(escape "$remote_dir")/var/cache/prod\""
commands=()
for setting in "${settings[@]}"; do
    commands+=("$setting")
done
commands+=("$mirror" "$remove_cache" 'quit')

if [[ $dry_run == true ]]; then
    printf 'Dry run: nothing is uploaded.\n'
    printf '  LFTP_PASSWORD=****** lftp --env-password -u %q %q -e\n' "$FTP_USER" "$host"
    for command in "${commands[@]}"; do
        printf '      %s\n' "$command"
    done
    find "$release_dir" -type f \
        ! -path '*/var/cache/*' ! -path '*/var/images/*' ! -path '*/var/log/*' -printf '%s\n' |
        awk '{ total += $1; files++ } END { printf "  Upload: %d files, %.1f MB from %s to %s\n", files, total / 1048576, release_dir, remote_dir }' \
            release_dir="$release_dir" remote_dir="$remote_dir"
    exit 0
fi

if ! command -v lftp >/dev/null; then
    fail "lftp is not installed. On Debian and Ubuntu: apt-get install -y lftp"
fi

# build-release.php writes the env file with mode 0600. A copy of the release can
# lose that mode, and lftp copies the local mode to the server, so set it again.
if [[ -f $release_dir/.env.local.php ]]; then
    chmod 600 "$release_dir/.env.local.php"
fi

lftp_commands=${commands[0]}
for command in "${commands[@]:1}"; do
    lftp_commands+="; $command"
done
LFTP_PASSWORD=$FTP_PASSWORD lftp --env-password -u "$FTP_USER" "$host" -e "$lftp_commands" </dev/null ||
    fail "the upload failed. See the lftp output above."

printf 'Uploaded %s to %s.\n' "$release_dir" "$remote_dir"
