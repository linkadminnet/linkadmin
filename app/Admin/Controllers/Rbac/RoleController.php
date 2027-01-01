<?php

namespace App\Admin\Controllers\Rbac;

use App\Admin\Forms\Rbac\RoleForm;
use App\Admin\Models\AdminRole;
use App\Admin\Support\Crud\CrudController;
use App\Admin\Support\Rbac\BuildsRuleTree;
use App\Admin\Support\Rbac\RoleScope;
use App\Common\Http\ApiResponse;
use App\Common\Services\Menu\AdminMenuTreeService;
use App\Common\Services\Rbac\RuleOwnerService;
use App\Common\Support\Rbac\GrantSet;
use App\Common\Support\Rbac\RbacDomain;
use App\Common\Support\Rbac\RbacEngine;
use App\Common\Support\Rbac\RoleTreeOptions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * 角色管理 —— CRUD-MODULE-PATTERN（FormCrud）；⚠️ 角色没有 guard 列（端信息在 `rules` 里）、没有「角色组」层（用户直接挂角色）；权限勾选树按端分组，每组一个「该端全部」开关。
 */
class RoleController extends CrudController
{
    use BuildsRuleTree;

    /** @var class-string<Model> */
    protected string $modelClass = AdminRole::class;

    /** @var class-string<FormRequest> */
    protected string $formClass = RoleForm::class;

    protected int $perPage = 20;

    /**
     * 启用哪些 CRUD action —— ⚠️ **没有 `sort` / `bulk`**：角色列表没有拖动排序、没有批量按钮（规则已从 `config/rbac.php` 删掉 → 端点也不注册，见 Routes/admin.php）。
     */
    protected array $actions = ['index', 'create', 'update', 'delete'];

    /** 全权角色（授权 = `*`）不可修改 / 不可编辑 —— 它的授权是整套后台权限的载体，改没了 → 谁都进不了后台。 */
    protected function isLockedRole($role): bool
    {
        return (bool) $role->isFullAccess();
    }

    /** 编辑角色 → 全权角色 / 上级角色 403（GET 表单 / POST 提交都拦住）。 */
    public function update(Request $request, $id)
    {
        $role = $id ? AdminRole::query()->find($id) : null;
        if ($role && $this->isLockedRole($role)) {
            abort(403, __('admin.rbac.full_access_roles_modified'));
        }

        // ⚠️ **上级角色不可编辑** —— 它的授权就是自己的权限上限，改它 = 给自己提权。
        if ($role && RoleScope::current()->isAncestor((int) $role->id)) {
            abort(403, __('admin.rbac.parent_role_edited'));
        }

        return parent::update($request, $id);
    }

    protected function indexQuery(array $data): Builder
    {
        $q = AdminRole::query();

        // ⚠️ **只列可见范围**（自己的角色 + 下级）；一个角色都没有 → **什么都看不到**（不是「全都能看到」）。
        $visible = RoleScope::current()->visibleRoleIds();
        $q->whereIn('id', $visible !== [] ? $visible : [0]);

        if (! empty($data['search'])) {
            $s = $data['search'];
            $q->where(function (Builder $x) use ($s) {
                $x->where('name', 'like', "%{$s}%")
                    ->orWhere('alias', 'like', "%{$s}%");
            });
        }

        if (! empty($data['owner'])) {
            $q->where('owner', $data['owner']);
        }

        return $q->orderBy('sort')->orderBy('id');
    }

    /**
     * 角色树（JSON）—— 与 `/admin/rule/tree` 同构（Tabulator dataTree 消费）；⚠️ 只返回可见范围（自己的角色 + 它们的下级）—— 上级角色不可见（看得见就等于能改）。
     */
    public function tree(): JsonResponse
    {
        $visible = RoleScope::current()->visibleRoleIds();

        $rows = AdminRole::query()
            ->whereIn('id', $visible !== [] ? $visible : [0])
            ->orderBy('parent_id')
            ->orderBy('sort')
            ->orderBy('id')
            ->get(['id', 'parent_id', 'alias', 'name', 'rules', 'note', 'status', 'sort', 'owner']);

        $owners = app(RuleOwnerService::class);

        return ApiResponse::success([
            'items' => $this->buildRoleTree($rows),
            'total' => $rows->count(),
            // 「归属」筛选下拉的选项来源（与权限规则列表同款：系统 / 自定义 / 本地插件）
            'owners' => $owners->roleOptions(),
        ]);
    }

