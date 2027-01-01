<?php

namespace App\Admin\Models;

use App\Admin\Models\Traits\SavesLoginStats;
use App\Common\Models\User as CommonUser;
use App\Common\Services\Auth\AuthLinkService;
use App\Common\Services\Log\OperationLogService;
use App\Common\Services\Login\LoginStatService;
use Illuminate\Validation\ValidationException;

/**
 * ⚠️ 只在后台入口用 —— 带后台专属守卫（不能删自己）；非列字段跟着模型走 → 与主表落库同处一个事务。前台用户不再有角色 —— 超管相关守卫只在 `App\Admin\Models\Admin` 上。
 */
class User extends CommonUser
{
    use SavesLoginStats;

    /** 本次提交带来的**个人简介**（`sys_user_profile.bio`，不是 `sys_user` 的列）；null = 本次提交没有该字段。 */
    protected ?string $bioSelection = null;

    protected static function booted(): void
    {
        parent::booted();

        static::deleting(function (self $user): void {
            $operator = app(AuthLinkService::class)->activeUser();

            if ($operator && (int) $operator->getKey() === (int) $user->getKey()) {
                throw ValidationException::withMessages(['id' => __('admin.common.delete_account_currently_signed')]);
            }

            // ⚠️ **「超级管理员不能删」挪到了管理员体系**（`App\Admin\Models\Admin`）—— 超管是 `sys_admin` 里的账号，不是 `sys_user` 里的用户。
        });

        static::deleted(function (self $user): void {
            OperationLogService::record('destroy', 'user', $user);
        });

        // ⚠️ 用 `saved`（不是 `updated`）—— 只改这些非列字段时主表没有脏列，`updated` 压根不触发。
        static::saved(function (self $user): void {
            $user->writeLoginStats();

            $user->writeBio();

            OperationLogService::record($user->wasRecentlyCreated ? 'create' : 'update', 'user', $user);
        });
    }

    /**
     * 表单输入通道 —— 登录统计 / 个人简介都不是 `sys_user` 的列 → 旁路记下来，`saved` 时落库。
     */
    public function fill(array $attributes)
    {
        $this->captureLoginStats($attributes);

        if (array_key_exists('bio', $attributes)) {
            $this->bioSelection = trim((string) $attributes['bio']);
        }

        return parent::fill($attributes);
    }

    /** 登录次数统计落库 —— 用户写 `sys_user_login_stat`。 */
    protected function writeLoginStatRow(array $columns): void
    {
        LoginStatService::setCounts((int) $this->getKey(), $columns);
    }

    /** 个人简介 → `sys_user_profile.bio`（一个用户最多一行；空串落成 null）。 */
    protected function writeBio(): void
    {
        if ($this->bioSelection === null) {
            return;
        }

        UserProfile::query()->updateOrCreate(
            ['user_id' => (int) $this->getKey()],
            ['bio' => $this->bioSelection === '' ? null : $this->bioSelection],
        );
    }
}
