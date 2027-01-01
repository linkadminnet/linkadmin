<?php

namespace App\Common\Support\Rbac;

use App\Common\Events\PermissionDenied;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * 访问闸的**公共骨架**（admin / web / api 三端共用）。
 * ⚠️ 中间件是白名单式（路由显式声明 `xxx.auth:<规则>` 才校验），admin 端另有一层「无参数时按路由名推导」的默认口径。
 */
abstract class PermissionMiddleware
{
    public function __construct(protected RbacEngine $engine) {}

    /** 本中间件守护的 **Laravel guard** 名（'admin' / 'web' / 'api' / 插件自建 guard）—— 决定**登录态从哪取**。 */
    abstract protected function guard(): string;

    /**
     * 本中间件守护的**端** —— 决定**鉴权按哪个端的规则判**。
     * ⚠️ 端与 guard 是两件事：`guard()` = 登录态的身份域，`end()` = 规则的命名空间；如教职工端 guard=`admin` 但 end=`staff`。
     *
     * @return string 默认 = `guard()`（框架三端两者同名）
     */
    protected function end(): string
    {
        return $this->guard();
    }

    /**
     * 未登录时跳的登录路由名。
     * null = 该端**不跳转**（机器客户端 → 由子类覆写 `unauthenticated()` 返 JSON）。
     */
    protected function loginRoute(): ?string
    {
        return null;
    }

    /** 登录态在 guard 上存在、但取不到用户时的 401 文案。 */
    abstract protected function missingUserMessage(): string;

    /**
     * ① 登录闸 —— guard 上有没有登录态。
     * 默认走 Laravel guard 契约 → session guard 与 token guard 都能用 → 三端共用。
     */
    protected function hasCredentials(Request $request): bool
    {
        return Auth::guard($this->guard())->check();
    }

    /** ① 登录闸 —— 解析出当前身份（拿不到 → null）。 */
    protected function resolveUser(Request $request): ?Authenticatable
    {
        return $request->user($this->guard());
    }

    /**
     * ② 身份闸 —— 「登录了」之外还要满足的条件。
     * 默认放行（web / api 端只要登录即可）；admin 端覆写为「必须持有 admin 角色」。
     */
    protected function passesIdentity(Request $request, Authenticatable $user): bool
    {
        return true;
    }

    /**
     * ③ 授权闸 —— **RBAC 规则**（guard 由各端给）。
     * ⚠️ 没有 uid 直通 —— 全量授权只来自角色的授权单元（`*` / 规则 ID）；规则没进表 ⇒ 放行（fail-open），显式规则名拼错会静默变成「只有登录闸」（不告警）；规则配了但没授 ⇒ 仍然 403。
     */
    protected function passesAuthorization(Request $request, Authenticatable $user, array $requirements): bool
    {
        if ($requirements === []) {
            return true;
        }

        $uid = (int) $user->getKey();

        // ⚠️ 先把「规则表里根本没有」的挑出来 —— 它们不生效（fail-open）。
        $effective = [];
        foreach ($requirements as $requirement) {
            if ($this->requirementIsConfigured($requirement)) {
                $effective[] = $requirement;
            }
        }

        // 一条都没配 ⇒ 形同没写这条要求 ⇒ 放行
        if ($effective === []) {
            return true;
        }

        foreach ($effective as $requirement) {
            // ⚠️ 按「端」鉴权（不是按 guard）—— 同一身份域下可以有多个端，各自只看自己那端的规则。
            if ($this->engine->check($requirement, $uid, $this->end())) {
                return true;
            }
        }

        return false;
    }

    /**
     * 这条要求**是不是「配过的规则」** —— 决定它「生效」还是「不生效」。
     * ⚠️ 默认口径 = 规则表里查得到（`RbacEngine::ruleExists()`，按规则名首段判端）；身份类要求不是规则 ⇒ 由子类覆写豁免。
     */
    protected function requirementIsConfigured(string $requirement): bool
    {
        return $this->engine->ruleExists($requirement);
    }

    /**
     * 认证通过后的钩子（注入 request user resolver / 审计 token 使用痕迹 …）。
     * 只在两道身份闸都过了之后跑 → 审计不会记到「被拒的请求」上。
     */
    protected function afterAuthenticated(Request $request, Authenticatable $user): void
    {
        // 默认空 —— admin / web 端不需要额外动作。
    }

    /**
     * 未登录时的响应。
     * admin 端对 AJAX 额外返 JSON；api 端恒返 JSON（机器客户端不能 redirect）。
     */
    protected function unauthenticated(Request $request): Response
    {
        $route = $this->loginRoute();
        if ($route !== null) {
            return redirect()->route($route);
        }

        abort(401, $this->missingUserMessage());
    }

    /** 登录态在、但取不到用户时的响应（默认 abort 401）。 */
    protected function missingUser(Request $request): Response
    {
        abort(401, $this->missingUserMessage());
    }

    /** 身份闸不通过时的响应（默认直接 abort）。 */
    protected function identityForbidden(Request $request, Authenticatable $user): Response
    {
        abort(403, __('common.rbac.rbac_area_denied'));
    }

    /** 授权闸不通过时的响应（默认直接 abort）。 */
    protected function forbidden(Request $request, array $requirements): Response
    {
        abort(403, __('common.rbac.rbac_permission_denied', [
            'permissions' => implode(' / ', $requirements),
        ]));
    }

    public function handle(Request $request, Closure $next, string ...$requirements): Response
    {
        if (! $this->hasCredentials($request)) {
            return $this->unauthenticated($request);
        }

        $user = $this->resolveUser($request);
        if (! $user) {
            return $this->missingUser($request);
        }

        // 身份闸在授权闸**之前** —— 「不是管理员」比「缺哪条规则」更根本。
        if (! $this->passesIdentity($request, $user)) {
            $this->notifyDenied($request, $user, PermissionDenied::KIND_IDENTITY);

            return $this->identityForbidden($request, $user);
        }

        if (! $this->passesAuthorization($request, $user, $requirements)) {
            $this->notifyDenied($request, $user, PermissionDenied::KIND_RULE, $requirements);

            return $this->forbidden($request, $requirements);
        }

        $this->afterAuthenticated($request, $user);

        return $next($request);
    }

    /**
     * 派发「鉴权被拒」事件 —— 插件据此做越权告警 / 审计外发。
     * ⚠️ 必须在这里派、且在调用 forbidden() 之前派 —— `AdminAuth` 覆写了 forbidden() 且不调 parent，在子类里派会整个漏掉 admin 端；不覆盖 401，监听器抛异常绝不能改写 403 响应。
     */
    protected function notifyDenied(Request $request, ?Authenticatable $user, string $kind, array $requirements = []): void
    {
        try {
            event(new PermissionDenied(
                request: $request,
                user: $user,
                kind: $kind,
                requirements: $requirements,
                guard: $this->guard(),
                end: $this->end(),
            ));
        } catch (\Throwable $e) {
            // 静默：审计插件挂了不该把 403 变成 500
        }
    }
}
