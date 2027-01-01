<?php

declare(strict_types=1);

namespace Src\Command;

use Src\Configuration\CommandDeclaration;
use Src\Configuration\Step;
use Src\Contract\PassesOnArgumentsInterface;
use Src\Project\Project;
use Src\Run\StepRunner;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function array_map;
use function implode;
use function sprintf;

/**
 * A command that the project declares in its configuration file, which runs its steps.
 *
 * @internal
 */
final class DeclaredCommand extends Command implements PassesOnArgumentsInterface
{
    use ProgramUsage;

    public function __construct(
        private readonly Project            $project,
        private readonly CommandDeclaration $declaration,
        private readonly StepRunner         $stepRunner,
    )
    {
        parent::__construct($declaration->name);
    }

    protected function configure(): void
    {
        $name = $this->declaration->name;
        $steps = array_map(
            static fn(Step $step): string => '  <info>skernel ' . OutputFormatter::escape((string) $step) . '</info>',
            $this->declaration->steps,
        );

        // The description is the developer's text, which every listing and help shows as it is written.
        $this->setDescription(OutputFormatter::escape($this->declaration->description ?? sprintf(
            'Run %s',
            implode(', then ', array_map(strval(...), $this->declaration->steps)),
        )));
        $this->setHelp(sprintf(
            "The <info>%s</info> command is declared in the project's skernel.json and runs these steps in\norder:\n\n%s"
            . "\n\nArguments after the command go to its last step:\n\n  <info>skernel %s -- </info>\\<arguments>",
            $name,
            implode("\n", $steps),
            $name,
        ) . ($this->declaration->watch ? "\n\nIt starts over from its first step whenever a watched file changes." : ''));
        $this->addArgument(
            'arguments',
            InputArgument::IS_ARRAY,
            'The arguments of the last step; put options after --',
        );
    }

    /**
     * @return int The exit status of the first step that failed, or of the last one
     *
     * @throws RuntimeException When a step cannot be started
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->stepRunner->run(
            $this->project,
            $this->declaration,
            $input->getArgument('arguments'),
            $input->isInteractive(),
            $output,
            $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output,
        );
    }
}
