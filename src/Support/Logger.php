<?php

declare(strict_types=1);

namespace Icafe\Support;

/**
 * 极简日志端口，避免绑定任何框架。生产环境可套一个 Monolog 适配器。
 */
interface Logger
{
    /** @param array<string,mixed> $context 只允许放标量，禁止整包 PII */
    public function warning(string $message, array $context = []): void;

    /** @param array<string,mixed> $context */
    public function error(string $message, array $context = []): void;
}
