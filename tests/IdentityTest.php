<?php

declare(strict_types=1);

namespace Icafe\Tests;

use Icafe\Exception\SourceDataException;
use Icafe\Identity\IdCard;
use Icafe\Identity\TimeWindow;
use Icafe\Tests\Support\TestCase;
use function Icafe\Tests\Support\corrupt_check_digit;
use function Icafe\Tests\Support\valid_id_card;

require __DIR__ . '/../autoload.php';
require_once __DIR__ . '/Support/id_cards.php';

return static function (TestCase $t): void {
    // ---------------- IdCard ----------------

    $t->run('IdCard: 合法证件解析成功，性别与出生日期正确', static function (TestCase $t): void {
        $male = IdCard::parse(valid_id_card('110101', 1990, 6, 15, 1)); // 第17位奇=男
        $t->assertSame('M', $male->gender());
        $t->assertSame(1990, $male->birthYear());

        $female = IdCard::parse(valid_id_card('110101', 1992, 3, 1, 2)); // 偶=女
        $t->assertSame('F', $female->gender());
    });

    $t->run('IdCard: 周岁计算，生日当天满岁、生日前一天不满岁', static function (TestCase $t): void {
        $card = IdCard::parse(valid_id_card('110101', 2000, 6, 15, 1));

        $before = ['year' => 2018, 'month' => 6, 'day' => 14];
        $t->assertSame(17, $card->ageAt($before));

        $birthday = ['year' => 2018, 'month' => 6, 'day' => 15];
        $t->assertSame(18, $card->ageAt($birthday));

        $after = ['year' => 2018, 'month' => 7, 'day' => 1];
        $t->assertSame(18, $card->ageAt($after));
    });

    $t->run('IdCard: 校验码错误被拒绝', static function (TestCase $t): void {
        $bad = corrupt_check_digit(valid_id_card());
        $t->assertThrows(SourceDataException::class, static fn() => IdCard::parse($bad));
    });

    $t->run('IdCard: 非法出生日期（02-30）被拒绝', static function (TestCase $t): void {
        $t->assertThrows(SourceDataException::class, static fn() => IdCard::parse(valid_id_card('110101', 2000, 2, 30, 1)));
    });

    $t->run('IdCard: 15位一代证、错误长度、非数字字符一律拒绝（fail-closed）', static function (TestCase $t): void {
        $t->assertThrows(SourceDataException::class, static fn() => IdCard::parse('110101900615123'));
        $t->assertThrows(SourceDataException::class, static fn() => IdCard::parse(valid_id_card() . '9'));
        $t->assertThrows(SourceDataException::class, static fn() => IdCard::parse('11010X19900615001X'));
    });

    // ---------------- TimeWindow ----------------

    $t->run('TimeWindow: 同日窗口命中与边界（半开区间）', static function (TestCase $t): void {
        $w = TimeWindow::fromStrings('09:00', '18:00');
        $t->assertTrue($w->contains(['weekday' => 1, 'hour' => 9, 'minute' => 0]));   // 起点含
        $t->assertTrue($w->contains(['weekday' => 1, 'hour' => 17, 'minute' => 59]));
        $t->assertFalse($w->contains(['weekday' => 1, 'hour' => 18, 'minute' => 0]));  // 终点不含
        $t->assertFalse($w->contains(['weekday' => 1, 'hour' => 8, 'minute' => 59]));
    });

    $t->run('TimeWindow: 跨零点窗口两段都命中', static function (TestCase $t): void {
        $w = TimeWindow::fromStrings('22:00', '08:00');
        $t->assertTrue($w->contains(['weekday' => 1, 'hour' => 23, 'minute' => 30]));
        $t->assertTrue($w->contains(['weekday' => 1, 'hour' => 0, 'minute' => 0]));
        $t->assertTrue($w->contains(['weekday' => 1, 'hour' => 7, 'minute' => 59]));
        $t->assertFalse($w->contains(['weekday' => 1, 'hour' => 8, 'minute' => 0]));
        $t->assertFalse($w->contains(['weekday' => 1, 'hour' => 21, 'minute' => 59]));
    });

    $t->run('TimeWindow: 星期过滤生效', static function (TestCase $t): void {
        $w = TimeWindow::fromStrings('22:00', '08:00', [TimeWindow::SATURDAY, TimeWindow::SUNDAY]);
        $t->assertTrue($w->contains(['weekday' => TimeWindow::SATURDAY, 'hour' => 23, 'minute' => 0]));
        $t->assertFalse($w->contains(['weekday' => TimeWindow::MONDAY, 'hour' => 23, 'minute' => 0]));
    });

    $t->run('TimeWindow: 非法时间文本与零长度窗口被拒绝', static function (TestCase $t): void {
        $t->assertThrows(SourceDataException::class, static fn() => TimeWindow::fromStrings('25:00', '08:00'));
        $t->assertThrows(SourceDataException::class, static fn() => TimeWindow::fromStrings('8点', '08:00'));
        $t->assertThrows(SourceDataException::class, static fn() => new TimeWindow(60, 60));
    });
};
