<?php

declare(strict_types=1);

/**
 * 热路径性能基准（无外部依赖，纯内存）。
 *
 * 测量三组数据：
 *   1. 显式访问器 vs 魔术 __get 的单次开销对比（解释"热路径为什么走访问器"）
 *   2. 完整准入检查（缓存命中、无网络）的吞吐与单次耗时
 *   3. IdCard 解析（国标校验码计算）的开销，评估刷卡链路成本
 */

require __DIR__ . '/../autoload.php';
require_once __DIR__ . '/../tests/Support/id_cards.php';

use Icafe\Admission\PowerOnGuard;
use Icafe\Identity\ArrayPoliceCache;
use Icafe\Identity\CachedPoliceClient;
use Icafe\Identity\IdCard;
use Icafe\Identity\PoliceVerdict;
use Icafe\Model\Member;
use Icafe\Model\MemberAssembler;
use Icafe\Model\MemberStatus;
use Icafe\Support\SystemClock;
use Icafe\Tests\Support\FakePoliceClient;
use Icafe\Support\FixedClock;

use function Icafe\Tests\Support\valid_id_card;

$id = valid_id_card('110101', 1990, 1, 1, 1);
$now = time();

// ---------- 1. 访问器 vs 魔术 ----------
$member = Member::build([
    'memberId' => 1,
    'realName' => '基准',
    'idCard' => IdCard::parse($id),
    'gender' => 'M',
    'status' => MemberStatus::NORMAL,
    'readerName' => '基准',
    'readerIdCard' => IdCard::parse($id),
    'readerGender' => 'M',
    'readAt' => $now - 5,
    'policeStatus' => null,
    'policeFetchedAt' => null,
    'restrictedWindows' => null,
]);

$iterations = 5_000_000;

$start = hrtime(true);
$sum = 0;
for ($i = 0; $i < $iterations; $i++) {
    $sum += $member->memberId(); // 显式访问器
}
$accessorNs = (hrtime(true) - $start) / $iterations;

$start = hrtime(true);
for ($i = 0; $i < $iterations; $i++) {
    $sum += $member->memberId; // 魔术 __get
}
$magicNs = (hrtime(true) - $start) / $iterations;

$start = hrtime(true);
for ($i = 0; $i < $iterations; $i++) {
    isset($member->status); // 魔术 __isset
}
$issetNs = (hrtime(true) - $start) / $iterations;

echo "== 单次属性访问（纳秒，{$iterations} 次均值）==\n";
printf("显式访问器 memberId() : %6.2f ns\n", $accessorNs);
printf("魔术 __get            : %6.2f ns（%.1fx 访问器）\n", $magicNs, $magicNs / $accessorNs);
printf("魔术 __isset          : %6.2f ns\n", $issetNs);
echo "(sum={$sum}，防止 JIT/OPcache 优化掉循环)\n\n";

// ---------- 2. 完整准入检查（缓存命中）----------
$clock = new FixedClock($now);
$assembler = new MemberAssembler($clock);
$inner = new FakePoliceClient();
$inner->setVerdict($id, PoliceVerdict::create(PoliceVerdict::NORMAL, [], $now));
$cached = new CachedPoliceClient($inner, new ArrayPoliceCache($clock), $clock, 60);
$guard = new PowerOnGuard($assembler, $cached, $clock);

$db = ['memberId' => 1, 'realName' => '基准', 'idCard' => $id, 'gender' => 'M', 'status' => 'normal'];
$reader = ['name' => '基准', 'idCard' => $id, 'gender' => 'M', 'readAt' => $now - 5];

// 预热一次，确保后续全部缓存命中
$guard->check($db, $reader);

$runs = 100_000;
$start = hrtime(true);
$allowed = 0;
for ($i = 0; $i < $runs; $i++) {
    if ($guard->check($db, $reader)->allowed) {
        ++$allowed;
    }
}
$elapsedMs = (hrtime(true) - $start) / 1_000_000;

echo "== 完整开机准入（缓存命中，无网络，{$runs} 次）==\n";
printf("总耗时 %.1f ms，单次 %.2f µs，吞吐 %.0f 次/秒\n", $elapsedMs, $elapsedMs * 1000 / $runs, $runs / ($elapsedMs / 1000));
echo "放行 {$allowed}/{$runs}\n\n";

// ---------- 3. 身份证解析 ----------
$start = hrtime(true);
for ($i = 0; $i < 100_000; $i++) {
    IdCard::parse($id);
}
$idcardMs = (hrtime(true) - $start) / 1_000_000;
echo "== 身份证解析（含国标校验码，10 万次）==\n";
printf("总耗时 %.1f ms，单次 %.2f µs\n\n", $idcardMs, $idcardMs * 1000 / 100_000);

// ---------- 4. 拒绝路径（未成年）----------
$minorId = valid_id_card('110101', 2010, 1, 1, 1);
$inner->setVerdict($minorId, PoliceVerdict::create(PoliceVerdict::NORMAL, [], $now));
$dbMinor = ['memberId' => 2, 'realName' => '小基准', 'idCard' => $minorId, 'gender' => 'M', 'status' => 'normal'];
$readerMinor = ['name' => '小基准', 'idCard' => $minorId, 'gender' => 'M', 'readAt' => $now - 5];

$start = hrtime(true);
for ($i = 0; $i < $runs; $i++) {
    $guard->check($dbMinor, $readerMinor);
}
$elapsedMs = (hrtime(true) - $start) / 1_000_000;
echo "== 拒绝路径（未成年短路，{$runs} 次）==\n";
printf("总耗时 %.1f ms，单次 %.2f µs\n", $elapsedMs, $elapsedMs * 1000 / $runs);

// 引用 SystemClock 确保生产时钟类在基准中也被加载验证
assert((new SystemClock())->now() > 0);
