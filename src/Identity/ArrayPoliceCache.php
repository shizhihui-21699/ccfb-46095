<?php

declare(strict_types=1);

namespace Icafe\Identity;

/**
 * 进程内数组缓存，主要用于单测与 CLI 场景（APCu 不可用时的回退）。
 * php-fpm 下每个进程独立，命中率有限，生产环境优先 APCu。
 */
final class ArrayPoliceCache implements PoliceCache
{
    /** @var array<string,array{verdict:PoliceVerdict,expiresAt:int}> */
    private array $items = [];

    public function __construct(private readonly \Icafe\Support\Clock $clock)
    {
    }

    public function get(string $key): ?PoliceVerdict
    {
        if (!isset($this->items[$key])) {
            return null;
        }

        $entry = $this->items[$key];
        if ($entry['expiresAt'] <= $this->clock->now()) {
            unset($this->items[$key]);
            return null;
        }

        return $entry['verdict'];
    }

    public function set(string $key, PoliceVerdict $verdict, int $ttlSeconds): void
    {
        $this->items[$key] = [
            'verdict' => $verdict,
            'expiresAt' => $this->clock->now() + $ttlSeconds,
        ];
    }
}
