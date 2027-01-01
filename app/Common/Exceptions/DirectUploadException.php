<?php

namespace App\Common\Exceptions;

use RuntimeException;

/** 直传（浏览器 → 云存储）过程中的业务异常 —— 控制器捕获后按 `errorCode()` 转 JSON 信封。 */
class DirectUploadException extends RuntimeException
{
    public function __construct(string $message, private readonly int $errorCode)
    {
        parent::__construct($message);
    }

    /** 信封里的 `code`（前端据此决定报错还是回落服务端中转）。 */
    public function errorCode(): int
    {
        return $this->errorCode;
    }
}
