<?php

namespace App\Web\Middleware;

use App\Web\Events\PageCacheHit;
use App\Web\Registries\PageCacheBypassRegistry;
use App\Web\Support\Attributes\CacheablePage;
use App\Web\Support\Attributes\NoCacheablePage;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Spatie\ResponseCache\Middlewares\CacheResponse;
use Spatie\ResponseCache\Support\AttributeReader;
use Symfony\Component\HttpFoundation\Response;

/** web 端整页缓存中间件（框架层机制，业务用 `#[CacheablePage]` 逐 action 声明）；⚠️ terminate() 必须转发 —— spatie 在 terminate 阶段才写缓存，漏了则缓存永远不写且不报错。 */
class PageCache
{
    /** 「本次请求命中了整页缓存」的标记（写在 request attributes 上），由 WebServiceProvider::boot() 监听 spatie ResponseCacheHitEvent 写入。 */
    public const HIT_ATTRIBUTE = 'pagecache.hit';

    /** attribute 查找结果缓存（key = "Controller@method"），避免每请求重复反射 */
    protected static array $attributeCache = [];

    public function __construct(protected CacheResponse $responsecache) {}

    public function handle(Request $request, Closure $next): Response
    {
        $config = $this->configFor($request);

        if ($config === null || $this->bypass($request)) {
            return $next($request);
        }

        $response = $this->responsecache->handle(
            $request,
            $next,
            CacheResponse::for($config->lifetime)
        );

        // 命中缓存 → 下游中间件链被短路 → 派发事件让业务补副作用；命中标记由 spatie 的 ResponseCacheHitEvent 写入（自己算 key 必然与 spatie 漂移）
        if ($request->attributes->get(self::HIT_ATTRIBUTE)) {
            event(new PageCacheHit($request, $response));
        }

        return $response;
    }

    /** 转发 terminate —— spatie 在这个阶段才把响应写进缓存；没有它，缓存永远不会被写入（且不报错）。 */
    public function terminate(Request $request, Response $response): void
    {
        $this->responsecache->terminate($request, $response);
    }

    /** 读框架自有的 `#[CacheablePage]` attribute；方法级优先于类级，`#[NoCacheablePage]` 优先于 `#[CacheablePage]`。 */
    protected function configFor(Request $request): ?CacheablePage
    {
        $action = $request->route()?->getAction('controller');

        if (! is_string($action) || $action === '') {
            return null;
        }

        if (! array_key_exists($action, self::$attributeCache)) {
            self::$attributeCache[$action] = AttributeReader::getFirstAttribute(
                $action,
                [NoCacheablePage::class, CacheablePage::class]
            );
        }

        $attribute = self::$attributeCache[$action];

        return $attribute instanceof CacheablePage ? $attribute : null;
    }

    /** 读缓存 / 写缓存两条路径都要过的门槛。 */
    protected function bypass(Request $request): bool
    {
        if (! $request->isMethod('GET')) {
            return true;
        }

        // 登录用户不缓存：nav / 布局按登录态渲染两份 HTML
        if (Auth::guard('web')->check()) {
            return true;
        }

        // 插件声明「本请求不缓存」（如装修预览态：带 ws_edit 的响应只对编辑者有意义，与访客共用缓存条目会把编辑态 HTML 发给访客）
        if (app(PageCacheBypassRegistry::class)->bypasses($request)) {
            return true;
        }

        // 微信内置浏览器：wx.config 签名写死在 HTML 里，缓存后签名失效
        if (str_contains((string) $request->userAgent(), 'MicroMessenger')) {
            return true;
        }

        // 本页要渲染上一次请求留下的 flash 提示 → 不能缓存（提示会被吞）
        if ($request->hasSession() && ! empty($request->session()->get('_flash.old', []))) {
            return true;
        }

        return false;
    }
}
