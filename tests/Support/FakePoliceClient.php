<?php

declare(strict_types=1);

namespace Icafe\Tests\Support;

use Icafe\Exception\PoliceException;
use Icafe\Identity\PoliceClient;
use Icafe\Identity\PoliceVerdict;

/**
 * 假公安客户端：按身份证号返回预置裁决，也可配置成抛异常模拟接口故障。
 */
final class FakePoliceClient implements PoliceClient
{
    /** @var array<string,PoliceVerdict> */
    private array $verdicts = [];

    /** @var array<string,true> */
    private array $failures = [];

    public int $callCount = 0;

    /** @param list<string> $failIdCards */
    public static function failingOn(array $failIdCards): self
    {
        $fake = new self();
        foreach ($failIdCards as $id) {
            $fake->failures[$id] = true;
        }

        return $fake;
    }

    public function setVerdict(string $idCardNumber, PoliceVerdict $verdict): void
    {
        $this->verdicts[$idCardNumber] = $verdict;
    }

    public function lookup(string $idCardNumber): PoliceVerdict
    {
        ++$this->callCount;

        if (isset($this->failures[$idCardNumber])) {
            throw new PoliceException(PoliceException::TRANSPORT_ERROR, '模拟公安接口超时');
        }

        if (!isset($this->verdicts[$idCardNumber])) {
            throw new PoliceException(PoliceException::BAD_RESPONSE, '假客户端未配置该身份证的裁决');
        }

        return $this->verdicts[$idCardNumber];
    }
}
