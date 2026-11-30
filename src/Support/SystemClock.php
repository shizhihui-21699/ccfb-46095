<?php

declare(strict_types=1);

namespace Icafe\Support;

/**
 * 生产环境时钟：薄封装原生函数，零对象分配（parts 复用 getdate 的数组）。
 */
final class SystemClock implements Clock
{
    public function now(): int
    {
        return time();
    }

    public function parts(): array
    {
        $d = getdate();

        return [
            'year' => $d['year'],
            'month' => $d['mon'],
            'day' => $d['mday'],
            'hour' => $d['hours'],
            'minute' => $d['minutes'],
            'second' => $d['seconds'],
            // getdate: 0=周日 … 6=周六，与本项目 TimeWindow::SUNDAY 约定一致
            'weekday' => $d['wday'],
        ];
    }
}
