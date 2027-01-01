<?php

namespace App\Admin\Models;

use App\Common\Models\UserGroup as CommonUserGroup;
use Illuminate\Validation\ValidationException;

/**
 * **前台用户组**模型 —— `sys_user_group` 的后台 CRUD 视图。
 * ⚠️ 与后台角色同一套口径：**全权用户组**（授权 = `*`）**不可删** —— 它的授权是前台权限的载体。
 */
class UserGroup extends CommonUserGroup
{
    protected static function booted(): void
    {
        parent::booted();

        static::deleting(function (self $group): void {
            if ($group->isFullAccess()) {
                throw ValidationException::withMessages(['id' => __('admin.common.full_access_groups_deleted')]);
            }
        });
    }
}
