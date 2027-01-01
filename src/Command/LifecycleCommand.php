<?php

declare(strict_types=1);

namespace Src\Command;

use Src\Configuration\ConfigurationLoader;
use Src\Contract\PassesOnArgumentsInterface;
use Src\Project\ProjectLocator;
use Src\Run\StepRunner;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function sprintf;

/**
 * A built-in command of the project's lifecycle, such as start, whose steps the project declares under its name in
 * its configuration file.
 *
 * @internal
 */
abstract class LifecycleCommand extends Command implements PassesOnArgumentsInterface
{
    use ProgramUsage;

    public function __construct(
        private readonly ProjectLocator      $projectLocator,
        private readonly ConfigurationLoader $configurationLoader,
        private readonly StepRunner          $stepRunner,
    )
    {
        parent::__construct();
    }

    /** The steps of the command in a typical project, for the message that asks for a declaration */
    abstract protected function example(): string;

    protected function configure(): void
    {
        $this->addArgument(
            'arguments',
            InputArgument::IS_ARRAY,
            'The arguments of the command\'s last step; put options after --',
        );
    }

    /**
     * @return int The exit status of the first step that failed, or of the last one
     *
     * @throws RuntimeException When the project or its configuration is invalid, the project declares no steps for the
     *                          command, or a step cannot be started
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = (string) $this->getName();
        $project = $this->projectLocator->find($input->getOption('working-dir'));
        $command = $this->configurationLoader->load($project->directory)->commands[$name] ?? null;

        if (null === $command) {
            throw new RuntimeException(sprintf(
                'The project declares no %s command; declare its steps in skernel.json.dist, as in'
                . ' {"commands": {"%s": %s}}.',
                $name,
                $name,
                $this->example(),
            ));
        }

        return $this->stepRunner->run(
            $project,
            $command,
            $input->getArgument('arguments'),
            $input->isInteractive(),
            $output,
            $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output,
        );
    }
}
