<?php

declare(strict_types=1);

namespace Icafe\Admission;

/**
 * 开机准入决策（不可变值对象）。
 * 不允许在对象外 new，只能走 allow()/deny()，杜绝"状态不明"的决策被构造出来。
 */
final class AdmissionDecision
{
    private function __construct(
        public readonly bool $allowed,
        public readonly string $reason,
        public readonly string $message,
        /** @var array<string,mixed> 只放标量上下文，供日志/审计使用 */
        public readonly array $context,
    ) {
    }

    /** @param array<string,mixed> $context */
    public static function allow(array $context = []): self
    {
        return new self(true, PowerOnGuard::ALLOWED, '允许开机', $context);
    }

    /** @param array<string,mixed> $context */
    public static function deny(string $reason, string $message, array $context = []): self
    {
        return new self(false, $reason, $message, $context);
    }
}
