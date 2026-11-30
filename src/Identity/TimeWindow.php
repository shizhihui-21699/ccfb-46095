<?php

declare(strict_types=1);

namespace Icafe\Identity;

use Icafe\Exception\SourceDataException;

/**
 * 一周内的每日限制时段窗口（半开区间 [start, end)，单位：分钟）。
 *
 * 例：22:00-次日08:00 = new TimeWindow(1320, 480)，start > end 即跨零点。
 * 半开区间保证相邻窗口在边界分钟上不会重复命中，也不会漏判。
 */
final class TimeWindow
{
    public const SUNDAY = 0;
    public const MONDAY = 1;
    public const TUESDAY = 2;
    public const WEDNESDAY = 3;
    public const THURSDAY = 4;
    public const FRIDAY = 5;
    public const SATURDAY = 6;

    public function __construct(
        public readonly int $startMinute,
        public readonly int $endMinute,
        /** @var list<int> 生效星期，空数组视为每天（防御性默认，具体语义由配置保证） */
        public readonly array $weekdays = [0, 1, 2, 3, 4, 5, 6],
    ) {
        if ($startMinute < 0 || $startMinute > 1439 || $endMinute < 0 || $endMinute > 1439) {
            throw new SourceDataException(
                SourceDataException::WINDOW_INVALID,
                "限制时段越界：{$startMinute}-{$endMinute}",
            );
        }
        if ($startMinute === $endMinute) {
            throw new SourceDataException(
                SourceDataException::WINDOW_INVALID,
                '限制时段起止时间相同（零长度窗口）',
            );
        }
        foreach ($weekdays as $w) {
            if (!is_int($w) || $w < 0 || $w > 6) {
                throw new SourceDataException(
                    SourceDataException::WINDOW_INVALID,
                    "限制时段星期值非法：{$w}",
                );
            }
        }
    }

    /**
     * 从 "HH:MM" 文本构造，配置/接口入参统一走这里，非法即异常（fail-closed）。
     */
    public static function fromStrings(string $start, string $end, array $weekdays = [0, 1, 2, 3, 4, 5, 6]): self
    {
        return new self(self::parseMinute($start), self::parseMinute($end), array_values($weekdays));
    }

    private static function parseMinute(string $hhmm): int
    {
        if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $hhmm, $m)) {
            throw new SourceDataException(
                SourceDataException::WINDOW_INVALID,
                "时间格式非法（应为HH:MM）：{$hhmm}",
            );
        }

        return (int) $m[1] * 60 + (int) $m[2];
    }

    /**
     * 给定星期与当天分钟数是否落在窗口内。
     *
     * @param array{weekday:int,hour:int,minute:int} $parts
     */
    public function contains(array $parts): bool
    {
        if (!in_array($parts['weekday'], $this->weekdays, true)) {
            return false;
        }

        $now = $parts['hour'] * 60 + $parts['minute'];

        if ($this->startMinute < $this->endMinute) {
            // 同日窗口
            return $now >= $this->startMinute && $now < $this->endMinute;
        }

        // 跨零点窗口：[start, 24:00) 或 [00:00, end)
        return $now >= $this->startMinute || $now < $this->endMinute;
    }
}
