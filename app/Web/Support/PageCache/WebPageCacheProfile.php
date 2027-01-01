<?php

namespace App\Web\Support\PageCache;

use Illuminate\Http\Request;
use Spatie\ResponseCache\CacheProfiles\BaseCacheProfile;
use Spatie\ResponseCache\Enums\HttpMethod;
use Symfony\Component\HttpFoundation\Response;

/** 整页缓存的响应准入策略 —— 只缓存 200 + text/html；请求级准入（游客 / 微信 UA / flash / CacheablePage 声明）在 App\Web\Middleware\PageCache。 */
class WebPageCacheProfile extends BaseCacheProfile
{
    public function shouldCacheRequest(Request $request): bool
    {
        if (! $request->isMethod(HttpMethod::Get->value)) {
            return false;
        }

        if ($request->ajax() || $request->wantsJson()) {
            return false;
        }

        return true;
    }

    public function shouldCacheResponse(Response $response): bool
    {
        // 只缓存 200。302 重定向缓存下来会把「跳登录页」固化住。
        if (! $response->isOk()) {
            return false;
        }

        // 只缓存 HTML（JSON / 纯文本 / 文件下载不进整页缓存）
        return str_contains((string) $response->headers->get('Content-Type'), 'text/html');
    }
}
