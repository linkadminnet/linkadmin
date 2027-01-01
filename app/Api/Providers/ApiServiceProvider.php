<?php

namespace App\Api\Providers;

use App\Api\Middleware\ApiAuth;
use App\Common\Drivers\UserTokenGuard;
use App\Common\Middleware\RedactResponse;
use App\Common\Middleware\SetLocale;
use App\Common\Middleware\UserRuleGate;
use App\Common\Services\Auth\UserTokenService;
use App\Common\Support\Area\AreaRegistry;
use App\Common\Support\EntryGate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class ApiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $router = $this->app['router'];

        // ⚠️ **API 只认 token 身份域（Bearer 头 或 ?token= 参数），不认浏览器的 session 登录态** —— 要用浏览器登录态的端点走 `web` 组 + controller 手判。
        // ⚠️ 每端只留一个 `xxx.auth`：`api.auth` = ①登录闸 ②身份闸；`api.auth:<规则>` 再加 ③ RBAC（guard='api'）。token 上不带权限信息，权限只在 RBAC 里。
        $router->aliasMiddleware('api.auth', ApiAuth::class);

        // ── api 组的组内中间件：请求级 locale 解析（i18n 机制层，框架横切）──
        // ⚠️ **api 组没有 StartSession** → 自动跳过 session 分支，只按请求头探测；组内中间件是【请求期】展开的 → 这里追加对已注册路由同样生效。
        $router->pushMiddlewareToGroup('api', SetLocale::class);
        // 响应出口脱敏 —— 插件登记的脱敏规则在这里套到 JSON 响应上（框架只提供机制，规则由插件给）。
        $router->pushMiddlewareToGroup('api', RedactResponse::class);
        // ⚠️ **用户规则闸**（web / api 端）—— 规则名 = 路由名；**规则没配 ⇒ 放行**。
        //   框架自己的 api 路由在 `api` 组里（见 boot()）、插件 api 区也由引擎挂 `api` 组
        //   ⇒ 规则闸统一由本组闸做，`api.auth` 只管登录 / 身份 / 显式规则。
        $router->pushMiddlewareToGroup('api', UserRuleGate::class);
        // ⚠️ **api 组的请求级限流** —— 本组原先零请求级刹车 ⇒ `/api/me`、`/api/user/*` 可被匿名无限敲打。
        $router->pushMiddlewareToGroup('api', 'throttle:api');

        // 注册 'user-token' driver —— 开放 API 的独立身份域（不写 session，只认 token）；做成真正的 Laravel guard，`Auth::guard('api')->user()` 才可用。
        // ⚠️ driver 名**不可**与内建的 `session` / `token` 撞名 —— 撞了 extend 失效会**静默回退**到内建 driver，报错指向一个根本不存在的列。
        $this->app['auth']->extend('user-token', function ($app, $name, array $config) {
            // ⚠️ `$name` = guard 名（框架自己的域 = `api`）→ 传进去按 `sys_user_token.guard` 过滤，跨域 token 不认
            //    ⚠️ 插件自建的 token 域（如 marketplace 的 `market`）**不走这个 driver** —— 框架既不知道也不传递那些域名。
            $guard = new UserTokenGuard(
                $app->make(Request::class),
                $app->make(UserTokenService::class),
                (string) $name,
            );

            // ⚠️ guard 是单例但 Request 每请求都换 → 必须注册 refresh，否则第 2 个请求起拿旧 header 解析 token（恒 401）。
            $app->refresh('request', $guard, 'setRequest');

            return $guard;
        });
    }

    public function boot(): void
    {
        // ⚠️ 三端入口开关（config/entry.php · API_ENABLED）：api 端关闭 → 只不注册路由（/api/** 全 404），
        // guard 驱动 / 中间件别名照旧（否则 `Auth::guard('api')` 抛 driver not defined）；插件 api area 同源一起关。
        if (EntryGate::enabled('api')) {
            // 主项目自身注册的 API 路由统一加 api 端前缀（`AreaRegistry::PREFIX_API`），
            // addon engine 自己的路由前缀由 AddonManager::routePrefix() 控制不叠加。
            Route::middleware('api')
                ->prefix(AreaRegistry::PREFIX_API)
                ->group(__DIR__.'/../Routes/api.php');
        }
    }
}
