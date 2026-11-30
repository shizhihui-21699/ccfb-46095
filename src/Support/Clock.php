<?php

declare(strict_types=1);

namespace Icafe\Support;

/**
 * 时钟抽象：让"当前时间"可注入，限流窗口、年龄计算都能确定性测试。
 */
interface Clock
{
    /** 当前 Unix 时间戳（秒） */
    public function now(): int;

    /**
     * 当前时间分解（本地时区），一次调用同时拿到判断窗口所需的全部分量，
     * 热路径上避免反复 getdate() / DateTime 分配。
     *
     * @return array{year:int,month:int,day:int,hour:int,minute:int,second:int,weekday:int}
     */
    public function parts(): array;
}
