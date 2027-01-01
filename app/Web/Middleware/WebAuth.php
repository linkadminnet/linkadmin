<?php

namespace App\Web\Middleware;

use App\Common\Support\Rbac\PermissionMiddleware as BasePermissionMiddleware;
use App\Common\Traits\RespondsWithApi;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Web guard 访问闸 —— 中间件别名 `web.auth` 指向本类；★ **与 admin / api 端同族**：裸 `web.auth` = **只做登录闸**（不含 RBAC），`web.auth:<规则>` = 登录闸 + **那一条**规则的授权闸。
 * ⚠️ 规则闸的另一半由 web 组里的 `UserRuleGate` 自动做（规则名 = 路由名，找不到 ⇒ 放行）⇒ 插件的 `rbac.php` 配不配都行；⚠️ **未登录的响应形态**：AJAX ⇒ 401 信封（HTTP 恒 200），页面请求 ⇒ 302 到登录页并存 `url.intended`。
 */
class WebAuth extends BasePermissionMiddleware
{
    use RespondsWithApi;

    protected function guard(): string
    {
        return 'web';
    }

    protected function loginRoute(): string
    {
        return 'web.login';
    }

    protected function missingUserMessage(): string
    {
        return 'Web user not authenticated';
    }

    /**
     * 未登录 —— AJAX 返 **401 信封**；页面请求 302 到登录页。
     * ⚠️ **必须自己实现**（不能沿用基类的 redirect ⇒ 不抛异常 ⇒ 不经过 `JsonErrorRenderer` ⇒ AJAX 拿到 302 HTML）；⚠️ 用 `redirect()->guest()` 才能把当前 URL 存进 session `url.intended`。
     */
    public function unauthenticated(Request $request): Response
    {
        if ($this->wantsJson($request)) {
            return $this->fail(__('common.rbac.rbac_login_required'), 401);
        }

        return redirect()->guest(route($this->loginRoute()));
    }

    /** 「要不要 JSON」—— 与框架 `AdminAuth` 同一口径（`expectsJson()` + `X-Requested-With`）。 */
    private function wantsJson(Request $request): bool
    {
        return $request->expectsJson() || $request->header('X-Requested-With') === 'XMLHttpRequest';
    }
}
