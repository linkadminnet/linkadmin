<?php

namespace App\Common\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\HttpFoundation\Response;

/**
 * AJAX 请求：把 controller 的 RedirectResponse 转成 JSON 信封，让前端 fetch 能可靠识别成功并跳 `data.redirect`。
 * ⚠️ **errors bag 也要读** —— `back()->withErrors([...])` 写的是 session 的 `errors`，要一并带进信封。
 */
class JsonSuccessRedirect
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->wantsJson()) {
            return $response;
        }
        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $response;
        }
        if (! $response instanceof RedirectResponse) {
            return $response;
        }

        $message = null;
        $code = 0;
        $errors = [];
        $session = $request->hasSession() ? $request->session() : null;

        if ($session) {
            // ① 校验错误（errors bag）—— 失败优先：不能让 success flash 掩盖失败
            $bag = $session->get('errors');
            if ($bag instanceof ViewErrorBag && $bag->any()) {
                $message = $bag->first();
                $code = 1;
                $errors = $bag->getMessages();
                $session->forget('errors');   // 避免 redirect 落地页再显示一遍
            }

            // ② 成功 / 业务失败的 flash
            if ($message === null) {
                // ⚠️ **`info` 也算「成功」这一档**（code 保持 0）—— 「提示」语义不是错误，但**要带着文案**，否则 message 回落到通用的「操作成功」；⚠️ **绝不能把它归进失败集合**（`error`/`danger`/`warning`）—— 那会把 code 置 1 ⇒ form.js 不再跳 `data.redirect`。
                foreach (['status', 'success', 'info'] as $key) {
                    if ($session->has($key)) {
                        $message = $session->get($key);
                        $session->forget($key); // forget 避免 reload flash 重复显示
                        break;
                    }
                }
            }
            if ($message === null) {
                foreach (['error', 'danger', 'warning'] as $key) {
                    if ($session->has($key)) {
                        $message = $session->get($key);
                        $code = 1;
                        $session->forget($key);
                        break;
                    }
                }
            }
        }

        return new JsonResponse([
            'code' => $code,
            'message' => $message ?: __('common.common.operation_succeeded'),
            'data' => [
                'redirect' => $response->getTargetUrl(),
            ],
            // 字段级错误 —— 前端 form.js 的 renderServerErrors() 按字段名渲染红字
            'errors' => $errors,
        ]);
    }
}
