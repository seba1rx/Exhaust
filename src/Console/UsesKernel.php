<?php

declare(strict_types=1);

namespace Exhaust\Console;

/**
 * Default KernelAware implementation.
 */
trait UsesKernel
{
    /**
     * The kernel the command belongs to
     * @var Kernel|null
     */
    protected ?Kernel $kernel = null;

    /**
     * Receives the kernel the command was registered in.
     *
     * @param Kernel $kernel
     * @return void the command keeps a reference to the kernel
     */
    public function setKernel(Kernel $kernel): void
    {
        $this->kernel = $kernel;
    }
}
