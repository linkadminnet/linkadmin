<?php

namespace App\Common\Exceptions;

/** 频率限制触发（同邮箱）。档位见 `config/verify.php`（`channels.email.*` + `ip.*`）。 */
class EmailRateLimitException extends EmailCodeException
{
    /** 频率限制 → API 码 6101。 */
    public const DEFAULT_API_CODE = 6101;
}
