<?php

namespace App\Admin\Models;

use App\Admin\Models\Traits\NormalizesIdList;
use App\Admin\Models\Traits\SavesLoginStats;
use App\Admin\Support\Rbac\RoleScope;
use App\Common\Models\Admin as CommonAdmin;
use App\Common\Models\AdminRole;
use App\Common\Services\Auth\AuthLinkService;
use App\Common\Services\Log\OperationLogService;
use App\Common\Services\Login\LoginStatService;
use App\Common\Support\Rbac\RbacEngine;
use Illuminate\Validation\ValidationException;

/** 后台管理员模型 —— `sys_admin` 的后台 CRUD 视图；角色挂 `sys_admin_role_assign`（可挂多个）；⚠️ 只在后台入口用 —— 带后台专属守卫（角色范围 / 超管保护）；非列字段跟着模型走 → 与主表落库同处一个事务。 */
class Admin extends CommonAdmin
{
    use NormalizesIdList;
    use SavesLoginStats;

    /** 本次提交带来的**角色选择**（role id 列表，仅写库前守卫用）—— null = 本次提交没有角色字段。 */
    protected ?array $rolesSelection = null;

    protected static function booted(): void
    {
        parent::booted();

        // ⚠️ 必须挂 `saving` 而不是 `updating` —— 只改角色（不是 `sys_admin` 的列）时没有脏列，Eloquent 压根不触发 `updating`。
        static::saving(function (self $admin): void {
            // ⚠️ **角色授予范围必须在写库前校验** —— 表单下拉框只给「可见角色」，但**提交值是客户端给的** → 不校验 = 任一管理员都能授予任意角色（含超管）= **提权**。
            $admin->assertRoleSelectionWithinScope();

            // ⚠️ 不能撤销自己的管理员权限：判据 = 本次提交的角色集合里还有没有能进后台的 —— 集合为空 = 撤光 → 拦住；本次提交没有角色字段（非后台表单的 save()）→ 不判。
            if ($admin->rolesSelection !== null && ! $admin->rolesSelectionHasAdmin()) {
                $operator = app(AuthLinkService::class)->adminUser();

                if ($operator
                    && (int) $operator->getKey() === (int) $admin->getKey()
                    && app(RbacEngine::class)->hasAdminRoleFresh((int) $admin->getKey())
                ) {
                    throw ValidationException::withMessages(['roles' => __('admin.common.revoke_own_administrator_permission')]);
                }
            }

            // ⚠️ **全权管理员账号不可编辑** —— 判据 = 挂着全权角色（授权 `*`）；只拦**后台的编辑表单**（本模型），个人资料页走 Common 模型 → 改昵称 / 邮箱仍可用。
            if ($admin->exists && $admin->isSuperAdmin()) {
                throw ValidationException::withMessages(['id' => __('admin.common.administrator_account_edited')]);
            }
        });

        static::deleting(function (self $admin): void {
            $operator = app(AuthLinkService::class)->adminUser();

            if ($operator && (int) $operator->getKey() === (int) $admin->getKey()) {
                throw ValidationException::withMessages(['id' => __('admin.common.delete_account_currently_signed')]);
            }

            // 1. 全权管理员不能删 —— 判据 = 挂着全权角色（授权 `*`；删了就没人能进后台了）
            if ($admin->isSuperAdmin()) {
                throw ValidationException::withMessages(['id' => __('admin.common.administrator_account_deleted')]);
            }

            // 2. 不能删最后一个管理员（与 `isAdmin()` 同口径，否则两个判定会打架）
            if ($admin->isAdmin() && app(RbacEngine::class)->countAdmins() <= 1) {
                throw ValidationException::withMessages(['id' => __('admin.common.last_administrator_deleted')]);
            }

            // 3. 被删者持有的角色必须在操作者可见范围内（可见范围外 = 权限更高且看不见的人 ⇒ 删他 = 越权）；⚠️ 超管不受此限：可见范围 = 自己的角色 + 其下级，**不含**别的顶级角色下的角色 ⇒ 不豁免则超管删不掉那些账号（误伤）。
            $scope = admin_user_id() === null ? null : RoleScope::current();

            if ($scope && ! $scope->isUnrestricted()) {
                $visible = $scope->visibleRoleIds();

                foreach ($admin->roles()->pluck('id')->map(fn ($v) => (int) $v)->all() as $rid) {
                    if (! in_array($rid, $visible, true)) {
                        throw ValidationException::withMessages([
                            'id' => __('admin.common.delete_administrator_role_outside_own_scope'),
                        ]);
                    }
                }
            }
        });

        static::deleted(function (self $admin): void {
            OperationLogService::record('destroy', 'admin', $admin);
        });

        // ⚠️ 用 `saved`（不是 `updated`）—— 只改角色（不是 `sys_admin` 的列）时没有脏列，`updated` 压根不触发 → 静默不落库。
        static::saved(function (self $admin): void {
            // ⚠️ 只在表单**带了角色字段**时同步 —— `rolesSelection` 为 null（换了个不带 roles 的 Form）→ 绝不能当成「撤光」。
            if ($admin->rolesSelection !== null) {
                $admin->syncRoles($admin->rolesSelection);
            }

            $admin->writeLoginStats();

            OperationLogService::record($admin->wasRecentlyCreated ? 'create' : 'update', 'admin', $admin);
        });
    }

