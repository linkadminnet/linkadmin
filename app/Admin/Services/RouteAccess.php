<?php

namespace App\Admin\Services;

use App\Common\Support\Area\AreaRegistry;
use App\Common\Support\Rbac\RbacEngine;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/** 路由级权限查询；⚠️ 中间件（`AdminAuth`）与视图（`admin_can_route()`）共用本类 ⇒ 两边判定永远同口径。 */
class RouteAccess
{
    /**
     * 免规则路由 —— 登录即用，不做规则限制；⚠️ `admin.upload` 系列必须在这里：否则路由名会被推导成规则名，库里没有 → 每次请求打一条 fail-open 警告日志。
     *
     * @var array<int, string>
     */
    public const FREE_ACCESS_ROUTES = [
        'admin.upload',       // 通用上传端点
        'admin.upload.direct.params',    // 直传：签名
        'admin.upload.direct.complete',  // 直传：落库
        'admin.upload.direct.abort',     // 直传：放弃
        'admin.upload.list',  // 附件选择器列表
        'admin.upload.cert',  // 证书 / 密钥上传
        // ⚠️ `admin.editor.upload` 不在这里 —— 那条路由在 admin.auth 外，鉴权由 EditorUploadController 自己做
        'admin.console',       // 控制台壳页（菜单为空 → controller 判 403）
        'admin.console.alias', // /admin/console 别名入口
    ];

    public function __construct(
        private RbacEngine $engine,
    ) {}

    /** 我能不能访问这个端点 —— 与 `AdminAuth` 中间件**同口径**；⚠️ 路由不存在 → false（fail-closed）：后端会 404，前端说「有权限」只会更误导。 */
    public function canAccessRoute(RoutingRoute|string|null $route, ?Authenticatable $user = null): bool
    {
        $user ??= Auth::guard('admin')->user();
        if (! $user) {
            return false;
        }

        $routeObj = $this->resolveRoute($route);
        if (! $routeObj) {
            Log::warning('[admin-perm] 路由不存在 → 按无权限处理', [
                'route' => is_string($route) ? $route : '?',
            ]);

            return false;
        }

        $explicit = $this->explicitRequirements($routeObj);
        if ($explicit !== []) {
            return $this->engine->check($explicit, (int) $user->getKey(), 'admin');
        }

        $rule = $this->ruleToCheck($routeObj);

        return $rule === null
            ? true
            : $this->engine->check([$rule], (int) $user->getKey(), 'admin');
    }

    /**
     * 这条路由**实际生效**的规则集（显式声明优先；免规则 / 非后台域 → 空）。
     *
     * @return array<int, string>
     */
    public function requirements(RoutingRoute|string|null $route): array
    {
        $routeObj = $this->resolveRoute($route);
        if (! $routeObj) {
            return [];
        }

        $explicit = $this->explicitRequirements($routeObj);
        if ($explicit !== []) {
            return $explicit;
        }

        $rule = $this->ruleToCheck($routeObj);

        return $rule === null ? [] : [$rule];
    }

    /**
     * 路由（或其所在 group）上显式声明的 `admin.auth:<规则>` —— 逗号分隔；⚠️ group 里的声明在注册时就展开进路由了（`Router::mergeGroupAttributesIntoRoute`）→ `gatherMiddleware()` 能读到。
     *
     * @return array<int, string>
     */
    public function explicitRequirements(RoutingRoute $route): array
    {
        foreach ($route->gatherMiddleware() as $m) {
            if (! is_string($m) || ! str_starts_with($m, 'admin.auth:')) {
                continue;
            }

            $list = array_values(array_filter(array_map('trim', explode(',', substr($m, strlen('admin.auth:'))))));
            if ($list !== []) {
                return $list;
            }
        }

        return [];
    }

    public function isFreeAccess(RoutingRoute|string|null $route): bool
    {
        $name = $this->resolveRoute($route)?->getName();

        return is_string($name) && in_array($name, self::FREE_ACCESS_ROUTES, true);
    }

    /** 这一层需要校验的规则名；返回 null = 直接放行；⚠️ 规则缺失时非高危 / 插件规则（`.addon.`）→ fail-open（放行），高危 → 交引擎判（持 `*` 的超管仍能进）。 */
    public function ruleToCheck(RoutingRoute|string|null $route): ?string
    {
        $routeObj = $this->resolveRoute($route);
        if (! $routeObj || $this->isFreeAccess($routeObj)) {
            return null;
        }

        $rule = $this->ruleFromRouteName($routeObj);
        if ($rule === null) {
            return null;
        }

        if (! $this->engine->ruleExists($rule)) {
            if (! AdminPermissionService::missingRuleDenied($rule)) {
                // ⚠️ **不告警** —— 「规则没配 ⇒ 不生效」是既定口径（绝大多数规则本来就不配，告警会刷成噪声）。靠「规则名 = 路由名」的拼写规范保证不出错。
                return null;
            }

            Log::error('[admin-perm] 高危模块规则缺失 → 拒绝访问（请跑 php artisan system:rbac-sync）', [
                'route' => $routeObj->getName(),
                'rule' => $rule,
            ]);
        }

        return $rule;
    }

    /** 路由名 → 规则名；⚠️ 框架 `admin.*` 与插件 `admin.addon.*` / `staff.addon.*` → 规则名就是路由名本身；判据 = 首段是**已注册的端**（`AreaRegistry`）。 */
    public function ruleFromRouteName(RoutingRoute|string|null $route): ?string
    {
        $name = $this->resolveRoute($route)?->getName();
        if (! is_string($name) || $name === '') {
            return null;
        }

        if (str_starts_with($name, 'admin.')) {
            return $name;
        }

        $area = AreaRegistry::areaByRouteName($name);
        if ($area !== null && $area !== 'admin') {
            return $name;
        }

        return null;
    }

    private function resolveRoute(RoutingRoute|string|null $route): ?RoutingRoute
    {
        if ($route instanceof RoutingRoute) {
            return $route;
        }

        if (! is_string($route) || $route === '') {
            return null;
        }

        return Route::getRoutes()->getByName($route);
    }
}
