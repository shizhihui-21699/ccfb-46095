<?php

declare(strict_types=1);

namespace Icafe\Identity;

/**
 * 公安接口对单个人员的核查裁决（不可变值对象）。
 *
 * status:
 *   normal  - 公安侧无限制记录
 *   watch   - 重点关注 / 限制时段内禁止上网
 *   blocked - 直接禁止上网
 *
 * 窗口以 TimeWindow 数组随裁决一起返回并参与序列化缓存，
 * 缓存命中时无需重新解析配置。
 */
final class PoliceVerdict
{
    public const NORMAL = 'normal';
    public const WATCH = 'watch';
    public const BLOCKED = 'blocked';

    private const ALLOWED = [self::NORMAL, self::WATCH, self::BLOCKED];

    /**
     * @param list<TimeWindow> $restrictedWindows
     */
    private function __construct(
        public readonly string $status,
        public readonly array $restrictedWindows,
        public readonly int $fetchedAt,
    ) {
    }

    /**
     * @param list<TimeWindow> $restrictedWindows
     */
    public static function create(string $status, array $restrictedWindows, int $fetchedAt): self
    {
        if (!in_array($status, self::ALLOWED, true)) {
            throw new \Icafe\Exception\SourceDataException(
                \Icafe\Exception\SourceDataException::TYPE_MISMATCH,
                "公安裁决状态非法：{$status}",
            );
        }
        if ($fetchedAt <= 0) {
            throw new \Icafe\Exception\SourceDataException(
                \Icafe\Exception\SourceDataException::READ_AT_INVALID,
                '公安裁决时间戳非法',
            );
        }

        return new self($status, array_values($restrictedWindows), $fetchedAt);
    }

    public function isBlocked(): bool
    {
        return $this->status === self::BLOCKED;
    }

    public function isWatch(): bool
    {
        return $this->status === self::WATCH;
    }
}
