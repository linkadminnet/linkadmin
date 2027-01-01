<?php

namespace App\Common\Exceptions;

use App\Common\Http\ApiResponse;

/**
 * 登录频次超限。
 * ⚠️ 走的是「拿不到密码也要拦」的路径（扫码 / 第三方授权等无密码直登）→ 不能抛 ValidationException。
 */
class LoginRateLimitException extends \RuntimeException
{
    /**
     * 接口请求 → 429 + 标准信封；页面请求 → 回上一跳 + 字段级错误。
     */
    public function render($request)
    {
        if ($request->expectsJson() || $request->is('api/*')) {
            return ApiResponse::error($this->getMessage(), 429, null);
        }

        return back()->withErrors(['login' => $this->getMessage()]);
    }
}
