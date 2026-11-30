<?php

declare(strict_types=1);

namespace Icafe\Identity;

use Icafe\Exception\PoliceException;

/**
 * 公安实名核查接口端口。
 *
 * 契约：
 *   - 查到结果：返回 PoliceVerdict（含 normal）
 *   - 任何不确定（超时、连接失败、5xx、报文非法）：抛 PoliceException，
 *     绝不返回 null——避免调用方写出"null 就放行"的错误分支。
 */
interface PoliceClient
{
    /**
     * @param string $idCardNumber 18 位身份证号（调用前已通过 IdCard 校验）
     */
    public function lookup(string $idCardNumber): PoliceVerdict;
}
