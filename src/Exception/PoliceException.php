<?php

declare(strict_types=1);

namespace Icafe\Exception;

/**
 * 公安接口不可用：传输失败、超时、HTTP 非 2xx、响应结构非法。
 *
 * 准入流程一律按拒绝处理——公安侧状态拿不准时不能开机。
 */
class PoliceException extends DomainException
{
    public const TRANSPORT_ERROR = 'police_transport_error';
    public const BAD_STATUS = 'police_bad_http_status';
    public const BAD_RESPONSE = 'police_bad_response';
}
