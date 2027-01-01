<?php

namespace App\Admin\Controllers\admin;

use App\Admin\Forms\admin\AdminForm;
use App\Admin\Models\Admin;
use App\Admin\Support\Crud\AccountCrudConcerns;
use App\Admin\Support\Crud\CrudController;
use App\Admin\Support\Rbac\RoleScope;
use App\Common\Models\AdminRole;
use App\Common\Models\AdminRoleAssign;
use App\Common\Services\Login\LoginStatService;
use App\Common\Services\Menu\AdminMenuTreeService;
use App\Common\Support\Rbac\RbacEngine;
use App\Common\Support\Rbac\RoleTreeOptions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * 管理员管理（CRUD-MODULE-PATTERN）；后台是独立的管理员体系（`sys_admin`），与「用户管理」（`sys_user`）不是一回事；⚠️ 可见范围：只列出自己可见的角色（自己的角色 + 其下级）所关联的管理员。
 */
class AdminController extends CrudController
{
    use AccountCrudConcerns;

    /** @var class-string<Model> */
    protected string $modelClass = Admin::class;

    /** @var class-string<FormRequest> 单 Request 类覆盖 create + update */
    protected string $formClass = AdminForm::class;

    /** 视图路径 —— 管理员页自己的视图目录（`resources/views/admin/admin/`）；与按命名空间推导的结果一致。 */
    protected ?string $viewPath = 'admin.admin';

    /** 列表视图路径 —— 同上。 */
    protected ?string $indexViewPath = 'admin.admin.index';

    protected int $perPage = 20;

    /**
     * 启用哪些 CRUD action —— ⚠️ **没有 `sort`**：管理员列表不拖动排序（规则已从 `config/rbac.php` 删掉 → 端点也不注册，见 Routes/admin.php）。
     */
    protected array $actions = ['index', 'create', 'update', 'delete', 'bulk'];

    /**
     * 角色候选项（供管理员表单以多选下拉展示）；⚠️ 只给可见范围内的角色 —— 上级角色不可见（改上级 = 提权），按树顺序排，标题带树形缩进前缀。
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildRoleOptions(): array
    {
        $visible = RoleScope::current()->visibleRoleIds();

        $rows = AdminRole::query()
            ->whereIn('id', $visible !== [] ? $visible : [0])
            ->orderBy('sort')
            ->orderBy('id')
            ->get(['id', 'parent_id', 'alias', 'name', 'note', 'status', 'rules', 'owner']);

        // 标题走 `titleFor()` —— 与角色列表 / 侧栏同一口径（`alias` 是机器键，`name` 是显示名）
        $menu = app(AdminMenuTreeService::class);
        foreach ($rows as $row) {
            $row->name = $menu->titleFor((string) $row->alias, (string) $row->name);
        }

        $out = [];
        foreach (RoleTreeOptions::tree($rows) as $node) {
            $out[] = [
                'id' => (int) $node['id'],
                'alias' => (string) $node['name'],
                // `name` 已带树线缩进（├─ / └─）—— 下拉里直接展示
                'name' => (string) $node['title'],
                'note' => (string) $node['description'],
                'level' => (int) $node['level'],
            ];
        }

        return $out;
    }

    /**
     * 表单页视图变量 —— 下拉候选 + 特殊回显值（**自己往 view 里写**，基类不再代劳）。
     */
    protected function renderForm(Request $request, $model, string $viewKind): View
    {
        $this->view->withMany([
            'roleOptions' => $this->buildRoleOptions(),
            'statusOptions' => Admin::statusList(),
            // 特殊回显值：edit 时给 `roles` 预填已绑角色 ids。
            'rolesValue' => $model ? $model->roles()->pluck('id')->map(fn ($v) => (int) $v)->all() : [],
        ]);

        // 登录次数统计（create = 0 / edit = 该账号）
        $this->withLoginStats($model, fn (int $id) => LoginStatService::adminCounts($id));

        return parent::renderForm($request, $model, $viewKind);
    }

