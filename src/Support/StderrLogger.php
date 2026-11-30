<?php

declare(strict_types=1);

namespace Icafe\Support;

/**
 * 开箱即用的 stderr 日志器，一行 JSON，方便 docker/k8s 采集。
 * 身份证号等敏感字段必须由调用方脱敏后再放进 context。
 */
final class StderrLogger implements Logger
{
    public function warning(string $message, array $context = []): void
    {
        $this->emit('WARNING', $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->emit('ERROR', $message, $context);
    }

    /** @param array<string,mixed> $context */
    private function emit(string $level, string $message, array $context): void
    {
        $line = json_encode(
            ['level' => $level, 'message' => $message, 'context' => $context],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );

        if ($line !== false) {
            fwrite(STDERR, $line . "\n");
        }
    }
}
