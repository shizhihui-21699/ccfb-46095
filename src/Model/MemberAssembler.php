<?php

declare(strict_types=1);

namespace Icafe\Model;

use Icafe\Exception\PoliceException;
use Icafe\Exception\SourceDataException;
use Icafe\Identity\IdCard;
use Icafe\Identity\PoliceClient;
use Icafe\Identity\PoliceVerdict;
use Icafe\Identity\TimeWindow;
use Icafe\Support\Clock;

/**
 * 会员数据组装器：把三处来源拼成一个满足全部不变量的 Member。
 *
 * 来源：
 *   1. 数据库会员资料（$dbRow）：memberId / realName / id_card / gender / status
 *   2. 身份证读卡器（$readerPayload）：name / idCard / gender / readAt
 *   3. 公安接口（PoliceClient）：status / restrictedWindows
 *
 * 设计为两阶段，便于把"本地纯内存校验"与"网络 IO"分开，
 * 准入流程可以先用零 IO 把脏数据挡在外面，再请求公安接口：
 *   - prepareLocal()：纯函数式校验，返回中间字段数组
 *   - withPolice() ：补公安裁决，产出 Member
 *
 * 所有拿不准的情况（缺字段、不一致、超时、时钟漂移）全部抛异常，
 * 由准入层统一翻译成"拒绝开机"。
 */
final class MemberAssembler
{
    /** 刷卡记录允许的最大年龄（秒）：超过必须重新刷卡 */
    public const DEFAULT_READ_TTL = 300;

    /** 允许的读卡时钟前漂（秒），超过视为伪造/故障 */
    private const READ_FUTURE_SKEW = 30;

    public function __construct(
        private readonly Clock $clock,
        private readonly int $readTtlSeconds = self::DEFAULT_READ_TTL,
    ) {
    }

    /**
     * 第一阶段：本地数据交叉校验，无任何 IO。
     *
     * @param array<string,mixed> $dbRow
     * @param array<string,mixed> $readerPayload
     * @return array{fields:array<string,mixed>, sources:array<string,string>}
     */
    public function prepareLocal(array $dbRow, array $readerPayload): array
    {
        // ---- 必填字段存在性（区分"缺失"与"合法为空"，本地字段一律不允许空）----
        $db = $this->requireFields($dbRow, [
            'memberId', 'realName', 'idCard', 'gender', 'status',
        ], SourceDataException::DB_FIELD_MISSING);

        $reader = $this->requireFields($readerPayload, [
            'name', 'idCard', 'gender', 'readAt',
        ], SourceDataException::READER_FIELD_MISSING);

        // 空白字符串不等于合法值
        foreach (['realName', 'idCard', 'gender'] as $f) {
            $this->rejectBlank($db[$f], "db.{$f}");
        }
        foreach (['name', 'idCard', 'gender'] as $f) {
            $this->rejectBlank($reader[$f], "reader.{$f}");
        }

        // ---- 身份证：构造即校验（格式 + 出生日期 + 国标校验码）----
        $dbIdCard = IdCard::parse((string) $db['idCard']);
        $readerIdCard = IdCard::parse((string) $reader['idCard']);

        // ---- 人证一致：数据库账号与现场证件必须是同一个人 ----
        if (!hash_equals($dbIdCard->number, $readerIdCard->number)) {
            throw new SourceDataException(
                SourceDataException::IDCARD_MISMATCH,
                '数据库身份证号与读卡器不一致，疑似证件调包或账号借用',
            );
        }

        // 读卡器性别必须与身份证编码性别一致（读卡器固件可能被篡改/故障）
        $readerGender = $this->normalizeGender((string) $reader['gender'], 'reader.gender');
        if ($readerGender !== $dbIdCard->gender()) {
            throw new SourceDataException(
                SourceDataException::GENDER_MISMATCH,
                '读卡器性别与身份证编码性别不一致',
            );
        }

        $dbGender = $this->normalizeGender((string) $db['gender'], 'db.gender');
        if ($dbGender !== $dbIdCard->gender()) {
            throw new SourceDataException(
                SourceDataException::GENDER_MISMATCH,
                '会员资料性别与身份证编码性别不一致',
            );
        }

        // 实名姓名与读卡姓名：比对去除空白后的精确值
        $dbName = trim((string) $db['realName']);
        $readerName = trim((string) $reader['name']);
        if ($dbName === '' || $readerName === '') {
            throw new SourceDataException(SourceDataException::FIELD_BLANK, '姓名不能为空');
        }
        if (!hash_equals($dbName, $readerName)) {
            throw new SourceDataException(
                SourceDataException::NAME_MISMATCH,
                '读卡器姓名与实名姓名不一致',
            );
        }

        // ---- 刷卡时效：必须是近期刷卡，拒绝回放旧记录 ----
        $readAt = $this->parseTimestamp($reader['readAt'], 'reader.readAt');
        $now = $this->clock->now();

        if ($readAt > $now + self::READ_FUTURE_SKEW) {
            throw new SourceDataException(
                SourceDataException::READ_IN_FUTURE,
                '刷卡时间落在未来，门店时钟异常或数据被伪造',
            );
        }
        if ($now - $readAt > $this->readTtlSeconds) {
            throw new SourceDataException(
                SourceDataException::READ_STALE,
                "刷卡记录已超过 {$this->readTtlSeconds} 秒，请重新刷卡",
            );
        }

        $memberId = $this->parseInt($db['memberId'], 'db.memberId');
        $status = MemberStatus::fromString((string) $db['status']);

        $fields = [
            'memberId' => $memberId,
            'realName' => $dbName,
            'idCard' => $dbIdCard,
            'gender' => $dbGender,
            'status' => $status,
            'readerName' => $readerName,
            'readerIdCard' => $readerIdCard,
            'readerGender' => $readerGender,
            'readAt' => $readAt,
            // 公安字段先占位，第二阶段填充；保持 schema 三态语义清晰
            'policeStatus' => null,
            'policeFetchedAt' => null,
            'restrictedWindows' => null,
        ];

        $sources = [
            'memberId' => Member::SOURCE_DB,
            'realName' => Member::SOURCE_DB,
            'idCard' => Member::SOURCE_DB,
            'gender' => Member::SOURCE_DB,
            'status' => Member::SOURCE_DB,
            'readerName' => Member::SOURCE_READER,
            'readerIdCard' => Member::SOURCE_READER,
            'readerGender' => Member::SOURCE_READER,
            'readAt' => Member::SOURCE_READER,
        ];

        return ['fields' => $fields, 'sources' => $sources];
    }

