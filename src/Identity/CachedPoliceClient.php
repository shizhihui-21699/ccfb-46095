<?php

declare(strict_types=1);

namespace Icafe\Identity;

use Icafe\Support\Clock;
use Icafe\Support\Logger;
use Icafe\Support\NullLogger;

/**
 * 公安客户端缓存装饰器：同身份证号在 TTL 内只打一次真实接口。
 *
 * 缓存策略（宁严勿纵）：
 *   - 只缓存"成功取得的裁决"，异常绝不缓存为否定结论；
 *   - 命中后再用当前时钟校验 fetchedAt + ttl，双重防过期；
 *   - 缓存读写异常只记日志、降级直连，不改变 fail-closed 语义；
 *   - 缓存键为 sha256(身份证号)，不落明文 PII。
 */
final class CachedPoliceClient implements PoliceClient
{
    public function __construct(
        private readonly PoliceClient $delegate,
        private readonly PoliceCache $cache,
        private readonly Clock $clock,
        private readonly int $ttlSeconds = 60,
        private readonly Logger $logger = new NullLogger(),
    ) {
        if ($ttlSeconds < 1) {
            throw new \InvalidArgumentException('公安缓存 TTL 必须 >= 1 秒');
        }
    }

    public function lookup(string $idCardNumber): PoliceVerdict
    {
        $key = hash('sha256', $idCardNumber);

        try {
            $cached = $this->cache->get($key);
            if ($cached !== null && $cached->fetchedAt + $this->ttlSeconds > $this->clock->now()) {
                return $cached;
            }
        } catch (\Throwable $e) {
            $this->logger->warning('公安缓存读取失败，降级直连', ['error' => $e->getMessage()]);
        }

        $verdict = $this->delegate->lookup($idCardNumber);

        try {
            $this->cache->set($key, $verdict, $this->ttlSeconds);
        } catch (\Throwable $e) {
            $this->logger->warning('公安缓存写入失败', ['error' => $e->getMessage()]);
        }

        return $verdict;
    }
}