    /** 后台表单的输入通道 —— 角色 / 登录统计都不是 `sys_admin` 的列 → 旁路记下来，写库前用角色做守卫，写库后（`saved`）落库。 */
    public function fill(array $attributes)
    {
        if (array_key_exists('roles', $attributes)) {
            $this->rolesSelection = $this->normalizeIdList($attributes['roles']);
        }

        $this->captureLoginStats($attributes);

        return parent::fill($attributes);
    }

    /** 登录次数统计落库 —— 管理员写 `sys_admin_login_stat`。 */
    protected function writeLoginStatRow(array $columns): void
    {
        LoginStatService::setAdminCounts((int) $this->getKey(), $columns);
    }

    /**
     * 角色授予范围校验 —— **服务端真源**（下拉框只是 UI，提交值是客户端给的）。
     * ⚠️ 可见范围 = 自己持有的角色 + 它们的下级（`RoleScope`）；**上级角色（祖先）不可见 = 不可授予**（授予它 = 提权）；被编辑的管理员**当前**持有的角色同样要可见（上级角色不可编辑）。
     *
     * @throws ValidationException 越界
     */
    protected function assertRoleSelectionWithinScope(): void
    {
        // 本次提交没带角色字段（非后台表单的 save()）或没有后台登录态（CLI / 系统上下文）→ 不判
        if ($this->rolesSelection === null) {
            return;
        }

        if (admin_user_id() === null) {
            return;
        }

        $visible = RoleScope::current()->visibleRoleIds();

        // ① 本次要授予的角色必须在可见范围内
        foreach (array_unique($this->rolesSelection) as $rid) {
            if (! in_array((int) $rid, $visible, true)) {
                throw ValidationException::withMessages([
                    'roles' => __('admin.common.grant_role_outside_own_scope'),
                ]);
            }
        }

        // ② 被编辑的管理员当前持有的角色也必须在可见范围内（上级角色不可编辑）
        if ($this->exists) {
            $current = $this->roles()->pluck('id')->map(fn ($v) => (int) $v)->all();

            foreach ($current as $rid) {
                if (! in_array($rid, $visible, true)) {
                    throw ValidationException::withMessages([
                        'roles' => __('admin.common.edit_administrator_role_outside_own_scope'),
                    ]);
                }
            }
        }
    }

    /**
     * 本次提交的角色集合里是否还有能进后台的角色；⚠️ 判据 = 该角色的有效授权覆盖 admin 端（`*` / 含 admin 端规则）并且角色启用中。
     *
     * @param  array<int,int>  $ids  角色 id 列表
     */
    protected function rolesSelectionHasAdmin(): bool
    {
        if ($this->rolesSelection === [] || $this->rolesSelection === null) {
            return false;
        }

        $engine = app(RbacEngine::class);

        foreach (AdminRole::query()->whereIn('id', $this->rolesSelection)->where('status', 1)->get() as $role) {
            $grants = $engine->effectiveRoleGrants($role);
            if ($grants->isUniversal()) {
                return true;
            }
            foreach ($engine->ruleGuards($grants->ruleIds()) as $guard) {
                if ($guard === 'admin') {
                    return true;
                }
            }
        }

        return false;
    }
}
