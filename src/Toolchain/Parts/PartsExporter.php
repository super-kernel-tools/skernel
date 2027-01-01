<?php

declare(strict_types=1);

namespace Src\Toolchain\Parts;

use Src\Filesystem\Directory;
use Src\Toolchain\Home;
use Src\Toolchain\Platform;
use Src\Toolchain\Runtime;
use Src\Toolchain\StaticPhpCli;
use Src\Toolchain\ZigRelease;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

use function array_chunk;
use function array_diff;
use function array_keys;
use function array_map;
use function array_slice;
use function array_unique;
use function array_values;
use function basename;
use function chmod;
use function copy;
use function count;
use function dirname;
use function explode;
use function file_put_contents;
use function filesize;
use function getenv;
use function hash;
use function hash_file;
use function in_array;
use function is_array;
use function is_dir;
use function is_file;
use function is_string;
use function json_decode;
use function json_encode;
use function ksort;
use function preg_match;
use function preg_replace;
use function preg_split;
use function rename;
use function scandir;
use function sort;
use function sprintf;
use function str_ends_with;
use function strlen;
use function strtolower;
use function substr;

use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;
use const PATH_SEPARATOR;
use const PHP_OS_FAMILY;
use const SORT_STRING;

/**
 * Keeps the objects of a finished build as a set of parts, from which PHP links again for a subset of its extensions.
 *
 * The set holds PHP's core and each extension as a group of objects without debug information, the static libraries
 * of the build and their licenses, and an index: the flags and the libraries of each program's link, each extension's
 * entry in PHP's table and its version, and what each group needs of the other groups, of the libraries, and of the
 * system. What a group needs is the union of the groups that define its undefined symbols, of the extensions that its
 * module entry declares as required, which xml names of libxml only so, and of static-php-cli's own list. On macOS the
 * set also holds the text stubs of SystemLibraries. It is published to the SKERNEL home by an atomic rename.
 *
 * The index lists the objects by their paths in PHP's sources, which is also the order that a link from the set
 * names them in, and each group numbers its own files, so that the order in which the build linked them changes no
 * part.
 *
 * @internal
 */
