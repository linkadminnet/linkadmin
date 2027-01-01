<?php

namespace App\Common\Http;

use App\Common\Contracts\HasApiCode;
use App\Common\Support\EntryGate;
use App\Providers\AppServiceProvider;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * JSON 请求的异常 → 统一信封（恒 200）：ValidationException → 422 + `data.errors`；AuthenticationException → 401；其它 4xx → 状态码。
 * ⚠️ 5xx 不转（服务端故障装成 200 会骗过监控与网关）；页面请求不转（HTML 走另一条通路）。Laravel 默认的 JSON 响应没有 `code`，与信封对不上。
 *
 * @see ApiResponse  统一信封的唯一实现
 * @see AppServiceProvider::boot()  注册处
 */
class JsonErrorRenderer
{
    public static function render(Throwable $e, Request $request): ?JsonResponse
    {
        // ⚠️ api 路径一律按 JSON 处理（机器客户端常发 `Accept: */*` → expectsJson 恒假 → 校验失败会漏成 Laravel 原生的 422 `{message,errors}`）。
        $isApi = EntryGate::areaForPath($request->path()) === 'api';

        if (! $isApi && ! $request->expectsJson()) {
            return null;   // 页面请求 → 保持默认
        }

        if ($e instanceof ValidationException) {
            // ⚠️ ValidationException 的 message 本身就是首个字段错误（Laravel 的 summarize()）→ 与旧 422 响应里 toast 的文案一致。
            return ApiResponse::validationError($e->errors(), $e->getMessage(), 422);
        }

        // ⚠️ 业务异常自带 API 错误码（`HasApiCode`）→ 信封 code = 业务码；码由抛出方决定，不靠「路径 → 码」的映射表反查。
        if ($e instanceof HasApiCode) {
            return ApiResponse::error($e->getMessage(), $e->toApiCode());
        }

        // ⚠️ 必须排在 5xx 判断之前 —— AuthenticationException 不是 HttpException，走状态码分支会被当成 500 而漏掉。
        if ($e instanceof AuthenticationException) {
            // ⚠️ Laravel 内置 `auth:web` 抛的是英文 'Unauthenticated.' → 只在仍是默认英文时换成框架自己的中文（自定义过的原样保留），
            //    与 `web.auth` / `UserRuleGate` 的 401 逐字一致（code 401 + 「请先登录」）；框架自己的 `web.auth` 不走这条。
            $message = $e->getMessage() === 'Unauthenticated.'
                ? __('common.rbac.rbac_login_required')
                : $e->getMessage();

            return ApiResponse::error($message, 401);
        }

        $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;

        if ($status >= 500) {
            return null;   // 服务端故障 → 保持 5xx
        }

        return ApiResponse::error($e->getMessage(), $status);
    }
}
