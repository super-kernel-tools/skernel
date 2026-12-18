<?php

declare(strict_types=1);

namespace Src\Configuration;

use Src\Project\AbsolutePath;
use Src\Project\JsonFile;
use stdClass;
use Symfony\Component\Console\Exception\RuntimeException;

use function array_keys;
use function array_reverse;
use function implode;
use function in_array;
use function is_file;
use function json_encode;
use function preg_match;
use function property_exists;
use function sprintf;
use function str_contains;

use const JSON_UNESCAPED_SLASHES;

/**
 * Reads a project's configuration: `skernel.json.dist`, which the project shares, and over it `skernel.json`, which
 * this machine keeps; a setting that neither file holds keeps its default.
 *
 * The local file merges over the shared one: objects merge key by key, and a list or a single value replaces. Each
 * file must be valid on its own, and the merged settings must be complete: every declared command has steps, every
 * step runs a command that exists, no command reaches itself, and a hook never reaches the command it belongs to.
 * Relative paths resolve against the project directory; a Composer without a `/` is a name looked up in PATH.
 */
final readonly class ConfigurationLoader
{
    /** The configuration files, the shared one first */
    private const array FILES = [
        'skernel.json.dist',
        'skernel.json',
    ];

    /**
     * @throws RuntimeException When a file is not valid JSON or holds an unknown setting or a value of the wrong type,
     *                          or the merged settings are incomplete or contradict each other
     */
    public function load(string $projectDirectory): ProjectConfiguration
    {
        $files = [];

        foreach (self::FILES as $file) {
            if (is_file($projectDirectory . '/' . $file)) {
                $files[$file] = JsonFile::decode($projectDirectory . '/' . $file, false);
                self::read($files[$file], $file, $projectDirectory, false);
            }
        }

        if ([] === $files) {
            return new ProjectConfiguration();
        }

        if (isset($files['skernel.json.dist'], $files['skernel.json'])) {
            self::checkReplacedSteps($files['skernel.json.dist'], $files['skernel.json']);
        }

        $merged = new stdClass();

        foreach ($files as $settings) {
            $merged = self::merge($merged, $settings);
        }

        return self::read($merged, implode(' over ', array_reverse(array_keys($files))), $projectDirectory, true);
    }

    /**
     * Explains a command that the local file declares as an object without steps over one that the shared file
     * declares as a step or a list of steps: the object replaces those steps rather than extending them.
     *
     * @throws RuntimeException When a command object of the local file would leave the shared command without steps
     */
    private static function checkReplacedSteps(mixed $shared, mixed $local): void
    {
        $sharedCommands = $shared instanceof stdClass ? $shared->commands ?? null : null;
        $localCommands = $local instanceof stdClass ? $local->commands ?? null : null;

        if (!$sharedCommands instanceof stdClass || !$localCommands instanceof stdClass) {
            return;
        }

        foreach ((array) $localCommands as $name => $command) {
            $steps = $sharedCommands->{$name} ?? null;

            if (
                $command instanceof stdClass
                && !property_exists($command, 'steps')
                && null !== $steps
                && !$steps instanceof stdClass
            ) {
                throw new RuntimeException(sprintf(
                    'skernel.json: "commands.%s" declares no steps, and an object replaces the steps that'
                    . ' skernel.json.dist declares for %s; declare %s there as %s for skernel.json to change only its'
                    . ' other settings.',
                    $name,
                    $name,
                    $name,
                    (string) json_encode([
                        'steps' => $steps,
                    ], JSON_UNESCAPED_SLASHES),
                ));
            }
        }
    }

    /** Merges the settings of a file over the ones before it: objects key by key, anything else by replacing it */
    private static function merge(mixed $base, mixed $over): mixed
    {
        if (!$base instanceof stdClass || !$over instanceof stdClass) {
            return $over;
        }

        $merged = clone $base;

        foreach ((array) $over as $key => $value) {
            $merged->{$key} = property_exists($merged, $key) ? self::merge($merged->{$key}, $value) : $value;
        }

        return $merged;
    }

    /**
     * Reads the settings of one file, or of the merged files when they must be complete.
     *
     * @throws RuntimeException When a setting is unknown or has the wrong type, or complete settings are incomplete or
     *                          contradict each other
     */
    private static function read(
        mixed  $value,
        string $file,
        string $projectDirectory,
        bool   $complete,
    ): ProjectConfiguration
    {
        if ($value instanceof stdClass && property_exists($value, 'run')) {
            throw new RuntimeException(sprintf(
                '%s: "run" is no longer a setting; a declared command watches instead, as in'
                . ' {"commands": {"start": {"steps": "run swoole:start", "watch": true}}}.',
                $file,
            ));
        }

        $settings = Setting::object($value, $file, '', [
            '$schema',
            'php',
            'prebuilt',
            'composer',
            'ini',
            'commands',
            'build',
            'package',
        ]);
        Setting::string($settings['$schema'] ?? null, $file, '$schema');
        $composer = Setting::string($settings['composer'] ?? null, $file, 'composer');
        $commands = [];

        foreach (Setting::object(
            $settings['commands'] ?? new stdClass(),
            $file,
            'commands',
            null,
        ) as $name => $declared) {
            $command = self::command((string) $name, $declared, $file, $complete);

            if (null !== $command) {
                $commands[$command->name] = $command;
            }
        }

        $build = Setting::object($settings['build'] ?? new stdClass(), $file, 'build', [
            'before',
            'after',
        ]);
        $package = Setting::object($settings['package'] ?? new stdClass(), $file, 'package', [
            'runtime',
            'output',
            'dev',
            'phar',
            'before',
            'after',
        ]);
        $runtime = Setting::string($package['runtime'] ?? null, $file, 'package.runtime');
        $output = Setting::string($package['output'] ?? null, $file, 'package.output');
        $configuration = new ProjectConfiguration(
            Setting::version($settings['php'] ?? null, $file, 'php'),
            Setting::boolean($settings['prebuilt'] ?? null, $file, 'prebuilt') ?? true,
            null !== $composer && str_contains($composer, '/')
                ? AbsolutePath::resolve($composer, $projectDirectory)
                : $composer,
            $commands,
            new BuildConfiguration(
                Setting::steps($build['before'] ?? null, $file, 'build.before') ?? [],
                Setting::steps($build['after'] ?? null, $file, 'build.after') ?? [],
            ),
            new PackageConfiguration(
                null === $runtime ? null : AbsolutePath::resolve($runtime, $projectDirectory),
                null === $output ? null : AbsolutePath::resolve($output, $projectDirectory),
                Setting::boolean($package['dev'] ?? null, $file, 'package.dev') ?? false,
                Setting::boolean($package['phar'] ?? null, $file, 'package.phar') ?? false,
                Setting::steps($package['before'] ?? null, $file, 'package.before') ?? [],
                Setting::steps($package['after'] ?? null, $file, 'package.after') ?? [],
            ),
            Setting::ini($settings['ini'] ?? null, $file, 'ini'),
        );

        if ($complete) {
            new StepGraph($configuration, $file)->check();
        }

        return $configuration;
    }

    /**
     * Reads a declared command: a step, a list of steps, or an object with its steps and settings.
     *
     * @return CommandDeclaration|null The command, or null when a single file leaves its steps to the other one
     *
     * @throws RuntimeException When the name is not a command name or is SKERNEL's, or the declaration is invalid
     */
    private static function command(string $name, mixed $declared, string $file, bool $complete): ?CommandDeclaration
    {
        $key = 'commands.' . $name;

        if (1 !== preg_match(Setting::COMMAND_NAME, $name)) {
            throw new RuntimeException(sprintf(
                '%s: "%s" must be named with lowercase letters and digits, joined by -, _, or :, such as format:check.',
                $file,
                $key,
            ));
        }

        if (in_array($name, CommandNames::RESERVED, true)) {
            throw new RuntimeException(sprintf(
                '%s: "%s" is a name of SKERNEL\'s own commands; choose another one.',
                $file,
                $key,
            ));
        }

        if (!$declared instanceof stdClass) {
            $steps = Setting::steps($declared, $file, $key);

            if (null === $steps) {
                throw new RuntimeException(sprintf(
                    '%s: "%s" must be a step, such as "run swoole:start", a list of steps, or an object with "steps".',
                    $file,
                    $key,
                ));
            }

            return new CommandDeclaration($name, $steps);
        }

        $settings = Setting::object($declared, $file, $key, [
            'steps',
            'description',
            'watch',
            'watch-files',
        ]);
        $steps = Setting::steps($settings['steps'] ?? null, $file, $key . '.steps');
        $description = Setting::string($settings['description'] ?? null, $file, $key . '.description');
        $watch = Setting::boolean($settings['watch'] ?? null, $file, $key . '.watch') ?? false;
        $watchFiles = Setting::list($settings['watch-files'] ?? null, $file, $key . '.watch-files');

        if (null === $steps) {
            if ($complete) {
                throw new RuntimeException(sprintf('%s: "%s" declares no steps.', $file, $key));
            }

            return null;
        }

        return new CommandDeclaration(
            $name,
            $steps,
            $description,
            $watch,
            $watchFiles ?? CommandDeclaration::WATCH_FILES,
        );
    }
}
