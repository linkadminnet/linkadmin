<?php

namespace App\Common\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ⚠️ `nosniff`：上传产物经 `public/storage` 软链由 web server 直出，浏览器会按内容嗅探渲染 ⇒ 白名单是第一道闸、nosniff 是第二道，两道都要在。
 * ⚠️ `X-Frame-Options: SAMEORIGIN`（不是 DENY）—— 后台是 iframe 壳，必须允许同源嵌套。
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        return $response;
    }
}
