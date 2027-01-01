<?php

declare(strict_types=1);

namespace Src\Toolchain\Parts;

use Src\Filesystem\Directory;
use Src\Process\Exception\StoppedException;
use Src\Toolchain\ExtensionFeatures;
use Src\Toolchain\ExtensionRequirements;
use Src\Toolchain\ExtensionVersions;
use Src\Toolchain\Home;
use Src\Toolchain\IniPaths;
use Src\Toolchain\Platform;
use Src\Toolchain\Runtime;
use Src\Toolchain\RuntimeDirectory;
use Src\Toolchain\StaticPhpCli;
use Src\Toolchain\ZigRelease;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

use function array_diff;
use function basename;
use function chmod;
use function count;
use function dirname;
use function glob;
use function implode;
use function is_dir;
use function sort;
use function sprintf;
use function uniqid;

/**
 * Installs a managed runtime by linking it from a set of parts on this machine, which a build kept or which the
 * parts store downloaded, see PartsStore, so that it need not be built.
 *
 * A set serves when it is of the same PHP version and recipe, has every required extension, and has the version of
 * each that the runtime's directory names: the one selected for it, or one that the installation accepts, see
 * PartsSet::serves(), and when it holds every part that the link reads, which a set of the parts store may not. Of the
 * sets that serve, the one with the fewest extensions is linked. The runtime has the required extensions and those
 * they need, and it is checked as a build is before it is published. A link needs only the Zig that SKERNEL installs,
 * see ZigRelease; static-php-cli is named in the manifest as the toolchain of the recipe, but neither downloaded nor
 * run.
 *
 * @internal
 */
final readonly class PartsRuntime
{
    public function __construct(
        private Home              $home,
        private ZigRelease        $zig,
        private StaticPhpCli      $staticPhpCli,
        private ExtensionVersions $extensionVersions,
        private PartsExporter     $exporter,
    )
    {
    }

    /**
     * @param string                $recipe   What the parts depend on besides their extensions
     * @param array<string, string> $selected The version selected for an extension, by extension
     *
     * @return bool Whether the runtime was linked; false when no set of this machine serves it
     *
     * @throws RuntimeException When Zig cannot be installed or link the runtime, or the runtime it links fails a
     *                          check of a build or cannot be published
     * @throws StoppedException When SIGINT or SIGTERM stopped Zig
     */
    public function install(
        Runtime               $runtime,
        string                $recipe,
        ExtensionRequirements $extensions,
        array                 $selected,
        OutputInterface       $output,
    ): bool
    {
        $serving = null;

        foreach (glob($this->exporter->directory($runtime->version, $recipe) . '/*/index.json') ?: [] as $index) {
            $set = PartsSet::read(dirname($index));

            // A set of the parts store holds only the parts that the links of this machine downloaded.
            if (
                null === $set
                || !$set->serves($runtime->version, $extensions, $selected)
                || !$set->holds($extensions->names)
            ) {
                continue;
            }

            if (null === $serving || count($set->extensions()) < count($serving->extensions())) {
                $serving = $set;
            }
        }

        if (null === $serving) {
            return false;
        }

        $this->link($serving, $runtime, $extensions, $output);

        return true;
    }

    /**
     * Links the runtime from a set that serves it and holds its parts, checks it as a build is checked, and publishes
     * it.
     *
     * @throws RuntimeException When Zig cannot be installed or link the runtime, a part does not match its digest, or
     *                          the runtime it links fails a check of a build or cannot be published
     * @throws StoppedException When SIGINT or SIGTERM stopped Zig
     */
    public function link(
        PartsSet              $set,
        Runtime               $runtime,
        ExtensionRequirements $extensions,
        OutputInterface       $output,
    ): void
    {
        $linked = $set->closure($extensions->names)['extensions'];
        $added = array_diff($linked, $extensions->names);
        sort($added);
        $output->writeln(sprintf(
            'Linking PHP %s for %s with the extensions %s%s from %s.',
            OutputFormatter::escape($runtime->version),
            OutputFormatter::escape(Platform::current()),
            OutputFormatter::escape(implode(', ', $extensions->names)),
            [] === $added ? '' : OutputFormatter::escape(
                sprintf(', and with %s, which they need,', implode(', ', $added)),
            ),
            // The parts store adds the archive of each group to the index of a set.
            isset($set->index['archives']) ? 'prebuilt parts' : 'the parts that a build on this machine kept',
        ));
        $job = $this->home->directory() . '/work/' . uniqid('parts-', true);
        $staged = $job . '/runtime';
        Directory::create($staged);

        try {
            $zig = $this->zig->install($output);

            if (!is_dir($zig->environment['ZIG_GLOBAL_CACHE_DIR'] ?? '')) {
                $output->writeln(
                    '<comment>Zig prepares itself for this machine once, which takes up to a minute.</comment>',
                );
            }

            PartsLinker::link($set, $extensions->names, 'cli', $staged . '/' . basename($runtime->php), $zig, $job);
            PartsLinker::link($set, $extensions->names, 'micro', $staged . '/' . basename($runtime->micro), $zig, $job);
            chmod($staged . '/' . basename($runtime->php), 0o755);
            chmod($staged . '/' . basename($runtime->micro), 0o755);
            $extensionVersions = $this->extensionVersions->verify($staged . '/' . basename($runtime->php), $extensions);
            IniPaths::assertNone($staged . '/' . basename($runtime->php));
            new ExtensionFeatures($extensions)->assertBuilt($staged . '/' . basename($runtime->php));
            RuntimeDirectory::publish($runtime, $staged, [
                'php'                => $runtime->version,
                'extensions'         => $extensions->names,
                'extension-versions' => $extensionVersions,
                'static-php-cli'     => $this->staticPhpCli->version(),
                'platform'           => Platform::current(),
                'parts'              => basename(dirname($set->directory)) . '/' . basename($set->directory),
                'linked-extensions'  => $linked,
            ]);
        } finally {
            Directory::remove($job);
        }
    }
}
