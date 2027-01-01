<?php

namespace App\Api\Controllers;

use App\Api\Support\ApiController;
use App\Common\Models\LoginLog;
use App\Common\Models\UserToken;
use App\Common\Services\Auth\UserTokenService;
use App\Common\Services\Login\LoginLimitService;
use App\Common\Services\Login\LoginPipeline;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/** 开放 API 的登录 / 退出 / 刷新端点（只签发 token，**不写 session**、无 `guard` 参数）；⚠️ **登录不申请任何权限** —— 权限只在 RBAC 里。 */
class AuthController extends ApiController
{
    public function __construct(
        private readonly UserTokenService $tokens,
    ) {}

    /** POST /api/auth/login —— 账号密码换 token；返回的 token 明文**只在这一次出现**，之后凭 `Authorization: Bearer <token>` 调用。 */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'login' => 'required|string|max:255',
            'password' => 'required|string|min:1|max:255',
        ]);

        $login = $data['login'];
        $password = $data['password'];

        // ★ 判定链与 web 端共用 {@see LoginPipeline}，本端点只做「发 token」+ 响应形态。
        $result = LoginPipeline::attempt(
            $login,
            $password,
            $request->ip(),
            'api',
            __('api.auth.reset_password_first'),
            'api',
        );

        if ($result['user'] === null) {
            // ⚠️ mustReset 的响应**不带 email 参数** —— 否则攻击者只提交 `login=<候选用户名>` 就能拿到注册邮箱明文。
            return $this->fail(
                $result['message'],
                match ($result['reason']) {
                    LoginPipeline::FAIL_MUST_RESET => 1003,
                    LoginPipeline::FAIL_ACCOUNT_DISABLED => 1005,
                    default => 1001,
                },
                $result['reason'] === LoginPipeline::FAIL_MUST_RESET
                    ? ['forgot' => route('web.password.forgot')]
                    : null,
            );
        }

        $user = $result['user'];

        $issued = $this->tokens->issue(
            user: $user,
            clientType: UserToken::CLIENT_TYPE_USER,
            ip: $request->ip(),
            userAgent: $request->userAgent(),
        );

        // ⚠️ 写在计数**之后**（计数表首次回填要从日志算历史，日志先写会多算一次）
        LoginLog::record($user, $login, null, success: true, context: 'api');

        // ★ 每日登录次数达阈值 → 发告警邮件（api 端不做频次拦截，但本次登录**计入**该账号每日次数）
        LoginLimitService::maybeAlert($user, false, 'api');

        // ⚠️ **登录成功要清失败计数** —— 否则匿名可用 N 次错密码把某账号的 api 域**永久**锁死（`login_limit_total` 无时间窗）。
        LoginLimitService::resetUserCounts((int) $user->getKey());

        return $this->success([
            'token' => $issued['token'],
            'token_type' => 'Bearer',
            'expires_at' => $this->expiresAt($issued['expires_at']),
            'user' => [
                'id' => $user->id,
                'username' => $user->username,
                'nickname' => $user->nickname,
                'email' => $user->email,
                'isAdmin' => $user->isAdmin(),
            ],
        ], __('api.auth.logged'));
    }

    /** POST /api/auth/logout —— 吊销当前 token（吊销后立即失效，不再等 TTL 到期）。 */
    public function logout(Request $request): JsonResponse
    {
        $token = $this->currentToken();
        if (! $token) {
            return $this->fail(__('api.common.signed_token_expired'), 2001);
        }

        $this->tokens->revoke($token);

        return $this->success(null, __('api.auth.signed_out'));
    }

    /** POST /api/auth/refresh —— 换发新 token（旧 token **立即吊销** = rotation）。 */
    public function refresh(Request $request): JsonResponse
    {
        $token = $this->currentToken();
        if (! $token) {
            return $this->fail(__('api.common.signed_token_expired'), 2001);
        }

        $user = $this->userModel($request);
        if (! $user) {
            return $this->fail(__('api.common.signed_token_expired'), 2001);
        }

        $issued = $this->tokens->issue(
            user: $user,
            clientType: (string) $token->client_type,
            ip: $request->ip(),
            userAgent: $request->userAgent(),
        );

        // 换发后再吊销旧的
        $this->tokens->revoke($token);

        return $this->success([
            'token' => $issued['token'],
            'token_type' => 'Bearer',
            'expires_at' => $this->expiresAt($issued['expires_at']),
        ], __('common.auth.refreshed_successfully'));
    }

    /** 当前请求携带的 token 记录（`api.auth` 已保证「有 token 才进 controller」→ 正常路径恒非 null）。 */
    private function currentToken(): ?UserToken
    {
        return Auth::guard('api')->token();
    }

    /** token 到期时间（ISO8601）；`Carbon(0)` = 永不过期 → 返 null 而不是 1970 年。 */
    private function expiresAt(Carbon $expiresAt): ?string
    {
        return $expiresAt->getTimestamp() > 0 ? $expiresAt->toIso8601String() : null;
    }
}
