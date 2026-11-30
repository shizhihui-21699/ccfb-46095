<?php

declare(strict_types=1);

namespace Icafe\Identity;

/**
 * APCu 共享缓存：php-fpm 多进程间共享，门店高峰期同一人员反复开机
 * （换机、重登）直接命中本机内存，零网络开销。
 *
 * 注意：
 *   - 键用 sha256 哈希，不存明文身份证号；
 *   - 存的是数组而非序列化对象，反序列化后逐字段重建，杜绝脏数据还原成非法对象；
 *   - 所有 APCu 调用用 function_exists 兜底，扩展缺失时退化为"永远 miss"。
 */
final class ApcuPoliceCache implements PoliceCache
{
    private const KEY_PREFIX = 'icafe:police:';

    public function get(string $key): ?PoliceVerdict
    {
        if (!function_exists('apcu_fetch')) {
            return null;
        }

        try {
            $raw = apcu_fetch(self::KEY_PREFIX . $key, $ok);
        } catch (\Throwable) {
            return null;
        }

        if (!$ok || !is_array($raw) || !isset($raw['status'], $raw['fetchedAt'], $raw['expiresAt'])) {
            return null;
        }

        return $this->rebuild($raw);
    }

    public function set(string $key, PoliceVerdict $verdict, int $ttlSeconds): void
    {
        if (!function_exists('apcu_store')) {
            return;
        }

        $windows = [];
        foreach ($verdict->restrictedWindows as $w) {
            $windows[] = [
                'startMinute' => $w->startMinute,
                'endMinute' => $w->endMinute,
                'weekdays' => $w->weekdays,
            ];
        }

        $payload = [
            'status' => $verdict->status,
            'fetchedAt' => $verdict->fetchedAt,
            'expiresAt' => $verdict->fetchedAt + $ttlSeconds,
            'windows' => $windows,
        ];

        try {
            apcu_store(self::KEY_PREFIX . $key, $payload, $ttlSeconds);
        } catch (\Throwable) {
            // 缓存写入失败不能影响主流程
        }
    }

    private function rebuild(array $raw): ?PoliceVerdict
    {
        if (!is_string($raw['status']) || !is_int($raw['fetchedAt']) || !is_int($raw['expiresAt'])) {
            return null;
        }

        $windows = [];
        try {
            foreach ($raw['windows'] ?? [] as $w) {
                if (!is_array($w) || !isset($w['startMinute'], $w['endMinute'], $w['weekdays'])) {
                    return null;
                }
                $windows[] = new TimeWindow(
                    (int) $w['startMinute'],
                    (int) $w['endMinute'],
                    array_map('intval', (array) $w['weekdays']),
                );
            }

            return PoliceVerdict::create($raw['status'], $windows, $raw['fetchedAt']);
        } catch (\Throwable) {
            return null;
        }
    }
}
