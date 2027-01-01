<?php

namespace App\Common\Models;

use App\Common\Models\Traits\HasAccountState;
use App\Common\Models\Traits\HasTableName;
use App\Common\Services\Attachment\StorageResourceService;
use App\Common\Services\Auth\AccountCache;
use App\Common\Support\Rbac\HasGroups;
use App\Common\Support\Rbac\HasPermissions;
use App\Common\Support\Rbac\RbacEngine;
use App\Common\Traits\SerializesDateTimes;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * linkadmin 用户模型。表 `sys_user`（linkcenter schema）。⚠️ `deleted_at` 已删 → 用户是硬删，别再带 `where('deleted_at', 0)`；前台授权单元是用户组（`group_id`），后台权限以绑定的管理员为准。
 */
class User extends Authenticatable
{
    use HasAccountState;
    use HasGroups;
    use HasPermissions;
    use HasTableName;
    use Notifiable;
    use SerializesDateTimes;

    protected $table = 'sys_user';

    protected $primaryKey = 'id';

    public $timestamps = true;

    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = 'updated_at';

    public const STATUS_PASS = 1;

    public const STATUS_HIDE = 2;

    /** 性别：0 保密 / 1 男 / 2 女（前台账户设置、后台用户表单、开放 API 同一套取值）。 */
    public const GENDER_UNKNOWN = 0;

    public const GENDER_MALE = 1;

    public const GENDER_FEMALE = 2;

    /**
     * 账号行缓存 —— 写后即失效。⚠️ 停用 / 改资料都走模型 `save()` → 「停用立即生效」不靠 TTL 兜底（TTL 只兜绕过模型的裸 SQL 写入）；换组了授权缓存也要失效（有效授权来自用户组 → `RbacEngine::forgetCache($uid)`）。
     */
    protected static function booted(): void
    {
        parent::booted();

        static::saved(function (self $user): void {
            app(AccountCache::class)->forgetModel($user);

            if ($user->wasChanged('group_id')) {
                app(RbacEngine::class)->forgetCache((int) $user->getKey());
            }
        });

        static::deleted(fn (self $user) => app(AccountCache::class)->forgetModel($user));
    }

    protected $fillable = [
        'username',
        'password',
        'mobile',
        'email',
        'nickname',
        'avatar_url',
        'gender',
        'status',
        'group_id',
        'last_logged_at',
        'password_changed_at',
        'last_logged_ip',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'last_logged_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'gender' => 'integer',
            'status' => 'integer',
        ];
        // 注：删除 'password' => 'hashed'。linkcenter Yii2 产物已是 hash，Eloquent 写时再 hash 会双重 hash。
    }

    // —— Authenticatable 的 4 个方法用 `Illuminate\Auth\Authenticatable` 的默认实现 —— 与本类原先的覆写逐字等价。

    /**
     * ⚠️ 必须同时是启用状态 —— 「停用即登出」是框架硬约定；不看 `sys_admin.status` ⇒ 停用的管理员靠已签发 token 仍持管理员级能力。
     */
    public function isAdmin(): bool
    {
        $admin = $this->boundAdmin();

        return $admin !== null && $admin->isActive() && $admin->isAdmin();
    }

    /** 是否后台全权 —— 绑定的管理员账号有效授权含 `*`；语义细节见 `RbacEngine::hasAdminScope()`。 */
    public function isSuperAdmin(): bool
    {
        $admin = $this->boundAdmin();

        return $admin !== null && $admin->isSuperAdmin();
    }

    /**
     * 本用户绑定的管理员账号（`sys_admin.user_id = 本用户 id`）。⚠️ 绑定是双向的（管理员在个人资料页输入用户账号 + 密码即可绑定）→ 绑了之后「后台 ↔ 前台」一键登录才成立。
     */
    public function boundAdmin(): ?Admin
    {
        $id = (int) $this->getKey();
        if ($id <= 0) {
            return null;
        }

        // ⚠️ 走账号行缓存（二级槽位 `user_id`）—— 与「按主键取 admin」是同一行、同一份缓存；写时失效把旧值和新值那一格一起清。
        return app(AccountCache::class)->rememberModelBy(Admin::class, 'user_id', (string) $id, function () use ($id) {
            return Admin::query()->where('user_id', $id)->first();
        });
    }

    // 自建 LinkAdmin RBAC（spatie 已 drop）—— guard 隔离：业务方显式传 'admin' / 'web'；见 App\Common\Support\Rbac\HasGroups / HasPermissions

    /** 按 email / username / mobile 任一查找用户。 */
    public static function findByLogin(string $login): ?self
    {
        $login = trim($login);
        if ($login === '') {
            return null;
        }

        return self::query()
            ->where('email', $login)
            ->orWhere('username', $login)
            ->orWhere('mobile', $login)
            ->first();
    }

    /** 账号是否激活：sys_user.status = 1（`deleted_at` 列已删 → 用户是硬删，没有「软删但还在表里」的第二种状态）。 */
    public function isActive(): bool
    {
        return (int) $this->status === self::STATUS_PASS;
    }

    /** 头像 URL：完整 URL（外部图床 / CDN）→ 原样返回；存储值（裸 path）→ 交给 `StorageResourceService` 按站点当前存储配置解析，解析不出来 → null。 */
    public function getAvatarUrlAttribute($value): ?string
    {
        if (! $value) {
            return null;
        }

        if (preg_match('#^https?://#i', $value)) {
            return $value;
        }

        return app(StorageResourceService::class)->resourceUrl($value);
    }

    /** 1:1 扩展档案：`sys_user_profile`（bio / level / tagline / location / social）。 */
    public function profile(): HasOne
    {
        return $this->hasOne(UserProfile::class, 'user_id');
    }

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
            'avatar' => __('common.user.avatar'),
            'gender' => __('common.user.gender'),
            'bio' => __('common.user.personal_bio'),
            'group_id' => __('common.user.user_group'),
            'is_admin' => __('common.administrator.administrator'),
            'status' => __('common.administrator.status'),
            'created_at' => __('common.user.registered'),
            'last_logged_at' => __('common.administrator.last_login'),
        ];
    }

    /** 性别下拉 / 筛选候选项（0 保密 / 1 男 / 2 女）。 */
    public static function genderList(): array
    {
        return [
            self::GENDER_UNKNOWN => __('common.user.prefer'),
            self::GENDER_MALE => __('common.user.male'),
            self::GENDER_FEMALE => __('common.user.female'),
        ];
    }

    /** status fillable 时基类自动注入 select options。 */
    public static function statusList(): array
    {
        return [
            self::STATUS_PASS => __('common.administrator.normal'),
            self::STATUS_HIDE => __('common.user.disabled'),
        ];
    }
}
