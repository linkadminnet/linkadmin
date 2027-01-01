<?php

namespace App\Common\Models;

use App\Common\Services\Auth\TokenCache;
use App\Common\Services\Auth\UserTokenService;
use App\Common\Traits\SerializesDateTimes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * `sys_user_token` — token 存储（用户维度：一用户多 token）；`guard` 列区分身份域，各域的 token 互不串用。
 * ⚠️ 框架自己的域只有 `api`（开放 API）；插件可以自建域（如 marketplace 插件的 `market`）—— 那些域名框架既不知道也不传递，由插件自己给、自己解析（框架的 `UserTokenService` 按本列过滤）；明文 token 只在签发那一刻存在，数据库里只有 sha256 哈希。
 *
 * @see UserTokenService 签发 / 校验 / 吊销
 */
class UserToken extends BaseModel
{
    use SerializesDateTimes;

    protected $table = 'sys_user_token';

    public $timestamps = true;

    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = 'updated_at';

    /** 签发类型：账号密码登录。 */
    public const CLIENT_TYPE_USER = 'user';

    /** 签发类型：应用凭证（AI 客户端 / 第三方系统）。 */
    public const CLIENT_TYPE_CLIENT = 'client';

    /** 身份域：开放 API（`config/auth.php` 的 `api` guard）—— 框架自己的域。 */
    public const GUARD_API = 'api';

    protected $fillable = [
        'user_id',
        'client_type',
        'guard',
        'token_prefix',
        'token_hash',
        'expires_at',
        'revoked_at',
        'last_used_at',
        'ip',
        'user_agent',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
        'last_used_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    protected $attributes = [
        'client_type' => self::CLIENT_TYPE_USER,
        'guard' => self::GUARD_API,
        'token_prefix' => '',
        'ip' => '',
        'user_agent' => '',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * token 行缓存 —— 写后即失效。
     * ⚠️ 吊销（`revoke()` 走模型 `save()`）→ 缓存即失效 → 下一个请求就作废，不靠 TTL 兜底；⚠️ `touch()` 只写 `last_used_at`（审计列）→ 走批量 `update()`、不触发本钩子 → 缓存不失效（清了等于白缓存）。
     */
    protected static function booted(): void
    {
        parent::booted();

        static::saved(fn (self $token) => app(TokenCache::class)->forget($token::class, (string) $token->guard, (string) $token->token_hash));
        static::deleted(fn (self $token) => app(TokenCache::class)->forget($token::class, (string) $token->guard, (string) $token->token_hash));
    }

    /** 是否已被吊销（`revoked_at` 非空 = 已吊销）。 */
    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /** 是否已过期（`expires_at` 为空 = 永不过期）。 */
    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /** 是否仍然可用。 */
    public function isValid(): bool
    {
        return ! $this->isRevoked() && ! $this->isExpired();
    }
}
