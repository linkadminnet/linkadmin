<?php

namespace App\Common\Exceptions;

use App\Common\Contracts\HasApiCode;

/**
 * SMS 异常基类。业务层 catch 后转 6xxx 段 API 错误码；⚠️ 多态设计：`toApiCode()` 由子类各自覆盖，不在基类里做 `match(true) + instanceof`。
 *
 * @see SmsRateLimitException 6001
 * @see SmsVerifyException 6002
 * @see SmsConfigException 6003
 * @see SmsProviderException 6004
 */
class SmsException extends \RuntimeException implements HasApiCode
{
    /** 本异常（族）的默认 API 错误码 —— 子类覆盖。 */
    public const DEFAULT_API_CODE = 6000;

    public function __construct(string $message = '', int $errorCode = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $errorCode, $previous);
    }

    /** 转为 API 错误码（给 SmsController::send/verify 用）。 */
    public function toApiCode(): int
    {
        return static::DEFAULT_API_CODE;
    }
}
