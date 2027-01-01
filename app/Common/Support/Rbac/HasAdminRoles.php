<?php

namespace App\Common\Support\Rbac;

use App\Common\Models\AdminRole;
use App\Common\Models\AdminRoleAssign;
use Illuminate\Support\Collection;

/**
 * **管理员**模型的角色集成：管理员 → `sys_admin_role_assign` → `sys_admin_role` → 授权单元（`*` / 规则 ID）。
 * ⚠️ 与前台用户完全分离：前台用户挂的是「用户组」（`sys_user_group`），不是角色。
 */
trait HasAdminRoles
{
    /**
     * 管理员持有的**角色**（含停用的 —— 过滤交给调用方）。
     * ⚠️ 走 RBAC 引擎的请求级 memo（角色表 + 角色分配各读一次，同请求内复用）→ 不再单独查库。
     *
     * @return Collection<int, AdminRole>
     */
    public function roles(): Collection
    {
        $adminId = (int) $this->getKey();

        if ($adminId <= 0) {
            return collect();
        }

        $engine = app(RbacEngine::class);
        $links = $engine->adminRoleLinks([$adminId]);
        $ids = $links[$adminId] ?? [];

        if ($ids === []) {
            return collect();
        }

        // ⚠️ `allRoles()` 已按 (sort, id) 排序 → 过滤后顺序不变
        return $engine->allRoles()
            ->filter(fn (AdminRole $r) => in_array((int) $r->id, $ids, true))
            ->values();
    }

    /** 角色名列表（`OperationLogService` 用）。 */
    public function getRoleNames(): Collection
    {
        return $this->roles()->pluck('alias')->values();
    }

    /**
     * 角色**显示名**列表（`title`，空则回落 `name`）—— 后台顶栏 / 个人资料页显示「我是谁」。
     *
     * @return array<int, string>
     */
    public function roleTitles(): array
    {
        // 停用的角色不显示（与引擎的「停用角色不授权」同一口径）
        return $this->roles()
            ->filter(fn (AdminRole $r) => (bool) $r->status)
            ->map(fn (AdminRole $r) => (string) ($r->name ?: $r->alias))
            ->filter(fn (string $v) => $v !== '')
            ->unique()
            ->values()
            ->all();
    }

    /** 同步**角色**（先清空该管理员的全部角色，再插入新集合）。 */
    public function syncRoles(iterable $roles): static
    {
        AdminRoleAssign::query()
            ->where('admin_id', $this->getKey())
            ->delete();

        $roleIds = [];
        foreach ($roles as $role) {
            $model = $this->resolveAdminRole($role);
            if ($model) {
                $roleIds[$model->id] = true;
            }
        }

        if ($roleIds !== []) {
            $now = now();
            $rows = [];
            foreach (array_keys($roleIds) as $rid) {
                $rows[] = [
                    'admin_id' => $this->getKey(),
                    'role_id' => $rid,
                    'created_aid' => admin_user_id(),
                    'created_at' => $now,
                ];
            }
            AdminRoleAssign::query()->insert($rows);
        }

        app(RbacEngine::class)->forgetCache($this->getKey());

        return $this;
    }

    /** 是否持有任一指定**角色**；`$requireAll=true` 时改 has-all 语义。 */
    public function hasRole($roles, bool $requireAll = false): bool
    {
        if (is_string($roles)) {
            $roles = explode('|', $roles);
        } elseif (! is_array($roles)) {
            $roles = [$roles];
        }
        $roles = array_values(array_filter(array_map('strval', $roles), fn ($v) => $v !== ''));
        if ($roles === []) {
            return false;
        }

        $owned = $this->getRoleNames()->all();

        if ($requireAll) {
            foreach ($roles as $r) {
                if (! in_array($r, $owned, true)) {
                    return false;
                }
            }

            return true;
        }
        foreach ($roles as $r) {
            if (in_array($r, $owned, true)) {
                return true;
            }
        }

        return false;
    }

    public function hasAnyRole($roles): bool
    {
        return $this->hasRole($roles, false);
    }

    public function hasAllRoles($roles): bool
    {
        return $this->hasRole($roles, true);
    }

    /** 当前激活 guard —— 管理员恒为 `admin`。 */
    public function getDefaultGuardName(): string
    {
        return 'admin';
    }

    /** 解析角色：模型直传 / 数字 id / 角色名。 */
    protected function resolveAdminRole(mixed $role): ?AdminRole
    {
        if ($role instanceof AdminRole) {
            return $role;
        }
        if (is_int($role) || (is_string($role) && ctype_digit($role))) {
            return AdminRole::query()->find((int) $role);
        }
        if (is_string($role)) {
            return AdminRole::query()->where('alias', $role)->first();
        }

        return null;
    }
}
