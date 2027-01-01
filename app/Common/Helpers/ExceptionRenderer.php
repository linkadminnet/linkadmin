<?php

namespace App\Common\Helpers;

use App\Common\Http\ApiResponse;
use App\Common\Http\JsonErrorRenderer;
use App\Common\Http\ThrottleRenderer;
use App\Common\Support\EntryGate;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 框架级异常渲染：JSON 一律信封（HTTP 恒 200），web 页面走友好错误页；⚠️ 给不给明细只看 `app.debug`：开 → 交回 Laravel（whoops 有堆栈）；关 → 友好页，不吐源码。
 *
 * @see ThrottleRenderer   限流 → 信封
 * @see JsonErrorRenderer  业务异常（422 / 401 / 4xx）→ 信封
 * @see ApiResponse        统一信封的实现（HTTP 恒 200）
 */
final class ExceptionRenderer
{
    public static function register(Exceptions $exceptions): void
    {
        // ⚠️ 顺序要紧：限流先判（它是 4xx 的一种），再判业务异常，最后才是 web 友好页。
        $exceptions->render([self::class, 'renderApiThrottle']);
        $exceptions->render([self::class, 'renderJsonError']);
        $exceptions->render([self::class, 'renderWebError']);

        // ⚠️ CSRF 失配换成人话 —— 映射这一层一次，三条消费通路（JSON 信封 / web 友好页 / admin 端）全中；只换文案，状态码仍是 419、校验逻辑一点没松。
        $exceptions->map(
            TokenMismatchException::class,
            fn (TokenMismatchException $e) => new TokenMismatchException(
                __('common.common.page_expired')
            )
        );
    }

    /** API 限流 → `{code,message,data}` 信封（Laravel 默认返 HTML 429，客户端按信封解析会炸）。 */
    public static function renderApiThrottle(ThrottleRequestsException $e, Request $request)
    {
        return ThrottleRenderer::render($e, $request);
    }

    /** JSON 请求的业务异常（校验失败 / 未登录 / 其它 4xx）→ 统一信封（HTTP 恒 200）。 */
    public static function renderJsonError(Throwable $e, Request $request)
    {
        return JsonErrorRenderer::render($e, $request);
    }

    /** web 端 4xx / 5xx → 友好错误页（debug 关着时不把源码吐给用户）。 */
    public static function renderWebError(Throwable $e, Request $request)
    {
        // ⚠️ AuthenticationException 必须放行：renderViaCallbacks 跑在 unauthenticated() 之前，闭包一旦返回响应，「未登录」就被吞成 500。
        if ($e instanceof AuthenticationException) {
            return null;
        }

        // api / admin 端各有自己的 JSON / 后台壳错误处理，走这条会把响应变成 HTML。
        if ($request->is('api', 'api/*') || $request->is('admin', 'admin/*')) {
            return null;
        }

        // ⚠️ web 端关掉 → 不用友好错误页：`web::error` 硬引用 `route('web.home')` 等 web 路由，路由不存在 → 渲染抛 RouteNotFoundException → 404 变 500。
        if (! EntryGate::enabled('web')) {
            return null;
        }

        // ⚠️ Laravel 13 已移除 Request::expectsHtml() → 自己判 Accept 头。
        $accept = strtolower((string) $request->header('Accept', ''));

        if ($request->wantsJson() || str_contains($accept, 'application/json')) {
            return null;
        }

        // 别的非 HTML 类型走框架默认；无 Accept 头（curl / 脚本）仍走友好页。
        if ($accept !== ''
            && ! str_contains($accept, 'text/html')
            && ! str_contains($accept, '*/*')
            && ! str_contains($accept, '+xml')) {
            return null;
        }

        // ⚠️ 404 不跟着 debug 走（4xx 不含内部信息）→ 恒走友好页；5xx 照旧：debug 开 → 交回 Laravel 看堆栈。
        if (config('app.debug') && ! self::isNotFound($e)) {
            return null;
        }

        $code = method_exists($e, 'getStatusCode') ? (int) $e->getStatusCode() : 500;
        $code = ($code >= 400 && $code < 600) ? $code : 500;

        // ⚠️ 4xx 记 warning，5xx 记 error —— 404 是访客的行为（路径写错 / 爬虫扫），记 ERROR 会刷满日志、污染告警。
        $level = $code < 500 ? 'warning' : 'error';

        Log::channel('stack')->{$level}('web error page', [
            'exception' => get_class($e),
            'message' => $e->getMessage(),
            'path' => $request->path(),
            'status' => $code,
        ]);

        $make = fn (): Response => response()->view('web::error', [
            'code' => $code,
            'site' => config('app.name'),
            // ⚠️ 只有 4xx 带自定义文案（5xx 的消息含内部信息）；路由未命中的 404 也不带 —— 那句会把内部路径显示给访客。
            'message' => ($request->route() !== null && $code < 500 && $e->getMessage() !== '') ? $e->getMessage() : '',
        ], $code);

        // ⚠️ 路由未命中 → web 中间件组一次都没跑（session 没开、locale 没解析）→ 错误页回落默认语言、顶栏显示未登录；安全方法（GET/HEAD/OPTIONS）在这里补跑一遍（写请求补跑会撞 CSRF 校验 → 419）。
        if ($request->route() === null && $request->isMethodSafe()) {
            // ⚠️ SubstituteBindings 直接拿 $request->route()（未命中时是 null）→ 必须剔掉，否则整条管道抛 Error；其余按原顺序跑。
            $group = array_values(array_filter(
                app('router')->getMiddlewareGroups()['web'],
                fn ($m): bool => ! str_starts_with((string) $m, SubstituteBindings::class)
            ));

            return (new Pipeline(app()))->send($request)->through($group)->then($make);
        }

        return $make();
    }

    /**
     * 这条异常是不是 404（路由未命中 / `abort(404)` / 记录不存在）。⚠️ 按状态码判，不按异常类 —— Laravel 已把 `ModelNotFoundException` 换成 `NotFoundHttpException`，插件自抛的异常也可能带 404 状态码。
     */
    protected static function isNotFound(Throwable $e): bool
    {
        return method_exists($e, 'getStatusCode') && (int) $e->getStatusCode() === 404;
    }
}
