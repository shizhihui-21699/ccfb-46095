<?php

declare(strict_types=1);

namespace Icafe\Tests\Support;

/**
 * 生成能通过 GB 11643 校验的 18 位测试身份证号。
 *
 * @param string $regionCode 6 位行政区划码
 * @param int $birthYear
 * @param int $birthMonth
 * @param int $birthDay
 * @param int $sequence 顺序码（第17位奇男偶女）
 */
function valid_id_card(
    string $regionCode = '110101',
    int $birthYear = 1990,
    int $birthMonth = 6,
    int $birthDay = 15,
    int $sequence = 1,
): string {
    $body = sprintf(
        '%s%04d%02d%02d%03d',
        $regionCode,
        $birthYear,
        $birthMonth,
        $birthDay,
        $sequence,
    );

    $weights = [7, 9, 10, 5, 8, 4, 2, 1, 6, 3, 7, 9, 10, 5, 8, 4, 2];
    $checkCodes = ['1', '0', 'X', '9', '8', '7', '6', '5', '4', '3', '2'];

    $sum = 0;
    for ($i = 0; $i < 17; $i++) {
        $sum += (int) $body[$i] * $weights[$i];
    }

    return $body . $checkCodes[$sum % 11];
}

/** 把合法身份证的校验码改坏，用于失败用例。 */
function corrupt_check_digit(string $validIdCard): string
{
    $last = $validIdCard[17];
    $replacement = $last === '1' ? '2' : '1';

    return substr($validIdCard, 0, 17) . $replacement;
}
