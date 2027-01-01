#!/bin/sh
# Installs SKERNEL with Homebrew from the formula that its argument names, such as super-kernel-tools/tap/skernel,
# checks it, and uninstalls it again; it runs from the root of a clone. The binary must live in the keg's libexec with
# the Homebrew mark beside it, the completion scripts that it prints must be where Homebrew puts each shell's, and
# self-update must refuse to replace it with the lines that say how to upgrade. Where bash-completion is installed, bash
# must complete skernel after loading the script as Homebrew's shell setup does, and zsh must read the script's
# directory after brew shellenv. VERSION, when set, is the version that the binary reports, and the formula's own test
# runs too.
set -eu

formula=$1
zsh_autoload=$(realpath .github/completion/zsh-autoload.zsh)
work=$(mktemp -d)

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

# Each completion script is what the installed binary prints; zsh's also ends with the line that completes the first
# Tab.
bash_completion=$prefix/etc/bash_completion.d/skernel
zsh_completion=$prefix/share/zsh/site-functions/_skernel
fish_completion=$prefix/share/fish/vendor_completions.d/skernel.fish
for shell in bash zsh fish; do
    case $shell in
        bash) file=$bash_completion ;;
        zsh) file=$zsh_completion ;;
        fish) file=$fish_completion ;;
    esac
    [ -s "$file" ] || fail "$file is missing or empty."
    "$prefix/bin/skernel" completion "$shell" >"$work/expected"
    if [ "$shell" = zsh ]; then
        cat "$zsh_autoload" >>"$work/expected"
    fi
    cmp -s "$work/expected" "$file" || fail "$file differs from what skernel completion $shell prints."
done

# Homebrew's shell setup for bash loads bash-completion and then each script of etc/bash_completion.d, with Homebrew's
# bin on the PATH, as brew shellenv puts it; the profile script of Homebrew's bash-completion loads it only in a shell
# with a prompt.
script=
for candidate in "$prefix/etc/profile.d/bash_completion.sh" /usr/share/bash-completion/bash_completion; do
    if [ -r "$candidate" ]; then
        script=$candidate
        break
    fi
done
if [ -n "$script" ]; then
    reply=$(bash --norc --noprofile -c '
        PATH=$3:$PATH
        PS1="$ "
        . "$1"
        . "$2"
        function=$(complete -p skernel | sed -E "s/.* -F ([^ ]+) .*/\1/")
        COMP_WORDS=(skernel self-up)
        COMP_CWORD=1
        COMP_LINE="skernel self-up"
        COMP_POINT=${#COMP_LINE}
        "$function" skernel self-up skernel
        printf "%s\n" "${COMPREPLY[@]}"' bash "$script" "$bash_completion" "$prefix/bin")
    if [ "$reply" != self-update ]; then
        fail "bash completed \"skernel self-up\" with \"$reply\" instead of self-update."
    fi
else
    echo 'bash-completion is not installed, so bash completing skernel is not checked.'
fi
if command -v zsh >/dev/null 2>&1; then
    if ! zsh -f -c 'eval "$(brew shellenv zsh)" && print -l -- $fpath' |
        grep -qxF "$prefix/share/zsh/site-functions"; then
        fail "zsh does not read $prefix/share/zsh/site-functions after brew shellenv."
    fi
else
    echo "zsh is not installed, so zsh reading $prefix/share/zsh/site-functions is not checked."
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
for path in "$prefix/bin/skernel" "$bash_completion" "$zsh_completion" "$fish_completion"; do
    if [ -e "$path" ] || [ -L "$path" ]; then
        fail "Uninstalling left $path behind."
    fi
done
rm -r "$work"
