<?php

declare(strict_types=1);

namespace Src\Configuration;

use Symfony\Component\Console\Exception\RuntimeException;

use function array_search;
use function array_slice;
use function implode;
use function in_array;
use function sprintf;
use function str_starts_with;

/**
 * Checks the steps of complete settings: each runs a command that a step can run, no declared command reaches itself,
 * and no hook reaches the command it belongs to.
 *
 * @internal
 */
final readonly class StepGraph
{
    /** @param string $file The files that the settings come from, for messages */
    public function __construct(private ProjectConfiguration $configuration, private string $file)
    {
    }

    /** @throws RuntimeException When a step runs an unknown command, a command reaches itself, or a hook its command */
    public function check(): void
    {
        $hooks = [
            'build.before'   => $this->configuration->build->before,
            'build.after'    => $this->configuration->build->after,
            'package.before' => $this->configuration->package->before,
            'package.after'  => $this->configuration->package->after,
        ];

        foreach ($this->configuration->commands as $name => $command) {
            foreach ($command->steps as $step) {
                $this->reference($step, 'commands.' . $name);
            }
        }

        foreach ($hooks as $key => $steps) {
            foreach ($steps as $step) {
                $this->reference($step, $key);
            }
        }

        foreach ($this->configuration->commands as $name => $command) {
            $this->cycle($name, []);
        }

        foreach ($hooks as $key => $steps) {
            $forbidden = str_starts_with($key, 'build.') ? CommandNames::BUILDING : [
                'package',
            ];

            foreach ($steps as $step) {
                $path = $this->reach($step, $forbidden);

                if (null !== $path) {
                    throw new RuntimeException(sprintf(
                        '%s: "%s" reaches %s; a step around %s cannot %s the project.',
                        $this->file,
                        $key,
                        implode(' -> ', $path),
                        str_starts_with($key, 'build.') ? 'the build' : 'packaging',
                        str_starts_with($key, 'build.') ? 'build, package, or run' : 'package',
                    ));
                }
            }
        }
    }

    /** @throws RuntimeException When the step runs a command that no step can run or that the project does not declare */
    private function reference(Step $step, string $key): void
    {
        $command = $step->command();
        $declared = isset($this->configuration->commands[$command]);

        if (in_array($command, CommandNames::LIFECYCLE, true) && !$declared) {
            throw new RuntimeException(sprintf(
                '%s: "%s" runs %s, which the project does not declare.',
                $this->file,
                $key,
                $command,
            ));
        }

        if (!$declared && !in_array($command, CommandNames::STEPS, true)) {
            throw new RuntimeException(sprintf(
                '%s: "%s" runs %s, which is neither a declared command nor one of %s.',
                $this->file,
                $key,
                $command,
                implode(', ', CommandNames::STEPS),
            ));
        }
    }

    /**
     * @param list<string> $path The declared commands that led here
     *
     * @throws RuntimeException When the command reaches itself
     */
    private function cycle(string $name, array $path): void
    {
        $start = array_search($name, $path, true);

        if (false !== $start) {
            throw new RuntimeException(sprintf(
                '%s: "commands.%s" reaches itself: %s.',
                $this->file,
                $name,
                implode(' -> ', [
                    ...array_slice($path, $start),
                    $name,
                ]),
            ));
        }

        foreach ($this->configuration->commands[$name]->steps as $step) {
            if (isset($this->configuration->commands[$step->command()])) {
                $this->cycle($step->command(), [
                    ...$path,
                    $name,
                ]);
            }
        }
    }

    /**
     * @param list<string> $forbidden The built-in commands that the step must not reach
     *
     * @return non-empty-list<string>|null The commands through which the step reaches a forbidden one, or null
     */
    private function reach(Step $step, array $forbidden): ?array
    {
        $command = $step->command();

        if (isset($this->configuration->commands[$command])) {
            foreach ($this->configuration->commands[$command]->steps as $inner) {
                $path = $this->reach($inner, $forbidden);

                if (null !== $path) {
                    return [
                        $command,
                        ...$path,
                    ];
                }
            }

            return null;
        }

        return in_array($command, $forbidden, true) ? [
            $command,
        ] : null;
    }
}
