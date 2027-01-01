<?php

namespace App\Admin\Middleware;

use App\Admin\Services\AdminPermissionService;
use App\Admin\Services\RouteAccess;
use App\Common\Models\Admin;
use App\Common\Support\Rbac\PermissionMiddleware as BasePermissionMiddleware;
use App\Common\Support\Rbac\RbacEngine;
use App\Common\Traits\RespondsWithApi;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/** Admin 端唯一的访问闸 —— 中间件别名 `admin.auth` 指向本类（见 `AdminServiceProvider::register()`）；⚠️ 规则闸统一走 `admin.auth:<规则>`。 */
class AdminAuth extends BasePermissionMiddleware
{
    use RespondsWithApi;

    public function __construct(RbacEngine $engine, protected RouteAccess $routeAccess)
    {
        parent::__construct($engine);
    }

    protected function guard(): string
    {
        return 'admin';
    }

    protected function loginRoute(): string
    {
        return 'admin.login';
    }

    protected function missingUserMessage(): string
    {
        return 'Admin not authenticated';
    }

    /** ③ 授权闸 —— 裸 `admin.auth`（`$requirements` 为空）→ 规则名 = 路由名；判定委托 {@see RouteAccess}（与视图同口径）。 */
    protected function passesAuthorization(Request $request, Authenticatable $user, array $requirements): bool
    {
        if ($requirements === []) {
            // 路由上另有显式规则声明 → 以那条为准，本层不重复校验
            if ($this->hasExplicitRequirement($request)) {
                return true;
            }

            // ⚠️ 派生 / 免规则 / fail-open 的判定全部委托 RouteAccess —— 与视图里的 admin_can_route() 同一份代码
            // 返回 null = 这一层直接放行（免规则路由 / 非后台域 / 规则缺失且非高危）
            $rule = $this->routeAccess->ruleToCheck($request->route());
            if ($rule === null) {
                return true;
            }

            $requirements = [$rule];
        }

        // ⚠️ **高危模块规则缺失 = 拒绝** —— 规则不在表里 = 部署没跑 `system:rbac-sync` ⇒ 该端点等于没设防 ⇒ 放行就是把改设置 / 装插件 / 建超管开给所有登录管理员
        //    ⚠️ 插件规则（name 含 `.addon.`）不适用 —— 豁免只声明在 `missingRuleDenied()` 一处
        foreach ($requirements as $requirement) {
            if (! $this->engine->ruleExists($requirement) && AdminPermissionService::missingRuleDenied($requirement)) {
                return false;
            }
        }

        return parent::passesAuthorization($request, $user, $requirements);
    }

    /** 路由上是否另有显式规则声明（`admin.auth:<规则>`）；⚠️ Laravel 的 `uniqueMiddleware()` 只按字符串去重 → 它与 `admin.auth` 会被当成两条不同的中间件。 */
    protected function hasExplicitRequirement(Request $request): bool
    {
        $route = $request->route();
        if (! $route instanceof Route) {
            return false;
        }

        return $this->routeAccess->explicitRequirements($route) !== [];
    }

    /** 身份闸 —— admin 端要求持有 admin 角色的管理员（`Admin::isAdmin()`）；⚠️ admin guard 上登录的是 `sys_admin` 里的管理员，不是前台用户。 */
    protected function passesIdentity(Request $request, Authenticatable $user): bool
    {
        return $user instanceof Admin && $user->isAdmin();
    }

    /** 未登录 → AJAX 返 JSON（信封 code 401，HTTP 恒 200；避免 fetch 跟随 Location 跳走），其余重定向到登录页。 */
    protected function unauthenticated(Request $request): Response
    {
        if ($this->wantsJson($request)) {
            return $this->fail(__('admin.common.signed_admin_panel_sign_again'), 401);
        }

        return redirect()->route($this->loginRoute());
    }

    /** 登录了但不是管理员 → 403（AJAX 返 JSON 信封 code 403，与规则闸同一口径）。 */
    protected function identityForbidden(Request $request, Authenticatable $user): Response
    {
        if ($this->wantsJson($request)) {
            return $this->fail(__('admin.common.no_administrator_permission'), 403);
        }

        abort(403, __('admin.common.no_administrator_permission'));
    }

    /**
     * 无权限 → AJAX 返 JSON 信封 code 403 而非 HTML（避免前端 fetch 跟随 redirect 跳走）。
     * ⚠️ 派生规则不在 `$requirements` 里（路由只挂 `admin.auth` 时规则按路由名推导，基类传的是声明那份空值）→ 文案会变成「（需要 ）」，这里自己补一次。
     */
    protected function forbidden(Request $request, array $requirements): Response
    {
        if ($requirements === []) {
            $rule = $this->routeAccess->ruleFromRouteName($request->route());

            if ($rule !== null) {
                $requirements = [$rule];
            }
        }

        $message = __('admin.common.current_account_lacks_permission_requires', [
            'rules' => implode(' / ', $requirements),
        ]);

        if ($this->wantsJson($request)) {
            return $this->fail($message, 403);
        }

        abort(403, $message);
    }

    /** 前后端分离的两种「要 JSON」的信号（与框架其它 AJAX 判定口径一致）。 */
    private function wantsJson(Request $request): bool
    {
        return $request->expectsJson() || $request->header('X-Requested-With') === 'XMLHttpRequest';
    }
}