    /** 列表查询：search/status/角色 覆盖父类默认。 */
    protected function indexQuery(array $data): Builder
    {
        $q = Admin::query();

        // ⚠️ **只列可见范围**（自己可见的角色所关联的管理员）
        $visible = RoleScope::current()->visibleRoleIds();
        if ($visible !== []) {
            $q->whereIn('id', function ($sub) use ($visible) {
                $sub->select('admin_id')
                    ->from(AdminRoleAssign::tableName())
                    ->whereIn('role_id', $visible);
            });
        } else {
            // 一个角色都看不见 → 什么都看不到（不是「全都能看到」）
            $q->whereRaw('1 = 0');
        }

        $this->applyKeywordSearch($q, $data, ['nickname', 'username', 'email', 'mobile']);

        if (isset($data['status']) && $data['status'] !== '' && $data['status'] !== null) {
            $q->where('status', (int) $data['status']);
        }

        // 按**角色**筛选（?roles=5）—— 管理员↔角色在 sys_admin_role_assign(admin_id, role_id)
        $roleId = (int) ($data['roles'] ?? 0);
        if ($roleId > 0) {
            $q->whereIn('id', function ($sub) use ($roleId) {
                $sub->select('admin_id')
                    ->from(AdminRoleAssign::tableName())
                    ->where('role_id', $roleId);
            });
        }

        return $q->orderByDesc('id');
    }

    /** JSON 列表输出追加 2 个合成字段：`roles`（角色）、`avatar_display_url`（头像可显示地址）。 */
    protected function mapListItems(LengthAwarePaginator $page, array $fields = []): array
    {
        $rolesByAdmin = $this->rolesByAdmin($page->items());

        // ⚠️ **批量算「是不是全权管理员」** —— 逐行 `$item->isSuperAdmin()` 是 N+1（每个管理员一次授权 join）。
        $superAdmins = app(RbacEngine::class)->superAdminIds(
            array_map(fn (Admin $a) => (int) $a->getKey(), $page->items())
        );

        return collect($page->items())->map(function (Admin $item) use ($rolesByAdmin, $superAdmins) {
            $arr = $item->toArray();
            // ⚠️ `avatar_url` 是裸 path（云存储下文件不在本站）→ 列表要显示图必须用解析后的地址（云存储 → CDN；本地 → /storage/…）。
            $arr['avatar_display_url'] = $item->avatarUrl();
            $arr['roles'] = ($rolesByAdmin[(int) $item->getKey()] ?? collect())->map(fn ($r) => [
                'id' => (int) $r->id,
                'name' => (string) $r->name,
                'title' => (string) ($r->title ?: $r->name),
            ])->all();
            // ⚠️ **全权管理员**（挂着授权 = `*` 的角色）→ 不可编辑 / 不可删除 / 不可改名（判据与后端 `Admin::isSuperAdmin()` 同一口径）
            $arr['is_locked'] = (bool) ($superAdmins[(int) $item->getKey()] ?? false);

            return $arr;
        })->all();
    }

    /**
     * 批量取一批管理员的角色（admin_id → 角色集合）；⚠️ 逐个 `$admin->roles()` 是 N+1 → 这里一次查完，且走 RBAC 引擎的请求级 memo（算全权管理员时复用同一批数据）。
     *
     * @param  iterable<Admin>  $admins
     * @return array<int,Collection>
     */
    protected function rolesByAdmin(iterable $admins): array
    {
        $ids = [];
        foreach ($admins as $a) {
            $ids[] = (int) $a->getKey();
        }
        $ids = array_values(array_unique(array_filter($ids)));

        if (! $ids) {
            return [];
        }

        $engine = app(RbacEngine::class);
        $links = $engine->adminRoleLinks($ids);
        $roles = $engine->allRoles();

        $out = [];
        foreach ($ids as $id) {
            $out[$id] = collect($links[$id] ?? [])
                ->map(fn ($rid) => $roles->get((int) $rid))
                ->filter()
                ->values();
        }

        return $out;
    }
}
