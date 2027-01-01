<?php

declare(strict_types=1);

namespace Src\Toolchain;

use Src\Filesystem\Directory;
use Symfony\Component\Console\Exception\RuntimeException;

use function array_all;
use function chmod;
use function file_get_contents;
use function file_put_contents;
use function is_dir;
use function is_link;
use function readlink;
use function rename;
use function sprintf;
use function str_replace;
use function strlen;
use function symlink;
use function uniqid;
use function unlink;

/**
 * Lays out the Zig that SKERNEL installed as static-php-cli 2.8.5 expects it before a build: `zig/` in its package
 * root, with `zig` linked to the installed executable, from whose real path Zig finds its library, and the six
 * compiler wrappers that static-php-cli writes when it installs Zig itself, word for word.
 *
 * This is the one piece of the Zig installation that exists for static-php-cli alone: a link from parts never uses it,
 * and it leaves with static-php-cli.
 *
 * @internal
 */
final class StaticPhpCliZig
{
    /**
     * static-php-cli 2.8.5's `src/SPC/store/scripts/zig-cc.sh`, from which it also writes `zig-c++` with `zig c++`.
     */
    private const string COMPILER = <<<'BASH'
        #!/usr/bin/env bash

        SCRIPT_DIR="$(dirname "${BASH_SOURCE[0]}")"
        BUILDROOT_ABS="$(realpath "$SCRIPT_DIR/../../../buildroot/include" 2>/dev/null || true)"
        PARSED_ARGS=()

        while [[ $# -gt 0 ]]; do
            case "$1" in
                -isystem)
                    shift
                    ARG="$1"
                    shift
                    ARG_ABS="$(realpath "$ARG" 2>/dev/null || true)"
                    [[ "$ARG_ABS" == "$BUILDROOT_ABS" ]] && PARSED_ARGS+=("-I$ARG") || PARSED_ARGS+=("-isystem" "$ARG")
                    ;;
                -isystem*)
                    ARG="${1#-isystem}"
                    shift
                    ARG_ABS="$(realpath "$ARG" 2>/dev/null || true)"
                    [[ "$ARG_ABS" == "$BUILDROOT_ABS" ]] && PARSED_ARGS+=("-I$ARG") || PARSED_ARGS+=("-isystem$ARG")
                    ;;
                -march=*|-mcpu=*)
                    OPT_NAME="${1%%=*}"
                    OPT_VALUE="${1#*=}"
                    # Skip armv8- flags entirely as Zig doesn't support them
                    if [[ "$OPT_VALUE" == armv8-* ]]; then
                        shift
                        continue
                    fi
                    # replace -march=x86-64 with -march=x86_64
                    OPT_VALUE="${OPT_VALUE//-/_}"
                    PARSED_ARGS+=("${OPT_NAME}=${OPT_VALUE}")
                    shift
                    ;;
                *)
                    PARSED_ARGS+=("$1")
                    shift
                    ;;
            esac
        done

        [[ -n "$SPC_TARGET" ]] && TARGET="-target $SPC_TARGET" || TARGET=""

        if [[ "$SPC_TARGET" =~ \.[0-9]+\.[0-9]+ ]]; then
            output=$(zig cc $TARGET $SPC_COMPILER_EXTRA "${PARSED_ARGS[@]}" 2>&1)
            status=$?

            if [[ $status -eq 0 ]]; then
                echo "$output"
                exit 0
            fi

            if echo "$output" | grep -qE "version '.*' in target triple"; then
                filtered_output=$(echo "$output" | grep -vE "version '.*' in target triple")
                echo "$filtered_output"
                exit 0
            fi
        fi

        exec zig cc $TARGET $SPC_COMPILER_EXTRA "${PARSED_ARGS[@]}"

        BASH;

    /**
     * Writes the layout into a package root's `zig/`, unless it is there for this executable already, in place of
     * whatever else is there.
     *
     * @param string $directory The `zig/` directory of static-php-cli's package root
     *
     * @throws RuntimeException When the layout cannot be written
     */
    public static function write(Zig $zig, string $directory): void
    {
        $wrappers = [
            'zig-cc'      => self::COMPILER,
            'zig-c++'     => str_replace('zig cc', 'zig c++', self::COMPILER),
            'zig-ar'      => "#!/usr/bin/env bash\nexec zig ar $@",
            'zig-ld.lld'  => "#!/usr/bin/env bash\nexec zig ld.lld $@",
            'zig-ranlib'  => "#!/usr/bin/env bash\nexec zig ranlib $@",
            'zig-objcopy' => "#!/usr/bin/env bash\nexec zig objcopy $@",
        ];

        if (
            is_link($directory . '/zig')
            && $zig->executable === readlink($directory . '/zig')
            && array_all(
                $wrappers,
                static fn(
                    string $script,
                    string $name,
                ): bool => $script === @file_get_contents($directory . '/' . $name),
            )
        ) {
            return;
        }

        // The layout is written beside its place and renamed there, so static-php-cli never finds it half written.
        $staged = $directory . '.' . uniqid('', true);
        Directory::create($staged);

        try {
            if (!@symlink($zig->executable, $staged . '/zig')) {
                throw new RuntimeException(sprintf('Unable to link %s to %s.', $staged . '/zig', $zig->executable));
            }

            foreach ($wrappers as $name => $script) {
                if (
                    strlen($script) !== @file_put_contents($staged . '/' . $name, $script)
                    || !@chmod($staged . '/' . $name, 0o755)
                ) {
                    throw new RuntimeException(sprintf('Unable to write %s.', $staged . '/' . $name));
                }
            }

            if (is_link($directory)) {
                @unlink($directory);
            }

            Directory::remove($directory);

            if (is_dir($directory) || !@rename($staged, $directory)) {
                throw new RuntimeException(sprintf('Unable to write %s.', $directory));
            }
        } finally {
            Directory::remove($staged);
        }
    }
}
