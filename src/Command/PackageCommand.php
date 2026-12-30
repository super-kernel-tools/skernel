<?php

declare(strict_types=1);

namespace Src\Command;

use Src\Build\ProjectBuilder;
use Src\Composer\ComposerLocator;
use Src\Configuration\ConfigurationLoader;
use Src\Filesystem\Directory;
use Src\Package\ArchiveSelection;
use Src\Package\DependencyInstaller;
use Src\Package\MicroSettings;
use Src\Package\PackageFile;
use Src\Package\PharBuilder;
use Src\Package\ProjectCopier;
use Src\Project\ProjectLocator;
use Src\Run\StepRunner;
use Src\Toolchain\ManagedPhp;
use SuperKernel\Command\Attribute\Command as AttributeCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function basename;
use function file_put_contents;
use function is_file;
use function json_encode;
use function sprintf;
use function strrchr;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * Builds a staged copy of the project with its managed PHP and packages it as a standalone binary or a PHAR.
 *
 * The PHP version, the Composer, and what is packaged where come from the project's configuration file.
 *
 * @internal
 */
#[AttributeCommand(name: 'package', description: 'Package the project as a standalone binary or a PHAR')]
final class PackageCommand extends Command
{
    use ProgramUsage;
    use SignalStop;

    public function __construct(
        private readonly ProjectLocator      $projectLocator,
        private readonly ConfigurationLoader $configurationLoader,
        private readonly ComposerLocator     $composerLocator,
        private readonly DependencyInstaller $dependencyInstaller,
        private readonly ManagedPhp          $managedPhp,
        private readonly ProjectBuilder      $projectBuilder,
        private readonly PharBuilder         $pharBuilder,
        private readonly StepRunner          $stepRunner,
    )
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(<<<'HELP'
            The <info>package</info> command packages the project as a standalone binary that
            needs no PHP:

              <info>skernel package</info>

            It works on a copy of the project, with the dependencies of its composer.lock
            except the development ones, and writes the binary into the project's target/
            directory, such as target/my-app.

            To write a PHAR instead, or to another path, say so in the project's
            skernel.json:

              <info>{"package": {"phar": true, "output": "build/my-app.phar"}}</info>
            HELP);
    }

    /**
     * @throws RuntimeException When the project or its configuration is invalid, or staging, selecting the files,
     *                          installing, building, or writing the package fails
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $project = $this->projectLocator->find($input->getOption('working-dir'));
        $settings = $this->configurationLoader->load($project->directory);
        $configuration = $settings->package;

        if (!is_file($project->directory . '/composer.lock')) {
            throw new RuntimeException(sprintf(
                'The project in %s has no composer.lock; run skernel composer install first.',
                $project->directory,
            ));
        }

        $phar = $configuration->phar;
        $runtime = $configuration->runtime;

        if (!$phar && null !== $runtime && !is_file($runtime)) {
            throw new RuntimeException(sprintf('The micro runtime %s was not found.', $runtime));
        }

        $name = null === $project->name
            ? basename($project->directory)
            : substr((string) strrchr('/' . $project->name, '/'), 1);
        $target = $configuration->output ?? $project->directory . '/target/' . $name . ($phar ? '.phar' : '');
        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $this->stepRunner->runAround($configuration->before, 'package.before', $project->directory, $errorOutput);
        $staging = tempnam(sys_get_temp_dir(), 'skernel-package-');

        if (false === $staging || !unlink($staging)) {
            throw new RuntimeException('Unable to create a staging directory for the package.');
        }

        try {
            // The configuration file holds SKERNEL's settings for this machine's builds, which the package never reads.
            ProjectCopier::copy($project->directory, $staging . '/project', [
                $project->vendorDirectory,
                $project->directory . '/target',
                $project->directory . '/skernel.json',
                $project->directory . '/skernel.json.dist',
                $target,
            ]);
            $composer = $this->composerLocator->command($settings->composer, $settings->prebuilt, $errorOutput);
            // The root .gitattributes' export-ignore and composer.json's archive.exclude leave files out as in
            // composer archive.
            $status = ArchiveSelection::apply($staging . '/project', $staging . '/selection', $composer, $errorOutput);

            if (0 !== $status) {
                throw new RuntimeException(sprintf(
                    'Selecting the files of the packaged copy with composer archive failed with exit status %d.',
                    $status,
                ));
            }

            $status = $this->dependencyInstaller->install(
                $staging . '/project',
                $composer,
                $configuration->dev,
                $errorOutput,
            );

            if (0 !== $status) {
                throw new RuntimeException(sprintf(
                    'Installing the dependencies of the packaged copy failed with exit status %d.',
                    $status,
                ));
            }

            $staged = $this->projectLocator->locate($staging . '/project');
            $managed = $this->managedPhp->runtime($staged, $settings->php, $settings->prebuilt, $errorOutput);
            // The steps around the build run in the copy as SKERNEL processes, which read the project's settings there;
            // the file leaves again before the archive is made.
            $configurationFile = $staged->directory . '/skernel.json';
            $hooked = [] !== $settings->build->before || [] !== $settings->build->after;

            if ($hooked && false === file_put_contents(
                $configurationFile,
                json_encode($settings->export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            )) {
                throw new RuntimeException(sprintf('Unable to write %s.', $configurationFile));
            }

            $this->projectBuilder->build(
                $staged,
                $managed->command($settings->ini),
                $composer,
                $settings->build,
                (string) $this->getApplication()?->getVersion(),
                $errorOutput,
            );

            if ($hooked && !unlink($configurationFile)) {
                throw new RuntimeException(sprintf('Unable to remove %s.', $configurationFile));
            }

            $archive = $staging . '/' . $name . '.phar';
            $status = $this->pharBuilder->build($staged, $archive, $phar, $managed->command(), $errorOutput);

            if (0 !== $status) {
                throw new RuntimeException(sprintf('Assembling the PHAR failed with exit status %d.', $status));
            }

            if ($phar) {
                PackageFile::write($target, [
                    $archive,
                ]);
            } else {
                $parts = [
                    $runtime ?? $managed->micro,
                ];

                // A standalone binary reads no php.ini either, so the project's settings go into it.
                if ([] !== $settings->ini) {
                    $parts[] = $staging . '/settings';

                    if (false === file_put_contents($parts[1], MicroSettings::block($settings->ini))) {
                        throw new RuntimeException(sprintf('Unable to write %s.', $parts[1]));
                    }
                }

                $parts[] = $archive;
                PackageFile::write($target, $parts);
            }
        } finally {
            Directory::remove($staging);
        }

        $this->stepRunner->runAround($configuration->after, 'package.after', $project->directory, $errorOutput);
        $output->writeln(sprintf('<info>Package written to %s.</info>', OutputFormatter::escape($target)));

        return self::SUCCESS;
    }
}
