<?php

declare(strict_types=1);

namespace Src\Listener;

use Src\Toolchain\Home;
use SuperKernel\Attribute\Listener;
use SuperKernel\Contract\ListenerInterface;
use SuperKernel\Event\BeforeApplicationStart;

/**
 * Makes a relative SKERNEL_HOME absolute once, before any command runs, so that the steps, programs, and SKERNEL
 * processes that start in the project directory use the home that the variable names where SKERNEL was started.
 *
 * @internal
 */
#[Listener]
final readonly class HomeListener implements ListenerInterface
{
    public function __construct(private Home $home)
    {
    }

    public function listen(): array
    {
        return [
            BeforeApplicationStart::class,
        ];
    }

    public function process(object $event): void
    {
        $this->home->anchor();
    }
}
