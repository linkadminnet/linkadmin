<?php

namespace App\Common\Drivers;

use App\Common\Models\UserToken;
use App\Common\Services\Auth\UserTokenService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Http\Request;

/**
 * 开放 API 的 **token guard** —— 第三个身份域（token 两种传递方式，不碰 session）；driver 名 `user-token`；⚠️ 只服务框架自己的 `api` 域；插件自建的 token 域自己解析凭据（`X-Token` 头与本 driver 的两种取法不同）。
 *
 * @see UserTokenService
 */
class UserTokenGuard implements Guard
{
    /** 解析出的 token 记录（供中间件做审计）。 */
    private ?UserToken $token = null;

    /** 本次请求是否已解析过（避免重复查库）。 */
    private bool $resolved = false;

    private ?Authenticatable $user = null;

    /** ⚠️ guard 是单例、Request 每请求都换 → 必须 setRequest() + `$app->refresh('request', $guard, 'setRequest')`，否则第 2 个请求起恒 401。 */
    private Request $request;

    public function __construct(
        Request $request,
        private readonly UserTokenService $tokens,
        private readonly string $guard = UserToken::GUARD_API,
    ) {
        $this->request = $request;
    }

    /** 替换当前请求（由容器 refresh 回调触发）。 */
    public function setRequest(Request $request): void
    {
        $this->request = $request;
        $this->resolved = false;
        $this->token = null;
        $this->user = null;
    }

    /** 当前请求携带的 token 记录（未携带 / 无效则 null）。 */
    public function token(): ?UserToken
    {
        $this->resolve();

        return $this->token;
    }

    /**
     * 解析当前请求的 token（`Bearer` 头 或 `?token=` 参数）→ User；⚠️ token 上不带权限信息 —— 权限只在 RBAC 里（api 角色 + guard='api' 的规则），一处真相源（`App\Api\Middleware\ApiAuth` 同口径）。
     */
    public function user(): ?Authenticatable
    {
        $this->resolve();

        return $this->user;
    }

    /** 校验 token 是否存在且有效（不要求解析出用户）。 */
    public function check(): bool
    {
        $this->resolve();

        return $this->token !== null && $this->user !== null;
    }

    /** 是否已解析出用户（Laravel 13 Guard 接口要求）。 */
    public function hasUser(): bool
    {
        return $this->user() !== null;
    }

    /** 本 guard 不维护 session，token 的「退出」是吊销而非登出。 */
    public function guest(): bool
    {
        return ! $this->check();
    }

    public function id(): int|string|null
    {
        $user = $this->user();

        return $user?->getAuthIdentifier();
    }

    /** 本 guard 不支持设置用户（token 是签发物，不是运行时状态）。 */
    public function setUser(Authenticatable $user): void
    {
        throw new \LogicException('UserTokenGuard 不支持 setUser —— 请改用 UserTokenService::issue() 签发 token。');
    }

    /** 校验凭据 —— 本 guard 无 provider 凭据校验流程，恒为 false。 */
    public function validate(array $credentials = []): bool
    {
        return false;
    }

    /**
     * 提取 token 明文 —— **两种并行的传递方式，任一命中即可**：`Authorization: Bearer` 头 / `?token=` 参数；⚠️ 不再接受 `X-Api-Token` 头 —— 只认标准头与 query 参数。
     */
    private function extractToken(): ?string
    {
        $auth = (string) $this->request->header('Authorization', '');
        if (stripos($auth, 'Bearer ') === 0) {
            $token = trim(substr($auth, 7));
            if ($token !== '') {
                return $token;
            }
        }

        $query = $this->request->query('token');
        if (is_string($query) && $query !== '') {
            return $query;
        }

        return null;
    }

    /** 解析 token（幂等）。 */
    private function resolve(): void
    {
        if ($this->resolved) {
            return;
        }
        $this->resolved = true;

        $plain = $this->extractToken();
        if ($plain === null) {
            return;
        }

        // 解析口径统一在 `UserTokenService::resolve()` 里 —— 这里不再自己查一遍，免得两处口径漂移
        $resolved = $this->tokens->resolve($plain, $this->guard);
        if ($resolved === null) {
            return;
        }

        [$token, $user] = $resolved;

        $this->token = $token;
        $this->user = $user;
    }
}
