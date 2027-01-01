<?php

namespace App\Admin\Support\Rbac;

use App\Common\Models\AdminRole;
use App\Common\Models\AdminRoleAssign;
use App\Common\Support\Rbac\GrantSet;
use App\Common\Support\Rbac\RbacEngine;

/**
 * **角色可见范围** —— 「自己的角色 + 它们的下级」；上级角色 = 权限上限，能改它就是**提权** → 上级角色不可见、不可编辑。
 * ⚠️ **只认后台身份域**（`admin` guard）—— web 端与后台端共用同一 session cookie，探错 guard 会拿到另一个人的角色。
 */
class RoleScope
{
    /** @var array<int,int>|null 自己持有的角色 id */
    protected ?array $ownIds = null;

    /** @var array<int,int>|null 可见角色 id（自己 + 下级） */
    protected ?array $visibleIds = null;

    /** @var array<int,int>|null 自己角色的上级链 id */
    protected ?array $ancestorIds = null;

    /**
     * 角色树（**一次读**出两张映射）。
     * @var array{children: array<int,array<int,int>>, parents: array<int,int>}|null
     */
    protected ?array $treeMemo = null;

    /** @var bool|null 自己是否**不受限**（有效授权是通配 `*`） */
    protected ?bool $unrestricted = null;

    public function __construct(protected int $uid) {}

    /**
     * 当前后台登录用户的可见范围（`$uid` 为空 = 没有角色 → 什么都看不到）。
     *
     * ⚠️ **容器单例** —— 原来每次 `new self()` → 实例上的 memo（角色 / 可见范围 / 上级链 / 角色树）同请求内不共享 → 同一批数据被重复查库。
     */
    public static function current(): self
    {
        return app(self::class);
    }

