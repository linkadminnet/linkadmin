<?php

namespace App\Common\Exceptions;

/** 频率限制触发（同手机号）。档位见 `config/verify.php`（`channels.sms.*` + `ip.*`）。 */
class SmsRateLimitException extends SmsException
{
    /** 频率限制 → API 码 6001。 */
    public const DEFAULT_API_CODE = 6001;
}
