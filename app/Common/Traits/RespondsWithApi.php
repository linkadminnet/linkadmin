<?php

namespace App\Common\Traits;

use App\Common\Http\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * API 响应的便捷门面（给控制器 / 中间件用）：`$this->success(...)` / `$this->fail(...)`。
 * ⚠️ 它不是信封实现 —— 信封只有 `App\Common\Http\ApiResponse` 一份，本 trait 只委派；HTTP 恒 200，业务成败看 `code`。
 *
 * @see resources/js/shared/form/form.js  form.js 协议
 * @see ApiResponse
 */
trait RespondsWithApi
{
    protected function success(mixed $data = null, ?string $message = null, int $code = 0): JsonResponse
    {
        return ApiResponse::success($data, $message, $code);
    }

    /**
     * 失败响应（无字段渲染）。
     *
     * @param  int  $code  业务错误码（非 0 即失败）
     */
    protected function fail(?string $message = null, int $code = 1, mixed $data = null): JsonResponse
    {
        return ApiResponse::error($message, $code, $data);
    }

    /**
     * 字段校验错误（toast + 字段下方红字）。
     *
     * @param  array<string, array<int, string>|string>  $errors
     */
    protected function validationError(array $errors, ?string $message = null, int $code = 422): JsonResponse
    {
        return ApiResponse::validationError($errors, $message, $code);
    }
}
