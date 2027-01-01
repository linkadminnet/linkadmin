<?php

namespace App\Api\Middleware;

use App\Common\Drivers\UserTokenGuard;
use App\Common\Models\User;
use App\Common\Services\Auth\UserTokenService;
use App\Common\Support\Rbac\PermissionMiddleware as BasePermissionMiddleware;
use App\Common\Support\Rbac\RouteRuleResolver;
use App\Common\Traits\RespondsWithApi;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** 开放 API 的访问闸 —— **只认 token 身份域**（`Bearer` 头 或 `?token=` 参数；**不认浏览器 session**）；⚠️ **token 上不带任何权限信息**，权限只在 RBAC 里。 */
class ApiAuth extends BasePermissionMiddleware
{
    use RespondsWithApi;

    /** 「管理员能力」这个要求的名字 —— **不是一条规则名**，走实时 `isAdmin()`（是**身份**，不是 api 域的规则）。 */
    public const ADMIN_CAPABILITY = 'admin';

    public function __construct(
        \App\Common\Support\Rbac\RbacEngine $engine,
        protected RouteRuleResolver $resolver,
    ) {
        parent::__construct($engine);
    }

    protected function guard(): string
    {
        return 'api';
    }

    // ⚠️ **不跳登录页** —— 机器客户端没有浏览器（登录是 `POST /api/auth/login`），由下面的 `unauthenticated()` 恒返 JSON。

    protected function missingUserMessage(): string
    {
        return 'Api not authenticated';
    }

    /** ③ 授权闸 —— **RBAC 规则（guard='api'）**，与 admin / web **同一段代码**；只多一个特判：`admin` = 「此刻仍是管理员」（实时 `isAdmin()`）；⚠️ **「规则没配 ⇒ 不生效」（fail-open）** —— 与 admin / web 两端同口径。 */
    protected function requirementIsConfigured(string $requirement): bool
    {
        // ⚠️ `admin` 是**身份**要求，**不是规则** ⇒ 不按「规则有没有配」过滤（否则「不是管理员」会被当成「没配 ⇒ 放行」⇒ 越权）。
        if ($requirement === self::ADMIN_CAPABILITY) {
            return true;
        }

        return parent::requirementIsConfigured($requirement);
    }

    protected function passesAuthorization(Request $request, Authenticatable $user, array $requirements): bool
    {
        if ($requirements === []) {
            // ⚠️ **裸 `api.auth`（没写规则）⇒ 只过登录闸** —— 规则闸由 `api` 组的 `UserRuleGate` 统一做，本闸不再自己派生一次。
            return true;
        }

        // ⚠️ `admin` 是**身份**要求 → 实时判定（不查规则表）
        foreach ($requirements as $requirement) {
            if ($requirement === self::ADMIN_CAPABILITY) {
                if ($user instanceof User && $user->isAdmin()) {
                    return true;
                }
            }
        }

        // 其余要求 → RBAC 规则（guard='api'）—— 与 admin / web 同一套
        return parent::passesAuthorization($request, $user, $requirements);
    }

    /** 认证通过后的钩子 —— 审计 token 使用痕迹 + 把身份塞进 request resolver；⚠️ resolver **必须认 guard 参数**，否则 `$request->user('web')` 会错拿到本 api 身份。 */
    protected function afterAuthenticated(Request $request, Authenticatable $user): void
    {
        // 审计：记录 token 最后使用时间（不阻塞主流程）
        /** @var UserTokenGuard $tokenGuard */
        $tokenGuard = Auth::guard('api');
        $token = $tokenGuard->token();
        if ($token) {
            try {
                app(UserTokenService::class)->touch($token);
            } catch (\Throwable $e) {
                // 忽略审计异常
            }
        }

        $request->setUserResolver(function (?string $guard = null) use ($user) {
            if ($guard === null || $guard === $this->guard()) {
                return $user;
            }

            return Auth::guard($guard)->user();
        });
    }

    // 响应 —— 恒 JSON（机器客户端没有浏览器，不能 redirect）

    protected function unauthenticated(Request $request): Response
    {
        return $this->fail(__('api.common.signed_token_expired'), 2001);
    }

    protected function missingUser(Request $request): Response
    {
        return $this->unauthenticated($request);
    }

    protected function identityForbidden(Request $request, Authenticatable $user): Response
    {
        return $this->fail(__('common.rbac.rbac_area_denied'), 2004);
    }

    protected function forbidden(Request $request, array $requirements): Response
    {
        return $this->fail(__('api.common.token_missing_required_permissions', ['permissions' => implode(' / ', $requirements)]), 2003);
    }
}
