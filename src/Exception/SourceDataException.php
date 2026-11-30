<?php

declare(strict_types=1);

namespace Icafe\Exception;

/**
 * 数据源（数据库 / 读卡器 / 公安接口）数据缺失、格式非法或互相矛盾。
 *
 * 准入流程捕获到本异常一律拒绝开机——拿不准的情况不能开机（fail-closed）。
 */
class SourceDataException extends DomainException
{
    /** 数据库缺少必填字段 */
    public const DB_FIELD_MISSING = 'db_field_missing';

    /** 读卡器缺少必填字段（未读到证件） */
    public const READER_FIELD_MISSING = 'reader_field_missing';

    /** 字符串字段存在但为纯空白（不算合法值） */
    public const FIELD_BLANK = 'field_blank';

    /** 整型字段无法解析为整数 */
    public const FIELD_NOT_INT = 'field_not_int';

    /** 出现模型 schema 未声明的字段（防止脏数据静默进入模型） */
    public const UNKNOWN_FIELD = 'unknown_field';

    /** 非可空字段拿到 null */
    public const NULL_NOT_ALLOWED = 'null_not_allowed';

    /** 字段类型与 schema 声明不符 */
    public const TYPE_MISMATCH = 'type_mismatch';

    /** 身份证号无法通过国标校验 */
    public const IDCARD_INVALID = 'idcard_invalid';

    /** 数据库与读卡器读到的身份证号不一致（证件调包 / 账号借用） */
    public const IDCARD_MISMATCH = 'idcard_mismatch';

    /** 读卡器性别与身份证编码性别不一致 */
    public const GENDER_MISMATCH = 'gender_mismatch';

    /** 读卡器姓名与实名姓名不一致 */
    public const NAME_MISMATCH = 'name_mismatch';

    /** 读卡时间缺失或不可解析 */
    public const READ_AT_INVALID = 'read_at_invalid';

    /** 读卡记录已超过允许的有效窗口，必须重新刷卡 */
    public const READ_STALE = 'read_stale';

    /** 读卡时间戳落在未来（时钟漂移 / 伪造数据） */
    public const READ_IN_FUTURE = 'read_in_future';

    /** 会员状态枚举值不在允许集合内 */
    public const MEMBER_STATUS_UNKNOWN = 'member_status_unknown';

    /** 限制时段配置无法解析（非法 HH:MM 等） */
    public const WINDOW_INVALID = 'window_invalid';
}
