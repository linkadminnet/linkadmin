<?php

namespace App\Web\Support;

use Illuminate\Http\Request;

/** 登录 / 注册后的跳转目标解析 —— 框架与插件共用的唯一一份实现；为什么抽出来：这段带 open redirect 与死循环防护，复制两份必然漂移。 */
final class RedirectTarget
{
    /** 解析登录/注册成功后跳到哪里（站内、且非认证页）。 */
    public function resolve(Request $request): string
    {
        $explicit = $this->sanitize($request->input('redirect'));

        if ($explicit !== null) {
            // 显式参数优先 —— 同时清掉可能残留的 url.intended，避免下次再被带偏
            $request->session()->forget('url.intended');

            return $explicit;
        }

        // session url.intended（pull 语义：取出即失效）
        $intended = $this->sanitize($request->session()->pull('url.intended'));

        return $intended ?? route('web.home');
    }

    /**
     * 登录 / 注册**页面**上该带哪个跳转目标（null = 不带，登录后落首页）；⚠️ **没有显式 `?redirect=` 时回退到 Referer** —— 页面上「登录」链接大多**不带参数**。
     * ⚠️ Referer 也要过 sanitize()：外站 Referer、认证页 Referer 全部丢掉（→ 落首页）。
     */
    public function targetFor(Request $request): ?string
    {
        return $this->sanitize($request->input('redirect'))
            ?? $this->sanitize($request->headers->get('referer'));
    }

    /** 校验并归一化跳转目标：只接受站内绝对 URL（host 与当前请求一致）或以 `/` 开头的站内相对路径；⚠️ 入参是 mixed 而不是 ?string —— query 参数可以是数组。 */
    public function sanitize(mixed $target): ?string
    {
        if (! is_string($target)) {
            return null;
        }

        $target = trim($target);
        if ($target === '') {
            return null;
        }

        // ⚠️⚠️ **反斜杠按 WHATWG 规范等价于正斜杠** ⇒ 浏览器会把 `/\evil.com` 解析成 `//evil.com`（**协议相对 URL → 外站**）⇒ 只挡字面 `//` 的那道闸形同虚设
        //    ⇒ **先归一化再判**：反斜杠一律换成正斜杠 ⇒ `/\evil.com` → `//evil.com` → 被下面那道闸拒。
        $target = str_replace('\\', '/', $target);

        // 协议相对 URL（//host）会被浏览器当外站 —— 直接拒
        if (str_starts_with($target, '//')) {
            return null;
        }

        if (preg_match('#^[a-zA-Z][a-zA-Z0-9+.\-]*://#', $target)) {
            // 绝对 URL —— host 必须与当前请求一致
            $parts = parse_url($target);
            $host = $parts['host'] ?? '';
            $port = isset($parts['port']) ? ':'.$parts['port'] : '';
            if (strcasecmp($host.$port, request()->getHttpHost()) !== 0) {
                return null;
            }
            // ⚠️ **query 必须一起带上** —— 只取 path 会把业务参数丢掉（订单预览 / 商品详情全靠 query 定位资源 → 只剩 path 跳回去 = 一个空页面）
            $path = ($parts['path'] ?? '/')
                . (isset($parts['query']) && $parts['query'] !== '' ? '?'.$parts['query'] : '');
        } else {
            // 相对路径 —— 必须以 / 开头
            if (! str_starts_with($target, '/')) {
                return null;
            }
            $path = $target;
        }

        $pathOnly = parse_url($path, PHP_URL_PATH) ?: '/';

        // 死循环 / 副作用防护：不能跳回认证页
        if ($this->isAuthPath($pathOnly)) {
            return null;
        }

        return $path;
    }

    /** 是否是「不能再跳回去」的认证 / 副作用页。 */
    public function isAuthPath(string $path): bool
    {
        $path = '/'.trim($path, '/');

        foreach (['login', 'register', 'password/forgot', 'password/reset', 'logout', 'logout-all'] as $forbidden) {
            if ($path === '/'.$forbidden || str_starts_with($path, '/'.$forbidden.'/')) {
                return true;
            }
        }

        return false;
    }
}
