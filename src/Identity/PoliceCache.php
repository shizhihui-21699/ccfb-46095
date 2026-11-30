<?php

declare(strict_types=1);

namespace Icafe\Identity;

/**
 * 公安裁决缓存端口。
 *
 * 命中返回未过期的 PoliceVerdict，未命中/过期返回 null。
 * 缓存自身的任何故障都由装饰器吞掉并降级为直连，不允许影响准入判断。
 */
interface PoliceCache
{
    public function get(string $key): ?PoliceVerdict;

    public function set(string $key, PoliceVerdict $verdict, int $ttlSeconds): void;
}
