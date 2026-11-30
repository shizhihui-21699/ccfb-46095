<?php

declare(strict_types=1);

namespace Icafe\Tests;

use Icafe\Exception\PoliceException;
use Icafe\Identity\HttpPoliceClient;
use Icafe\Identity\PoliceVerdict;
use Icafe\Support\FixedClock;
use Icafe\Tests\Support\TestCase;
use function Icafe\Tests\Support\valid_id_card;

require __DIR__ . '/../autoload.php';
require_once __DIR__ . '/Support/id_cards.php';

return static function (TestCase $t): void {
    $now = 1_700_000_000;
    $id = valid_id_card();

    $makeClient = static function (callable $transport) use ($now): HttpPoliceClient {
        return new HttpPoliceClient('https://police.example/lookup', new FixedClock($now), $transport);
    };

    $t->run('HttpPolice: 合法 normal 报文水化成功', static function (TestCase $t) use ($makeClient, $id, $now): void {
        $transport = static fn(): array => ['status' => 200, 'body' => json_encode(['status' => 'normal'], JSON_UNESCAPED_UNICODE)];
        $v = $makeClient($transport)->lookup($id);
        $t->assertSame(PoliceVerdict::NORMAL, $v->status);
        $t->assertSame([], $v->restrictedWindows);
        $t->assertSame($now, $v->fetchedAt);
    });

    $t->run('HttpPolice: 带限制时段的 watch 报文正确解析', static function (TestCase $t) use ($makeClient, $id): void {
        $body = json_encode([
            'status' => 'watch',
            'restrictedWindows' => [
                ['start' => '22:00', 'end' => '08:00', 'weekdays' => [0, 6]],
            ],
        ], JSON_UNESCAPED_UNICODE);
        $transport = static fn(): array => ['status' => 200, 'body' => $body];

        $v = $makeClient($transport)->lookup($id);
        $t->assertSame(PoliceVerdict::WATCH, $v->status);
        $t->assertSame(1, count($v->restrictedWindows));
        $t->assertTrue($v->isWatch());
    });

    $t->run('HttpPolice: HTTP 500 -> PoliceException', static function (TestCase $t) use ($makeClient, $id): void {
        $transport = static fn(): array => ['status' => 500, 'body' => 'err'];
        $e = $t->assertThrows(PoliceException::class, static fn() => $makeClient($transport)->lookup($id));
        $t->assertSame(PoliceException::BAD_STATUS, $e->reason);
    });

    $t->run('HttpPolice: 传输抛异常 -> 包装成 PoliceException', static function (TestCase $t) use ($makeClient, $id): void {
        $transport = static function (): never {
            throw new \RuntimeException('connection refused');
        };
        $e = $t->assertThrows(PoliceException::class, static fn() => $makeClient($transport)->lookup($id));
        $t->assertSame(PoliceException::TRANSPORT_ERROR, $e->reason);
    });

    $t->run('HttpPolice: 坏 JSON / 缺 status / 非法枚举 -> PoliceException', static function (TestCase $t) use ($makeClient, $id): void {
        foreach (['{bad json', '{}', '{"status":"weird"}', '{"status":123}'] as $body) {
            $transport = static fn(): array => ['status' => 200, 'body' => $body];
            $t->assertThrows(PoliceException::class, static fn() => $makeClient($transport)->lookup($id));
        }
    });

    $t->run('HttpPolice: 报文里时段非法 -> PoliceException（不静默忽略）', static function (TestCase $t) use ($makeClient, $id): void {
        $body = json_encode(['status' => 'watch', 'restrictedWindows' => [['start' => '25:00', 'end' => '08:00']]]);
        $transport = static fn(): array => ['status' => 200, 'body' => $body];
        $t->assertThrows(PoliceException::class, static fn() => $makeClient($transport)->lookup($id));
    });

    $t->run('HttpPolice: 响应结构缺字段 -> PoliceException', static function (TestCase $t) use ($makeClient, $id): void {
        $transport = static fn(): array => ['status' => 200];
        $t->assertThrows(PoliceException::class, static fn() => $makeClient($transport)->lookup($id));
    });
};
