<?php

declare(strict_types=1);

namespace Icafe\Tests;

use Icafe\Exception\SourceDataException;
use Icafe\Identity\PoliceVerdict;
use Icafe\Identity\TimeWindow;
use Icafe\Model\Member;
use Icafe\Model\MemberAssembler;
use Icafe\Tests\Support\FakePoliceClient;
use Icafe\Support\FixedClock;
use Icafe\Tests\Support\TestCase;
use function Icafe\Tests\Support\valid_id_card;

require __DIR__ . '/../autoload.php';
require_once __DIR__ . '/Support/id_cards.php';

/**
 * @return array{0:array<string,mixed>,1:array<string,mixed>}
 */
function fixtures(string $id, int $now, string $gender = 'M'): array
{
    $db = [
        'memberId' => 2002,
        'realName' => '李四',
        'idCard' => $id,
        'gender' => $gender,
        'status' => 'normal',
    ];
    $reader = [
        'name' => '李四',
        'idCard' => $id,
        'gender' => $gender,
        'readAt' => $now - 10,
    ];

    return [$db, $reader];
}

return static function (TestCase $t): void {
    $now = mktime(12, 0, 0, 6, 15, 2026);
    $clock = new FixedClock($now);
    $assembler = new MemberAssembler($clock);
    $id = valid_id_card('110101', 1990, 6, 15, 1);

    $t->run('Assembler: 三源正常组装，字段来源标注正确', static function (TestCase $t) use ($assembler, $clock, $id, $now): void {
        [$db, $reader] = fixtures($id, $now);
        $verdict = PoliceVerdict::create(PoliceVerdict::NORMAL, [], $now);
        $member = $assembler->withVerdict($assembler->prepareLocal($db, $reader), $verdict);

        $t->assertSame(2002, $member->memberId());
        $t->assertSame('normal', $member->policeStatus());
        $t->assertSame([], $member->restrictedWindows(), '明确空窗口必须是 [] 而非 null');
        $t->assertSame(Member::SOURCE_DB, $member->sourceOf('status'));
        $t->assertSame(Member::SOURCE_READER, $member->sourceOf('readAt'));
        $t->assertSame(Member::SOURCE_POLICE, $member->sourceOf('policeStatus'));
    });

    $t->run('Assembler: 未补公安裁决前，公安字段保持 null 三态', static function (TestCase $t) use ($assembler, $id, $now): void {
        [$db, $reader] = fixtures($id, $now);
        $prepared = $assembler->prepareLocal($db, $reader);
        $t->assertNull($prepared['fields']['policeStatus']);
        $t->assertNull($prepared['fields']['restrictedWindows']);
    });

    $t->run('Assembler: 数据库缺字段 / 读卡器缺字段', static function (TestCase $t) use ($assembler, $id, $now): void {
        [$db, $reader] = fixtures($id, $now);
        unset($db['status']);
        $e = $t->assertThrows(SourceDataException::class, static fn() => $assembler->prepareLocal($db, $reader));
        $t->assertSame(SourceDataException::DB_FIELD_MISSING, $e->reason);

        [$db, $reader] = fixtures($id, $now);
        unset($reader['readAt']);
        $e = $t->assertThrows(SourceDataException::class, static fn() => $assembler->prepareLocal($db, $reader));
        $t->assertSame(SourceDataException::READER_FIELD_MISSING, $e->reason);
    });

    $t->run('Assembler: 数据库与读卡器身份证不一致 -> 拒绝', static function (TestCase $t) use ($assembler, $id, $now): void {
        [$db, $reader] = fixtures($id, $now);
        $other = valid_id_card('310101', 1990, 6, 15, 3);
        $reader['idCard'] = $other;
        $e = $t->assertThrows(SourceDataException::class, static fn() => $assembler->prepareLocal($db, $reader));
        $t->assertSame(SourceDataException::IDCARD_MISMATCH, $e->reason);
    });

    $t->run('Assembler: 姓名不一致 -> 拒绝', static function (TestCase $t) use ($assembler, $id, $now): void {
        [$db, $reader] = fixtures($id, $now);
        $reader['name'] = '王五';
        $e = $t->assertThrows(SourceDataException::class, static fn() => $assembler->prepareLocal($db, $reader));
        $t->assertSame(SourceDataException::NAME_MISMATCH, $e->reason);
    });

    $t->run('Assembler: 读卡器性别与身份证冲突 -> 拒绝', static function (TestCase $t) use ($assembler, $id, $now): void {
        [$db, $reader] = fixtures($id, $now);
        $reader['gender'] = 'F'; // 证件第17位为1=男
        $e = $t->assertThrows(SourceDataException::class, static fn() => $assembler->prepareLocal($db, $reader));
        $t->assertSame(SourceDataException::GENDER_MISMATCH, $e->reason);
    });

    $t->run('Assembler: 刷卡记录过期 -> 拒绝', static function (TestCase $t) use ($clock, $id, $now): void {
        $strict = new MemberAssembler($clock, 60);
        [$db, $reader] = fixtures($id, $now);
        $reader['readAt'] = $now - 120;
        $e = $t->assertThrows(SourceDataException::class, static fn() => $strict->prepareLocal($db, $reader));
        $t->assertSame(SourceDataException::READ_STALE, $e->reason);
    });

    $t->run('Assembler: 刷卡时间在未来 -> 拒绝', static function (TestCase $t) use ($assembler, $id, $now): void {
        [$db, $reader] = fixtures($id, $now);
        $reader['readAt'] = $now + 300;
        $e = $t->assertThrows(SourceDataException::class, static fn() => $assembler->prepareLocal($db, $reader));
        $t->assertSame(SourceDataException::READ_IN_FUTURE, $e->reason);
    });

    $t->run('Assembler: 空白字符串、非法状态、坏身份证 -> 拒绝', static function (TestCase $t) use ($assembler, $id, $now): void {
        [$db, $reader] = fixtures($id, $now);
        $db['realName'] = '   ';
        $t->assertThrows(SourceDataException::class, static fn() => $assembler->prepareLocal($db, $reader));

        [$db, $reader] = fixtures($id, $now);
        $db['status'] = 'banned';
        $t->assertThrows(SourceDataException::class, static fn() => $assembler->prepareLocal($db, $reader));

        [$db, $reader] = fixtures($id, $now);
        $db['idCard'] = substr($id, 0, 17) . '0';
        $t->assertThrows(SourceDataException::class, static fn() => $assembler->prepareLocal($db, $reader));
    });

    $t->run('Assembler: 便捷组装方法内部调用公安客户端', static function (TestCase $t) use ($assembler, $clock, $id, $now): void {
        [$db, $reader] = fixtures($id, $now);
        $police = new FakePoliceClient();
        $police->setVerdict($id, PoliceVerdict::create(PoliceVerdict::WATCH, [
            TimeWindow::fromStrings('22:00', '08:00'),
        ], $now));

        $member = $assembler->assemble($db, $reader, $police);
        $t->assertSame(1, $police->callCount);
        $t->assertSame(PoliceVerdict::WATCH, $member->policeStatus());
        $t->assertSame(1, count($member->restrictedWindows()));
    });
};
