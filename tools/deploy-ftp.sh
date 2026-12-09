#!/usr/bin/env bash

# Uploads a release to the server with lftp, as one archive.
#
# Usage: tools/deploy-ftp.sh [--dry-run] (--archive [<zip>] <script> | --cleanup <name> | --env-only)
#
# Environment:
#   FTP_HOST         required, with a scheme: ftp://HOST for explicit FTPS on
#                    port 21, ftps://HOST for implicit FTPS on port 990, or
#                    sftp://HOST. Plain FTP is refused: the upload carries the
#                    env file with the database password.
#   FTP_USER         required.
#   FTP_PASSWORD     required. lftp reads it from the environment, so it never
#                    appears on a command line.
#   FTP_REMOTE_DIR   optional. The installation directory on the server, the
#                    directory that holds public/, config/ and app/. Default /.
#   RELEASE_DIR      optional. The built release, default var/release. Only
#                    --env-only reads it.
#
# --archive [<zip>] <script> uploads the release as one archive, together with
# the prepared copy of tools/unpack.php that swaps it in (docs/08-deployment.md,
# section "Deployment with GitHub Actions"). lftp keeps the local name of a
# file, so the archive must be named release.zip and the script
# unpack-<32 hex>.php: the unpack script reads release.zip next to the
# installation and is called as public/<its name>. A rollback needs the script
# alone, so the archive is left out.
#
# --cleanup <name> removes release.zip and public/<name> again, after the
# unpack script has run. A file that is already gone does not fail the run:
# the script deletes itself after a successful run.
#
# --env-only uploads .env.local.php alone (docs/08-deployment.md, section 4):
# the pipeline renders it without the setup token and replaces the file on the
# server right after the migration. The compiled cache stays, a changed env
# file takes effect with the next request.
#
# --dry-run prints the command list without connecting. A real run needs lftp.
#
# Exit codes: 0 success, 1 on any error.

set -euo pipefail

