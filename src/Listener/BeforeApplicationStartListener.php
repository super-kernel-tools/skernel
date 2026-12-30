<?php

declare(strict_types=1);

namespace Src\Listener;

use Src\Command\CompleteCommand;
use Src\Command\CompletionCommand;
use Src\Command\DeclaredCommand;
use Src\Command\HelpCommand;
use Src\Command\ListCommand;
use Src\Command\UnavailableCommand;
use Src\Configuration\CommandNames;
use Src\Configuration\ConfigurationLoader;
use Src\Project\ProjectLocator;
use Src\Run\StepRunner;
use SuperKernel\Attribute\Listener;
use SuperKernel\Contract\ListenerInterface;
use SuperKernel\Event\BeforeApplicationStart;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputOption;

use function in_array;
use function is_string;

/**
 * Presents the console as SKERNEL, adds the global project-directory option, replaces Symfony's help, list, and
 * completion commands, and the hidden _complete command, with SKERNEL's own, and adds the commands that the project
 * declares when the typed name may be one of them.
 *
 * The project's configuration is read only for a name that is not SKERNEL's own, and for list and help; never for a
 * shell completion, or for a command such as new or self-update that needs no project. When it cannot be read, running
 * the name reports why, and a listing names the reason on STDERR.
 *
 * @internal
 */
#[Listener]
final readonly class BeforeApplicationStartListener implements ListenerInterface
{
    public function __construct(
        private HelpCommand         $helpCommand,
        private ListCommand         $listCommand,
        private CompletionCommand   $completionCommand,
        private CompleteCommand     $completeCommand,
        private ProjectLocator      $projectLocator,
        private ConfigurationLoader $configurationLoader,
        private StepRunner          $stepRunner,
    )
    {
    }

    public function listen(): array
    {
        return [
            BeforeApplicationStart::class,
        ];
    }

    /**
     * @psalm-param BeforeApplicationStart $event
     */
    public function process(object $event): void
    {
        $application = $event->application();

        if ($application instanceof Application) {
            $application->setName('SKERNEL');
            $definition = $application->getDefinition();
            $definition->setOptions([
                ...$definition->getOptions(),
                'help' => new InputOption(
                    'help',
                    'h',
                    InputOption::VALUE_NONE,
                    'Display help for the given command, or the overview when no command is given',
                ),
                'working-dir' => new InputOption(
                    'working-dir',
                    'd',
                    InputOption::VALUE_REQUIRED,
                    'Use the given directory as the project directory instead of the current one',
                ),
            ]);
            $application->addCommand($this->helpCommand);
            $application->addCommand($this->listCommand);
            $application->addCommand($this->completionCommand);
            $application->addCommand($this->completeCommand);
            $this->declare($application, new ArgvInput());
        }
    }

    /** Adds the project's declared commands when the typed command may be one of them, or is list or help */
    private function declare(Application $application, ArgvInput $input): void
    {
        try {
            // As Symfony Console does, so that the first argument is not the value of an option.
            $input->bind($application->getDefinition());
        } catch (ExceptionInterface) {
        }

        $name = $input->getFirstArgument();
        $listing = null === $name || in_array($name, [
            'help',
            'list',
        ], true);

        if ('_complete' === $name || (!$listing && $application->has((string) $name))) {
            return;
        }

        $workingDirectory = $input->getParameterOption([
            '--working-dir',
            '-d',
        ], null, true);

        try {
            $project = $this->projectLocator->find(is_string($workingDirectory) ? $workingDirectory : null);
        } catch (RuntimeException) {
            // Outside a project there is nothing to declare, and Symfony reports an unknown command as usual.
            return;
        }

        try {
            $configuration = $this->configurationLoader->load($project->directory);
        } catch (RuntimeException $exception) {
            if ($listing) {
                $this->listCommand->omitProjectCommands($exception);
            } else {
                $application->addCommand(new UnavailableCommand((string) $name, $exception));
            }

            return;
        }

        foreach ($configuration->commands as $command) {
            if (!in_array($command->name, CommandNames::LIFECYCLE, true)) {
                $application->addCommand(new DeclaredCommand($project, $command, $this->stepRunner));
            }
        }
    }
}
