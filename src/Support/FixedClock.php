<?php

declare(strict_types=1);

namespace Icafe\Support;

use Icafe\Support\Clock;

/**
 * 可拨弄的测试时钟。
 */
final class FixedClock implements Clock
{
    public function __construct(private int $timestamp)
    {
    }

    public function set(int $timestamp): void
    {
        $this->timestamp = $timestamp;
    }

    public function advance(int $seconds): void
    {
        $this->timestamp += $seconds;
    }

    public function now(): int
    {
        return $this->timestamp;
    }

    public function parts(): array
    {
        $d = getdate($this->timestamp);

        return [
            'year' => $d['year'],
            'month' => $d['mon'],
            'day' => $d['mday'],
            'hour' => $d['hours'],
            'minute' => $d['minutes'],
            'second' => $d['seconds'],
            'weekday' => $d['wday'],
        ];
    }
}
