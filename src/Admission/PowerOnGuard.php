<?php

declare(strict_types=1);

namespace Icafe\Admission;

use Icafe\Exception\PoliceException;
use Icafe\Exception\SourceDataException;
use Icafe\Identity\PoliceClient;
use Icafe\Identity\PoliceVerdict;
use Icafe\Model\Member;
use Icafe\Model\MemberAssembler;
use Icafe\Model\MemberStatus;
use Icafe\Support\Clock;
use Icafe\Support\Logger;
use Icafe\Support\NullLogger;

/**
 * 开机准入守卫——本系统的"拿不准就拒绝"总闸门。
 *
 * 检查顺序（先零成本本地、后外部接口，失败短路）：
 *
 *   1. 本地组装校验（无 IO）：三源字段齐全、人证一致、刷卡新鲜
 *      任何异常 -> 拒绝（data_invalid / 各具体 reason）
 *   2. 会员账号状态：停用/注销 -> 拒绝
 *   3. 公安核查：接口故障 -> 拒绝（police_unavailable，绝不放行）
 *      裁决 blocked -> 拒绝；watch -> 进入时段判断
 *   4. 未成年（实名身份证周岁 < 18）-> 拒绝
 *   5. 限制时段：watch 人员或带窗口的裁决命中当前时间 -> 拒绝
 *      窗口字段为 null（未知）而非 []（明确无窗口）时，watch 状态按拒绝处理
 *
 * 性能（上千门店高峰同时开机）：
 *   - 热路径全部显式方法调用 + 整数比较，无魔术分发、无 DateTime 分配；
 *   - 公安结果经 CachedPoliceClient 缓存，绝大多数开机零外部调用；
 *   - 无反射、无属性注解解析、无数据库 ORM  hydration；
 *   - 决策对象只在出口分配一次。
 */
final class PowerOnGuard
{
    public const ALLOWED = 'allowed';

    // 本地数据类
    public const DATA_INVALID = 'data_invalid';
    // 账号状态类
    public const MEMBER_STATUS_BLOCKED = 'member_status_blocked';
    // 公安接口类
    public const POLICE_UNAVAILABLE = 'police_unavailable';
    public const POLICE_BLOCKED = 'police_blocked';
    // 未成年
    public const UNDERAGE = 'underage';
    // 限制时段
    public const RESTRICTED_WINDOW = 'restricted_window';
    public const RESTRICTION_UNKNOWN = 'restriction_unknown';
    // 兜底
    public const UNKNOWN_ERROR = 'unknown_error';

    public const ADULT_AGE = 18;

    public function __construct(
        private readonly MemberAssembler $assembler,
        private readonly PoliceClient $police,
        private readonly Clock $clock,
        private readonly Logger $logger = new NullLogger(),
        private readonly int $adultAge = self::ADULT_AGE,
    ) {
    }

