<?php

declare(strict_types=1);

namespace Src\Tests\Unit\Configuration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Src\Configuration\BuildConfiguration;
use Src\Configuration\CommandDeclaration;
use Src\Configuration\CommandNames;
use Src\Configuration\ConfigurationLoader;
use Src\Configuration\PackageConfiguration;
use Src\Configuration\ProjectConfiguration;
use Src\Configuration\Setting;
use Src\Configuration\Step;
use Symfony\Component\Console\Exception\RuntimeException;

use function array_keys;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function json_decode;
use function mkdir;
use function rmdir;
use function sys_get_temp_dir;
use function tempnam;
use function trim;
use function unlink;

use const GLOB_BRACE;

final class ConfigurationLoaderTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $directory = tempnam(sys_get_temp_dir(), 'skernel-configuration-');
        self::assertIsString($directory);
        self::assertTrue(unlink($directory) && mkdir($directory, 0o700));
        $this->directory = $directory;
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/{,.}*.json*', GLOB_BRACE) ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }

    public function testAProjectWithoutAConfigurationFileGetsTheDefaults(): void
    {
        $configuration = new ConfigurationLoader()->load($this->directory);

        self::assertNull($configuration->php);
        self::assertTrue($configuration->prebuilt);
        self::assertNull($configuration->composer);
        self::assertSame([], $configuration->commands);
        self::assertEquals(new BuildConfiguration(), $configuration->build);
        self::assertEquals(new PackageConfiguration(null, null, false, false), $configuration->package);
        self::assertSame([], $configuration->ini);
    }

    public function testAnEmptyFileKeepsEveryDefault(): void
    {
        $this->write('skernel.json', '{"ini": {}, "commands": {}, "build": {}, "package": {}}');

        self::assertEquals(new ProjectConfiguration(), new ConfigurationLoader()->load($this->directory));
    }

    public function testReadsEverySettingAndResolvesFilePathsAgainstTheProject(): void
    {
        $this->write('skernel.json', <<<'JSON'
            {
                "$schema": "https://example.com/skernel.schema.json",
                "php": "8.4",
                "prebuilt": false,
                "composer": "tools/composer",
                "ini": {"memory_limit": "512M", "precision": 7, "display_errors": false, "zend.assertions": true},
                "commands": {
                    "start": {
                        "steps": "run swoole:start",
                        "description": "Start the server",
                        "watch": true,
                        "watch-files": ["*.php", "*.yaml"]
                    },
                    "test": ["build", "exec phpunit"],
                    "greet": [["run", "app:greet", "Ada Lovelace"]],
                    "format:check": "  exec   php-cs-fixer -- check  "
                },
                "build": {
                    "before": "exec generate-clients",
                    "after": ["format:check"]
                },
                "package": {
                    "runtime": "build/micro.sfx",
                    "output": "/opt/my-app",
                    "dev": true,
                    "phar": true,
                    "before": "test",
                    "after": ["exec checksum", "clean"]
                }
            }
            JSON);

        self::assertEquals(new ProjectConfiguration(
            '8.4',
            false,
            $this->directory . '/tools/composer',
            [
                'start' => new CommandDeclaration('start', [
                    new Step([
                        'run',
                        'swoole:start',
                    ]),
                ], 'Start the server', true, [
                    '*.php',
                    '*.yaml',
                ]),
                'test' => new CommandDeclaration('test', [
                    new Step([
                        'build',
                    ]),
                    new Step([
                        'exec',
                        'phpunit',
                    ]),
                ]),
                'greet' => new CommandDeclaration('greet', [
                    new Step([
                        'run',
                        'app:greet',
                        'Ada Lovelace',
                    ]),
                ]),
                'format:check' => new CommandDeclaration('format:check', [
                    new Step([
                        'exec',
                        'php-cs-fixer',
                        '--',
                        'check',
                    ]),
                ]),
            ],
            new BuildConfiguration([
                new Step([
                    'exec',
                    'generate-clients',
                ]),
            ], [
                new Step([
                    'format:check',
                ]),
            ]),
            new PackageConfiguration(
                $this->directory . '/build/micro.sfx',
                '/opt/my-app',
                true,
                true,
                [
                    new Step([
                        'test',
                    ]),
                ],
                [
                    new Step([
                        'exec',
                        'checksum',
                    ]),
                    new Step([
                        'clean',
                    ]),
                ],
            ),
            [
                'memory_limit'    => '512M',
                'precision'       => '7',
                'display_errors'  => '0',
                'zend.assertions' => '1',
            ],
        ), new ConfigurationLoader()->load($this->directory));
    }

    public function testAComposerWithoutASlashIsANameLookedUpInPath(): void
    {
        $this->write('skernel.json', '{"composer": "composer2"}');

        self::assertEquals(
            new ProjectConfiguration(composer: 'composer2'),
            new ConfigurationLoader()->load($this->directory),
        );
    }

    public function testTheSharedFileAppliesAlone(): void
    {
        $this->write('skernel.json.dist', '{"php": "8.3", "package": {"dev": true}}');

        self::assertEquals(
            new ProjectConfiguration('8.3', package: new PackageConfiguration(dev: true)),
            new ConfigurationLoader()->load($this->directory),
        );
    }

    public function testTheLocalFileMergesOverTheSharedOneKeyByKey(): void
    {
        $this->write('skernel.json.dist', <<<'JSON'
            {
                "php": "8.3",
                "ini": {"memory_limit": "256M", "precision": 7},
                "package": {"dev": true, "phar": true},
                "commands": {
                    "start": {"steps": "run swoole:start", "description": "Start the server"},
                    "test": ["build", "exec phpunit"]
                }
            }
            JSON);
        $this->write('skernel.json', <<<'JSON'
            {
                "php": "8.4.27",
                "ini": {"memory_limit": "512M"},
                "package": {"phar": false},
                "commands": {
                    "start": {"watch": true},
                    "test": ["exec phpunit"],
                    "lint": "exec php-cs-fixer -- check"
                }
            }
            JSON);

        $configuration = new ConfigurationLoader()->load($this->directory);

        self::assertSame('8.4.27', $configuration->php);
        self::assertSame([
            'memory_limit' => '512M',
            'precision'    => '7',
        ], $configuration->ini);
        self::assertSame([
            'memory_limit' => '512M',
            'precision'    => '7',
        ], $configuration->export()['ini'], 'a copy of the project is built with the same settings');
        self::assertEquals(new PackageConfiguration(dev: true), $configuration->package);
        self::assertEquals(new CommandDeclaration('start', [
            new Step([
                'run',
                'swoole:start',
            ]),
        ], 'Start the server', true), $configuration->commands['start']);
        self::assertEquals(new CommandDeclaration('test', [
            new Step([
                'exec',
                'phpunit',
            ]),
        ]), $configuration->commands['test'], 'a list replaces the shared one');
        self::assertArrayHasKey('lint', $configuration->commands);
    }

    public function testTheMergedSettingsMustDeclareTheStepsOfEveryCommand(): void
    {
        $this->write('skernel.json.dist', '{"commands": {"start": {"steps": "run swoole:start"}}}');
        $this->write('skernel.json', '{"commands": {"lint": {"description": "Check the code style"}}}');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('skernel.json over skernel.json.dist: "commands.lint" declares no steps.');

        new ConfigurationLoader()->load($this->directory);
    }

    public function testExplainsThatALocalObjectReplacesTheSharedStepsOfACommand(): void
    {
        $this->write('skernel.json.dist', '{"commands": {"start": "run swoole:start"}}');
        $this->write('skernel.json', '{"commands": {"start": {"watch": true}}}');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs(
            'skernel.json: "commands.start" declares no steps, and an object replaces the steps that skernel.json.dist'
            . ' declares for start; declare start there as {"steps":"run swoole:start"} for skernel.json to change'
            . ' only its other settings.',
        );

        new ConfigurationLoader()->load($this->directory);
    }

    public function testEachFileMustBeValidOnItsOwn(): void
    {
        $this->write('skernel.json.dist', '{"prebuilt": "no"}');
        $this->write('skernel.json', '{"prebuilt": true}');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('skernel.json.dist: "prebuilt" must be true or false.');

        new ConfigurationLoader()->load($this->directory);
    }

    /** @return array<string, array{string, string}> */
    public static function invalidFiles(): array
    {
        $step = 'must be a step: a string of words, such as "run swoole:start", or a list of words.';

        return [
            'list root' => [
                '[]',
                'skernel.json must contain a JSON object.',
            ],
            'unknown setting' => [
                '{"name": "my-app"}',
                'skernel.json: unknown setting "name".',
            ],
            'the former run settings' => [
                '{"run": {"watch": true}}',
                'skernel.json: "run" is no longer a setting; a declared command watches instead, as in'
                . ' {"commands": {"start": {"steps": "run swoole:start", "watch": true}}}.',
            ],
            'settings of PHP that are no object' => [
                '{"ini": ["memory_limit=512M"]}',
                'skernel.json: "ini" must be an object.',
            ],
            'a PHP setting with a space' => [
                '{"ini": {"memory limit": "512M"}}',
                'skernel.json: "ini.memory limit" is not a PHP setting; a name holds letters, digits, _, ., and -.',
            ],
            'a PHP setting that loads an extension' => [
                '{"ini": {"extension": "redis"}}',
                'skernel.json: "ini.extension" cannot load an extension: the managed PHP has the extensions that the'
                . ' project\'s ext-* requirements name built in.',
            ],
            'a PHP setting on two lines' => [
                '{"ini": {"user_agent": "a\\nb"}}',
                'skernel.json: "ini.user_agent" must be a string on one line, an integer, or true or false.',
            ],
            'a PHP setting with a fraction' => [
                '{"ini": {"precision": 1.5}}',
                'skernel.json: "ini.precision" must be a string on one line, an integer, or true or false.',
            ],
            'a PHP setting without a value' => [
                '{"ini": {"precision": null}}',
                'skernel.json: "ini.precision" must be a string on one line, an integer, or true or false.',
            ],
            'unknown package' => [
                '{"package": {"target": "dist"}}',
                'skernel.json: unknown setting "package.target".',
            ],
            'composer in package' => [
                '{"package": {"composer": "composer"}}',
                'skernel.json: unknown setting "package.composer".',
            ],
            'empty composer' => [
                '{"composer": ""}',
                'skernel.json: "composer" must be a non-empty string.',
            ],
            'package list' => [
                '{"package": []}',
                'skernel.json: "package" must be an object.',
            ],
            'binary as php' => [
                '{"php": "php8.4"}',
                'skernel.json: "php" must be a PHP version such as 8.4 or 8.4.27.',
            ],
            'numeric php' => [
                '{"php": 8.4}',
                'skernel.json: "php" must be a PHP version such as 8.4 or 8.4.27.',
            ],
            'string prebuilt' => [
                '{"prebuilt": "no"}',
                'skernel.json: "prebuilt" must be true or false.',
            ],
            'string flag' => [
                '{"package": {"dev": "yes"}}',
                'skernel.json: "package.dev" must be true or false.',
            ],
            'empty runtime' => [
                '{"package": {"runtime": ""}}',
                'skernel.json: "package.runtime" must be a non-empty string.',
            ],
            'malformed schema' => [
                '{"$schema": 1}',
                'skernel.json: "$schema" must be a non-empty string.',
            ],
            'commands list' => [
                '{"commands": ["start"]}',
                'skernel.json: "commands" must be an object.',
            ],
            'uppercase name' => [
                '{"commands": {"Lint": "exec php-cs-fixer"}}',
                'skernel.json: "commands.Lint" must be named with lowercase letters and digits, joined by -, _, or :,'
                . ' such as format:check.',
            ],
            'name of SKERNEL' => [
                '{"commands": {"build": "exec php-cs-fixer"}}',
                'skernel.json: "commands.build" is a name of SKERNEL\'s own commands; choose another one.',
            ],
            'reserved name' => [
                '{"commands": {"deploy": "package"}}',
                'skernel.json: "commands.deploy" is a name of SKERNEL\'s own commands; choose another one.',
            ],
            'null command' => [
                '{"commands": {"lint": null}}',
                'skernel.json: "commands.lint" must be a step, such as "run swoole:start", a list of steps, or an'
                . ' object with "steps".',
            ],
            'number as steps' => [
                '{"commands": {"lint": 1}}',
                'skernel.json: "commands.lint" must be a step, such as "run swoole:start", or a list of steps.',
            ],
            'no steps' => [
                '{"commands": {"lint": []}}',
                'skernel.json: "commands.lint" must be a step, such as "run swoole:start", or a list of steps.',
            ],
            'blank step' => [
                '{"commands": {"lint": "  "}}',
                'skernel.json: "commands.lint" ' . $step,
            ],
            'empty word' => [
                '{"commands": {"lint": [["exec", ""]]}}',
                'skernel.json: "commands.lint[0]" ' . $step,
            ],
            'step starting with an option' => [
                '{"commands": {"lint": "--verbose exec phpunit"}}',
                'skernel.json: "commands.lint" must start with the name of an SKERNEL command, such as run or exec.',
            ],
            'step naming another directory' => [
                '{"commands": {"lint": ["build", "run -d ../other app:import"]}}',
                'skernel.json: "commands.lint[1]" runs in the project and cannot name another directory with -d or'
                . ' --working-dir; words for another program go after --.',
            ],
            'unknown command setting' => [
                '{"commands": {"lint": {"steps": "exec phpunit", "shell": true}}}',
                'skernel.json: unknown setting "commands.lint.shell".',
            ],
            'string watch' => [
                '{"commands": {"start": {"steps": "run swoole:start", "watch": "yes"}}}',
                'skernel.json: "commands.start.watch" must be true or false.',
            ],
            'no watched files' => [
                '{"commands": {"start": {"steps": "run swoole:start", "watch-files": []}}}',
                'skernel.json: "commands.start.watch-files" must be a non-empty list of non-empty strings.',
            ],
            'empty description' => [
                '{"commands": {"start": {"steps": "run swoole:start", "description": ""}}}',
                'skernel.json: "commands.start.description" must be a non-empty string.',
            ],
            'unknown build setting' => [
                '{"build": {"during": "exec x"}}',
                'skernel.json: unknown setting "build.during".',
            ],
            'build step of the wrong type' => [
                '{"build": {"before": true}}',
                'skernel.json: "build.before" must be a step, such as "run swoole:start", or a list of steps.',
            ],
            'unknown step command' => [
                '{"commands": {"lint": "phpunit"}}',
                'skernel.json: "commands.lint" runs phpunit, which is neither a declared command nor one of build,'
                . ' clean, composer, exec, package, php, run, start, test.',
            ],
            'self-update as a step' => [
                '{"build": {"after": "self-update"}}',
                'skernel.json: "build.after" runs self-update, which is neither a declared command nor one of build,'
                . ' clean, composer, exec, package, php, run, start, test.',
            ],
            'undeclared test' => [
                '{"commands": {"ci": ["build", "test"]}}',
                'skernel.json: "commands.ci" runs test, which the project does not declare.',
            ],
            'command reaching itself' => [
                '{"commands": {"a": "b", "b": ["build", "c"], "c": "a"}}',
                'skernel.json: "commands.a" reaches itself: a -> b -> c -> a.',
            ],
            'build step building' => [
                '{"build": {"before": "run app:prepare"}}',
                'skernel.json: "build.before" reaches run; a step around the build cannot build the project.',
            ],
            'build step building indirectly' => [
                '{"commands": {"test": ["build", "exec phpunit"]}, "build": {"after": "test"}}',
                'skernel.json: "build.after" reaches test -> build; a step around the build cannot build the project.',
            ],
            'package step packaging' => [
                '{"commands": {"release": ["test", "package"], "test": "exec phpunit"},'
                . ' "package": {"after": "release"}}',
                'skernel.json: "package.after" reaches release -> package; a step around packaging cannot package'
                . ' the project.',
            ],
        ];
    }

    #[DataProvider('invalidFiles')]
    public function testRejectsAnInvalidFile(string $contents, string $message): void
    {
        $this->write('skernel.json', $contents);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs($message);

        new ConfigurationLoader()->load($this->directory);
    }

    public function testRejectsAFileThatIsNotJson(): void
    {
        $this->write('skernel.json', '{');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs($this->directory . '/skernel.json does not contain valid JSON.');

        new ConfigurationLoader()->load($this->directory);
    }

    public function testTheSchemaDescribesExactlyTheAcceptedSettings(): void
    {
        $schema = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/skernel.schema.json'), true);

        self::assertIsArray($schema);
        self::assertSame([
            '$schema',
            'php',
            'prebuilt',
            'composer',
            'ini',
            'commands',
            'build',
            'package',
        ], array_keys($schema['properties']));
        self::assertSame([
            'extension',
            'zend_extension',
        ], $schema['properties']['ini']['propertyNames']['not']['enum']);
        self::assertSame([
            'before',
            'after',
        ], array_keys($schema['properties']['build']['properties']));
        self::assertSame([
            'runtime',
            'output',
            'dev',
            'phar',
            'before',
            'after',
        ], array_keys($schema['properties']['package']['properties']));
        self::assertSame([
            'steps',
            'description',
            'watch',
            'watch-files',
        ], array_keys($schema['$defs']['command']['oneOf'][1]['properties']));
        self::assertFalse($schema['additionalProperties']);
        self::assertFalse($schema['properties']['build']['additionalProperties']);
        self::assertFalse($schema['properties']['package']['additionalProperties']);
        self::assertSame(CommandNames::RESERVED, $schema['properties']['commands']['propertyNames']['not']['enum']);
        self::assertSame(
            trim(Setting::COMMAND_NAME, '/'),
            $schema['properties']['commands']['propertyNames']['pattern'],
        );
        self::assertSame(
            CommandDeclaration::WATCH_FILES,
            $schema['$defs']['command']['oneOf'][1]['properties']['watch-files']['default'],
        );
    }

    private function write(string $file, string $contents): void
    {
        self::assertNotFalse(file_put_contents($this->directory . '/' . $file, $contents));
    }
}
