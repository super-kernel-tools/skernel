#!/bin/sh
# Installs SKERNEL with Homebrew from the formula that its argument names, such as super-kernel-tools/tap/skernel,
# checks it, and uninstalls it again. The binary must live in the keg's libexec with the Homebrew mark beside it, and
# self-update must refuse to replace it with the lines that say how to upgrade. VERSION, when set, is the version
# that the binary reports, and the formula's own test runs too.
set -eu

formula=$1

fail() {
    echo "$1" >&2
    exit 1
}

brew install --formula "$formula"

prefix=$(brew --prefix)
binary=$(realpath "$prefix/bin/skernel")
case $binary in
    */libexec/skernel) ;;
    *) fail "$prefix/bin/skernel resolves to $binary, not to the keg's libexec." ;;
esac
if [ "$(cat "$(dirname "$binary")/INSTALLER")" != homebrew ]; then
    fail "The INSTALLER mark beside $binary does not name homebrew."
fi

version=$("$prefix/bin/skernel" --version)
echo "$version"
if [ -n "${VERSION:-}" ]; then
    [ "$version" = "SKERNEL $VERSION" ] || fail "Expected SKERNEL $VERSION."
    brew test "$formula"
fi

expected='SKERNEL was installed with Homebrew, so self-update replaces nothing. Upgrade it with Homebrew:
  brew upgrade skernel'
status=0
errors=$("$prefix/bin/skernel" self-update 2>&1 >/dev/null) || status=$?
echo "$errors"
if [ "$status" -ne 1 ] || [ "$errors" != "$expected" ]; then
    fail "self-update did not refuse the SKERNEL that Homebrew installed (exit status $status)."
fi

brew uninstall --formula "$formula"
if [ -e "$prefix/bin/skernel" ] || [ -L "$prefix/bin/skernel" ]; then
    fail "Uninstalling left $prefix/bin/skernel behind."
fi
