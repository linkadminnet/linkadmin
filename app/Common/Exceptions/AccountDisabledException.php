<?php

namespace App\Common\Exceptions;

use App\Common\Http\ApiResponse;

/**
 * 账号已停用 —— 不给登录态。⚠️ 走的是「拿不到密码也要拦」的路径（扫码 / 第三方授权 / 跨端一键登录）→ 不能抛 ValidationException（那里还能弹字段级错误）。
 */
class AccountDisabledException extends \RuntimeException
{
    /**
     * 接口请求 → 标准信封（码 1005）；页面请求 → 回上一跳 + 字段级错误。
     */
    public function render($request)
    {
        if ($request->expectsJson() || $request->is('api/*')) {
            return ApiResponse::error($this->getMessage(), 1005);
        }

        return back()->withErrors(['login' => $this->getMessage()]);
    }
}
