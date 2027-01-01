#!/bin/sh
# Installs the .deb or .rpm package of SKERNEL that its argument names, with apt or dnf, checks it as a user without
# privileges, and removes it again; it runs as root from the root of a clone. The package must put the binary in
# /usr/libexec/skernel with the mark of its package manager beside it and link it from /usr/bin, install the completion
# scripts that the binary prints where bash, zsh, and fish load them, and self-update must refuse to replace it. Where
# bash-completion, zsh, or fish is installed, the check also has that shell find the script. VERSION, when set, is the
# version that the binary reports.
set -eu

package=$(realpath "$1")
user=skernel-check
zsh_autoload=$(realpath .github/completion/zsh-autoload.zsh)

case $package in
    *.deb)
        installer=deb
        zsh_directory=/usr/share/zsh/vendor-completions
        apt-get install --yes --no-install-recommends "$package"
        ;;
    *.rpm)
        installer=rpm
        zsh_directory=/usr/share/zsh/site-functions
        dnf install --assumeyes "$package"
        ;;
    *)
        echo "$package is neither a .deb nor an .rpm package." >&2
        exit 1
        ;;
esac

fail() {
    echo "$1" >&2
    exit 1
}

# Fedora's container image has sudo but not runuser, and Debian's has runuser but not sudo.
as_user() {
    if command -v runuser >/dev/null 2>&1; then
        runuser -u "$user" -- env HOME="/home/$user" "$@"
    else
        sudo -u "$user" env HOME="/home/$user" "$@"
    fi
}

id "$user" >/dev/null 2>&1 || useradd --create-home "$user"

if [ "$(readlink -f /usr/bin/skernel)" != /usr/libexec/skernel/skernel ]; then
    fail '/usr/bin/skernel does not link to /usr/libexec/skernel/skernel.'
fi
if [ "$(cat /usr/libexec/skernel/INSTALLER)" != "$installer" ]; then
    fail "/usr/libexec/skernel/INSTALLER does not name $installer."
fi

# Each completion script is what the installed binary prints; zsh's also ends with the line that completes the first
# Tab.
bash_completion=/usr/share/bash-completion/completions/skernel
zsh_completion=$zsh_directory/_skernel
fish_completion=/usr/share/fish/vendor_completions.d/skernel.fish
for shell in bash zsh fish; do
    case $shell in
        bash) file=$bash_completion ;;
        zsh) file=$zsh_completion ;;
        fish) file=$fish_completion ;;
    esac
    if [ ! -s "$file" ] || [ "$(stat -c %a "$file")" != 644 ]; then
        fail "$file is not a non-empty file of the mode 0644."
    fi
    expected=$(
        as_user skernel completion "$shell"
        if [ "$shell" = zsh ]; then
            cat "$zsh_autoload"
        fi
    )
    if [ "$(printf '%s\n' "$expected" | sha256sum)" != "$(sha256sum <"$file")" ]; then
        fail "$file differs from what skernel completion $shell prints."
    fi
done

# bash-completion loads a command's script at its first Tab, through the loader that it registers for every command.
if [ -r /usr/share/bash-completion/bash_completion ]; then
    reply=$(as_user bash --norc --noprofile -c '
        . /usr/share/bash-completion/bash_completion
        loader=$(complete -p -D | sed -E "s/.* -F ([^ ]+) .*/\1/")
        "$loader" skernel "" skernel || true
        function=$(complete -p skernel | sed -E "s/.* -F ([^ ]+) .*/\1/")
        COMP_WORDS=(skernel self-up)
        COMP_CWORD=1
        COMP_LINE="skernel self-up"
        COMP_POINT=${#COMP_LINE}
        "$function" skernel self-up skernel
        printf "%s\n" "${COMPREPLY[@]}"')
    if [ "$reply" != self-update ]; then
        fail "bash completed \"skernel self-up\" with \"$reply\" instead of self-update."
    fi
else
    echo 'bash-completion is not installed, so bash completing skernel is not checked.'
fi
if command -v zsh >/dev/null 2>&1; then
    if ! as_user zsh -f -c 'print -l -- $fpath' | grep -qxF "$zsh_directory"; then
        fail "zsh does not read $zsh_directory."
    fi
else
    echo "zsh is not installed, so zsh reading $zsh_directory is not checked."
fi
if command -v fish >/dev/null 2>&1; then
    if ! as_user fish -c "contains -- /usr/share/fish/vendor_completions.d \$fish_complete_path"; then
        fail 'fish does not read /usr/share/fish/vendor_completions.d.'
    fi
else
    echo 'fish is not installed, so fish reading /usr/share/fish/vendor_completions.d is not checked.'
fi

version=$(as_user skernel --version)
echo "$version"
if [ -n "${VERSION:-}" ] && [ "$version" != "SKERNEL $VERSION" ]; then
    fail "Expected SKERNEL $VERSION."
fi

digest=$(sha256sum /usr/libexec/skernel/skernel)
status=0
errors=$(as_user skernel self-update 2>&1 >/dev/null) || status=$?
echo "$errors"
if [ "$status" -eq 0 ] || ! echo "$errors" | grep -q "SKERNEL was installed from its .$installer package"; then
    fail "self-update did not refuse the packaged SKERNEL (exit status $status)."
fi
if [ "$(sha256sum /usr/libexec/skernel/skernel)" != "$digest" ]; then
    fail 'self-update changed the packaged binary.'
fi

case $installer in
    deb) apt-get purge --yes skernel ;;
    rpm) dnf remove --assumeyes skernel ;;
esac

for path in /usr/bin/skernel /usr/libexec/skernel /usr/share/doc/skernel /usr/share/licenses/skernel \
    "$bash_completion" "$zsh_completion" "$fish_completion"; do
    if [ -e "$path" ] || [ -L "$path" ]; then
        fail "Removing the package left $path behind."
    fi
done
