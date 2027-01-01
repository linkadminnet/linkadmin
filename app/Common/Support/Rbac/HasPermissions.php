<?php

namespace App\Common\Support\Rbac;

use Illuminate\Support\Collection;

/** User model 权限集成 —— `can()` / `hasPermissionTo()` 直查 `RbacEngine`。 */
trait HasPermissions
{
    /** Laravel Gate 主入口。 */
    public function can($ability, $arguments = []): bool
    {
        return $this->hasPermissionTo((string) $ability, $this->getDefaultGuardName());
    }

    public function cannot($abilities, $arguments = []): bool
    {
        return ! $this->can($abilities, $arguments);
    }

    /** 直查 RbacEngine，不走 Gate。 */
    public function hasPermissionTo(string $permission, ?string $guard = null): bool
    {
        $guard = $guard ?? $this->getDefaultGuardName();

        return app(RbacEngine::class)->check($permission, (int) $this->getKey(), $guard);
    }

    /** 持有一个或多个 permission 之一。 */
    public function hasAnyPermission(...$permissions): bool
    {
        $guard = $this->getDefaultGuardName();
        foreach ($permissions as $perm) {
            if ($this->hasPermissionTo((string) $perm, $guard)) {
                return true;
            }
        }

        return false;
    }

    /** 持有全部 permission。 */
    public function hasAllPermissions(...$permissions): bool
    {
        $guard = $this->getDefaultGuardName();
        foreach ($permissions as $perm) {
            if (! $this->hasPermissionTo((string) $perm, $guard)) {
                return false;
            }
        }

        return true;
    }

    /** 当前 guard 下所有 rule name 列表（`OperationLogService` 用）。 */
    public function getAllPermissions(): Collection
    {
        return app(RbacEngine::class)->getUserPermissions((int) $this->getKey(), $this->getDefaultGuardName());
    }
}
