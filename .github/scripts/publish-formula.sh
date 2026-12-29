#!/bin/sh
# Commits the Homebrew formula that its argument names as Formula/skernel.rb to the main branch of
# super-kernel-tools/homebrew-tap, over SSH with the tap's deploy key from TAP_DEPLOY_KEY, which is written only for
# the push. GitHub's host keys are those of .github/homebrew/known_hosts, as GitHub publishes them. VERSION names the
# release in the commit message. A formula that the tap already has is not committed.
set -eu

formula=$(realpath "$1")
root=$(pwd)
work=$(mktemp -d)

cleanup() {
    rm -rf "$work"
}

trap cleanup EXIT

(
    umask 077
    printf '%s\n' "$TAP_DEPLOY_KEY" >"$work/key"
)

GIT_SSH_COMMAND="ssh -i $work/key -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes"
GIT_SSH_COMMAND="$GIT_SSH_COMMAND -o UserKnownHostsFile=$root/.github/homebrew/known_hosts"
export GIT_SSH_COMMAND

git clone --quiet --depth 1 --branch main git@github.com:super-kernel-tools/homebrew-tap.git "$work/tap"
mkdir -p "$work/tap/Formula"
cp "$formula" "$work/tap/Formula/skernel.rb"

cd "$work/tap"
git add Formula/skernel.rb
if git diff --cached --quiet; then
    echo "The tap already has the formula of SKERNEL $VERSION."
    exit 0
fi

git -c user.name='github-actions[bot]' -c user.email='41898282+github-actions[bot]@users.noreply.github.com' \
    commit --quiet --message "Update SKERNEL to $VERSION"
git push --quiet origin HEAD:main
echo "The tap's formula now installs SKERNEL $VERSION."
