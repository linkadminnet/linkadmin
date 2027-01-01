<?php

namespace App\Admin\Controllers\User;

use App\Admin\Forms\User\UserForm;
use App\Admin\Models\User;
use App\Admin\Support\Crud\AccountCrudConcerns;
use App\Admin\Support\Crud\CrudController;
use App\Common\Models\UserGroup;
use App\Common\Models\UserProfile;
use App\Common\Services\Login\LoginStatService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

/** 用户管理；⚠️ 删除守卫、登录次数统计 / 个人简介**都在模型上**（`saved` 事件）—— 控制器只管列表与表单。 */
class UserController extends CrudController
{
    use AccountCrudConcerns;

    /** @var class-string<Model> */
    protected string $modelClass = User::class;

    /** @var class-string<FormRequest> 单 Request 类覆盖 create + update */
    protected string $formClass = UserForm::class;

    protected int $perPage = 20;

    /** 启用哪些 CRUD action —— ⚠️ **没有 `sort`**：用户列表没有拖动排序（规则已从 `config/rbac.php` 删掉 → 端点不注册，见 Routes/admin.php）。 */
    protected array $actions = ['index', 'create', 'update', 'delete', 'bulk'];

    /**
     * 「批量修改」弹窗的字段 —— 批量改用户组（前台授权单元就是用户组，`sys_user.group_id`）；⚠️ 覆写方法而不是属性（用户组是数据）；⚠️ 换组触发模型 `saved` 钩子 → 授权缓存一并失效（`RbacEngine::forgetCache`），不用等 TTL。
     */
    protected function bulkEditFields(): array
    {
        return [
            'group_id' => [
                'label' => (string) (User::labels()['group_id'] ?? '用户组'),
                'type' => 'select',
                'options' => UserGroup::options(),
            ],
        ];
    }

    /**
     * 用户组候选项（供用户表单以单选下拉展示）；⚠️ 一个用户只挂一个组 → 单选（后台管理员才是多角色）。
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildGroupOptions(): array
    {
        $rows = UserGroup::query()
            ->orderBy('sort')
            ->orderBy('id')
            ->get(['id', 'alias', 'name', 'note', 'status']);

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row->id,
                'alias' => (string) $row->alias,
                'name' => (string) ($row->name ?: $row->alias),
                'note' => (string) ($row->note ?? ''),
                'status' => (int) $row->status,
            ];
        }

        return $out;
    }

    /** 表单页视图变量 —— 下拉候选 + 特殊回显值（自己往 view 里写，基类不再代劳）；⚠️ `group_id` 的候选由 `buildGroupOptions()` 给（注入 `groupOptions`），视图里就地渲染成单选下拉。 */
    protected function renderForm(Request $request, $model, string $viewKind): View
    {
        $this->view->withMany([
            'groupOptions' => $this->buildGroupOptions(),
            'statusOptions' => User::statusList(),
            'genderOptions' => User::genderList(),
            'groupIdValue' => $model ? (int) ($model->group_id ?? 0) : 0,
            'bioValue' => $model ? (string) (UserProfile::forUser((int) $model->getKey())?->bio ?? '') : '',
        ]);

        // 登录次数统计（create = 0 / edit = 该账号）
        $this->withLoginStats($model, fn (int $id) => LoginStatService::counts($id));

        return parent::renderForm($request, $model, $viewKind);
    }

    protected function indexQuery(array $data): Builder
    {
        $q = User::query();

        $this->applyKeywordSearch($q, $data, ['nickname', 'username', 'email', 'mobile']);

        if (isset($data['status']) && $data['status'] !== '' && $data['status'] !== null) {
            $q->where('status', (int) $data['status']);
        }

        // 按**性别**筛选（?gender=1）；⚠️ 筛选参数名 = 列字段名（前端 searchList 按 col.field 发）
        if (isset($data['gender']) && $data['gender'] !== '' && $data['gender'] !== null) {
            $q->where('gender', (int) $data['gender']);
        }

        // 按**用户组**筛选（?group=5）—— 用户↔组在 sys_user.group_id
        $groupId = (int) ($data['group'] ?? 0);
        if ($groupId > 0) {
            $q->where('group_id', $groupId);
        }

        return $q->orderByDesc('id');
    }

    /** JSON 列表输出追加 1 个合成字段：`group`（用户组）。 */
    protected function mapListItems(LengthAwarePaginator $page, array $fields = []): array
    {
        $groupByUser = $this->groupByUser($page->items());

        return collect($page->items())->map(function (User $item) use ($groupByUser) {
            $arr = $item->toArray();
            // 一个用户只挂一个组 → 合成字段给单个对象（没有组时 null）
            $group = $groupByUser[(int) $item->getKey()] ?? null;
            $arr['group'] = $group ? [
                'id' => (int) $group->id,
                'alias' => (string) $group->alias,
                'name' => (string) ($group->name ?: $group->alias),
            ] : null;

            return $arr;
        })->all();
    }

    /**
     * 批量取一批用户的用户组（uid → 组）；⚠️ 逐个 `$user->group` 是 N+1 → 这里一次查完。
     *
     * @param  iterable<User>  $users
     * @return array<int,UserGroup|null>
     */
    protected function groupByUser(iterable $users): array
    {
        $uids = [];
        foreach ($users as $u) {
            $uids[] = (int) $u->getKey();
        }
        $uids = array_values(array_unique(array_filter($uids)));

        if (! $uids) {
            return [];
        }

        $groups = UserGroup::query()
            ->orderBy('sort')
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        $out = [];
        foreach ($users as $u) {
            $gid = (int) ($u->group_id ?? 0);
            $out[(int) $u->getKey()] = $gid > 0 ? $groups->get($gid) : null;
        }

        return $out;
    }
}
