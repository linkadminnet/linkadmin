<?php

namespace App\Admin\Providers;

use App\Admin\Middleware\AdminAuth;
use App\Admin\Support\Rbac\RoleScope;
use App\Common\Support\EntryGate;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;
use LinkAdmin\AddonEngine\Service\AddonService;

class AdminServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $router = $this->app['router'];

        // ⚠️ admin 端没有独立的中间件组 —— 走 web 组 + `admin.auth` 别名；挂在 web 组上的框架中间件自动覆盖后台端点（挂两遍 = 跑两次）。

        // ⚠️ admin 端只有一道闸、一个别名：`admin.auth` = 登录闸 + 身份闸，`admin.auth:<规则>` = 再加规则闸；别名不能删（框架后台路由 + 插件 admin 路由都靠它）。
        $router->aliasMiddleware('admin.auth', AdminAuth::class);

        // ⚠️ **角色可见范围必须单例** —— 否则实例上的 memo（自己角色 / 可见范围 / 上级链 / 角色树）同请求内不共享 → 同一批数据被重复查库。
        //    ⚠️ uid 在**首次解析**时取（= 那一刻的登录身份）→ 解析点在 controller / form（都在鉴权之后）。
        $this->app->singleton(RoleScope::class, fn () => new RoleScope((int) (admin_user_id() ?? 0)));

        // 图标**只有 Tabler 一套**（图标字体），菜单表存 `'ti ti-xxx'` 类名；插件要加图标 → 写 Tabler 类名 + 重编字体子集（php artisan system:icons-subset）。

        // ⚠️ 菜单 / 权限规则同步命令（`system:rbac-sync`）不在这里注册 —— 由 `bootstrap/app.php` 的 `->withCommands()` 自动发现。

        // 「后台登录页 / 登录 controller 接管」的服务注册点；⚠️ 默认值用闭包读 config —— 插件的 `Config::set()` 在 boot 期（晚于 register()）→ 直接读会拿到旧值。
        $addonService = $this->app->make(AddonService::class);
        // ⚠️ 描述文字不能在这里过 `__()` —— 本方法跑在 register() 阶段，此时 translator 还没注册 → 解析即抛「Target class [translator] does not exist.」。
        $addonService->define('admin.login.view', fn () => (string) config('admin.login.view_path', 'admin::login'), '后台登录页视图');
        $addonService->define('admin.login.controller', fn () => config('admin.login.controller_class'), '后台登录 controller');
    }

    public function boot(): void
    {
        // ⚠️ 三端入口开关（config/entry.php · ADMIN_ENABLED）：admin 端关闭 → **只不注册路由**，其余照旧；⚠️ **不要连视图命名空间一起关**。
        if (EntryGate::enabled('admin')) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/admin.php');

            // ⚠️ URL 与路由名前缀必须是 `marketplace`，不能用 `addon` —— 插件后台的 URL 命名空间是 `/admin/addon/<插件名>/`（引擎写死），框架若也占 → 撞 URI + method + 路由名 → 静默串路由。
            $this->loadRoutesFrom(__DIR__.'/../Routes/marketplace.php');
        }

        $this->loadViewsFrom(resource_path('views/admin'), 'admin');

        // Laravel 13 默认不自动加载匿名组件，须显式注册；组件按域分目录，标签用点号命名空间（components/form/select.blade.php → [x-form.select]）。
        Blade::anonymousComponentPath(
            resource_path('views/components')
        );

        $this->registerBladeDirectives();

        // ⚠️ 核心菜单**不在这里同步** —— 它是框架自己的静态数据，只在安装时 / `php artisan system:rbac-sync` 时跑（见 App\Admin\Services\CoreMenuService）。
    }

    /** 注册 admin Blade 指令（@adminModule）。实现见 App\Admin\Support\BladeDirectives。 */
    protected function registerBladeDirectives(): void
    {
        Blade::directive('adminModule', function (string $expression) {
            $args = preg_split('/\s*,\s*/', trim($expression), 2) ?: [];
            $name = $args[0] ?? "''";
            $action = $args[1] ?? "'index'";

            // ⚠️ $__addonName = 调用方视图所属插件名（由 CommonServiceProvider 的视图 composer 注入）；插件视图拿得到、框架视图拿不到（null）→ 相对模块名据此分流（见 BladeDirectives::resolveModuleName()）。
            return "<?php echo \\App\\Admin\\Support\\BladeDirectives::adminModule({$name}, {$action}, \$__addonName ?? null); ?>";
        });
    }
}
