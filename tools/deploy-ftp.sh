#!/usr/bin/env bash

# Uploads a release to the server with lftp. The mirror commands are the ones from
# docs/08-deployment.md, section "Upload by hand".
#
# Usage: tools/deploy-ftp.sh [--dry-run] [--env-only]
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
#   RELEASE_DIR      optional. The release to upload, default var/release.
#
# The password file of the web client (.htpasswd in the release root, written by
# tools/build-release.php) is uploaded before public/, whose .htaccess refers to
# it: Apache answers 500 for the web client while the file is missing. It gets
# mode 644 on the server. --env-only uploads the env file alone.
#
# The upload replaces the top-level entries of the release in FTP_REMOTE_DIR:
# every directory is mirrored with --delete, every file is put. Everything else
# in FTP_REMOTE_DIR stays, such as logs/ or .well-known/, so FTP_REMOTE_DIR can
# be the root of the FTP account. Top-level entries of an earlier release that
# the new release no longer has stay as well: remove them by hand. After the
# upload, the script deletes var/cache/prod there, because the compiled cache
# belongs to the files of the previous release. The first request builds the
# cache again.
# --dry-run prints the command list with the file count and size, without
# connecting. A real run needs lftp, both need GNU find.
# --env-only uploads .env.local.php alone and leaves the compiled cache: the
# pipeline uses it right after the migration, to replace the setup token by an
# empty one.
#
# Exit codes: 0 success, 1 on any error.

set -euo pipefail

name=${0##*/}
dry_run=false
env_only=false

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
        --dry-run) dry_run=true ;;
        --env-only) env_only=true ;;
        -h | --help)
            usage
            exit 0
            ;;
        *)
            fail "unknown argument \"$1\". See $name --help."
            ;;
    esac
    shift
done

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
if [[ ! -d $release_dir ]]; then
    fail "RELEASE_DIR is not a directory: $release_dir. Build the release first, see docs/08-deployment.md, section \"Build the release\"."
fi

# The top-level entries of the release, dotfiles included, in name order.
shopt -s nullglob dotglob
entries=("$release_dir"/*)
# --env-only uploads the env file alone (docs/08-deployment.md, section 4):
# the pipeline renders it without the setup token and replaces the file on the
# server right after the migration. The compiled cache stays, a changed env
# file takes effect with the next request.
if [[ $env_only == true ]]; then
    if [[ ! -f $release_dir/.env.local.php ]]; then
        fail "RELEASE_DIR has no .env.local.php: $release_dir. Build the release first."
    fi
    entries=("$release_dir/.env.local.php")
fi
if ((${#entries[@]} == 0)); then
    fail "RELEASE_DIR is empty: $release_dir. Build the release first, see docs/08-deployment.md, section \"Build the release\"."
fi
for entry in "${entries[@]}"; do
    if [[ ! -d $entry && ! -f $entry ]]; then
        fail "RELEASE_DIR has an entry that is neither a file nor a directory: $entry."
    fi
done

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
commands=("${settings[@]}" "cls -1 -a \"$(escape "$remote_dir")\"" 'set cmd:fail-exit yes')

# lftp matches an exclude pattern against the path below the mirrored directory,
# as a regular expression that may match anywhere, with a slash after the name
# of a directory. The anchored patterns name exactly the three directories. They
# belong to the mirror of var alone: on a mirror from the release root the paths
# read var/cache/ and so on, and the patterns would not match.
#
# Without --upload-older, lftp skips a file that is older than its copy on the
# server and has the same size, whatever its content. A release can hold such
# files, for example the vendor/ files, and a rollback uploads older files on
# purpose. Files with the same size and the same modification time are still
# skipped, as with every mirror.
#
# Directories first, public/ as the last one. A missing installation directory
# is created by the first mirror, so the files land in a directory that exists,
# and public/, whose .htaccess refers to the password file of the web client, is
# mirrored only after that file is in place.
for entry in "${entries[@]}"; do
    if [[ -d $entry && ${entry##*/} != public ]]; then
        mirror='mirror -R --delete --upload-older -v'
        if [[ ${entry##*/} == var ]]; then
            mirror+=" --exclude '^cache/$' --exclude '^images/$' --exclude '^log/$'"
        fi
        commands+=("$mirror -- \"$(escape "$entry")\" \"$(escape "$remote_root/${entry##*/}")\"")
    fi
done
if [[ $env_only == false && -d $release_dir/public ]]; then
    if [[ -f $release_dir/.htpasswd ]]; then
        chmod 644 "$release_dir/.htpasswd"
        commands+=("put -O \"$(escape "$base")\" \"$(escape "$release_dir/.htpasswd")\"" "chmod 644 \"$(escape "$remote_root")/.htpasswd\"")
    fi
    commands+=("mirror -R --delete --upload-older -v -- \"$(escape "$release_dir/public")\" \"$(escape "$remote_root/public")\"")
fi
for entry in "${entries[@]}"; do
    if [[ -f $entry && ${entry##*/} != .htpasswd ]]; then
        commands+=("put -O \"$(escape "$base")\" \"$(escape "$entry")\"")
    fi
done

# A copy of the release can lose the mode of the env file, and lftp copies the
# local mode to the server, so the mode is set here and there.
if [[ -f $release_dir/.env.local.php ]]; then
    chmod 600 "$release_dir/.env.local.php"
    commands+=("chmod 600 \"$(escape "$remote_root")/.env.local.php\"")
fi
if [[ $env_only == false ]]; then
    commands+=("rm -rf \"$(escape "$remote_root")/var/cache/prod\"")
fi
commands+=('quit')

if [[ $dry_run == true ]]; then
    printf 'Dry run: nothing is uploaded.\n'
    printf '  LFTP_PASSWORD=****** lftp --env-password -u %q %q -e\n' "$FTP_USER" "$host"
    for command in "${commands[@]}"; do
        printf '      %s\n' "$command"
    done
    if [[ $env_only == true ]]; then
        printf '  Upload: .env.local.php to %s\n' "$remote_dir"
    else
        find "$release_dir" \( -path "$release_dir/var/cache/*" -o -path "$release_dir/var/images/*" -o -path "$release_dir/var/log/*" \) -prune -o -type f -printf '%s\n' |
            awk '{ total += $1; files++ } END { printf "  Upload: %d files, %.1f MB from %s to %s\n", files, total / 1048576, release_dir, remote_dir }' release_dir="$release_dir" remote_dir="$remote_dir"
    fi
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
# shows how far the upload is and how long the server takes for a file.
LFTP_PASSWORD="$FTP_PASSWORD" lftp --env-password -u "$FTP_USER" "$host" -e "$lftp_commands" </dev/null 2>&1 |
    while IFS= read -r line; do
        printf '%s %s\n' "$(date -u +%H:%M:%S)" "$line"
    done ||
    fail "the upload failed. See the lftp output above."
printf 'Uploaded %s to %s.\n' "$release_dir" "$remote_dir"
