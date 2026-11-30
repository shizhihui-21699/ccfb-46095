<?php

declare(strict_types=1);

namespace Icafe\Tests;

use Icafe\Identity\IdCard;
use Icafe\Model\Member;
use Icafe\Model\MemberStatus;
use Icafe\Tests\Support\TestCase;
use function Icafe\Tests\Support\valid_id_card;

require __DIR__ . '/../autoload.php';
require_once __DIR__ . '/Support/id_cards.php';

return static function (TestCase $t): void {
    $id = valid_id_card();

    $base = [
        'memberId' => 1001,
        'realName' => '张三',
        'idCard' => IdCard::parse($id),
        'gender' => 'M',
        'status' => MemberStatus::NORMAL,
        'readerName' => '张三',
        'readerIdCard' => IdCard::parse($id),
        'readerGender' => 'M',
        'readAt' => 1_700_000_000,
        'policeStatus' => null,      // 合法为空
        'policeFetchedAt' => null,   // 合法为空
        'restrictedWindows' => null, // 合法为空（未知，区别于 []）
    ];

    $t->run('Member: __isset 对有值字段返回 true（事故回归：只有__get时恒为false）', static function (TestCase $t) use ($base): void {
        $m = Member::build($base);
        $t->assertTrue(isset($m->status), 'isset(status) 必须为 true');
        $t->assertTrue(isset($m->memberId), 'isset(memberId) 必须为 true');
        $t->assertTrue(!empty($m->realName), '!empty(realName) 必须为 true');
    });

    $t->run('Member: 键存在但值为 null 时 __isset 仍为 true（三态区分）', static function (TestCase $t) use ($base): void {
        $m = Member::build($base);
        $t->assertTrue(isset($m->policeStatus), 'null 值字段 isset 必须为 true，表示"键存在"');
        $t->assertTrue(empty($m->policeStatus), 'null 值 empty 必须为 true，表示"值为空"');
        $t->assertSame('unknown', $m->policeStatus ?? 'unknown', '?? 在 null 时落到默认值');

        $t->assertTrue(isset($m->restrictedWindows));
        $t->assertNull($m->restrictedWindows);
    });

    $t->run('Member: 不存在的字段 __isset 为 false，__get 抛异常', static function (TestCase $t) use ($base): void {
        $m = Member::build($base);
        $t->assertFalse(isset($m->noSuchField));
        $t->assertSame('fallback', $m->noSuchField ?? 'fallback');
        $t->assertThrows(\Icafe\Exception\SourceDataException::class, static fn() => $m->noSuchField);
    });

    $t->run('Member: 有值字段上的 ?? 取真值而非默认值', static function (TestCase $t) use ($base): void {
        $m = Member::build($base);
        $t->assertSame(MemberStatus::NORMAL, $m->status ?? MemberStatus::SUSPENDED);
        $t->assertSame(1001, $m->memberId ?? 0);
    });

    $t->run('Member: 空数组窗口与 null 窗口语义不同且都可被 isset 检测', static function (TestCase $t) use ($base): void {
        $data = $base;
        $data['restrictedWindows'] = [];
        $m = Member::build($data);
        $t->assertTrue(isset($m->restrictedWindows));
        $t->assertSame([], $m->restrictedWindows);

        // 注意：PHP 中 empty([]) 与 empty(null) 都为 true，empty 无法区分这两个语义；
        // 三态区分必须用严格比较 === null / === []，isset 负责区分"键不存在"。
        $mNull = Member::build($base);
        $t->assertTrue($mNull->restrictedWindows === null);
        $t->assertTrue($m->restrictedWindows === []);
        $t->assertTrue($mNull->restrictedWindows !== $m->restrictedWindows);
    });

    $t->run('Member: 身份证字符串别名可经魔术属性读取', static function (TestCase $t) use ($base, $id): void {
        $m = Member::build($base);
        $t->assertTrue(isset($m->idCardNumber));
        $t->assertSame($id, $m->idCardNumber);
        $t->assertSame($id, $m->readerIdCardNumber);
    });

    $t->run('Member: 不可变，__set/__unset 一律拒绝', static function (TestCase $t) use ($base): void {
        $m = Member::build($base);
        $t->assertThrows(\Icafe\Exception\SourceDataException::class, static fn() => $m->status = MemberStatus::REVOKED);
        $t->assertThrows(\Icafe\Exception\SourceDataException::class, static function () use ($m): void {
            unset($m->status);
        });
    });

    $t->run('Member: build 拒绝缺字段、非法 null、未知字段和坏类型', static function (TestCase $t) use ($base): void {
        $missing = $base;
        unset($missing['memberId']);
        $t->assertThrows(\Icafe\Exception\SourceDataException::class, static fn() => Member::build($missing));

        $badNull = $base;
        $badNull['realName'] = null;
        $t->assertThrows(\Icafe\Exception\SourceDataException::class, static fn() => Member::build($badNull));

        $unknown = $base;
        $unknown['extra'] = 1;
        $t->assertThrows(\Icafe\Exception\SourceDataException::class, static fn() => Member::build($unknown));

        $badType = $base;
        $badType['memberId'] = 'abc';
        $t->assertThrows(\Icafe\Exception\SourceDataException::class, static fn() => Member::build($badType));
    });

    $t->run('Member: 来源标注可追溯', static function (TestCase $t) use ($base): void {
        $m = Member::build($base, [
            'realName' => Member::SOURCE_DB,
            'readerName' => Member::SOURCE_READER,
            'policeStatus' => Member::SOURCE_POLICE,
        ]);
        $t->assertSame(Member::SOURCE_DB, $m->sourceOf('realName'));
        $t->assertSame(Member::SOURCE_READER, $m->sourceOf('readerName'));
        $t->assertSame(Member::SOURCE_POLICE, $m->sourceOf('policeStatus'));
        $t->assertNull($m->sourceOf('memberId'));
    });
};
