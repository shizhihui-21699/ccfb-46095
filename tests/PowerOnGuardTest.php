<?php

declare(strict_types=1);

namespace Icafe\Tests;

use Icafe\Admission\PowerOnGuard;
use Icafe\Identity\ArrayPoliceCache;
use Icafe\Identity\CachedPoliceClient;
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
 * 构造一份与时钟对齐的数据库行 + 读卡器报文（刷卡时间 = now - 5s）。
 *
 * @return array{0:array<string,mixed>,1:array<string,mixed>}
 */
function guard_fixtures(string $id, int $now, string $gender): array
{
    $db = [
        'memberId' => 3003,
        'realName' => '赵六',
        'idCard' => $id,
        'gender' => $gender,
        'status' => 'normal',
    ];
    $reader = [
        'name' => '赵六',
        'idCard' => $id,
        'gender' => $gender,
        'readAt' => $now - 5,
    ];

    return [$db, $reader];
}

return static function (TestCase $t): void {
    // 固定在 2026-06-15(周一) 12:00 本地时间
    $baseNow = mktime(12, 0, 0, 6, 15, 2026);

    $adultId = valid_id_card('110101', 1990, 1, 1, 1);     // 36 岁男
    $minorId = valid_id_card('110101', 2010, 1, 1, 1);     // 16 岁男
    $birthdayTodayAdult = valid_id_card('110101', 2008, 6, 15, 1); // 当天满 18
    $birthdayTomorrowMinor = valid_id_card('110101', 2008, 6, 16, 1); // 明天才满 18

    // 每个用例拿独立时钟/组装器，杜绝测试间的时钟污染
    $newKit = static function (?int $now = null) use ($baseNow): array {
        $clock = new FixedClock($now ?? $baseNow);

        return [$clock, new MemberAssembler($clock)];
    };

    // 轻量工厂闭包（避免再引入类）
    $factory = static function (FixedClock $clock, MemberAssembler $assembler): \Closure {
        return static fn(\Icafe\Identity\PoliceClient $police): PowerOnGuard
            => new PowerOnGuard($assembler, $police, $clock);
    };

    $t->run('准入: 成年 + normal 裁决 -> 允许', static function (TestCase $t) use ($newKit, $factory, $adultId, $baseNow): void {
        [$clock, $assembler] = $newKit();
        $police = new FakePoliceClient();
        $police->setVerdict($adultId, PoliceVerdict::create(PoliceVerdict::NORMAL, [], $baseNow));
        [$db, $reader] = guard_fixtures($adultId, $baseNow, 'M');

        $d = $factory($clock, $assembler)($police)->check($db, $reader);
        $t->assertTrue($d->allowed);
        $t->assertSame(PowerOnGuard::ALLOWED, $d->reason);
    });

    $t->run('准入【事故回归】: isset 前置判断不再跳过限制检查，blocked 必被挡', static function (TestCase $t) use ($newKit, $factory, $adultId, $baseNow): void {
        [$clock, $assembler] = $newKit();
        $police = new FakePoliceClient();
        $police->setVerdict($adultId, PoliceVerdict::create(PoliceVerdict::BLOCKED, [], $baseNow));
        [$db, $reader] = guard_fixtures($adultId, $baseNow, 'M');

        // 先组装出 Member，验证与旧系统同构的 isset 风格写法
        $member = $assembler->assemble($db, $reader, $police);
        $t->assertTrue(isset($member->policeStatus), 'isset 现在能正确反映字段存在');
        $t->assertTrue(isset($member->restrictedWindows), '窗口字段存在性可检测');

        $legacyStyle = static function (Member $m): bool {
            if (!isset($m->policeStatus)) {
                return true; // 旧 bug：字段"不存在"直接放行
            }

            return $m->policeStatus() !== PoliceVerdict::BLOCKED;
        };
        $t->assertFalse($legacyStyle($member), 'blocked 人员不能被旧风格写法放行');

        $d = $factory($clock, $assembler)($police)->check($db, $reader);
        $t->assertFalse($d->allowed);
        $t->assertSame(PowerOnGuard::POLICE_BLOCKED, $d->reason);
    });

    $t->run('准入: 未成年 -> 拒绝（即使公安裁决 normal）', static function (TestCase $t) use ($newKit, $factory, $minorId, $baseNow): void {
        [$clock, $assembler] = $newKit();
        $police = new FakePoliceClient();
        $police->setVerdict($minorId, PoliceVerdict::create(PoliceVerdict::NORMAL, [], $baseNow));
        [$db, $reader] = guard_fixtures($minorId, $baseNow, 'M');

        $d = $factory($clock, $assembler)($police)->check($db, $reader);
        $t->assertFalse($d->allowed);
        $t->assertSame(PowerOnGuard::UNDERAGE, $d->reason);
        $t->assertSame(16, $d->context['age']);
    });

    $t->run('准入: 18岁生日当天允许，生日前一天仍按未成年拒绝', static function (TestCase $t) use ($newKit, $factory, $birthdayTodayAdult, $birthdayTomorrowMinor, $baseNow): void {
        [$clock, $assembler] = $newKit();
        $police = new FakePoliceClient();
        foreach ([$birthdayTodayAdult, $birthdayTomorrowMinor] as $id) {
            $police->setVerdict($id, PoliceVerdict::create(PoliceVerdict::NORMAL, [], $baseNow));
        }
        $makeGuard = $factory($clock, $assembler);

        [$db1, $r1] = guard_fixtures($birthdayTodayAdult, $baseNow, 'M');
        $t->assertTrue($makeGuard($police)->check($db1, $r1)->allowed);

        [$db2, $r2] = guard_fixtures($birthdayTomorrowMinor, $baseNow, 'M');
        $d = $makeGuard($police)->check($db2, $r2);
        $t->assertFalse($d->allowed);
        $t->assertSame(PowerOnGuard::UNDERAGE, $d->reason);
    });

    $t->run('准入: blocked 裁决 -> 拒绝', static function (TestCase $t) use ($newKit, $factory, $adultId, $baseNow): void {
        [$clock, $assembler] = $newKit();
        $police = new FakePoliceClient();
        $police->setVerdict($adultId, PoliceVerdict::create(PoliceVerdict::BLOCKED, [], $baseNow));
        [$db, $reader] = guard_fixtures($adultId, $baseNow, 'M');

        $d = $factory($clock, $assembler)($police)->check($db, $reader);
        $t->assertFalse($d->allowed);
        $t->assertSame(PowerOnGuard::POLICE_BLOCKED, $d->reason);
    });

    $t->run('准入: watch 命中限制时段 -> 拒绝；时段外 -> 允许（独立时钟）', static function (TestCase $t) use ($adultId, $baseNow): void {
        $clock = new FixedClock($baseNow);
        $assembler = new MemberAssembler($clock);
        $police = new FakePoliceClient();
        // 22:00-08:00 跨零点窗口；当前 12:00 不在窗口内
        $police->setVerdict($adultId, PoliceVerdict::create(PoliceVerdict::WATCH, [
            TimeWindow::fromStrings('22:00', '08:00'),
        ], $baseNow));
        [$db, $reader] = guard_fixtures($adultId, $baseNow, 'M');
        $guard = new PowerOnGuard($assembler, $police, $clock);

        $t->assertTrue($guard->check($db, $reader)->allowed, '12点不在夜间窗口');

        // 只拨这一个用例自己的时钟，并同步刷新刷卡时间
        $night = mktime(23, 0, 0, 6, 15, 2026);
        $clock->set($night);
        $reader['readAt'] = $night - 5;
        $d = $guard->check($db, $reader);
        $t->assertFalse($d->allowed);
        $t->assertSame(PowerOnGuard::RESTRICTED_WINDOW, $d->reason);
    });

    $t->run('准入: watch + 窗口未知(null) -> 拒绝；明确空窗口([]) -> 允许', static function (TestCase $t) use ($newKit, $factory, $adultId, $baseNow): void {
        [$clock, $assembler] = $newKit();
        $police = new FakePoliceClient();
        $police->setVerdict($adultId, PoliceVerdict::create(PoliceVerdict::WATCH, [], $baseNow));
        [$db, $reader] = guard_fixtures($adultId, $baseNow, 'M');

        // [] 是接口明确告知"当前无窗口" -> 允许
        $t->assertTrue($factory($clock, $assembler)($police)->check($db, $reader)->allowed);

        // null 是"未知"三态：手工构造该状态，用反射直接验证守卫的限制时段规则
        $prepared = $assembler->prepareLocal($db, $reader);
        $fields = $prepared['fields'];
        $fields['policeStatus'] = PoliceVerdict::WATCH;
        $fields['policeFetchedAt'] = $baseNow;
        $fields['restrictedWindows'] = null; // 未知，而不是 []
        $sources = $prepared['sources'] + [
            'policeStatus' => Member::SOURCE_POLICE,
            'policeFetchedAt' => Member::SOURCE_POLICE,
            'restrictedWindows' => Member::SOURCE_POLICE,
        ];
        $unknownMember = Member::build($fields, $sources);

        $method = new \ReflectionMethod(PowerOnGuard::class, 'checkWindows');
        $decision = $method->invoke($factory($clock, $assembler)($police), $unknownMember);
        $t->assertTrue($decision !== null && !$decision->allowed);
        $t->assertSame(PowerOnGuard::RESTRICTION_UNKNOWN, $decision->reason);
    });

    $t->run('准入: 公安接口故障 -> 拒绝且原因 police_unavailable', static function (TestCase $t) use ($newKit, $factory, $adultId, $baseNow): void {
        [$clock, $assembler] = $newKit();
        $police = FakePoliceClient::failingOn([$adultId]);
        [$db, $reader] = guard_fixtures($adultId, $baseNow, 'M');

        $d = $factory($clock, $assembler)($police)->check($db, $reader);
        $t->assertFalse($d->allowed);
        $t->assertSame(PowerOnGuard::POLICE_UNAVAILABLE, $d->reason);
    });

    $t->run('准入: 账号停用/注销 -> 拒绝，且不触发公安调用（本地短路）', static function (TestCase $t) use ($newKit, $adultId, $baseNow): void {
        [$clock, $assembler] = $newKit();
        $police = new FakePoliceClient();
        [$db, $reader] = guard_fixtures($adultId, $baseNow, 'M');
        $db['status'] = 'revoked';

        $d = (new PowerOnGuard($assembler, $police, $clock))->check($db, $reader);
        $t->assertFalse($d->allowed);
        $t->assertSame(PowerOnGuard::MEMBER_STATUS_BLOCKED, $d->reason);
        $t->assertSame(0, $police->callCount, '本地拒绝不应再请求公安接口');
    });

    $t->run('准入: 本地脏数据（人证不一致）-> 拒绝，且不触发公安调用', static function (TestCase $t) use ($newKit, $adultId, $baseNow): void {
        [$clock, $assembler] = $newKit();
        $police = new FakePoliceClient();
        [$db, $reader] = guard_fixtures($adultId, $baseNow, 'M');
        $reader['name'] = '别人';

        $d = (new PowerOnGuard($assembler, $police, $clock))->check($db, $reader);
        $t->assertFalse($d->allowed);
        $t->assertSame(0, $police->callCount);
    });

    $t->run('准入: 缓存命中时第二次开机零公安调用', static function (TestCase $t) use ($adultId, $baseNow): void {
        $clock = new FixedClock($baseNow);
        $assembler = new MemberAssembler($clock);
        $inner = new FakePoliceClient();
        $inner->setVerdict($adultId, PoliceVerdict::create(PoliceVerdict::NORMAL, [], $baseNow));
        $cached = new CachedPoliceClient($inner, new ArrayPoliceCache($clock), $clock, 60);
        [$db, $reader] = guard_fixtures($adultId, $baseNow, 'M');

        $guard = new PowerOnGuard($assembler, $cached, $clock);
        $t->assertTrue($guard->check($db, $reader)->allowed);
        $t->assertTrue($guard->check($db, $reader)->allowed);
        $t->assertSame(1, $inner->callCount, '第二次必须命中缓存');
    });

    $t->run('准入: 缓存 TTL 过期后重新查询', static function (TestCase $t) use ($adultId, $baseNow): void {
        $clock = new FixedClock($baseNow);
        $assembler = new MemberAssembler($clock);
        $inner = new FakePoliceClient();
        $inner->setVerdict($adultId, PoliceVerdict::create(PoliceVerdict::NORMAL, [], $baseNow));
        $cached = new CachedPoliceClient($inner, new ArrayPoliceCache($clock), $clock, 60);
        [$db, $reader] = guard_fixtures($adultId, $baseNow, 'M');

        $guard = new PowerOnGuard($assembler, $cached, $clock);
        $guard->check($db, $reader);
        $clock->advance(61);
        $reader['readAt'] = $clock->now() - 5; // 同步刷新刷卡时间，避免被时效校验拦截
        $guard->check($db, $reader);
        $t->assertSame(2, $inner->callCount);
    });

    $t->run('准入: 未预期异常被兜底为拒绝（绝不放行）', static function (TestCase $t) use ($newKit, $adultId, $baseNow): void {
        [$clock, $assembler] = $newKit();
        $police = new class implements \Icafe\Identity\PoliceClient {
            public function lookup(string $idCardNumber): PoliceVerdict
            {
                throw new \Error('模拟致命错误');
            }
        };
        [$db, $reader] = guard_fixtures($adultId, $baseNow, 'M');

        $d = (new PowerOnGuard($assembler, $police, $clock))->check($db, $reader);
        $t->assertFalse($d->allowed);
        $t->assertSame(PowerOnGuard::UNKNOWN_ERROR, $d->reason, '契约外的 Throwable 走兜底拒绝');
    });
};
