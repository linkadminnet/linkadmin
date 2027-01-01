<?php

namespace App\Common\Services\Auth;

use App\Common\Models\User;
use App\Common\Models\UserToken;
use Illuminate\Support\Carbon;

/**
 * token 的签发 / 校验 / 吊销（落库 `sys_user_token` → 可精确吊销、可批量踢下线）；明文只在签发那一刻返回，库里只留 sha256 哈希（`lat_<40 位 base64url>`）。
 * ⚠️ **按 `guard` 列分身份域** —— 开放 API（`api`）与**插件自建的域**的 token 互不串用；**落位 `Common/` 而不是 `Api/`** —— token 是**凭据机制**，与「哪一端」无关。
 */
class UserTokenService
{
    /** token 明文前缀。 */
    public const PREFIX = 'lat_';

    /** 明文 token 的随机部分长度（base64url 字符数）。 */
    public const RANDOM_LENGTH = 40;

    /**
     * 签发一个 token（明文只在这一次返回，库里只留 sha256 哈希）。
     * ⚠️ **token 上不带任何权限信息** —— 权限只在 RBAC 里，一处真相源。
     *
     * @param  int|null  $ttl  有效期秒数；null 走 config；0 = 永不过期
     * @param  string  $guard  身份域 —— 落 `sys_user_token.guard`，`resolve()` 只认同一域；⚠️ 框架自己的域是 `api`，**插件自建的域**由插件自己给名字
     * @return array{token: string, model: UserToken, expires_at: Carbon|null} `expires_at` 为 null = 永不过期
     */
    public function issue(
        User $user,
        string $clientType = UserToken::CLIENT_TYPE_USER,
        ?int $ttl = null,
        ?string $ip = null,
        ?string $userAgent = null,
        string $guard = UserToken::GUARD_API,
    ): array {
        $this->assertTokenGuard($guard);

        $plain = $this->generatePlain();

        $ttl ??= (int) config('api.token_ttl', 60 * 60 * 24 * 30);
        // ⚠️ **NULL = 永不过期**（列是 datetime，NULL 才是「没有」）；**必须显式给应用时区** —— 不带时区参数时返回 UTC → 与同表 `created_at`（本地）差一个时区 → `isPast()` 恒 true。
        $expiresAt = $ttl > 0 ? Carbon::createFromTimestamp(time() + $ttl, config('app.timezone', 'UTC')) : null;

        $model = new UserToken;
        $model->user_id = (int) $user->getKey();
        $model->client_type = $clientType;
        $model->guard = $guard;
        $model->token_prefix = substr($plain, 0, 8);
        $model->token_hash = $this->hash($plain);
        $model->expires_at = $expiresAt;
        $model->ip = $ip ?? '';
        $model->user_agent = substr((string) ($userAgent ?? ''), 0, 255);
        $model->created_at = now();
        $model->updated_at = now();
        $model->save();

        return [
            'token' => $plain,
            'model' => $model,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * 校验 token 并返回对应记录（**不区分来源** —— Bearer 头 与 `?token=` 参数等价）。
     * ⚠️ **按身份域过滤** —— `api` 域的 token 拿到插件自建的域去用 = 无效（反之亦然）；**token 行走缓存**（{@see TokenCache}），**有效性判定在缓存之外**。
     *
     * @return UserToken|null 有效则返回记录；无效 / 过期 / 吊销 / 跨域返回 null
     */
    private function findValid(string $plain, string $guard): ?UserToken
    {
        $plain = trim($plain);
        if ($plain === '') {
            return null;
        }

        $hash = $this->hash($plain);

        $model = app(TokenCache::class)->rememberModel(UserToken::class, $guard, $hash, function () use ($guard, $hash) {
            return UserToken::query()
                ->where('guard', $guard)
                ->where('token_hash', $hash)
                ->first();
        });

        if (! $model || ! $model->isValid()) {
            return null;
        }

        return $model;
    }

    /**
     * 解析 token → [token 记录, 用户]。
     * ⚠️ **token 记录与用户一起返** —— 调用方两样都要（记录给 scope / 审计用，用户给身份用）；**两步都走缓存但口径不同** —— token 行走 {@see TokenCache}（**吊销 / 过期仍在缓存之外实时判**），user 行走 {@see AccountCache} → 停用用户后 api 端也是**下一个请求就失效**。
     *
     * @param  string  $guard  身份域 —— 只认 `sys_user_token.guard` 等于它的那一行
     * @return array{0: UserToken, 1: User}|null 任一关不过 → null
     */
    public function resolve(string $plain, string $guard = UserToken::GUARD_API): ?array
    {
        $model = $this->findValid($plain, $guard);
        if (! $model) {
            return null;
        }

        $user = app(AccountCache::class)->rememberModel(User::class, (string) $model->user_id, function () use ($model) {
            return User::find($model->user_id);
        });

        if (! $user instanceof User || ! $user->isActive()) {
            return null;
        }

        return [$model, $user];
    }

    /**
     * 记录 token 使用痕迹（审计 + 活跃度）。
     * ⚠️ **分钟粒度** —— 原先**每个**已鉴权请求都写一次库（写放大 + 行锁热点）⇒ 距上次记录**不足 1 分钟**就跳过；**写完要把缓存里的副本同步跟上**，否则分钟节流形同虚设。
     */
    public function touch(UserToken $model): void
    {
        if ($model->last_used_at !== null && $model->last_used_at->gt(now()->subMinute())) {
            return;
        }

        $now = now();

        UserToken::query()
            ->where('id', $model->getKey())
            ->update(['last_used_at' => $now]);

        $model->last_used_at = $now;

        app(TokenCache::class)->put(
            UserToken::class,
            (string) $model->guard,
            (string) $model->token_hash,
            $model->getAttributes()
        );
    }

    public function revoke(UserToken $model): bool
    {
        if ($model->isRevoked()) {
            return false;
        }

        $model->revoked_at = now();
        $model->updated_at = now();
        $model->save();

        return true;
    }

    /**
     * 批量吊销某用户的所有 token（改密码 / 禁用账号时让所有客户端立刻掉线）。
     * ⚠️ **批量 `update()` 不触发模型事件** → token 行缓存不会自己失效 → 这里**显式把受影响的 token 逐个清掉**。
     *
     * @return int 吊销条数
     */
    public function revokeAllForUser(int $userId): int
    {
        $rows = UserToken::query()
            ->where('user_id', $userId)
            ->whereNull('revoked_at')
            ->get(['guard', 'token_hash']);

        $count = UserToken::query()
            ->where('user_id', $userId)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'updated_at' => now()]);

        foreach ($rows as $row) {
            app(TokenCache::class)->forget(UserToken::class, (string) $row->guard, (string) $row->token_hash);
        }

        return $count;
    }