name=${0##*/}
dry_run=false
mode=
values=()

usage() {
    sed -n '3,/^set -euo/p' "$0" | sed '$d' | sed -E 's/^# ?//'
}

fail() {
    printf '%s: %s\n' "$name" "$1" >&2
    exit 1
}

# lftp splits the -e argument at semicolons, and a double quote ends a quoted
# path, so backslashes and double quotes in the paths need an escape.
escape() {
    local text=$1
    text=${text//\\/\\\\}
    printf '%s' "${text//\"/\\\"}"
}

while (($#)); do
    case $1 in
        --dry-run)
            dry_run=true
            shift
            ;;
        --archive | --cleanup | --env-only)
            if [[ -n $mode ]]; then
                fail "choose one of --archive, --cleanup or --env-only. See $name --help."
            fi
            mode=${1#--}
            shift
            values=()
            while [[ -n ${1:-} && $1 != --* ]]; do
                values+=("$1")
                shift
            done
            ;;
        -h | --help)
            usage
            exit 0
            ;;
        *)
            fail "unknown argument \"$1\". See $name --help."
            ;;
    esac
done

archive=
script=
cleanup=
case $mode in
    archive)
        if ((${#values[@]} == 2)); then
            archive=${values[0]}
            script=${values[1]}
        elif ((${#values[@]} == 1)); then
            script=${values[0]}
        else
            fail "--archive takes the script and, for a deployment, the archive before it: --archive [<zip>] <script>. See $name --help."
        fi
        for file in "${values[@]}"; do
            if [[ ! -f $file ]]; then
                fail "$file is not a file. Build and pack the release and prepare the script first, see docs/08-deployment.md."
            fi
        done
        ;;
    cleanup)
        if ((${#values[@]} != 1)); then
            fail "--cleanup takes the name of the script on the server: --cleanup <name>. See $name --help."
        fi
        cleanup=${values[0]}
        ;;
    env-only) ;;
    *)
        usage
        fail "choose one of --archive, --cleanup or --env-only."
        ;;
esac

for variable in FTP_HOST FTP_USER FTP_PASSWORD; do
    if [[ -z ${!variable:-} ]]; then
        fail "$variable is not set. See $name --help."
    fi
done

host=$FTP_HOST
case $host in
    ftp://* | ftps://* | sftp://*) ;;
    *) fail "FTP_HOST must start with ftp://, ftps:// or sftp://. Plain FTP does not protect the password and the env file." ;;
esac

remote_dir=${FTP_REMOTE_DIR:-/}
# Paths are joined with the installation directory without its trailing slashes.
# The root keeps its slash for put -O.
remote_root=$(printf '%s' "$remote_dir" | sed -E 's|^//+|/|; s|/+$||')
base=${remote_root:-/}
release_dir=${RELEASE_DIR:-var/release}
release_dir=${release_dir%/}
if [[ $mode == env-only ]]; then
    if [[ ! -d $release_dir ]]; then
        fail "RELEASE_DIR is not a directory: $release_dir. Build the release first, see docs/08-deployment.md, section \"Build the release\"."
    fi
    if [[ ! -f $release_dir/.env.local.php ]]; then
        fail "RELEASE_DIR has no .env.local.php: $release_dir. Build the release first."
    fi
fi

# Timeouts and retries are short so that an unreachable server fails the job in
# about half a minute instead of lftp's default of 5 minutes per attempt.
settings=('set net:timeout 30' 'set net:max-retries 3' 'set net:reconnect-interval-base 5' 'set net:reconnect-interval-max 30' 'set xfer:timeout 5m' 'set sftp:auto-confirm yes')

# FTPS from the first byte: lftp does not send the password before the server
# has accepted AUTH TLS, and the data connection is protected as well, because
# it carries the release with the env file. ftp://HOST with these settings is
# explicit FTPS on port 21, ftps://HOST is implicit FTPS on port 990.
case $host in
    ftp://* | ftps://*)
        settings+=('set ftp:ssl-force yes' 'set ftp:ssl-protect-data yes' 'set ftp:ssl-protect-list yes')
        ;;
esac

# The listing of the installation directory comes first, before a failed command
# stops lftp: the listing of an empty or of a missing directory must not fail
# the upload. The log shows what else is there.
commands=("${settings[@]}" "cls -1 -a \"$(escape "$remote_dir")\"")
case $mode in
    archive)
        commands+=('set cmd:fail-exit yes')
        if [[ -n $archive ]]; then
            commands+=("put -O \"$(escape "$base")\" \"$(escape "$archive")\"")
        fi
        commands+=("put -O \"$(escape "$remote_root/public")\" \"$(escape "$script")\"")
        ;;
    cleanup)
        # Without cmd:fail-exit, lftp goes on after a file that is already gone.
        commands+=("rm \"$(escape "$remote_root")/release.zip\"" "rm \"$(escape "$remote_root")/public/$(escape "$cleanup")\"")
        ;;
    env-only)
        # lftp copies the local mode to the server, and a copy of the release can
        # lose the mode of the env file, so the mode is set here and there.
        chmod 600 "$release_dir/.env.local.php"
        commands+=('set cmd:fail-exit yes' "put -O \"$(escape "$base")\" \"$(escape "$release_dir/.env.local.php")\"" "chmod 600 \"$(escape "$remote_root")/.env.local.php\"")
        ;;
esac
commands+=('quit')

if [[ $dry_run == true ]]; then
    printf 'Dry run: nothing is uploaded or removed.\n'
    printf '  LFTP_PASSWORD=<password> lftp --env-password -u %q %q -e\n' "$FTP_USER" "$host"
    for command in "${commands[@]}"; do
        printf '      %s\n' "$command"
    done
    case $mode in
        archive)
            if [[ -n $archive ]]; then
                megabytes=$(awk -v bytes="$(wc -c <"$archive")" 'BEGIN { printf "%.1f", bytes / 1048576 }')
                printf '  Upload: %s (%s MB) and %s to %s\n' "${archive##*/}" "$megabytes" "${script##*/}" "$remote_dir"
            else
                printf '  Upload: %s to %s/public\n' "${script##*/}" "$remote_dir"
            fi
            ;;
        cleanup)
            printf '  Remove: release.zip and public/%s on %s\n' "$cleanup" "$remote_dir"
            ;;
        env-only)
            printf '  Upload: .env.local.php to %s\n' "$remote_dir"
            ;;
    esac
    exit 0
fi

if ! command -v lftp >/dev/null; then
    fail "lftp is not installed. On Debian and Ubuntu: apt-get install -y lftp"
fi

lftp_commands=${commands[0]}
for command in "${commands[@]:1}"; do
    lftp_commands+="; $command"
done
# Every transferred file gets a line with the time, so that the log of the job
# shows how long the server takes for the archive.
LFTP_PASSWORD="$FTP_PASSWORD" lftp --env-password -u "$FTP_USER" "$host" -e "$lftp_commands" </dev/null 2>&1 |
    while IFS= read -r line; do
        printf '%s %s\n' "$(date -u +%H:%M:%S)" "$line"
    done ||
    fail "lftp failed. See its output above."

case $mode in
    archive)
        if [[ -n $archive ]]; then
            printf 'Uploaded %s and %s to %s.\n' "${archive##*/}" "${script##*/}" "$remote_dir"
        else
            printf 'Uploaded %s to %s/public.\n' "${script##*/}" "$remote_dir"
        fi
        ;;
    cleanup)
        printf 'Removed release.zip and public/%s on %s.\n' "$cleanup" "$remote_dir"
        ;;
    env-only)
        printf 'Uploaded .env.local.php to %s.\n' "$remote_dir"
        ;;
esac
