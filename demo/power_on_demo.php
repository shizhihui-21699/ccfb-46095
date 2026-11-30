<?php

declare(strict_types=1);

/**
 * 端到端演示：模拟门店前台一次开机请求的完整裁决过程。
 * 运行：php demo/power_on_demo.php
 */

require __DIR__ . '/../autoload.php';
require_once __DIR__ . '/../tests/Support/id_cards.php';

use Icafe\Admission\PowerOnGuard;
use Icafe\Identity\ArrayPoliceCache;
use Icafe\Identity\CachedPoliceClient;
use Icafe\Identity\PoliceVerdict;
use Icafe\Identity\TimeWindow;
use Icafe\Model\MemberAssembler;
use Icafe\Support\FixedClock;
use Icafe\Support\StderrLogger;
use Icafe\Tests\Support\FakePoliceClient;
use function Icafe\Tests\Support\valid_id_card;

// 演示时钟固定在 2026-06-15 周一 23:30（夜间限制时段内）
$now = mktime(23, 30, 0, 6, 15, 2026);
$clock = new FixedClock($now);

// 准备三类人员的合法身份证（都能通过国标校验）
$adultNormal = valid_id_card('110101', 1990, 1, 1, 1);
$adultWatch = valid_id_card('310101', 1992, 5, 5, 3);
$adultBlocked = valid_id_card('440101', 1988, 8, 8, 5);
$minor = valid_id_card('440101', 2010, 9, 1, 7);

// 模拟公安接口裁决
$police = new FakePoliceClient();
$police->setVerdict($adultNormal, PoliceVerdict::create(PoliceVerdict::NORMAL, [], $now));
$police->setVerdict($adultWatch, PoliceVerdict::create(PoliceVerdict::WATCH, [
    TimeWindow::fromStrings('22:00', '08:00'), // 夜间禁止上网
], $now));
$police->setVerdict($adultBlocked, PoliceVerdict::create(PoliceVerdict::BLOCKED, [], $now));
$police->setVerdict($minor, PoliceVerdict::create(PoliceVerdict::NORMAL, [], $now));

// 生产形态：缓存装饰器（演示用进程内缓存，生产换 ApcuPoliceCache）
$cachedPolice = new CachedPoliceClient($police, new ArrayPoliceCache($clock), $clock, 60);

$guard = new PowerOnGuard(new MemberAssembler($clock), $cachedPolice, $clock, new StderrLogger());

$makeInput = static function (string $id, string $name, string $gender, array $dbOverride = []) use ($now): array {
    // 注意：+ 运算符左值优先，override 必须放左边才能覆盖默认值
    $db = $dbOverride + ['memberId' => random_int(1000, 9999), 'realName' => $name, 'idCard' => $id, 'gender' => $gender, 'status' => 'normal'];
    $reader = ['name' => $name, 'idCard' => $id, 'gender' => $gender, 'readAt' => $now - 10];

    return [$db, $reader];
};

$scenarios = [
    '成年正常人员（23:30）' => $makeInput($adultNormal, '张三', 'M'),
    '重点关注人员命中夜间窗口' => $makeInput($adultWatch, '李四', 'M'),
    '公安封禁人员' => $makeInput($adultBlocked, '王五', 'M'),
    '未成年（公安状态正常也拒绝）' => $makeInput($minor, '赵小六', 'M'),
    '账号已注销' => $makeInput($adultNormal, '张三', 'M', ['status' => 'revoked']),
];

// 人证不一致场景单独构造：会员卡是张三的，现场刷卡人姓名对不上
$mismatchDb = ['memberId' => 8888, 'realName' => '张三', 'idCard' => $adultNormal, 'gender' => 'M', 'status' => 'normal'];
$mismatchReader = ['name' => '陌生人', 'idCard' => $adultNormal, 'gender' => 'M', 'readAt' => $now - 10];
$scenarios['人证不一致（捡到别人的会员卡）'] = [$mismatchDb, $mismatchReader];

foreach ($scenarios as $label => [$db, $reader]) {
    $decision = $guard->check($db, $reader);
    printf(
        "%s\n  -> %s | reason=%s | %s\n\n",
        $label,
        $decision->allowed ? '✅ 允许开机' : '⛔ 拒绝开机',
        $decision->reason,
        $decision->message,
    );
}

echo "注：拒绝事件同时以 JSON 写入 stderr（见上方日志行），审计系统可直接采集。\n";
