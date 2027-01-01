<?php

namespace App\Admin\Models;

use App\Common\Models\AdminRole as CommonAuthRole;
use App\Common\Models\AdminRoleAssign;
use App\Common\Services\Log\OperationLogService;
use App\Common\Support\Rbac\RuleRegistrar;
use Illuminate\Validation\ValidationException;

/**
 * ⚠️ 角色没有 guard 列（端信息在 `rules` 里）、没有「角色组」层；`owner` 列（`framework` / 插件名）→ 插件卸载时删掉它声明的角色。
 */
class AdminRole extends CommonAuthRole
{
    protected static function booted(): void
    {
        parent::booted();

        static::deleting(function (self $role): void {
            // 1. 全权角色（授权 = `*`）不可删 —— 它是整套后台权限的载体
            if ($role->isFullAccess()) {
                throw ValidationException::withMessages(['id' => __('admin.common.full_access_roles_deleted')]);
            }

            // 2. 仍被用户引用不可删（先把它从用户身上摘掉）
            $count = AdminRoleAssign::query()->where('role_id', $role->id)->count();
            if ($count > 0) {
                throw ValidationException::withMessages([
                    'id' => __('admin.common.role_assigned_count_users_remove_first', [
                        'count' => $count,
                    ]),
                ]);
            }
        });

        // 写库后（副作用 + 审计）—— 新增 / 修改分开注册，不靠 wasRecentlyCreated 判（同一实例「先建后改」时它不复位）
        static::created(function (self $role): void {
            $role->afterSaved('create');
        });

        static::updated(function (self $role): void {
            $role->afterSaved('update');
        });

        static::deleted(function (self $role): void {
            OperationLogService::record('destroy', 'roles', $role);
        });
    }

    /** 写库后 —— 清 RBAC 缓存 + 记审计；⚠️ 清缓存是必须的：角色被停用后持有它的用户要立刻失去权限（引擎按 `sys_admin_role.status=1` 过滤，缓存不清就还能用满 TTL）。 */
    protected function afterSaved(string $action): void
    {
        try {
            app(RuleRegistrar::class)->forgetCache();
        } catch (\Throwable $e) {
            // 缓存清理失败不阻塞保存
        }

        OperationLogService::record($action, 'roles', $this, [
            'rules' => $this->rules,
            'status' => (int) $this->status,
        ]);
    }
}
