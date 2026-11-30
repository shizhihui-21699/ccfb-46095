<?php

declare(strict_types=1);

namespace Icafe\Model;

use Icafe\Exception\SourceDataException;
use Icafe\Identity\IdCard;
use Icafe\Identity\TimeWindow;

/**
 * 会员模型（不可变值对象）。
 *
 * 字段全部存于内部数组 $data，通过魔术方法对外暴露——但与故障代码的关键区别是：
 *
 *   1. __get 必须与 __isset 成对实现。PHP 中 isset()/empty() 对重载属性只调用
 *      __isset，没有 __isset 时永远返回 false，于是 `isset($m->status)`、
 *      `!empty($m->status)` 这类限制检查的前置判断全部失效，检查被整段跳过。
 *   2. __isset 用 array_key_exists() 而不是 isset($this->data[$k])：
 *      前者区分"键存在但值为 null（合法为空）"与"键根本不存在（数据缺失）"，
 *      后者会把 null 也当成不存在，三态塌缩成两态，空值语义丢失。
 *   3. 热路径（开机准入）一律走显式访问器，零魔术开销；魔术方法只服务框架层
 *      （模板、数组式工具、序列化器等）的通用属性访问。
 *
 * 三态语义：
 *   - 键不存在         -> 数据缺失     -> 组装阶段直接拒绝（fail-closed）
 *   - 键存在、值为 null -> 合法为空     -> 业务按"未知"处理，限制检查宁严勿纵
 *   - 键存在、有值      -> 正常使用
 */
final class Member
{
    public const SOURCE_DB = 'db';
    public const SOURCE_READER = 'reader';
    public const SOURCE_POLICE = 'police';

    /**
     * 字段 schema：field => [nullable, type]
     * type 取值：int | string | status | idcard | windows
     */
    private const SCHEMA = [
        // ---- 数据库（会员资料）----
        'memberId'          => [false, 'int'],
        'realName'          => [false, 'string'],
        'idCard'            => [false, 'idcard'],   // 内部存 IdCard 对象
        'gender'            => [false, 'string'],   // 'M' | 'F'
        'status'            => [false, 'status'],   // MemberStatus
        // ---- 身份证读卡器 ----
        'readerName'        => [false, 'string'],
        'readerIdCard'      => [false, 'idcard'],
        'readerGender'      => [false, 'string'],
        'readAt'            => [false, 'int'],      // 刷卡 Unix 时间戳
        // ---- 公安接口 ----
        // null = 公安侧无限制记录（接口明确返回"正常"）；
        // 注意：接口"调不通"不会进入模型，而是在准入层直接拒绝。
        'policeStatus'      => [true,  'string'],   // 'normal' | 'blocked' | 'watch'
        'policeFetchedAt'   => [true,  'int'],
        // 合法为空的典型字段：null = 配置/接口未给出任何窗口（未知）；
        // [] = 明确存在该字段但当前没有生效窗口。两者语义不同，不能合并。
        'restrictedWindows' => [true,  'windows'],  // ?list<TimeWindow>
    ];

    /** __get 暴露身份证对象时对外呈现的虚拟字段名 -> 内部字段名 */
    private const IDCARD_STRING_ALIASES = [
        'idCardNumber' => 'idCard',
        'readerIdCardNumber' => 'readerIdCard',
    ];

    /**
     * @param array<string,mixed> $data    已按 schema 校验、完成类型转换的字段
     * @param array<string,string> $sources 字段 => SOURCE_* 来源标注
     */
    private function __construct(
        private readonly array $data,
        private readonly array $sources,
    ) {
    }

    /**
     * 严格工厂：缺字段、非法空值、类型不符、未知字段一律抛异常，
     * 保证构造出来的 Member 永远满足不变量，调用方无需再防御。
     *
     * @param array<string,mixed> $data
     * @param array<string,string> $sources
     */
    public static function build(array $data, array $sources = []): self
    {
        $casted = [];

        foreach (self::SCHEMA as $field => [$nullable, $type]) {
            if (!array_key_exists($field, $data)) {
                throw new SourceDataException(
                    SourceDataException::DB_FIELD_MISSING,
                    "会员字段缺失：{$field}",
                );
            }

            $value = $data[$field];

            if ($value === null) {
                if (!$nullable) {
                    throw new SourceDataException(
                        SourceDataException::NULL_NOT_ALLOWED,
                        "非可空字段收到 null：{$field}",
                    );
                }
                $casted[$field] = null;
                continue;
            }

            $casted[$field] = self::cast($field, $type, $value);
        }

        // 拒绝 schema 外的脏字段，防止拼写错误被静默吞掉
        $unknown = array_diff(array_keys($data), array_keys(self::SCHEMA));
        if ($unknown !== []) {
            throw new SourceDataException(
                SourceDataException::UNKNOWN_FIELD,
                '未知会员字段：' . implode(',', $unknown),
            );
        }

        return new self($casted, $sources);
    }

