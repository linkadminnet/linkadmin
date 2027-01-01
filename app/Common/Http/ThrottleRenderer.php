<?php

namespace App\Common\Http;

use App\Common\Support\EntryGate;
use App\Providers\AppServiceProvider;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 限流（`throttle:*`）的响应形态 —— 判据是客户端要什么形态：JSON 请求 → 统一信封 + HTTP 恒 200（`Retry-After` 照给）；HTML 页面 → 交回 Laravel 默认 429 页。
 * ⚠️ JSON 一律 200：前端只认 envelope.code，给 4xx 会让 `form.js` 直接弹「HTTP 429」；带业务语义的限流由限流器自己抛业务异常，这里只出通用码 4290。
 *
 * @see ApiResponse  统一信封的唯一实现
 * @see AppServiceProvider::boot()  注册处（与 RateLimiter 定义放一处）
 */
class ThrottleRenderer
{
    /** 通用限流码（没有业务码时的兜底）。 */
    public const GENERIC_CODE = 4290;

    public static function render(ThrottleRequestsException $e, Request $request): ?JsonResponse
    {
        $area = EntryGate::areaForPath($request->path());

        // 页面请求（浏览器直接打开 / 整页表单 POST）→ 走默认 429 页
        if ($area !== 'api' && ! $request->expectsJson()) {
            return null;
        }

        return ApiResponse::error(
            __('common.common.many_requests_again'),
            self::GENERIC_CODE,
            null,
            $e->getHeaders(),   // 第 4 位是响应头（Retry-After 等）—— HTTP 恒 200
        );
    }
}
