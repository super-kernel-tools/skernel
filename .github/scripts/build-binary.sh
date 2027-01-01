#!/bin/sh
# Builds SKERNEL with SKERNEL, from the root of a clone, into the binary that its argument names. Stage 0, the released
# SKERNEL that STAGE0_VERSION and STAGE0_DIGEST pin for PLATFORM, serves the sources only as it serves any project: its
# Composer installs their dependencies on its managed PHP, and `skernel run` builds them and runs them from source, so
# that they package themselves, with their own generator and recipe, into stage 1.
# Stage 1 packages the same sources once more into stage 2, the binary that is checked and published. A packaging is
# not reproducible to the byte, so stages are compared by checking the binary, not by their bytes. VERSION, when set,
# is the version that the binary reports.
set -eu

binary=$1
root=$(pwd)
stages=$(mktemp -d)

case $binary in
    /*) ;;
    *) binary=$root/$binary ;;
esac

sha256() {
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum "$1" | cut -d ' ' -f 1
    else
        shasum -a 256 "$1" | cut -d ' ' -f 1
    fi
}

# Runs a stage's command and says how long it took.
stage() {
    name=$1
    shift
    echo "::group::$name"
    started=$(date +%s)
    "$@"
    echo "::endgroup::"
    echo "$name took $(($(date +%s) - started)) s."
}

# The package path is a setting of the project, so it goes into SKERNEL's own configuration file.
package_to() {
    printf '{"package": {"output": "%s"}}\n' "$1" >"$root/skernel.json"
}

stage0=$stages/skernel-stage0
curl --fail --location --silent --show-error --retry 3 --output "$stage0" \
    "https://github.com/super-kernel-tools/skernel/releases/download/$STAGE0_VERSION/skernel-$PLATFORM"
digest=sha256:$(sha256 "$stage0")
if [ "$digest" != "$STAGE0_DIGEST" ]; then
    echo "::error::SKERNEL $STAGE0_VERSION for $PLATFORM has the digest $digest instead of $STAGE0_DIGEST."
    exit 1
fi
chmod 0755 "$stage0"
"$stage0" --version

# The version is part of the lock's content hash, so the lock takes the new hash; its packages stay as committed.
if [ -n "${VERSION:-}" ]; then
    stage 'Set the version' sh -c '
        "$1" -n composer -- config version "$2"
        "$1" -n composer -- update --lock --no-install --no-progress
    ' sh "$stage0" "$VERSION"
fi

stage 'Install the dependencies with stage 0' "$stage0" -n composer -- install --no-dev --no-progress

package_to "$stages/skernel-stage1"
stage 'Package stage 1 from source with stage 0' "$stage0" run -- package
"$stages/skernel-stage1" --version

package_to "$binary"
stage 'Package stage 2 with stage 1' "$stages/skernel-stage1" package
"$binary" --version

rm -rf "$stages"