final readonly class PartsExporter
{
    /** The format of a set's index, which a change of its layout or of the meaning of an entry raises */
    public const int FORMAT = 2;

    /** @var list<string> The extensions that every PHP has, whose objects belong to the core */
    private const array ALWAYS = [
        'date',
        'hash',
        'json',
        'pcre',
        'random',
        'reflection',
        'spl',
        'standard',
    ];

    private const string LISTING = 'foreach (get_loaded_extensions() as $name) {'
        . ' $extension = new ReflectionExtension($name);'
        . ' echo json_encode([strtolower($name), $extension->getVersion(), $extension->getDependencies()]), "\n"; }';

    /** @var array<string, string> The group of an extension whose loaded name differs from its directory */
    private const array GROUPS = [
        'zend opcache' => 'opcache',
    ];

    public function __construct(private Home $home, private StaticPhpCli $staticPhpCli, private ZigRelease $zig)
    {
    }

    /**
     * Names the directory of the sets of parts of a PHP version and recipe on this machine.
     *
     * @throws RuntimeException When the home directory cannot be located or the platform is unsupported
     */
    public function directory(string $version, string $recipe): string
    {
        return sprintf('%s/parts/%s/php-%s/%s', $this->home->directory(), Platform::current(), $version, $recipe);
    }

    /**
     * @param string  $job     The job of the build, in which MakeRecorder kept the objects of the CLI build
     * @param string  $recipe  What the objects depend on besides their extensions, from RuntimeProvider
     * @param Runtime $runtime The runtime that the build published
     *
     * @return string The directory of the set
     *
     * @throws RuntimeException When nm or strip is missing, the build did not keep what a set needs, a command of the
     *                          build cannot be read again, or the set cannot be written
     */
    public function export(string $job, string $recipe, Runtime $runtime, OutputInterface $output): string
    {
        $macos = 'Darwin' === PHP_OS_FAMILY;

        foreach ([
            'nm',
            'strip',
        ] as $tool) {
            if (null === new ExecutableFinder()->find($tool)) {
                throw new RuntimeException(sprintf('%s is not installed.', $tool));
            }
        }

        $kept = MakeRecorder::objects($job);

        if (!is_dir($kept)) {
            throw new RuntimeException('The objects of the CLI build were not kept before micro was built.');
        }

        $sources = $job . '/source/php-src';
        // A Linux build compiled with Zig through the wrappers that static-php-cli expects in its package root, which
        // its commands run again; on macOS they are the system's.
        $linuxTarget = $this->staticPhpCli->target();
        $zig = null === $linuxTarget ? null : $this->zig->install($output);
        $environment = null === $zig ? [] : [
            ...$zig->environment,
            'PATH' => $this->home->directory() . '/pkgroot/' . Platform::current() . '/zig' . PATH_SEPARATOR
                . dirname($zig->executable) . PATH_SEPARATOR . getenv('PATH'),
            'SPC_TARGET' => $linuxTarget,
        ];
        $commands = BuildCommands::read($job, $environment);
        $staged = $job . '/parts';
        Directory::remove($staged);
        Directory::create($staged . '/lib');
        $index = [
            'format'    => self::FORMAT,
            'php'       => $runtime->version,
            'platform'  => Platform::current(),
            'recipe'    => $recipe,
            'programs'  => [],
            'objects'   => [],
            'libraries' => [],
        ];
        /** @var array<string, list<string>> $linked The programs that link each object, by its path in the sources */
        $linked = [];
        /** @var array<string, int> $numbers The number of objects of each group so far */
        $numbers = [];
        /** @var array<string, list<string>> $files The stored files of each group */
        $files = [];
        /** @var list<string> $stored Every stored object and library, whose debug information is taken off */
        $stored = [];
        $store = static function (string $source, string $target) use ($staged, &$stored): string {
            Directory::create(dirname($staged . '/' . $target));

            if (!@copy($source, $staged . '/' . $target) || !chmod($staged . '/' . $target, 0o644)) {
                throw new RuntimeException(sprintf('Unable to copy %s into the parts.', $source));
            }

            return $stored[] = $staged . '/' . $target;
        };

        foreach ($commands->links as $program => $words) {
            $link = LinkCommand::parse($words, $job, $macos);
            $index['programs'][$program] = [
                'flags'     => $link->flags,
                'libraries' => $link->libraries,
            ];
            $index['libraries'] = array_values(array_unique([
                ...$index['libraries'],
                ...$link->libraries,
            ]));

            foreach ($link->objects as $path) {
                // Both programs link most objects, and an entry names the programs that do.
                if (!str_ends_with($path, 'main/internal_functions_cli.o')) {
                    $linked[$path][] = $program;
                }
            }
        }

        // A link names the objects in the order of the build's makefile, which an extension can take from a listing of
        // its directories, as swoole's configure does with find, and so from the file system of the build machine.
        // The set lists them by their paths in the sources instead and numbers them within their group, so that the
        // same inputs give the same parts, and the files of a group depend on that group alone.
        ksort($linked, SORT_STRING);

        foreach ($linked as $path => $programs) {
            $group = 1 === preg_match('~\Aext/([^/]+)/~', $path, $match) && !in_array($match[1], self::ALWAYS, true)
                ? $match[1]
                : 'core';
            $number = $numbers[$group] ?? 0;
            $numbers[$group] = $number + 1;
            $file = sprintf('%s/%04d-%s', 'core' === $group ? 'core' : 'ext/' . $group, $number, basename($path));
            $entry = [
                'file'     => $file,
                'group'    => $group,
                'programs' => $programs,
            ];

            if (
                is_file($kept . '/' . $path)
                && (
                    filesize($kept . '/' . $path) !== filesize($sources . '/' . $path)
                    || hash_file('sha256', $kept . '/' . $path) !== hash_file('sha256', $sources . '/' . $path)
                )
            ) {
                // static-php-cli changed the source between the programs, so the object has a variant for each.
                $entry['variants'] = [
                    'cli',
                    'micro',
                ];
                $files[$group][] = $store($kept . '/' . $path, substr($file, 0, -2) . '.cli.o');
                $files[$group][] = $store($sources . '/' . $path, substr($file, 0, -2) . '.micro.o');
            } else {
                $files[$group][] = $store($sources . '/' . $path, $file);
            }

            $index['objects'][] = $entry;
        }

        $libraries = [];

        foreach ($index['libraries'] as $name) {
            $libraries[$name] = $store($job . '/buildroot/lib/' . $name, 'lib/' . $name);
        }

        foreach (is_dir($job . '/buildroot/license') ? scandir($job . '/buildroot/license') ?: [] : [] as $name) {
            if (is_file($job . '/buildroot/license/' . $name)) {
                Directory::create($staged . '/license');

                if (!@copy($job . '/buildroot/license/' . $name, $staged . '/license/' . $name)) {
                    throw new RuntimeException(sprintf('Unable to copy the license %s into the parts.', $name));
                }
            }
        }

        foreach (array_chunk($stored, 256) as $batch) {
            // No local tool of a build has a timeout: a slow machine takes minutes where another takes seconds. A
            // library that strip rewrites would otherwise give its members the time strip runs and the user's ids,
            // which GNU strip leaves out when deterministic and Apple's when ZERO_AR_DATE is set, so that a rebuild
            // keeps the same parts.
            $process = new Process([
                'strip',
                ...($macos ? [
                    '-S',
                ] : [
                    '--strip-debug',
                    '--enable-deterministic-archives',
                ]),
                ...$batch,
            ], null, [
                'ZERO_AR_DATE' => '1',
            ], null, null);
            $process->run();

            if (!$process->isSuccessful()) {
                throw new RuntimeException(
                    sprintf('strip could not take the debug information off the parts: %s', $process->getErrorOutput()),
                );
            }
        }

        // Zig's own compiler takes the place of static-php-cli's wrapper, which needs the build's environment.
        $compiler = $commands->compiler;

        if (null !== $zig && 'zig-cc' === basename($compiler[0])) {
            $compiler = [
                $zig->executable,
                'cc',
                '-target',
                $linuxTarget,
                ...array_slice($compiler, 1),
            ];
        }

        $table = ExtensionTable::read($sources, $compiler, $environment);
        $index['table'] = array_map(static fn(array $entry): array => [
            ...$entry,
            'always' => in_array($entry['extension'], self::ALWAYS, true),
        ], $table->entries);
        $index['loader'] = $table->loader;

        // Each extension's version and what its module entry declares to require, read from the build's own PHP.
        $process = new Process([
            $runtime->php,
            '-n',
            '-r',
            self::LISTING,
        ], null, null, null, null);
        $process->run();
        $versions = [];
        $declared = [];

        foreach (preg_split('/\R/', $process->getOutput()) ?: [] as $line) {
            $listed = json_decode($line, true);

            if (is_array($listed) && is_string($listed[0] ?? null)) {
                $group = self::GROUPS[$listed[0]] ?? $listed[0];
                $versions[$group] = is_string($listed[1] ?? null) ? $listed[1] : null;

                foreach (is_array($listed[2] ?? null) ? $listed[2] : [] as $dependency => $kind) {
                    $dependency = strtolower((string) $dependency);

                    if ('Required' === $kind) {
                        $declared[$group][] = self::GROUPS[$dependency] ?? $dependency;
                    }
                }
            }
        }

        if (!$process->isSuccessful() || [] === $versions) {
            throw new RuntimeException(sprintf('Unable to list the extensions of %s.', $runtime->php));
        }

        $dependencies = $this->staticPhpCli->dependencies($job, $output);

        // What the parts define: the group or the library that has a symbol.
        ksort($files);
        $owner = [];

        foreach ($files as $group => $list) {
            if ('core' !== $group) {
                foreach (Symbols::read($list, true) as $symbol => $_) {
                    $owner[$symbol] ??= $group;
                }
            }
        }

        $core = Symbols::read($files['core'] ?? [], true);
        $libraryOf = [];

        foreach ($libraries as $name => $path) {
            foreach (Symbols::read([
                $path,
            ], true) as $symbol => $_) {
                $libraryOf[$symbol] ??= $name;
            }
        }

        $system = [];
        $index['stubs'] = [];

        if ($macos) {
            $systemLibraries = SystemLibraries::read([
                MachO::read($runtime->php),
                MachO::read($runtime->micro),
            ], $core + $owner + $libraryOf);
            $system = $systemLibraries->owners;

            foreach ($systemLibraries->stubs as $library => $stub) {
                $file = 'stubs/' . preg_replace('/\.dylib\z/', '', basename($library)) . '.tbd';
                Directory::create($staged . '/stubs');

                if (false === file_put_contents($staged . '/' . $file, $stub)) {
                    throw new RuntimeException(sprintf('Unable to write %s into the parts.', $file));
                }

                $index['stubs'][$library] = $file;
            }

            // The system version that the objects were compiled for, which a link has to name again.
            $main = MachO::read($sources . '/main/main.o');
            $minimum = explode('.', $main->minimum ?? '');

            if (2 > count($minimum)) {
                throw new RuntimeException('main.o of the build names no system version.');
            }

            $index['target'] = sprintf(
                '%s-macos.%s.%s-none',
                'arm64' === $main->architecture ? 'aarch64' : 'x86_64',
                $minimum[0],
                $minimum[1],
            );
        } else {
            $index['target'] = $linuxTarget;
        }

        // What each group and each library needs: who defines what it leaves undefined, and what it declares.
        $sorted = static function (array $names, array $without = []): array {
            $names = array_values(array_diff(array_keys($names), $without));
            sort($names);

            return $names;
        };
        $index['library-needs'] = [];

        foreach ($libraries as $name => $path) {
            $needed = [];
            $fromSystem = [];

            foreach (Symbols::read([
                $path,
            ], false) as $symbol => $_) {
                if (isset($libraryOf[$symbol])) {
                    $needed[$libraryOf[$symbol]] = true;
                } elseif (isset($system[$symbol])) {
                    $fromSystem[$system[$symbol]] = true;
                }
            }

            $index['library-needs'][$name] = [
                'libraries' => $sorted($needed, [
                    $name,
                ]),
                'system' => $sorted($fromSystem, [
                    SystemLibraries::SYSTEM,
                ]),
            ];
        }

        $index['needs'] = [];

        foreach ($files as $group => $list) {
            $extensions = [];
            $needed = [];
            $fromSystem = [];

            foreach (Symbols::read($list, false) as $symbol => $_) {
                if (isset($core[$symbol])) {
                    continue;
                }

                if (isset($owner[$symbol])) {
                    $extensions[$owner[$symbol]] = true;
                } elseif (isset($libraryOf[$symbol])) {
                    $needed[$libraryOf[$symbol]] = true;
                } elseif (isset($system[$symbol])) {
                    $fromSystem[$system[$symbol]] = true;
                }
            }

            foreach ([
                ...$declared[$group] ?? [],
                ...$dependencies[$group] ?? [],
            ] as $name) {
                if (isset($files[$name]) && 'core' !== $name) {
                    $extensions[$name] = true;
                }
            }

            $index['needs'][$group] = [
                'extensions' => $sorted($extensions, [
                    $group,
                ]),
                'libraries' => $sorted($needed),
                'system'    => $sorted($fromSystem, [
                    SystemLibraries::SYSTEM,
                ]),
            ];
        }

        // The Zend extensions that the table's own file registers, by the group that defines each; a C name has an
        // underscore before it in a Mach-O symbol table.
        $index['zend-extensions'] = [];

        foreach ($table->registered as $symbol) {
            $group = $owner[($macos ? '_' : '') . $symbol] ?? null;

            if (null !== $group) {
                $index['zend-extensions'][] = [
                    'extension' => $group,
                    'symbol'    => $symbol,
                ];
            }
        }

        $index['extensions'] = [];

        foreach (array_keys($files) as $group) {
            if ('core' !== $group) {
                $index['extensions'][$group] = $versions[$group] ?? null;
            }
        }

        $index['sha256'] = [];

        foreach ([
            ...$stored,
            ...array_map(static fn(string $file): string => $staged . '/' . $file, $index['stubs']),
        ] as $path) {
            $index['sha256'][substr($path, strlen($staged) + 1)] = hash_file('sha256', $path);
        }

        ksort($index['sha256']);
        $encoded = json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if (false === $encoded || false === file_put_contents($staged . '/index.json', $encoded . "\n")) {
            throw new RuntimeException(sprintf('Unable to write %s/index.json.', $staged));
        }

        // A set is named by its extensions and their versions, so that the same build again finds its set there.
        $name = substr(hash('sha256', (string) json_encode($index['extensions'])), 0, 16);
        $directory = $this->directory($runtime->version, $recipe) . '/' . $name;
        Directory::create(dirname($directory));

        if (!@rename($staged, $directory) && !is_file($directory . '/index.json')) {
            throw new RuntimeException(sprintf('Unable to publish the parts to %s.', $directory));
        }

        return $directory;
    }
}