    private static function cast(string $field, string $type, mixed $value): mixed
    {
        switch ($type) {
            case 'int':
                if (is_int($value)) {
                    return $value;
                }
                if (is_string($value) && preg_match('/^-?\d+$/', $value)) {
                    return (int) $value;
                }
                throw new SourceDataException(
                    SourceDataException::TYPE_MISMATCH,
                    "字段应为整数：{$field}",
                );

            case 'string':
                if (!is_string($value)) {
                    throw new SourceDataException(
                        SourceDataException::TYPE_MISMATCH,
                        "字段应为字符串：{$field}",
                    );
                }
                return $value;

            case 'status':
                if ($value instanceof MemberStatus) {
                    return $value;
                }
                if (is_string($value)) {
                    $enum = MemberStatus::tryFrom($value);
                    if ($enum === null) {
                        throw new SourceDataException(
                            SourceDataException::MEMBER_STATUS_UNKNOWN,
                            "未知会员状态：{$value}",
                        );
                    }
                    return $enum;
                }
                throw new SourceDataException(
                    SourceDataException::TYPE_MISMATCH,
                    "会员状态类型非法：{$field}",
                );

            case 'idcard':
                if ($value instanceof IdCard) {
                    return $value;
                }
                if (is_string($value)) {
                    return IdCard::parse($value); // 非法身份证直接异常
                }
                throw new SourceDataException(
                    SourceDataException::TYPE_MISMATCH,
                    "身份证字段类型非法：{$field}",
                );

            case 'windows':
                if (!is_array($value)) {
                    throw new SourceDataException(
                        SourceDataException::TYPE_MISMATCH,
                        "限制时段字段类型非法：{$field}",
                    );
                }
                foreach ($value as $w) {
                    if (!$w instanceof TimeWindow) {
                        throw new SourceDataException(
                            SourceDataException::TYPE_MISMATCH,
                            "限制时段数组中存在非 TimeWindow 元素：{$field}",
                        );
                    }
                }
                return array_values($value);

            default:
                throw new SourceDataException(
                    SourceDataException::TYPE_MISMATCH,
                    "schema 声明了未知类型：{$type}",
                );
        }
    }

    // ------------------------------------------------------------------
    // 显式访问器：开机热路径走这里，方法调用 + 数组取键，无任何魔术分发
    // ------------------------------------------------------------------

    public function memberId(): int
    {
        return $this->data['memberId'];
    }

    public function realName(): string
    {
        return $this->data['realName'];
    }

    public function idCard(): IdCard
    {
        return $this->data['idCard'];
    }

    /** @return 'M'|'F' */
    public function gender(): string
    {
        return $this->data['gender'];
    }

    public function status(): MemberStatus
    {
        return $this->data['status'];
    }

    public function readerName(): string
    {
        return $this->data['readerName'];
    }

    public function readerIdCard(): IdCard
    {
        return $this->data['readerIdCard'];
    }

    /** @return 'M'|'F' */
    public function readerGender(): string
    {
        return $this->data['readerGender'];
    }

    public function readAt(): int
    {
        return $this->data['readAt'];
    }

    public function policeStatus(): ?string
    {
        return $this->data['policeStatus'];
    }

    public function policeFetchedAt(): ?int
    {
        return $this->data['policeFetchedAt'];
    }

    /** @return list<TimeWindow>|null */
    public function restrictedWindows(): ?array
    {
        return $this->data['restrictedWindows'];
    }

    /**
     * 周岁（基于数据库实名身份证，以门店本地时钟为准）。
     *
     * @param array{year:int,month:int,day:int} $today
     */
    public function ageAt(array $today): int
    {
        return $this->data['idCard']->ageAt($today);
    }

    public function sourceOf(string $field): ?string
    {
        return $this->sources[$field] ?? null;
    }

    // ------------------------------------------------------------------
    // 魔术方法：与框架层通用属性访问兼容。__isset 与 __get 必须成对出现。
    // ------------------------------------------------------------------

    /**
     * 重载属性的存在性检查。
     *
     * 关键：用 array_key_exists 而非 isset()，使"键存在但为 null"返回 true，
     * 与"键不存在"的 false 区分开。这样：
     *   isset($m->restrictedWindows)  能区分 null（未知）与缺失（故障）
     *   $m->policeStatus ?? 'unknown' 在 null 时落到默认值，在有值时取真值
     *   empty($m->realName)           仅在值本身为空/空串时为 true
     */
    public function __isset(string $name): bool
    {
        if (array_key_exists($name, self::IDCARD_STRING_ALIASES)) {
            return true; // 身份证对象为非可空字段，必然存在
        }

        return array_key_exists($name, self::SCHEMA)
            && array_key_exists($name, $this->data);
    }

    public function __get(string $name): mixed
    {
        if (isset(self::IDCARD_STRING_ALIASES[$name])) {
            // 对外暴露证件号字符串，内部保持强类型 IdCard
            return (string) $this->data[self::IDCARD_STRING_ALIASES[$name]];
        }

        if (!array_key_exists($name, self::SCHEMA)) {
            throw new SourceDataException(
                SourceDataException::UNKNOWN_FIELD,
                "读取未知会员属性：{$name}",
            );
        }

        return $this->data[$name];
    }

    /**
     * 模型不可变：外部赋值直接拒绝，避免绕过 schema 写入脏数据。
     */
    public function __set(string $name, mixed $value): void
    {
        throw new SourceDataException(
            SourceDataException::UNKNOWN_FIELD,
            "会员模型不可变，禁止写入属性：{$name}",
        );
    }

    public function __unset(string $name): void
    {
        throw new SourceDataException(
            SourceDataException::UNKNOWN_FIELD,
            "会员模型不可变，禁止注销属性：{$name}",
        );
    }
}
