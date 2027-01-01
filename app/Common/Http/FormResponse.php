<?php

namespace App\Common\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * 表单提交结果的响应口径 —— AJAX 回信封 / 普通 POST 回 302 + flash。
 * ⚠️ 端点回 302 时 `form.js` 的 fetch 会跟过去拿到目标页的 HTML（没有 `code` 键 → 当成成功 → 弹「保存成功」，真报错被中间渲染消费掉）⇒ 给 `form.js` 用的端点 AJAX 分支一律回信封 `{code,message,data}`，不该出现「HTML 冒充信封」。
 */
final class FormResponse
{
    /**
     * 成功。
     *
     * @param  string|null  $redirectTo  成功后跳哪儿（AJAX 分支会放进信封的 `data.redirect`，前端据此跳转）
     * @param  bool  $flash  是否回一条 flash 提示（AJAX 分支落 session / 非 AJAX 分支挂 redirect）；传 false = 只回信封不落 flash（页面自己有 toast 时整页刷新会再冒一条绿条 = 重复提示）。
     */
    public static function ok(Request $request, string $message, ?string $redirectTo = null, bool $flash = true): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            // ⚠️ 顺带 flash 一下 → form.js 提交完会整页刷新，刷新后页面上的提示条还在（否则被刷新吃掉）
            if ($flash && $request->hasSession()) {
                $request->session()->flash('status', $message);
            }

            return ApiResponse::success($redirectTo ? ['redirect' => $redirectTo] : null, $message);
        }

        $redirect = redirect($redirectTo ?? url()->previous());

        return $flash ? $redirect->with('status', $message) : $redirect;
    }

    /**
     * 失败（带字段级错误 → 渲染在对应输入框下方）。
     *
     * @param  array<string,string>  $fieldErrors  字段名 → 错误文案
     * @param  int  $code  业务错误码（AJAX 分支进信封 `code`）
     */
    public static function fail(
        Request $request,
        string $message,
        array $fieldErrors = [],
        int $code = 1,
        ?string $redirectTo = null,
    ): JsonResponse|RedirectResponse {
        if ($request->expectsJson()) {
            return ApiResponse::validationError($fieldErrors, $message, $code);
        }

        $redirect = back()
            ->withInput($request->only(array_keys($fieldErrors)))
            ->withErrors($fieldErrors);

        /* ★ 没有字段级错误时，总消息也要看得见 —— `withErrors([])` 落的是空错误包 → 页面上的 `session('error')` 是空 → 一条提示都没有；有字段级错误时不重复弹总消息（红字已经说清楚了）。 */
        if ($fieldErrors === []) {
            $redirect->with('error', $message);
        }

        return $redirect;
    }
}
