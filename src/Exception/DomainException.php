<?php

declare(strict_types=1);

namespace Icafe\Exception;

/**
 * 业务规则被违反的基类异常。
 *
 * 所有异常都带一个稳定的 reason code（英文常量），方便网关层按码统计、告警，
 * 中文文案只用于日志，不参与逻辑判断。
 */
class DomainException extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
        string $message,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
