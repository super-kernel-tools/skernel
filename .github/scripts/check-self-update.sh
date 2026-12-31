#!/bin/sh
# Lets an earlier release of SKERNEL replace itself with self-update on this machine and checks that it became the
# latest release. FROM names the earlier release, by default the newest one published before the latest; PLATFORM is
# the binary's platform, such as linux-x86_64. It reads only public releases; GH_TOKEN, when set, authorizes its own
# reads of the release API, never SKERNEL's. When self-update fails, it prints the API limit that SKERNEL's read without
# a token counts against, the one of this runner's address, and fails.
set -eu

api=https://api.github.com/repos/super-kernel-tools/skernel
work=$(mktemp -d)

cleanup() {
    rm -rf "$work"
}

trap cleanup EXIT

fail() {
    echo "$1" >&2
    exit 1
}

get() {
    if [ -n "${GH_TOKEN:-}" ]; then
        curl --fail --silent --show-error --location --retry 3 --header "Authorization: Bearer $GH_TOKEN" "$@"
    else
        curl --fail --silent --show-error --location --retry 3 "$@"
    fi
}

sha256() {
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum "$1" | cut -d ' ' -f 1
    else
        shasum -a 256 "$1" | cut -d ' ' -f 1
    fi
}

# Runs self-update and prints what it writes to STDOUT; when it fails, prints the API limit of this runner's address
# without a token, which a read of rate_limit does not count against, and fails.
self_update() {
    if ! output=$(skernel self-update); then
        [ -z "$output" ] || echo "$output"
        if limit=$(curl --fail --silent --show-error --location --retry 3 https://api.github.com/rate_limit); then
            echo "$limit" | jq --raw-output --arg address "this runner's address" '.resources.core
                | "The unauthenticated API limit of \($address): \(.remaining) of \(.limit) left until "
                + "\(.reset | strftime("%H:%M")) UTC."' >&2
        else
            echo "Unable to read the API limit of this runner's address." >&2
        fi
        fail 'self-update failed.'
    fi
    echo "$output"
}

# The digest that the release API reports for the platform's binary of a release.
digest() {
    get "$api/releases/tags/$1" | jq --raw-output --arg name "skernel-$PLATFORM" \
        '.assets[] | select(.name == $name) | .digest'
}

latest=$(get "$api/releases/latest" | jq --raw-output .tag_name)
from=${FROM:-}
if [ -z "$from" ]; then
    from=$(get "$api/releases?per_page=100" | jq --raw-output --arg latest "$latest" '
        [.[] | select(.draft == false and .tag_name != $latest)] | sort_by(.published_at) | last | .tag_name')
fi
[ "$from" != "$latest" ] || fail "$from is the latest release already; name an earlier one."
echo "Updating SKERNEL $from to the latest release, $latest, on $PLATFORM."

from_digest=$(digest "$from")
latest_digest=$(digest "$latest")
case $from_digest in sha256:*) ;; *) fail "The release $from reports no digest for skernel-$PLATFORM." ;; esac
case $latest_digest in sha256:*) ;; *) fail "The release $latest reports no digest for skernel-$PLATFORM." ;; esac

mkdir "$work/bin" "$work/home"
binary=$work/bin/skernel
get --output "$binary" "https://github.com/super-kernel-tools/skernel/releases/download/$from/skernel-$PLATFORM"
[ "sha256:$(sha256 "$binary")" = "$from_digest" ] || fail "The binary of $from does not have the digest $from_digest."
chmod 0755 "$binary"

PATH=$work/bin:$PATH
export PATH
export SKERNEL_HOME="$work/home"

# Only the downloaded binary may answer to the name.
found=$(
    IFS=:
    for directory in $PATH; do
        if [ -x "$directory/skernel" ]; then
            echo "$directory/skernel"
        fi
    done
)
[ "$found" = "$binary" ] || fail "Other programs named skernel are on the PATH: $found"

[ "$(skernel --version)" = "SKERNEL $from" ] || fail "The binary of $from reports $(skernel --version)."

self_update
echo "$output" | grep -qxF "SKERNEL updated to $latest." || fail "self-update did not report the update to $latest."

[ "$(skernel --version)" = "SKERNEL $latest" ] || fail "After self-update, $binary reports $(skernel --version)."
[ "sha256:$(sha256 "$binary")" = "$latest_digest" ] || fail "After self-update, $binary does not have the digest $latest_digest."
[ -x "$binary" ] || fail "After self-update, $binary is not executable."

self_update
echo "$output" | grep -qxF 'SKERNEL is up to date.' || fail 'A second self-update did not find SKERNEL up to date.'
[ "sha256:$(sha256 "$binary")" = "$latest_digest" ] || fail 'A second self-update changed the binary.'

echo "SKERNEL $from replaced itself with $latest on $PLATFORM."
