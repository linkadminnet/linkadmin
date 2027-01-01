<?php

namespace App\Common\Middleware;

use App\Common\Http\ApiResponse;
use App\Common\Support\Rbac\RbacEngine;
use App\Common\Support\Rbac\RouteRuleResolver;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * **用户规则闸** —— web / api 端（与后台端同一套口径：**规则名 = 路由名**）；⚠️ **只管规则，不管登录**（登录闸仍按路由配置走 `web.auth` / `api.auth`）⇒ web 端公开页不会因为挂了这个闸而要登录。
 * 判定：规则表里没有这条规则 ⇒ 放行；配了 ⇒ 用户**必须登录**且**所属用户组授了这条规则**（管理员组 `rules='*'` ⇒ 全放行）。📌 不能直接用 `web.auth` —— 它带登录闸，整组挂会让所有公开页都要登录；判定逻辑与后台端共用（{@see RouteRuleResolver} + {@see RbacEngine}）。
 */
class UserRuleGate
{
    /** 本闸服务的端（用户域的两个端）—— 其余端（admin / 插件自建端）不归它管。 */
    public const ENDS = ['web', 'api'];

    public function __construct(
        protected RbacEngine $engine,
        protected RouteRuleResolver $resolver,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();

        // ⚠️ **按路由名判端**（不是按中间件组）—— admin 区与 web 区**共用 web 中间件组**，靠端判才知道这条路由归不归本闸管。
        $end = $this->resolver->endOf($route);
        if ($end === null || ! in_array($end, self::ENDS, true)) {
            return $next($request);
        }

        $rule = $this->resolver->ruleName($route);
        if ($rule === null || ! $this->resolver->isControlled($route, $this->engine, $end)) {
            // 规则没配 ⇒ 不受规则约束（放行）—— 这是 web 端的常态，别刷日志。
            return $next($request);
        }

        $user = Auth::guard($end)->user();
        if (! $user) {
            return $this->unauthenticated($end, $rule);
        }

        if (! $this->engine->check($rule, (int) $user->getKey(), $end)) {
            return $this->forbidden($end, $rule);
        }

        return $next($request);
    }

    /** 未登录 —— web 端**跳登录页**（AJAX 走框架的异常渲染器 → 401 信封）；api 端恒返 JSON 信封（机器客户端不能 redirect）。 */
    protected function unauthenticated(string $end, string $rule): Response
    {
        if ($end === 'api') {
            return ApiResponse::error(__('api.common.signed_token_expired'), 2001);
        }

        // ⚠️ 抛 AuthenticationException ⇒ 页面请求 302 到登录页（框架的 redirectGuestsTo），AJAX 请求由 JsonErrorRenderer 转成 401 信封 —— 与 `web.auth` 的表现**逐字一致**。
        throw new AuthenticationException(__('common.rbac.rbac_login_required'));
    }

    /** 登录了但没权限 —— web 端 403 错误页 / 信封；api 端 2003 信封。 */
    protected function forbidden(string $end, string $rule): Response
    {
        Log::warning('[user-rule] 规则闸拒绝', [
            'end' => $end,
            'rule' => $rule,
            'user' => Auth::guard($end)->id(),
        ]);

        if ($end === 'api') {
            return ApiResponse::error(__('api.common.token_missing_required_permissions', ['permissions' => $rule]), 2003);
        }

        abort(403, __('common.rbac.rbac_permission_denied', ['permissions' => $rule]));
    }
}
