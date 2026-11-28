<?php

declare(strict_types=1);

namespace Exhaust\Console;

/**
 * Implemented by commands that need the Kernel (e.g. to build the schedule).
 */
interface KernelAware
{
    /**
     * Receives the kernel the command was registered in.
     *
     * @param Kernel $kernel
     * @return void the command keeps a reference to the kernel
     */
    public function setKernel(Kernel $kernel): void;
}
