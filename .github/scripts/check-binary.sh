#!/bin/sh
# Checks a packaged SKERNEL with an empty environment and no PHP on the PATH, then uses it to create, test, package, and
# serve a project. test builds the project and runs its tests on the managed PHP with the project's development
# requirements, and package uses the one without them, so both are downloaded prebuilt, or built when they are not
# published, in which case package links its runtime from the parts of the build.
set -eu

binary=$1
work=$(mktemp -d)
server=

stop_server() {
    if [ -n "$server" ]; then
        kill -TERM "$server" 2>/dev/null || true
        wait "$server" 2>/dev/null || true
        server=
    fi
}

trap stop_server EXIT

cd "$work"

errors=$(env -i "$binary" --version 2>&1 >/dev/null)
if [ -n "$errors" ]; then
    echo "SKERNEL wrote to STDERR: $errors" >&2
    exit 1
fi

version=$(env -i "$binary" --version)
echo "$version"
if [ -n "${VERSION:-}" ] && [ "$version" != "SKERNEL $VERSION" ]; then
    echo "Expected SKERNEL $VERSION." >&2
    exit 1
fi

env -i "$binary" list --raw

# A shell asks for completions with the words typed so far, here only the program's name. Symfony Console answers with
# PHP functions that no other command uses, so this finds an extension that SKERNEL does not declare.
status=0
commands=$(env -i "$binary" _complete --no-interaction -sbash -c1 -a1 -iskernel 2>"$work/completion.log") || status=$?
if [ "$status" -ne 0 ] || [ -s "$work/completion.log" ] || ! echo "$commands" | grep -qx new; then
    cat "$work/completion.log" >&2
    echo "SKERNEL did not complete its commands (exit status $status)." >&2
    exit 1
fi

env -i "$binary" completion bash >/dev/null

"$binary" new -n "$work/app"
printf '{"package": {"output": "%s"}}\n' "$work/app-binary" >"$work/app/skernel.json"

# The project declares test, whose steps start SKERNEL again; its tests start SKERNEL by name, as a developer's shell
# finds it.
mkdir "$work/bin"
ln -s "$binary" "$work/bin/skernel"
PATH="$work/bin:$PATH" "$binary" test -d "$work/app"

# A runtime that test built here keeps its objects as parts, a set with swoole.
home=${SKERNEL_HOME:-$HOME/.skernel}
kept=$(grep -l '"swoole"' "$home"/parts/*/*/*/*/index.json 2>/dev/null || true)

# php runs the project's managed PHP, which has the extensions of the project, and without a terminal it hands on what
# is redirected into SKERNEL, as a workflow uses it.
loaded=$("$binary" php -d "$work/app" -- -r 'echo extension_loaded("swoole") ? "swoole" : "no swoole";')
printf '<?php echo PHP_SAPI;' >"$work/sapi.php"
sapi=$("$binary" php -d "$work/app" <"$work/sapi.php")
if [ "$loaded" != swoole ] || [ "$sapi" != cli ]; then
    echo "skernel php ran a PHP with $loaded that read a redirected script as '$sapi'." >&2
    exit 1
fi

"$binary" package -d "$work/app"

# When test kept parts, package links the runtime without the development requirements from them instead of building
# it or downloading it.
if [ -n "$kept" ]; then
    linked=$(grep -l '"parts":' "$home"/runtimes/*/*/*/manifest.json 2>/dev/null || true)
    if [ -z "$linked" ]; then
        echo "test kept the parts $kept, but package linked no runtime from them." >&2
        exit 1
    fi
    echo "Linked from parts: $linked"
fi

mkdir "$work/elsewhere"
mv "$work/app-binary" "$work/elsewhere/app"
cd "$work/elsewhere"
env -i ./app swoole:start >"$work/server.log" 2>&1 &
server=$!

attempt=0
until curl --silent --fail --max-time 2 --output /dev/null http://127.0.0.1:9600/index; do
    attempt=$((attempt + 1))
    if [ "$attempt" -ge 60 ] || ! kill -0 "$server" 2>/dev/null; then
        cat "$work/server.log" >&2
        exit 1
    fi
    sleep 1
done

curl --silent --fail http://127.0.0.1:9600/user
echo

kill -TERM "$server"
status=0
wait "$server" || status=$?
server=
if [ "$status" -ne 0 ]; then
    cat "$work/server.log" >&2
    echo "The application exited with status $status." >&2
    exit 1
fi

echo "Checked $version."