    /**
     * 第二阶段：请求公安接口并补齐字段。
     * 接口不可用时 PoliceException 直接向上抛（准入层拒绝开机），不会产出"无公安数据"的会员。
     *
     * @param array{fields:array<string,mixed>, sources:array<string,string>} $prepared
     */
    public function withPolice(array $prepared, PoliceClient $police): Member
    {
        /** @var IdCard $idCard */
        $idCard = $prepared['fields']['idCard'];

        $verdict = $police->lookup($idCard->number);

        return $this->withVerdict($prepared, $verdict);
    }

    /**
     * 与 withPolice 对称的裁决注入入口，单测和"已有裁决"的调用链直接用它，免打网络。
     *
     * @param array{fields:array<string,mixed>, sources:array<string,string>} $prepared
     */
    public function withVerdict(array $prepared, PoliceVerdict $verdict): Member
    {
        $fields = $prepared['fields'];
        $sources = $prepared['sources'];

        $fields['policeStatus'] = $verdict->status;
        $fields['policeFetchedAt'] = $verdict->fetchedAt;
        // 注意区分：null（未知/未取得）与 []（接口明确告知当前无窗口）
        $fields['restrictedWindows'] = $verdict->restrictedWindows === []
            ? []
            : $this->cloneWindows($verdict->restrictedWindows);

        $sources['policeStatus'] = Member::SOURCE_POLICE;
        $sources['policeFetchedAt'] = Member::SOURCE_POLICE;
        $sources['restrictedWindows'] = Member::SOURCE_POLICE;

        return Member::build($fields, $sources);
    }

    /**
     * 一步到位的便捷方法（内部仍是两阶段）。
     *
     * @param array<string,mixed> $dbRow
     * @param array<string,mixed> $readerPayload
     */
    public function assemble(array $dbRow, array $readerPayload, PoliceClient $police): Member
    {
        $prepared = $this->prepareLocal($dbRow, $readerPayload);

        return $this->withPolice($prepared, $police);
    }

    /** @param list<TimeWindow> $windows @return list<TimeWindow> */
    private function cloneWindows(array $windows): array
    {
        $cloned = [];
        foreach ($windows as $w) {
            $cloned[] = new TimeWindow($w->startMinute, $w->endMinute, $w->weekdays);
        }

        return $cloned;
    }

    /**
     * @param array<string,mixed> $row
     * @param list<string> $required
     * @return array<string,mixed>
     */
    private function requireFields(array $row, array $required, string $reason): array
    {
        $missing = [];
        foreach ($required as $f) {
            if (!array_key_exists($f, $row) || $row[$f] === null) {
                $missing[] = $f;
            }
        }
        if ($missing !== []) {
            throw new SourceDataException($reason, '必填字段缺失或为 null：' . implode(',', $missing));
        }

        return $row;
    }

    private function rejectBlank(mixed $value, string $field): void
    {
        if (is_string($value) && trim($value) === '') {
            throw new SourceDataException(SourceDataException::FIELD_BLANK, "字段为纯空白：{$field}");
        }
    }

    /** @return 'M'|'F' */
    private function normalizeGender(string $gender, string $field): string
    {
        $g = strtoupper(trim($gender));
        if ($g === 'M' || $g === 'F') {
            return $g;
        }
        if ($g === '1' || $g === '男') {
            return 'M';
        }
        if ($g === '2' || $g === '女') {
            return 'F';
        }

        throw new SourceDataException(SourceDataException::TYPE_MISMATCH, "性别取值非法：{$field}={$gender}");
    }

    private function parseTimestamp(mixed $value, string $field): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d+$/', $value)) {
            return (int) $value;
        }

        throw new SourceDataException(SourceDataException::READ_AT_INVALID, "时间戳非法：{$field}");
    }

    private function parseInt(mixed $value, string $field): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value)) {
            return (int) $value;
        }

        throw new SourceDataException(SourceDataException::FIELD_NOT_INT, "整数字段非法：{$field}");
    }
}
