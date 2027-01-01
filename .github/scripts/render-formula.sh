#!/bin/sh
# Writes SKERNEL's Homebrew formula for the version that its first argument names to STDOUT, rendered from
# .github/homebrew/skernel.rb in the root of a clone. Each binary's address is the second argument, ending in a slash,
# followed by the binary's name. STDIN gives the binaries' digests, one "<name> sha256:<hex>" line each, as
# gh api repos/super-kernel-tools/skernel/releases/tags/<version> --jq '.assets[] | "\(.name) \(.digest)"' lists them;
# every one of the four platforms must be there. The formula appends the line of .github/completion/zsh-autoload.zsh to
# its zsh completion script, as the packages do.
set -eu

version=$1
base=$2
digests=$(cat)

digest() {
    found=$(printf '%s\n' "$digests" | awk -v name="skernel-$1" '$1 == name { sub(/^sha256:/, "", $2); print $2 }')
    if ! printf '%s' "$found" | grep -Eqx '[0-9a-f]{64}'; then
        echo "No SHA-256 digest of skernel-$1 was given." >&2
        exit 1
    fi
    printf '%s' "$found"
}

macos_aarch64=$(digest macos-aarch64)
macos_x86_64=$(digest macos-x86_64)
linux_aarch64=$(digest linux-aarch64)
linux_x86_64=$(digest linux-x86_64)

# The line goes into a Ruby string in single quotes and through sed, so it holds no quote or backslash, no | or &.
zsh_autoload=$(cat .github/completion/zsh-autoload.zsh)
case $zsh_autoload in
    *"'"* | *\\* | *'|'* | *'&'* | *"
"*)
        echo '.github/completion/zsh-autoload.zsh must be one line without a single quote, a backslash, | or &.' >&2
        exit 1
        ;;
esac

sed -e "s|@VERSION@|$version|g" \
    -e "s|@BASE_URL@|$base|g" \
    -e "s|@SHA256_MACOS_AARCH64@|$macos_aarch64|" \
    -e "s|@SHA256_MACOS_X86_64@|$macos_x86_64|" \
    -e "s|@SHA256_LINUX_AARCH64@|$linux_aarch64|" \
    -e "s|@SHA256_LINUX_X86_64@|$linux_x86_64|" \
    -e "s|@ZSH_AUTOLOAD@|$zsh_autoload|" \
    .github/homebrew/skernel.rb
