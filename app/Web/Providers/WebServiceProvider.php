<?php

namespace App\Web\Providers;

use App\Common\Middleware\RedactResponse;
use App\Common\Middleware\SetLocale;
use App\Common\Middleware\UserRuleGate;
use App\Common\Support\EntryGate;
use App\Web\Middleware\PageCache;
use App\Web\Middleware\WebAuth;
use App\Web\Registries\AuthMethodRegistry;
use App\Web\Registries\PageCacheBypassRegistry;
use App\Web\Registries\PageCacheKeyRegistry;
use App\Web\Registries\SocialAccountRegistry;
use App\Web\Registries\UserNavRegistry;
use App\Web\Registries\UserSettingsRegistry;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use LinkAdmin\AddonEngine\Service\AddonService;
use Spatie\ResponseCache\Events\ResponseCacheHitEvent;

class WebServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $router = $this->app['router'];
        $router->aliasMiddleware('web.auth', WebAuth::class);

        // ── web 组的组内中间件 ── ⚠️ 执行顺序是硬约束（pushMiddlewareToGroup 是追加）：SetLocale 必须在 StartSession 之后，PageCache 必须在 SetLocale 之后
        // ⚠️ 组内中间件是【请求期】展开的 → 在 Provider 里追加对已注册路由同样生效；没有 #[CacheablePage] 的 action 一律放行
        $router->pushMiddlewareToGroup('web', SetLocale::class);
        // ⚠️ **用户规则闸**（web / api 端）—— 规则名 = 路由名；**规则没配 ⇒ 放行**；**必须排在 PageCache 之前**（PageCache 命中时短路返回 ⇒ 排在它后面的闸根本不执行 → 受控端点的缓存会把「未授权也能看到」的结果发给所有人）
        // ⚠️ 它**不管登录**（登录闸仍按路由配置走）⇒ 公开页不会因为挂了这个闸而要登录；⚠️ admin 区与 web 区**共用 web 组** ⇒ 本闸按**路由名的首段（端）**判归属
        $router->pushMiddlewareToGroup('web', UserRuleGate::class);
        $router->pushMiddlewareToGroup('web', PageCache::class);
        // 响应出口脱敏 —— 排在 PageCache **之后**：缓存命中时短路返回（缓存里存的本来就是脱敏后的内容），未命中时脱敏在写盘之前执行
        $router->pushMiddlewareToGroup('web', RedactResponse::class);

        // 认证方式注册表 —— 插件往登录/注册/找回密码页追加认证方式的扩展点（单例，插件在自己的 boot() 里 register()）
        $this->app->singleton(AuthMethodRegistry::class);

        // 账户设置页扩展点注册表 —— 插件往「账户安全」区追加行 / 弹窗（单例，框架账户设置页渲染期取）
        $this->app->singleton(UserSettingsRegistry::class);

        // 第三方账号注册表 —— 插件注册社交登录 / 社交绑定账号（如微信），框架在登录页与账户设置页渲染成**图标行**
        $this->app->singleton(SocialAccountRegistry::class);

        // 整页缓存 key 的插件贡献点 —— 插件把「渲染进页面的后台可改值」登记进来，框架算 cache key 时取 → 改值不用手工 flush
        $this->app->singleton(PageCacheKeyRegistry::class);

        // 整页缓存「跳过」的插件贡献点 —— 插件声明「本请求不缓存」（如装修预览态）。
        $this->app->singleton(PageCacheBypassRegistry::class);

        // 用户中心左侧栏注册表 —— 插件往「用户中心 / 账户设置」后面追加菜单项；⚠️ 框架自带的两项也登记进来（sort 10 / 20）→ 插件可自由取 15 / 30 / 900 插在任意位置
        $this->app->singleton(UserNavRegistry::class);
        $this->app->make(UserNavRegistry::class)
            ->add('index', fn (): array => [
                'label' => __('common.common.user_center'),
                'icon' => 'ti ti-home',
                'href' => route('web.user.index'),
                'sort' => 10,
            ])
            ->add('settings', fn (): array => [
                'label' => __('web.common.account_settings'),
                'icon' => 'ti ti-settings',
                'href' => route('web.user.settings'),
                'sort' => 20,
            ]);

        $this->registerTakeoverServices();
    }

    /** 「整页 / 整 controller 接管」的服务注册点；⚠️ 默认值用闭包读 config —— 插件在自己的 boot() 里 Config::set()，本方法跑在 register() 阶段 → 直接读 config 会拿到旧值。 */
    protected function registerTakeoverServices(): void
    {
        $addonService = $this->app->make(AddonService::class);

        $addonService->define('web.home.controller', fn () => config('web.home.controller_class'), '首页接管 controller');
        $addonService->define('web.auth.login.view', fn () => (string) config('web.auth.login.view_path', 'web::auth.login'), '登录页视图');
        $addonService->define('web.auth.register.view', fn () => (string) config('web.auth.register.view_path', 'web::auth.register'), '注册页视图');
        $addonService->define('web.auth.password.forgot.view', fn () => (string) config('web.auth.password.forgot.view_path', 'web::password.forgot'), '找回密码页视图');
        $addonService->define('web.auth.password.reset.view', fn () => (string) config('web.auth.password.reset.view_path', 'web::password.reset'), '重置密码页视图');

        $addonService->define('web.user.index.view', fn () => (string) config('web.user.index.view_path', 'web::user.index'), '个人中心视图');
        $addonService->define('web.user.settings.view', fn () => (string) config('web.user.settings.view_path', 'web::user.settings'), '账户设置页视图');
        // ⚠️ **没有 `web.user.profile.view` / `web.user.password.view`** —— 独立「资料页 / 改密页」已并入账户设置页，框架不再提供那两个 GET 入口

        $addonService->define('web.user.index.controller', fn () => config('web.user.index.controller_class'), '个人中心 controller');
        $addonService->define('web.user.settings.controller', fn () => config('web.user.settings.controller_class'), '账户设置页 controller');
        // ⚠️ 这两条**只服务写端点**（updateProfile / updatePassword）—— 视图接管钩子已随独立页一起删。
        $addonService->define('web.user.profile.controller', fn () => config('web.user.profile.controller_class'), '资料更新 controller');
        $addonService->define('web.user.password.controller', fn () => config('web.user.password.controller_class'), '改密提交 controller');
        $addonService->define('web.user.email.controller', fn () => config('web.user.email.controller_class'), '换绑邮箱 controller');
        $addonService->define('web.user.mobile.controller', fn () => config('web.user.mobile.controller_class'), '换绑手机 controller');
    }

    public function boot(): void
    {
        // ⚠️ 三端入口开关（config/entry.php · WEB_ENABLED）：web 端关闭 → 只不注册路由（/、/login … 全 404），视图命名空间 / 中间件别名 / @webModule 照旧
        if (EntryGate::enabled('web')) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        }

        $this->loadViewsFrom(resource_path('views/web'), 'web');

        // 整页缓存**命中**标记：spatie 的 ResponseCacheHitEvent → request attributes → 框架的 PageCacheHit 事件；⚠️ 转发一层让业务只认框架契约，不依赖 spatie 包
        Event::listen(ResponseCacheHitEvent::class, function (ResponseCacheHitEvent $e) {
            $e->request->attributes->set(PageCache::HIT_ATTRIBUTE, true);
        });

        // @webModule(name, action) — emit 模块启动配置
        Blade::directive('webModule', function (string $expression) {
            // ⚠️ 拆成 name/action 两段再拼 —— 直接把 $expression 透传进去的话，`@webModule('x')`（省略 action）会把插件名塞进 $action 参数位
            $args = preg_split('/\s*,\s*/', trim($expression), 2) ?: [];
            $name = $args[0] ?? "''";
            $action = $args[1] ?? "'index'";

            // ⚠️ $__addonName = 调用方视图所属插件名（视图作用域里的变量，框架视图拿不到 = null）→ 相对模块名据此分流
            return "<?php \\App\\Web\\Support\\BladeDirectives::webModule(\$__env, {$name}, {$action}, \$__addonName ?? null); ?>";
        });
    }
}
