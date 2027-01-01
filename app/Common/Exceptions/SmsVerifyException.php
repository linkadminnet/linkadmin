<?php

namespace App\Common\Exceptions;

/** 验证码校验失败：code 错 / 已过期 / 已消费 / 尝试次数过多。 */
class SmsVerifyException extends SmsException
{
    /** 验证码校验失败 → API 码 6002。 */
    public const DEFAULT_API_CODE = 6002;
}
