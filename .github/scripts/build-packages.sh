#!/bin/sh
# Builds the .deb and the .rpm package of the Linux binary that its argument names, beside it as
# skernel-<platform>.deb and skernel-<platform>.rpm, from the root of a clone. The binary must run on the machine,
# since it prints the completion scripts that the packages install. nFPM builds them; NFPM_VERSION and
# NFPM_DIGEST pin its release for the runner's architecture. VERSION, when set, is the release's SemVer version, which
# nFPM writes as the packages' version, such as 1.0.0~rc.23 for 1.0.0-rc.23; a pull request's packages are 0.0.0~dev.
set -eu

binary=$1
root=$(pwd)
work=$(mktemp -d)

# nFPM runs in another directory, so a relative argument is taken from the root of the clone first.
case $binary in
    /*) ;;
    *) binary=$root/$binary ;;
esac

case $PLATFORM in
    linux-x86_64)
        arch=amd64
        nfpm_arch=x86_64
        ;;
    linux-aarch64)
        arch=arm64
        nfpm_arch=arm64
        ;;
    *)
        echo "::error::SKERNEL has no packages for $PLATFORM."
        exit 1
        ;;
esac

archive=$work/nfpm.tar.gz
curl --fail --location --silent --show-error --retry 3 --output "$archive" \
    "https://github.com/goreleaser/nfpm/releases/download/v$NFPM_VERSION/nfpm_${NFPM_VERSION}_Linux_$nfpm_arch.tar.gz"
digest=sha256:$(sha256sum "$archive" | cut -d ' ' -f 1)
if [ "$digest" != "$NFPM_DIGEST" ]; then
    echo "::error::nFPM $NFPM_VERSION for $nfpm_arch has the digest $digest instead of $NFPM_DIGEST."
    exit 1
fi
tar -xzf "$archive" -C "$work" nfpm

# The configuration names its files relative to the directory that nFPM runs in. NFPM_VERSION is nFPM's own release;
# the packages' version and architecture reach the configuration as SKERNEL_PACKAGE_VERSION and SKERNEL_PACKAGE_ARCH.
mkdir "$work/files"
cp "$binary" "$work/files/skernel"
cp "$root/LICENSE" "$work/files/LICENSE"

# The binary prints each completion script as skernel, the name that the scripts complete. Printing one reads and writes
# no file, so the empty home that the binary gets here must stay empty.
home=$work/home
mkdir "$home"
for shell in bash zsh fish; do
    HOME=$home SKERNEL_HOME=$home/.skernel "$work/files/skernel" completion "$shell" >"$work/files/completion.$shell"
    if [ ! -s "$work/files/completion.$shell" ]; then
        echo "::error::skernel completion $shell printed nothing."
        exit 1
    fi
done
if [ -n "$(ls -A "$home")" ]; then
    echo "::error::skernel completion wrote into its home: $(ls -A "$home")"
    exit 1
fi

# zsh loads the file _skernel as the body of a function of that name at the first Tab. The script only registers its
# own function then, so the line appended to it also completes that first Tab, and does nothing in a script sourced
# with eval.
cat "$root/.github/completion/zsh-autoload.zsh" >>"$work/files/completion.zsh"

for packager in deb rpm; do
    printf '%s\n' "$packager" >"$work/files/INSTALLER"
    (
        cd "$work/files"
        SKERNEL_PACKAGE_ARCH=$arch SKERNEL_PACKAGE_VERSION=${VERSION:-0.0.0-dev} "$work/nfpm" package \
            --config "$root/.github/nfpm.yaml" --packager "$packager" \
            --target "$(dirname "$binary")/skernel-$PLATFORM.$packager"
    )
done

rm -rf "$work"