    /** 平铺角色行 → 嵌套树。 */
    protected function buildRoleTree($rows): array
    {
        $byParentId = [];
        $ids = [];
        foreach ($rows as $row) {
            $byParentId[(int) $row->parent_id][] = $row;
            $ids[(int) $row->id] = true;
        }

        $makeNode = function ($row) use (&$makeNode, $byParentId) {
            $rules = (string) ($row->rules ?? '');
            $grants = GrantSet::parse($rules);
            $node = [
                'id' => (int) $row->id,
                'parent_id' => (int) $row->parent_id,
                'alias' => (string) $row->alias,
                // ⚠️ 标题走 `titleFor()`（与侧栏 / 规则列表同一口径）—— 按 `title_i18n[locale]` → 核心菜单定义 → DB 标题 解析，最后统一过 `__()`。
                'name' => app(AdminMenuTreeService::class)->titleFor((string) $row->alias, (string) $row->name),
                'note' => (string) ($row->note ?? '') === ''
                    ? ''
                    : __((string) $row->note),
                'status' => (bool) $row->status,
                'owner' => (string) ($row->owner ?? ''),
                // 归属的**展示名**（存标识、展示名称）—— 与权限规则列表同一口径
                'owner_label' => app(RuleOwnerService::class)->roleLabel((string) $row->owner),
                'is_locked' => $this->isLockedRole($row),
                'sort' => (int) $row->sort,
                // '*' = 本域全量；否则是 rule ID 逗号串
                'rules' => $rules,
                'rules_count' => $grants->isUniversal()
                    ? -1                                   // -1 = 通配，列表上显示「全部」
                    : count($grants->ruleIds()),
            ];

            $children = [];
            foreach ($byParentId[(int) $row->id] ?? [] as $child) {
                $children[] = $makeNode($child);
            }
            if ($children !== []) {
                $node['_children'] = $children;
            }

            return $node;
        };

        // ⚠️ **上级不可见 → 自己提为根** —— 上级在可见范围外（权限上限），但它的下级照样要显示，不能因父节点缺席就整枝丢掉。
        $out = [];
        foreach ($rows as $row) {
            $parentId = (int) $row->parent_id;
            if ($parentId === 0 || ! isset($ids[$parentId])) {
                $out[] = $makeNode($row);
            }
        }

        return $out;
    }

    /** 删角色 —— 上级角色不可删（删掉它 = 抬高整条链上所有人的权限上限）。 */
    public function delete(Request $request)
    {
        $scope = RoleScope::current();

        // ⚠️ `ids[]` 分支在 `validateScenario()` **之前**就被 `CrudController::delete()` 分流走 ⇒ 只查标量 `id` 会被绕开 ⇒ 只带 `ids` 能删掉自己的上级角色。
        $ids = $request->input('ids');
        $ids = is_array($ids) ? $ids : [$request->input('id') ?: $request->query('id')];

        foreach ($ids as $rid) {
            if ($rid && $scope->isAncestor((int) $rid)) {
                abort(403, __('admin.rbac.parent_role_deleted'));
            }
        }

        return parent::delete($request);
    }

    /**
     * 表单页视图变量 —— status 下拉（角色没有 guard 下拉）+ 归属下拉（自定义 / 系统 / 已启用的本地插件）；⚠️ **自己往 view 里写**（基类不再代劳）。
     */
    protected function renderForm(Request $request, $model, string $viewKind): View
    {
        $this->withOwnerStatusFormData($model, AdminRole::statusList());
        $this->withRoleFormData($model);

        return parent::renderForm($request, $model, $viewKind);
    }