    /** 清理过期且已吊销的历史记录（保留 N 天便于审计）。 */
    public function purge(int $keepDays = 90): int
    {
        $threshold = Carbon::createFromTimestamp(time() - ($keepDays * 86400), config('app.timezone', 'UTC'));

        return UserToken::query()
            ->where(function ($q) use ($threshold) {
                $q->whereNotNull('expires_at')->where('expires_at', '<', $threshold);
            })
            ->orWhere(function ($q) use ($threshold) {
                $q->whereNotNull('revoked_at')->where('revoked_at', '<', $threshold);
            })
            ->delete();
    }

    /**
     * 只允许往「token 身份域」签发 —— **不能是 session 域**。
     * ⚠️ **框架不维护 token 域的清单** —— 插件自建的域由插件自己给名字、自己解析；⇒ 这里的校验是**反向的**：只挡掉「已注册成 session 域」的名字（`admin` / `web`）。
     */
    private function assertTokenGuard(string $guard): void
    {
        $driver = config('auth.guards.'.$guard.'.driver');

        if ($driver !== null && $driver !== 'user-token') {
            throw new \InvalidArgumentException("guard [{$guard}] 不是 token 身份域（不能是 session 域）");
        }
    }

    private function generatePlain(): string
    {
        return self::PREFIX.$this->randomString(self::RANDOM_LENGTH);
    }

    /** token → sha256 十六进制。 */
    private function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }

    /** 生成 URL-safe 随机串（base64url 字符集，去掉 `=` 填充）。 */
    private function randomString(int $length): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
        $out = '';

        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $out;
    }
}
