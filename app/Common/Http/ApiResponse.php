<?php

namespace App\Common\Http;

use Illuminate\Http\JsonResponse;

/**
 * 统一 JSON 信封 `{code, message, data}` —— 框架里唯一的一份信封实现；HTTP 状态码恒 200，业务成败一律由 `code` 承载（0 = 成功）；⚠️ 前端只读 `code`，给 4xx/5xx 反而让它们跳过信封直接报「HTTP 4xx」；页面请求（HTML）不受此约束。签名第 4 位是 `array|int`（传 int = 旧版状态码，忽略）。
 *
 * @see resources/js/shared/form/form.js  form.js 协议
 * @see JsonErrorRenderer  Laravel 默认异常 → 信封
 */
class ApiResponse
{
    /**
     * 成功响应。
     * ⚠️ 默认文案走 `__()` —— 不能把中文写进默认参数值（PHP 默认参数只能是常量表达式）→ 只能传 `null`，在方法体里再解析。
     */
    public static function success(mixed $data = null, ?string $message = null, int $code = 0): JsonResponse
    {
        return self::respond($code, $message ?? __('common.common.operation_succeeded'), $data);
    }

    /**
     * 业务错误响应（无 field 渲染）。
     *
     * @param  array<string,string>|int  $headers  附加响应头（如限流的 Retry-After）；传 int = 旧版的状态码位 → 忽略
     */
    public static function error(?string $message = null, int $code = 1, mixed $payload = null, array|int $headers = []): JsonResponse
    {
        return self::respond($code, $message ?? __('common.common.operation_failed'), $payload, $headers);
    }

    /**
     * 字段校验错误（toast + 字段红字）。
     *
     * @param  array<string, array<int, string>|string>  $errors
     * @param  array<string,string>|int  $headers  同上
     */
    public static function validationError(array $errors, ?string $message = null, int $code = 422): JsonResponse
    {
        $message = $message ?? __('common.common.parameter_error');
        $normalized = [];
        foreach ($errors as $field => $msgs) {
            $normalized[$field] = is_array($msgs) ? array_values($msgs) : [$msgs];
        }

        return self::respond($code, $message, ['errors' => $normalized]);
    }

    private static function respond(int $code, string $message, mixed $data, array|int $headers = []): JsonResponse
    {
        return response()->json([
            'code' => $code,
            'message' => $message,
            'data' => $data,
        ], 200, is_array($headers) ? $headers : []);
    }
}
