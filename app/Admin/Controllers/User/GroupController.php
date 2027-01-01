<?php

namespace App\Admin\Controllers\User;

use App\Admin\Forms\User\GroupForm;
use App\Admin\Models\UserGroup;
use App\Admin\Support\Crud\CrudController;
use App\Admin\Support\Rbac\BuildsRuleTree;
use App\Common\Services\Rbac\RuleOwnerService;
use App\Common\Support\Rbac\GrantSet;
use App\Common\Support\Rbac\RbacDomain;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * 分组权限管理（CRUD-MODULE-PATTERN）；分组权限是前台侧的授权单元（表 `sys_user_group`）；⚠️ 没有上级角色（用户挂一个组）；权限树取前台侧规则（`sys_user_rule`，guard = web / api）；用户组不限范围 → 列表不过滤。
 */
class GroupController extends CrudController
{
    use BuildsRuleTree;

    /** @var class-string<Model> */
    protected string $modelClass = UserGroup::class;

    /** @var class-string<FormRequest> */
    protected string $formClass = GroupForm::class;

    protected int $perPage = 20;

    /**
     * 启用哪些 CRUD action —— ⚠️ **没有 `sort` / `bulk`**：分组列表没有拖动排序、没有批量按钮（规则已同步从 `config/rbac.php` 删掉 → 端点也不注册，见 Routes/admin.php）。
     */
    protected array $actions = ['index', 'create', 'update', 'delete'];

    protected function indexQuery(array $data): Builder
    {
        $q = UserGroup::query();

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

        // 按**状态**筛选（?status=1|0）—— 参数名 = 列字段名 `status`（前端 searchList 按 col.field 发）
        if (isset($data['status']) && $data['status'] !== '' && $data['status'] !== null) {
            $q->where('status', (int) $data['status']);
        }

        return $q->orderBy('sort')->orderBy('id');
    }

    /** 表单页视图变量 —— status 下拉（用户组没有 guard 下拉）+ 归属下拉（自定义 / 系统 / 已启用的本地插件）；⚠️ **自己往 view 里写**（基类不再代劳）。 */
    protected function renderForm(Request $request, $model, string $viewKind): View
    {
        $this->withOwnerStatusFormData($model, UserGroup::statusList());
        // 按端分组的权限树（前台侧规则；create = null / edit = 实例）
        $this->withGroupFormData($model);

        return parent::renderForm($request, $model, $viewKind);
    }

    /** 页面级配置 —— 列表页「归属」筛选下拉的选项（自定义 / 系统 / 本地插件；存标识、显示插件名）。 */
    protected function pageConfig(): array
    {
        return [
            'userGroup' => [
                'owners' => app(RuleOwnerService::class)->roleOptions(),
            ],
        ];
    }

    /** 表单页视图变量 —— 按端分组的权限树（前台侧规则）；⚠️ 没有上级角色下拉（用户组不需要选上级）。 */
    private function withGroupFormData(?UserGroup $group): void
    {
        $grants = $group ? $group->getGrants() : new GrantSet;

        // 用户组**没有上级上限** → permitted 传 null（= 不限制）、上级下拉传 []
        $this->withRuleTreeFormData(RbacDomain::user(), $grants, null, []);
    }

    /** 编辑用户组 → 全权用户组 403（GET 表单 / POST 提交都拦住）。 */
    public function update(Request $request, $id)
    {
        $group = $id ? UserGroup::query()->find($id) : null;

        // ⚠️ **全权用户组不可修改**（GET 表单 / POST 提交都拦住）—— 它的授权（`*`）是前台权限的载体，改没了 → 前台用户集体失去权限。
        if ($group && $group->isFullAccess()) {
            abort(403, __('admin.user.full_access_groups_modified'));
        }

        return parent::update($request, $id);
    }

    /** 删用户组 —— 内置用户组不可删（403）；其余走模型守卫（仍被用户引用也不可删）。 */
    public function delete(Request $request)
    {
        $id = $request->input('id') ?: $request->query('id');
        $group = $id ? UserGroup::query()->find((int) $id) : null;

        if ($group && $group->isFullAccess()) {
            abort(403, __('admin.common.full_access_groups_deleted'));
        }

        return parent::delete($request);
    }
}
