<?php

declare(strict_types=1);

namespace Icafe\Tests;

use Icafe\Tests\Support\TestCase;

require __DIR__ . '/../autoload.php';
require_once __DIR__ . '/Support/id_cards.php';

$case = new TestCase();

$suites = [
    '会员模型 / 魔术方法三态' => require __DIR__ . '/MemberModelTest.php',
    '身份证与限制时段' => require __DIR__ . '/IdentityTest.php',
    '三源组装器' => require __DIR__ . '/AssemblerTest.php',
    '公安 HTTP 客户端' => require __DIR__ . '/HttpPoliceClientTest.php',
    '开机准入守卫（端到端）' => require __DIR__ . '/PowerOnGuardTest.php',
];

foreach ($suites as $name => $suite) {
    echo "\n== {$name} ==\n";
    $suite($case);
}

echo "\n----------------------------------------\n";
echo "通过 {$case->passed} 项，失败 {$case->failed} 项\n";

if ($case->failed > 0) {
    echo "\n失败明细：\n";
    foreach ($case->failures as $f) {
        echo "  - {$f}\n";
    }
    exit(1);
}

echo "全部通过。\n";
