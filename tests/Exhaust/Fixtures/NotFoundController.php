<?php

declare(strict_types=1);

namespace tests\Exhaust\Fixtures;

/**
 * App-style NotFound controller that answers with commands.
 */
final class NotFoundController
{
    /**
     * @return array<string, mixed> Engeen commands
     */
    public function __invoke(): array
    {
        return ['html' => ['main' => '<p>Page not found</p>']];
    }
}
