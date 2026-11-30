<?php

declare(strict_types=1);

namespace Icafe\Model;

use Icafe\Exception\SourceDataException;

/**
 * 会员账号状态（数据库 member.status 字段的合法取值）。
 */
enum MemberStatus: string
{
    case NORMAL = 'normal';
    case SUSPENDED = 'suspended';
    case REVOKED = 'revoked';

    /**
     * 从数据库字符串构造；非法值抛领域异常（fail-closed），
     * 不用原生 from() 让 ValueError 泄漏到业务层。
     */
    public static function fromString(string $value): self
    {
        $status = self::tryFrom(trim($value));
        if ($status === null) {
            throw new SourceDataException(
                SourceDataException::MEMBER_STATUS_UNKNOWN,
                "未知会员状态：{$value}",
            );
        }

        return $status;
    }

    public function isBlocked(): bool
    {
        return $this !== self::NORMAL;
    }
}