    /** 按端分组的权限树 + 上级角色下拉（每端一块：只列该端的规则树）。 */
    private function withRoleFormData(?AdminRole $role): void
    {
        $grants = $role ? $role->getGrants() : new GrantSet;

        // 上级角色 → 权限上限
        $parentId = $role ? (int) $role->parent_id : 0;

        $this->withRuleTreeFormData(
            RbacDomain::admin(),
            $grants,
            $this->permittedGrants($parentId),
            $this->parentRoleOptions($role?->getKey()),
        );
    }

    /**
     * 上级角色候选项（一棵树，视图里手写原生 `<select>` —— options map）；⚠️ 只给可见范围（自己的角色 + 下级），上级角色不可见也不能被挂成自己的上级。
     */
    protected function parentRoleOptions(?int $excludeId = null): array
    {
        $scope = RoleScope::current();

        // ⚠️ **当前上级要留着** —— 它常在可见范围外，表单要能原样回填，否则保存时会把上限悄悄换掉。
        $keepParentId = null;
        if ($excludeId !== null) {
            $keepParentId = (int) (AdminRole::query()->find($excludeId)?->parent_id ?? 0) ?: null;
        }

        $allowed = $scope->allowedParentIds($excludeId, $keepParentId);

        $rows = AdminRole::query()
            ->whereIn('id', $allowed)
            ->orderBy('sort')
            ->orderBy('id')
            ->get(['id', 'parent_id', 'alias', 'name']);

        $out = [];
        foreach (RoleTreeOptions::tree($rows) as $node) {
            $out[] = [
                'id' => $node['id'],
                'title' => $node['title'],
            ];
        }

        return $out;
    }

    /**
     * ⚠️ 上级取的是**有效**集（自身授权 ∩ 它的上级上限）；不收窄「编辑者自身」这一道，UI 会勾出服务端并不会真授的规则。
     */
    public function permittedGrants(?int $parentId): ?array
    {
        $parentIds = null;   // null = 不限制
        if ($parentId && $parentId > 0) {
            $parent = AdminRole::query()->find($parentId);
            if (! $parent) {
                $parentIds = [];
            } else {
                $grants = app(RbacEngine::class)->effectiveRoleGrants($parent);
                $parentIds = $grants->isUniversal() ? null : $grants->ruleIds();
            }
        }

        $own = RoleScope::current()->ownGrants();
        $ownIds = ($own === null || $own->isUniversal()) ? null : $own->ruleIds();

        if ($ownIds === null) {
            return $parentIds;
        }
        if ($parentIds === null) {
            return $ownIds;
        }

        return array_values(array_intersect($ownIds, $parentIds));
    }

    /** 某个角色的授权集 —— 给「选了上级角色 → 可选权限 = 上级拥有的权限」用；⚠️ 返回有效集（自身授权 ∩ 自己的上级上限），与引擎判定口径一致。 */
    public function permissions(int $id): JsonResponse
    {
        $role = AdminRole::query()->find($id);

        if (! $role) {
            return ApiResponse::error(__('admin.rbac.role_exist'), 404, [
                'id' => $id,
                'rules' => [],
                'all' => false,
            ]);
        }

        // ⚠️ **只给「可能出现在上级下拉里」的角色** —— 拿不到上级的授权，前端只能整片标成禁选（看着像权限全丢了）。
        $scope = RoleScope::current();
        if (! in_array((int) $role->id, $scope->possibleParentIds(), true)) {
            return ApiResponse::error(__('admin.rbac.role_exist'), 404, [
                'id' => $id,
                'rules' => [],
                'all' => false,
            ]);
        }

        $grants = app(RbacEngine::class)->effectiveRoleGrants($role);
        $all = $grants->isUniversal();

        return ApiResponse::success([
            'id' => (int) $role->id,
            'rules' => $all ? [] : $grants->ruleIds(),
            'all' => $all,
            // 上级角色**覆盖到哪些端** —— 前端据此把「一条规则都没有」的端整块藏掉
            'guards' => $all ? RbacDomain::admin()->guards : $this->grantedGuards($grants),
        ]);
    }
}
