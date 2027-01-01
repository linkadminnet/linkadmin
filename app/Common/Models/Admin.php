<?php

namespace App\Common\Models;

use App\Common\Models\Traits\HasAccountState;
use App\Common\Models\Traits\HasStatusList;
use App\Common\Models\Traits\HasTableName;
use App\Common\Services\Attachment\StorageResourceService;
use App\Common\Services\Auth\AccountCache;
use App\Common\Support\Rbac\GrantSet;
use App\Common\Support\Rbac\HasAdminRoles;
use App\Common\Support\Rbac\HasPermissions;
use App\Common\Support\Rbac\RbacEngine;
use App\Common\Traits\SerializesDateTimes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * 后台管理员模型。表 `sys_admin`。
 * ⚠️ 独立账号体系：只支持用户名登录（`email` / `mobile` 只是登记信息）；`user_id` = 绑定的 `sys_user.id`（绑了才能一键登录）；角色多对多。
 */
class Admin extends Authenticatable
{
    use HasAccountState;
    use HasAdminRoles;
    use HasPermissions;
    use HasStatusList;

    // ⚠️ 必须有 —— 静态取表名（`Admin::tableName()`），个人资料页的「用户名 / 邮箱 / 手机号唯一性校验」用它拼 `Rule::unique()`。
    use HasTableName;
    use Notifiable;
    use SerializesDateTimes;

    protected $table = 'sys_admin';

    public $timestamps = true;

    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = 'updated_at';

    /** 正常。 */
    public const STATUS_PASS = 1;

    /** 停用。 */
    public const STATUS_DISABLED = 0;

    /**
     * 账号行缓存 —— 写后即失效。
     * ⚠️ 停用 / 改资料都走模型 `save()` → 「停用立即生效」不靠 TTL 兜底（TTL 只兜绕过模型的裸 SQL 写入）；清的是所有槽位（主键 + 二级槽位），改绑 `user_id` 时连旧值那一格也清。
     */
    protected static function booted(): void
    {
        parent::booted();

        // ⚠️ 改绑前的原值必须在 `saving` 阶段抓 —— `saved` 之后 `getOriginal()` 已同步成新值。
        static::saving(function (self $admin): void {
            foreach (self::accountCacheAliases() as $column) {
                $admin->cacheAliasWere[$column] = $admin->getOriginal($column);
            }
        });

        static::saved(fn (self $admin) => app(AccountCache::class)->forgetModel($admin, $admin->cacheAliasWere));
        static::deleted(fn (self $admin) => app(AccountCache::class)->forgetModel($admin, $admin->cacheAliasWere));
    }

    /**
     * 账号行缓存的二级槽位 —— `sys_admin` 这一行还有第二个入口：按 `user_id` 取（见 `User::boundAdmin()`）。
     */
    public static function accountCacheAliases(): array
    {
        return ['user_id'];
    }

    /** 改绑前的二级槽位值（列名 => 旧值）—— `saving` 阶段抓，`saved` 时交给 `AccountCache::forgetModel()`。 */
    protected array $cacheAliasWere = [];

    protected $fillable = [
        'username',
        'password',
        'nickname',
        'email',
        'mobile',
        'avatar_url',
        'user_id',
        'status',
        'last_logged_at',
        'password_changed_at',
        'last_logged_ip',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'status' => 'integer',
        'last_logged_at' => 'datetime',
        'password_changed_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /** 字段 label —— view / 错误提示全局复用。 */
    public static function labels(): array
    {
        return [
            'id' => '#',
            'username' => __('common.user.username'),
            'nickname' => __('common.user.nickname'),
            'mobile' => __('common.administrator.mobile_number'),
            'email' => __('common.ui.email'),
            'password' => __('common.administrator.password'),
            'roles' => __('common.administrator.roles'),
            'user_id' => __('common.administrator.bound_user'),
            'status' => __('common.administrator.status'),
            'created_at' => __('common.user.registered'),
            'last_logged_at' => __('common.administrator.last_login'),
        ];
    }

    /** status 枚举。 */
    public static function statusList(): array
    {
        return [
            self::STATUS_PASS => __('common.administrator.normal'),
            self::STATUS_DISABLED => __('common.user.disabled'),
        ];
    }

    /**
     * 头像可显示地址：`avatar_url` 是裸 path（`uploads/…`）或完整 URL。
     * ⚠️ 完整 URL 原样；裸 path → 交给 `StorageResourceService` 按站点存储配置解析（解析不出 → null）；与 `[x-form.upload]` 的 `previews` 同一口径，别自己拼 `/storage/`。
     */
    public function avatarUrl(): ?string
    {
        $raw = trim((string) $this->avatar_url);
        if ($raw === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $raw)) {
            return $raw;
        }

        try {
            return app(StorageResourceService::class)->webUrl($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    /** 账号是否可用（`sys_admin.status = 1`）。 */
    public function isActive(): bool
    {
        return (int) $this->status === self::STATUS_PASS;
    }

    /**
     * 是否能进后台 —— 有效授权里至少有一条 admin 端权限。
     * ⚠️ 分级口径：`*` = 后台全权；部分 admin 权限 = 能进后台但按钮受控。
     */
    public function isAdmin(): bool
    {
        return app(RbacEngine::class)->hasAdminRole((int) $this->getKey());
    }

    /**
     * 是否全权管理员 —— 有效授权含 `*`（即：挂着全权角色）。
     * ⚠️ 判据只有一条：授权是不是 `*`（与用户名、角色名无关）；全权管理员账号不可编辑 / 删除 / 改名 —— 它是唯一能进后台并修权限的账号。
     */
    public function isSuperAdmin(): bool
    {
        return app(RbacEngine::class)->hasAdminScope((int) $this->getKey());
    }

    /** 绑定的**前台用户**（可空 —— 绑定后才能「后台 ↔ 前台」一键登录）。 */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** 本管理员的**有效授权**（所有启用角色的有效集之并）。 */
    public function getGrants(): GrantSet
    {
        return app(RbacEngine::class)->adminGrants((int) $this->getKey());
    }
}
