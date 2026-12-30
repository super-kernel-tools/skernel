<?php

declare(strict_types=1);

namespace Src\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Stands for a name that may be a command of the project when the project's configuration cannot be read, so that
 * running it reports why instead of an unknown command.
 *
 * @internal
 */
final class UnavailableCommand extends Command
{
    use ProgramUsage;

    public function __construct(string $name, private readonly RuntimeException $exception)
    {
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->setHidden();
        $this->ignoreValidationErrors();
        $this->addArgument('arguments', InputArgument::IS_ARRAY);
    }

    /** @throws RuntimeException The reason why the project's configuration cannot be read */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        throw $this->exception;
    }
}
