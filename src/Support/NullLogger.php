<?php

declare(strict_types=1);

namespace Icafe\Support;

final class NullLogger implements Logger
{
    public function warning(string $message, array $context = []): void
    {
    }

    public function error(string $message, array $context = []): void
    {
    }
}
