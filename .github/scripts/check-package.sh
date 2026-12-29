#!/bin/sh
# Installs the .deb or .rpm package of SKERNEL that its argument names, with apt or dnf, checks it as a user without
# privileges, and removes it again; it runs as root. The package must put the binary in /usr/libexec/skernel with the
# mark of its package manager beside it and link it from /usr/bin, and self-update must refuse to replace it. VERSION,
# when set, is the version that the binary reports.
set -eu

package=$(realpath "$1")
user=skernel-check

case $package in
    *.deb)
        installer=deb
        apt-get install --yes --no-install-recommends "$package"
        ;;
    *.rpm)
        installer=rpm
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

for path in /usr/bin/skernel /usr/libexec/skernel /usr/share/doc/skernel /usr/share/licenses/skernel; do
    if [ -e "$path" ] || [ -L "$path" ]; then
        fail "Removing the package left $path behind."
    fi
done
