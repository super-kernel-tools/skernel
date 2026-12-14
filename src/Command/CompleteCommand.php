<?php

declare(strict_types=1);

namespace Src\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\CompleteCommand as ConsoleCompleteCommand;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Completion\Output\BashCompletionOutput;
use Symfony\Component\Console\Completion\Output\CompletionOutputInterface;
use Symfony\Component\Console\Completion\Output\FishCompletionOutput;
use Symfony\Component\Console\Completion\Output\ZshCompletionOutput;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function array_filter;
use function count;
use function is_string;
use function str_contains;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * Answers the shell's completion requests, and lets the program that a command passes its arguments on to complete
 * them, such as Composer for the composer command.
 *
 * Every other request goes to Symfony Console's command. That command completes a word that starts with a dash as an
 * option of the command even after --, where the word is passed on instead.
 */
final class CompleteCommand extends Command
{
    /** @var array<string, class-string<CompletionOutputInterface>> */
    private const array OUTPUTS = [
        'bash' => BashCompletionOutput::class,
        'fish' => FishCompletionOutput::class,
        'zsh'  => ZshCompletionOutput::class,
    ];

    protected function configure(): void
    {
        $command = new ConsoleCompleteCommand();

        $this->setName('_complete');
        $this->setHidden();
        $this->setDescription($command->getDescription());
        $this->setDefinition($command->getDefinition());
    }

    /** @throws ExceptionInterface When Symfony Console's command does not accept the input */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $shell = $input->getOption('shell');
        $suggestions = is_string($shell) && isset(self::OUTPUTS[$shell])
            ? $this->passOn($input->getOption('input'), (int) $input->getOption('current'))
            : null;

        if (null !== $suggestions) {
            $completions = new CompletionSuggestions();
            $completions->suggestValues($suggestions);
            new (self::OUTPUTS[$shell])()->write($completions, $output);

            return self::SUCCESS;
        }

        $command = new ConsoleCompleteCommand();
        $command->setApplication($this->getApplication());

        // An option that the shell did not give stays out, because a null would be its missing value.
        return $command->run(new ArrayInput(array_filter([
            '--shell'       => $shell,
            '--input'       => $input->getOption('input'),
            '--current'     => $input->getOption('current'),
            '--api-version' => $input->getOption('api-version'),
            '--symfony'     => $input->getOption('symfony'),
        ], static fn(mixed $value): bool => null !== $value)), $output);
    }

    /**
     * @param list<string> $tokens  The words on the command line, starting with the program's name
     * @param int          $current The index of the word being completed
     *
     * @return list<string>|null The suggestions of the program that the command passes the word on to, or null when
     *                           SKERNEL completes the word itself
     */
    private function passOn(array $tokens, int $current): ?array
    {
        $application = $this->getApplication();
        $input = CompletionInput::fromTokens($tokens, $current);

        try {
            $input->bind($application->getDefinition());
            $name = $input->getFirstArgument();
            $command = null === $name ? null : $application->find((string) $name);
        } catch (ExceptionInterface) {
            return null;
        }

        // A command that the application loads when it is used comes wrapped.
        if ($command instanceof LazyCommand) {
            $command = $command->getCommand();
        }

        if (!$command instanceof PassesOnArguments) {
            return null;
        }

        $command->mergeApplicationDefinition();
        $definition = $command->getDefinition();

        try {
            $input->bind($definition);
        } catch (ExceptionInterface) {
            return null;
        }

        // The words after the command name: before --, its options are SKERNEL's and the rest is passed on; after --,
        // everything is.
        $start = count($tokens) - count($input->getRawTokens(true));

        if ($current < $start) {
            return null;
        }

        $words = [];
        $passing = false;
        $skip = false;

        for ($index = $start; $index < $current; ++$index) {
            $token = $tokens[$index];

            if ($passing) {
                $words[] = $token;
            } elseif ($skip) {
                $skip = false;
            } elseif ('--' === $token) {
                $passing = true;
            } elseif (str_starts_with($token, '-')) {
                // An option of SKERNEL that requires a value and has none attached takes the next word.
                $long = str_starts_with($token, '--');
                $name = $long ? substr($token, 2) : substr($token, 1);
                $option = match (true) {
                    str_contains($token, '=')                                        => null,
                    $long && $definition->hasOption($name)                           => $definition->getOption($name),
                    !$long && 1 === strlen($name) && $definition->hasShortcut($name) => $definition
                        ->getOptionForShortcut($name),
                    default => null,
                };
                $skip = null !== $option && $option->isValueRequired();
            } else {
                $words[] = $token;
            }
        }

        $word = $tokens[$current] ?? '';

        if ($skip || (!$passing && str_starts_with($word, '-'))) {
            return null;
        }

        return $command->completePassedOn($input, $words, $word);
    }
}
