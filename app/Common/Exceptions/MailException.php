<?php

namespace App\Common\Exceptions;

use App\Common\Contracts\HasApiCode;

/**
 * 邮件异常基类（邮件服务层面，不是「邮箱验证码」那一族）。⚠️ 邮件服务没配 / 投递失败是站点级状态 → 找回密码链路必须如实报给用户，不能吞掉后回一句「已发送」（那是静默骗人）。
 *
 * @see MailConfigException    6104 服务未配置（通道是 log / SMTP 关键项缺失）
 * @see MailDeliveryException  6105 投递失败（配了但发不出去）
 */
class MailException extends \RuntimeException implements HasApiCode
{
    /** 本异常（族）的默认 API 错误码 —— 子类覆盖。 */
    public const DEFAULT_API_CODE = 6100;

    public function __construct(string $message = '', int $errorCode = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $errorCode, $previous);
    }

    /** 转为 API 错误码（构造时显式给了码就用它，否则用本类默认码）。 */
    public function toApiCode(): int
    {
        $code = (int) $this->getCode();

        return $code !== 0 ? $code : static::DEFAULT_API_CODE;
    }
}
