<?php

namespace App\Common\Support\Rbac;

use App\Common\Models\UserGroup;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * **前台用户**的用户组集成：用户 → `sys_user.group_id` → `sys_user_group` → 授权单元（`*` / 规则 ID）。
 * ⚠️ 一个用户只挂一个组（不是多对多）—— 后台侧的管理员才是多角色（`sys_admin_role_assign`）。
 */
trait HasGroups
{
    /** 用户组（`sys_user_group`）。 */
    public function group(): BelongsTo
    {
        return $this->belongsTo(UserGroup::class, 'group_id');
    }

    /**
     * 用户挂的**用户组**（含停用的 —— 过滤交给调用方）。
     *
     * @return Collection<int, UserGroup>
     */
    public function groups(): Collection
    {
        $groupId = (int) ($this->group_id ?? 0);
        if ($groupId <= 0) {
            return collect();
        }

        $group = UserGroup::query()->find($groupId);

        return $group ? collect([$group]) : collect();
    }

    /** 用户组名列表（`OperationLogService` 用）。 */
    public function getGroupNames(): Collection
    {
        return $this->groups()->pluck('alias')->values();
    }

    /** 当前激活 guard —— 前台用户恒为 `web`。 */
    public function getDefaultGuardName(): string
    {
        return 'web';
    }
}
