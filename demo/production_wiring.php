<?php

declare(strict_types=1);

/**
 * 生产环境装配示例（工厂模式）。
 *
 * 门店前台/网关只需：
 *   $guard = require 'production_wiring.php';
 *   $decision = $guard->check($dbRow, $readerPayload);
 *
 * 依赖全部在此集中构造，业务代码不接触具体实现。
 */

require __DIR__ . '/../autoload.php';

use Icafe\Admission\PowerOnGuard;
use Icafe\Identity\ApcuPoliceCache;
use Icafe\Identity\CachedPoliceClient;
use Icafe\Identity\HttpPoliceClient;
use Icafe\Model\MemberAssembler;
use Icafe\Support\StderrLogger;
use Icafe\Support\SystemClock;

$clock = new SystemClock();
$logger = new StderrLogger();

// 1. 真实公安 HTTP 客户端：1s 连接 / 2s 总超时，快速失败而非拖垮前台
$httpPolice = new HttpPoliceClient(
    endpoint: (string) (getenv('POLICE_API_ENDPOINT') ?: 'https://police.gov/local-lookup'),
    clock: $clock,
    options: ['connectTimeout' => 1.0, 'timeout' => 2.0],
);

// 2. APCu 本机共享缓存 + 装饰器：TTL 60s，高峰期同人员换机/重登零外部调用
//    若部署环境无 APCu，降级为 new ArrayPoliceCache($clock)
$cache = extension_loaded('apcu')
    ? new ApcuPoliceCache()
    : new \Icafe\Identity\ArrayPoliceCache($clock);

$cachedPolice = new CachedPoliceClient(
    delegate: $httpPolice,
    cache: $cache,
    clock: $clock,
    ttlSeconds: 60,
    logger: $logger,
);

// 3. 组装器（刷卡有效期 5 分钟）与准入守卫
$assembler = new MemberAssembler($clock, readTtlSeconds: 300);

return new PowerOnGuard(
    assembler: $assembler,
    police: $cachedPolice,
    clock: $clock,
    logger: $logger,
);