    /**
     * 自己持有的角色 id（`sys_admin_role_assign`；不看启停 —— 停用的角色持有者也要看得见自己的角色）。
     *
     * @return array<int,int>
     */
    public function ownRoleIds(): array
    {
        if ($this->ownIds !== null) {
            return $this->ownIds;
        }

        if ($this->uid <= 0) {
            return $this->ownIds = [];
        }

        return $this->ownIds = AdminRoleAssign::query()
            ->where('admin_id', $this->uid)
            ->pluck('role_id')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    /**
     * 可见角色 id = 自己角色 + 自己的下级（沿 `parent_id` 递归）。
     *
     * @return array<int,int>
     */
    public function visibleRoleIds(): array
    {
        if ($this->visibleIds !== null) {
            return $this->visibleIds;
        }

        $own = $this->ownRoleIds();
        if ($own === []) {
            return $this->visibleIds = [];
        }

        $children = $this->childrenMap();
        $seen = [];
        $stack = $own;
        while ($stack !== []) {
            $id = array_pop($stack);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            foreach ($children[$id] ?? [] as $child) {
                $stack[] = $child;
            }
        }

        return $this->visibleIds = array_keys($seen);
    }

    /**
     * 自己角色的**上级链** id（祖先）—— 不可见、不可编辑；⚠️ **不受限者（超管）返回空**（见 {@see isUnrestricted()}）。
     *
     * @return array<int,int>
     */
    public function ancestorRoleIds(): array
    {
        if ($this->ancestorIds !== null) {
            return $this->ancestorIds;
        }

        // ⚠️ **超管没有「权限上限」** → 没有任何角色是他的上级 → 上级角色照常可编辑 / 可改备注 / 可删。
        if ($this->isUnrestricted()) {
            return $this->ancestorIds = [];
        }

        $parents = $this->parentMap();
        $seen = [];
        $stack = $this->ownRoleIds();
        while ($stack !== []) {
            $parentId = $parents[array_pop($stack)] ?? 0;
            if ($parentId <= 0 || isset($seen[$parentId])) {
                continue;
            }
            $seen[$parentId] = true;
            $stack[] = $parentId;
        }

        return $this->ancestorIds = array_keys($seen);
    }

    /**
     * 自己是否**不受限**（有效授权是通配 `*`）—— 不受限就没有「提权」可言 → 上级角色不再被冻结。
     * ⚠️ 判定口径 = **本域全量**（`*`）；超管同时挂着「小编」与「小小编」时，按祖先链算会把自己挂着的角色也冻住。
     */
    public function isUnrestricted(): bool
    {
        if ($this->unrestricted !== null) {
            return $this->unrestricted;
        }

        $engine = app(RbacEngine::class);

        foreach ($this->ownRoleIds() as $roleId) {
            if ($engine->effectiveRoleGrants($roleId)->isUniversal()) {
                return $this->unrestricted = true;
            }
        }

        return $this->unrestricted = false;
    }

    public function isVisible(int $roleId): bool
    {
        return in_array($roleId, $this->visibleRoleIds(), true);
    }

    /**
     * ⚠️ null = 没有后台登录态（CLI / seed / sync）→ 调用方按「不设限」处理；超管（含 `*`）返回 universal 集 → 按「不受限」处理。
     */
    public function ownGrants(): ?GrantSet
    {
        if ($this->uid <= 0) {
            return null;
        }

        return app(RbacEngine::class)->subjectGrants($this->uid, 'admin');
    }

    public function isAncestor(int $roleId): bool
    {
        return in_array($roleId, $this->ancestorRoleIds(), true);
    }

    /**
     * **可选的上级角色** id —— 可见范围，剔除自己和自己的下级（否则会成环）；⚠️ **当前上级一定要留着** —— 它往往在可见范围之外，表单要能原样回填，否则保存时会把上限悄悄换掉。
     *
     * @param  int|null  $excludeId  正在编辑的角色 id（剔除它和它的下级）
     * @param  int|null  $keepParentId  该角色当前的上级 id（回填用）
     * @return array<int,int>
     */
    public function allowedParentIds(?int $excludeId = null, ?int $keepParentId = null): array
    {
        $ids = $this->visibleRoleIds();

        if ($keepParentId !== null && $keepParentId > 0 && ! in_array($keepParentId, $ids, true)) {
            $ids[] = $keepParentId;
        }

        if ($excludeId !== null) {
            $ids = array_values(array_diff($ids, $this->descendantIds([$excludeId])));
        }

        sort($ids);

        return $ids;
    }

    /**
     * **可能出现在上级下拉里的角色 id** —— 可见范围 + 自己的上级链 + 「自己有权编辑、但它的上级不在可见范围内」的那些角色挂着的那一层。
     * ⚠️ **为什么要有第三项** —— 前端拉它的授权算上限时会拿到 404 → 权限树整片被标成「禁选」。
     *
     * @return array<int,int>
     */
    public function possibleParentIds(): array
    {
        $ancestors = $this->ancestorRoleIds();
        $ids = $this->visibleRoleIds();

        foreach ($this->parentMap() as $id => $parentId) {
            // ⚠️ 跳过自己的祖先 —— 它们不能被自己编辑，其上级也不用为了自己而查
            if ($parentId > 0 && ! in_array((int) $id, $ancestors, true)) {
                $ids[] = (int) $parentId;
            }
        }

        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /**
     * 给定角色 id 的全部下级 id（含自身）。
     *
     * @param  array<int,int>  $rootIds
     * @return array<int,int>
     */
    protected function descendantIds(array $rootIds): array
    {
        $children = $this->childrenMap();
        $seen = [];
        $stack = $rootIds;
        while ($stack !== []) {
            $id = array_pop($stack);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            foreach ($children[$id] ?? [] as $child) {
                $stack[] = $child;
            }
        }

        return array_keys($seen);
    }

    /**
     * 角色 id → 下级 id 列表（按 `parent_id` 展开）。
     *
     * @return array<int,array<int,int>>
     */
    protected function childrenMap(): array
    {
        return $this->roleTree()['children'];
    }

    /**
     * 角色 id → 上级 id。
     *
     * @return array<int,int>
     */
    protected function parentMap(): array
    {
        return $this->roleTree()['parents'];
    }

    /**
     * 角色树的**两张映射**（下级表 + 上级表）—— **一次读**出两张。
     *
     * ⚠️ **原来 childrenMap / parentMap 各查一次**（同一条 SQL 跑两遍）→ 合成一次读。
     *
     * @return array{children: array<int,array<int,int>>, parents: array<int,int>}
     */
    protected function roleTree(): array
    {
        if ($this->treeMemo !== null) {
            return $this->treeMemo;
        }

        $children = [];
        $parents = [];

        foreach (AdminRole::query()->get(['id', 'parent_id']) as $row) {
            $children[(int) $row->parent_id][] = (int) $row->id;
            $parents[(int) $row->id] = (int) $row->parent_id;
        }

        return $this->treeMemo = ['children' => $children, 'parents' => $parents];
    }
}