    /**
     * 开机准入主入口。
     *
     * @param array<string,mixed> $dbRow         数据库会员行
     * @param array<string,mixed> $readerPayload 读卡器报文
     */
    public function check(array $dbRow, array $readerPayload): AdmissionDecision
    {
        try {
            return $this->doCheck($dbRow, $readerPayload);
        } catch (PoliceException | SourceDataException $e) {
            // 理论上内层已分别处理，这里防御性兜底：领域异常绝不放行
            return $this->reject($e->reason ?? self::DATA_INVALID, $e->getMessage(), [
                'memberId' => $this->scalar($dbRow['memberId'] ?? null),
            ], $e);
        } catch (\Throwable $e) {
            // 未预期异常（PHP Error 等）：fail-closed，拒绝并保留现场日志
            $this->logger->error('准入检查发生未预期异常，按拒绝处理', [
                'memberId' => $this->scalar($dbRow['memberId'] ?? null),
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return AdmissionDecision::deny(
                self::UNKNOWN_ERROR,
                '准入检查内部异常，按安全策略拒绝开机',
                ['memberId' => $this->scalar($dbRow['memberId'] ?? null)],
            );
        }
    }

    private function doCheck(array $dbRow, array $readerPayload): AdmissionDecision
    {
        // 1. 本地零 IO 校验先跑：脏数据不浪费一次公安调用
        try {
            $prepared = $this->assembler->prepareLocal($dbRow, $readerPayload);
        } catch (SourceDataException $e) {
            return $this->reject($e->reason, $e->getMessage(), [
                'memberId' => $this->scalar($dbRow['memberId'] ?? null),
            ], $e);
        }

        /** @var MemberStatus $status */
        $status = $prepared['fields']['status'];

        // 2. 账号状态
        if ($status->isBlocked()) {
            return $this->reject(
                self::MEMBER_STATUS_BLOCKED,
                "会员账号状态为 {$status->value}，禁止开机",
                ['memberId' => $prepared['fields']['memberId'], 'status' => $status->value],
            );
        }

        // 3. 公安核查（缓存命中时无网络）；任何不确定性都拒绝
        try {
            $member = $this->assembler->withPolice($prepared, $this->police);
        } catch (PoliceException $e) {
            return $this->reject(self::POLICE_UNAVAILABLE, '公安核查服务不可用，按规定拒绝开机', [
                'memberId' => $prepared['fields']['memberId'],
                'detail' => $e->reason,
            ], $e);
        } catch (SourceDataException $e) {
            return $this->reject($e->reason, $e->getMessage(), [
                'memberId' => $prepared['fields']['memberId'],
            ], $e);
        }

        // 3a. 公安直接封禁
        if ($member->policeStatus() === PoliceVerdict::BLOCKED) {
            return $this->reject(self::POLICE_BLOCKED, '公安核查裁决为禁止上网', [
                'memberId' => $member->memberId(),
            ]);
        }

        // 4. 未成年硬规则（年龄来自已校验身份证，纯整数计算）
        $age = $member->ageAt($this->clock->parts());
        if ($age < $this->adultAge) {
            return $this->reject(self::UNDERAGE, "未成年（{$age}周岁）禁止开机", [
                'memberId' => $member->memberId(),
                'age' => $age,
            ]);
        }

        // 5. 限制时段
        $windowDecision = $this->checkWindows($member);
        if ($windowDecision !== null) {
            return $windowDecision;
        }

        return AdmissionDecision::allow([
            'memberId' => $member->memberId(),
            'age' => $age,
            'policeStatus' => $member->policeStatus(),
        ]);
    }

    /**
     * 限制时段判断，三态处理是重点：
     *
     *   restrictedWindows === null 且 watch：配置缺失/未知 -> 拒绝（宁严勿纵）
     *   restrictedWindows === []         ：明确无窗口   -> 该维度放行
     *   非空数组命中当前时间             -> 拒绝
     */
    private function checkWindows(Member $member): ?AdmissionDecision
    {
        $isWatch = $member->policeStatus() === PoliceVerdict::WATCH;
        $windows = $member->restrictedWindows();

        if ($windows === null) {
            if ($isWatch) {
                return $this->reject(
                    self::RESTRICTION_UNKNOWN,
                    '重点关注人员的限制时段配置缺失，按最严格策略拒绝开机',
                    ['memberId' => $member->memberId()],
                );
            }
            // 非 watch 且无窗口数据：没有可执行的时段限制，该维度放行
            return null;
        }

        if ($windows === []) {
            // 接口明确告知当前无生效窗口
            return null;
        }

        $parts = $this->clock->parts();
        foreach ($windows as $window) {
            if ($window->contains($parts)) {
                return $this->reject(
                    self::RESTRICTED_WINDOW,
                    '当前处于限制上网时段，禁止开机',
                    [
                        'memberId' => $member->memberId(),
                        'weekday' => $parts['weekday'],
                        'minuteOfDay' => $parts['hour'] * 60 + $parts['minute'],
                        'watch' => $isWatch,
                    ],
                );
            }
        }

        return null;
    }

    /**
     * 统一拒绝出口：记日志（脱敏，不带身份证号/姓名）、产出决策。
     * 顶层 catch-all 保证任何未预期异常也只会变成"拒绝"，不会误放行。
     *
     * @param array<string,mixed> $context
     */
    private function reject(string $reason, string $message, array $context, ?\Throwable $e = null): AdmissionDecision
    {
        $this->logger->warning('开机被拒绝', ['reason' => $reason, 'context' => $context]
            + ($e !== null ? ['exception' => $e::class] : []));

        return AdmissionDecision::deny($reason, $message, $context);
    }

    private function scalar(mixed $value): mixed
    {
        return is_scalar($value) ? $value : null;
    }
}
