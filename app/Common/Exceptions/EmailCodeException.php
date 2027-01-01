<?php

namespace App\Common\Exceptions;

use App\Common\Contracts\HasApiCode;

/**
 * 邮箱验证码异常基类。业务层 catch 后转 61xx 段 API 错误码；⚠️ 多态设计：`toApiCode()` 由子类各自覆盖，不在基类里做 `match(true) + instanceof`。
 *
 * @see EmailRateLimitException 6101
 * @see EmailVerifyException 6102
 */
class EmailCodeException extends \RuntimeException implements HasApiCode
{
    /** 本异常（族）的默认 API 错误码 —— 子类覆盖。 */
    public const DEFAULT_API_CODE = 6100;

    public function __construct(string $message = '', int $errorCode = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $errorCode, $previous);
    }

    public function toApiCode(): int
    {
        // ⚠️ 构造时显式给了码就用它（例：邮件投递失败抛的是基类 + 6103），否则回落到本类默认码。
        $code = (int) $this->getCode();

        return $code !== 0 ? $code : static::DEFAULT_API_CODE;
    }
}
