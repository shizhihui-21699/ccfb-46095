<?php

declare(strict_types=1);

namespace Icafe\Identity;

use Icafe\Exception\SourceDataException;

/**
 * 18 位居民身份证号值对象（GB 11643-1999）。
 *
 * 不可变、构造即合法：任何一位格式、出生日期或校验码不对都会抛异常，
 * 业务侧拿到的 IdCard 一定是合法的，无需重复校验。
 *
 * 设计取舍：15 位一代证已于 2004 年停发、2013 年起全面停用，
 * 本系统直接拒绝（fail-closed），不做补位猜测，避免误判年龄。
 */
final class IdCard
{
    private const PATTERN = '/^\d{17}[\dX]$/';

    private const WEIGHTS = [7, 9, 10, 5, 8, 4, 2, 1, 6, 3, 7, 9, 10, 5, 8, 4, 2];
    private const CHECK_CODES = ['1', '0', 'X', '9', '8', '7', '6', '5', '4', '3', '2'];

    private readonly int $birthYear;
    private readonly int $birthMonth;
    private readonly int $birthDay;

    private function __construct(public readonly string $number)
    {
        if (!preg_match(self::PATTERN, $number)) {
            throw new SourceDataException(
                SourceDataException::IDCARD_INVALID,
                '身份证号格式非法（需为18位，末位可为X）',
            );
        }

        $year = (int) substr($number, 6, 4);
        $month = (int) substr($number, 10, 2);
        $day = (int) substr($number, 12, 2);

        // checkdate 同时拦住 02-30、月份越界等非法日期
        if (!checkdate($month, $day, $year)) {
            throw new SourceDataException(
                SourceDataException::IDCARD_INVALID,
                '身份证号中的出生日期非法',
            );
        }

        $sum = 0;
        for ($i = 0; $i < 17; $i++) {
            $sum += (int) $number[$i] * self::WEIGHTS[$i];
        }

        if (self::CHECK_CODES[$sum % 11] !== $number[17]) {
            throw new SourceDataException(
                SourceDataException::IDCARD_INVALID,
                '身份证号校验码不正确',
            );
        }

        $this->birthYear = $year;
        $this->birthMonth = $month;
        $this->birthDay = $day;
    }

    /**
     * 按 GB 11643 严格解析；任何不合法输入都抛 SourceDataException，绝不返回 null。
     */
    public static function parse(string $number): self
    {
        return new self($number);
    }

    /**
     * 周岁年龄，纯整数运算，不分配 DateTime 对象。
     *
     * @param array{year:int,month:int,day:int} $today Clock::parts() 的日期分量
     */
    public function ageAt(array $today): int
    {
        $age = $today['year'] - $this->birthYear;

        // 今年生日未到则减一岁
        if ($today['month'] < $this->birthMonth
            || ($today['month'] === $this->birthMonth && $today['day'] < $this->birthDay)
        ) {
            --$age;
        }

        return $age;
    }

    /**
     * 第 17 位奇数为男、偶数为女。
     *
     * @return 'M'|'F'
     */
    public function gender(): string
    {
        return ((int) $this->number[16]) % 2 === 1 ? 'M' : 'F';
    }

    public function birthYear(): int
    {
        return $this->birthYear;
    }

    public function birthMonth(): int
    {
        return $this->birthMonth;
    }

    public function birthDay(): int
    {
        return $this->birthDay;
    }

    public function __toString(): string
    {
        return $this->number;
    }
}
