<?php

namespace App\Common\Exceptions;

/** 网关调用失败：provider 返回非 success 或网络异常。 */
class SmsProviderException extends SmsException
{
    /** 网关调用失败 → API 码 6004。 */
    public const DEFAULT_API_CODE = 6004;

    public function __construct(string $message = '', public readonly ?array $rawResponse = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
