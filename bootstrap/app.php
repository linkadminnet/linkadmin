<?php

use App\Application;
use App\Common\Helpers\ExceptionRenderer;
use App\Common\Middleware\DebugWhitelist;
use App\Common\Middleware\SecurityHeaders;
use App\Common\Support\EntryGate;
use App\Common\Support\Env\PruneEmptyEnvAdapter;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Env;
use LinkAdmin\AddonEngine\Engine\AddonClassLoader;

// ⚠️ .env「有键但没值」→ env() 返 ''（不退默认值）→ 空值一路传到「非空才合法」的场合 → boot 期硬失败；须剪两处（进程环境 + .env 文件）且在 Application 启动前跑。
PruneEmptyEnvAdapter::pruneProcessEnvironment();
Env::extend(fn () => new PruneEmptyEnvAdapter);

// 插件的 PHP 类只进 composer classmap → 「后台装完插件」到「classmap 重建」之间 autoload 不到；引擎的 AddonClassLoader 兜底（Studly ↔ kebab 互逆，不依赖 composer）；引擎未安装时跳过。
if (class_exists(AddonClassLoader::class)) {
    AddonClassLoader::register(dirname(__DIR__));
}

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        // Web / Api 路由由各模块 ServiceProvider 通过 loadRoutesFrom() 加载。
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // ⚠️ 开启自动发现 app/Console/Commands/ 下的命令类；不开启则命令类存在但 artisan 看不见（零报错）。
    ->withCommands()
    ->withMiddleware(function (Middleware $middleware) {
        // ⚠️ Laravel 11+ 的 web 组已含 session / cookie / CSRF 中间件 —— 别重复 append（跑两次会清掉顶层 errors）；业务中间件（install 向导 redirect、center 邀请码捕获）由插件自己的 ServiceProvider::boot() 用 pushMiddlewareToGroup() 注册

        // 未登录跳转目标：admin → admin.login，其余 → web.login；⚠️ redirectGuestsTo 是全局静态回调、不能按 guard 分设 → 只能按路径分端；目标端被关时 route() 抛异常 → 整页 500，故先判 enabled()
        $middleware->redirectGuestsTo(function (Request $r) {
            $area = EntryGate::areaForPath($r->path());

            return EntryGate::enabled($area)
                ? route($area.'.login')
                : url('/');
        });

        // 反代信任：只信 X-Forwarded-For / X-Forwarded-Proto（**不信 X-Forwarded-Host** → 堵 Host 注入 → 开放重定向 / 缓存投毒）；⚠️ 代理列表走 config('trustedproxy.proxies')（env TRUSTED_PROXIES，默认空 = 不信任任何代理）；反代终止 TLS 的部署才设，且反代必须**覆盖**这两个头。
        $middleware->trustProxies(
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO,
        );

        // ⚠️ 调试白名单（env APP_DEBUG_IPS）—— **配了才校验**：名单内 app.debug=true，名单外一律 false；没配 = 不校验；⚠️ 必须 append（排在 TrustProxies 之后 → 才拿得到 XFF 还原的真实客户端 IP）；prepend 会排到 TrustProxies 之前 → 只能拿到反代 IP（同机通常 127.0.0.1）→ 白名单形同虚设。
        $middleware->append(DebugWhitelist::class);

        // ⚠️ **基础安全响应头**（nosniff / X-Frame-Options / Referrer-Policy）—— 框架统一补，**不依赖部署层**（nginx / Apache 各补一套 = 迟早漏一处）
        // ⚠️ `nosniff` 是上传链路的第二道闸（第一道是扩展名/MIME 白名单）：上传产物由 web server 直出，浏览器会按内容嗅探渲染 ⇒ 白名单一旦被放宽，脚本会在**应用自身 origin** 下执行 ⇒ 拿后台会话 / CSRF token（2026-12-28 安全审计 P2）。
        $middleware->append(SecurityHeaders::class);

        // ⚠️ 框架没有 CSRF 豁免端点 → 这里不调 validateCsrfTokens(except:)；业务豁免由插件自己用 Csrf::except() 精确声明 —— 通配会让任何长得像回调的路径静默失去 CSRF 保护

        // ⚠️ 三端 ↔ 中间件组：admin / web 走 web 组（admin 另加 admin.auth 别名），api 走 api 组（无 session / 无 CSRF）；追加顺序硬约束：SetLocale 在 StartSession 之后、PageCache 在 SetLocale 之后
        // ⚠️ path 全字面量、业务参数走 query / body，由 BindQueryParameters（RouteMatched 事件，非中间件）还原。
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // 框架级异常渲染（实现见 App\Common\Helpers\ExceptionRenderer）：限流 / JSON 业务异常 → 统一信封 {code,message,data}；web 页面 → 友好错误页
        ExceptionRenderer::register($exceptions);
    })->create();
