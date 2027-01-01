<?php

namespace App\Admin\Controllers\Rbac;

use App\Admin\Forms\Rbac\RuleForm;
use App\Admin\Models\AdminRule;
use App\Admin\Models\UserRule;
use App\Admin\Support\Crud\CrudController;
use App\Admin\Support\Crud\FormAction;
use App\Common\Http\ApiResponse;
use App\Common\Services\Rbac\RuleGuardService;
use App\Common\Services\Rbac\RuleOwnerService;
use App\Common\Support\Rbac\RbacDomain;
use App\Common\Support\Rbac\RbacEngine;
use App\Common\Support\Rbac\RuleTree;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

/**
 * 权限 / 菜单规则管理 —— CRUD-MODULE-PATTERN（FormCrud）；新增 / 删除时机的处理挂在模型上；⚠️ 两个域的规则表分开管：本控制器服务后台域（`sys_admin_rule`），前台域见 User\RuleController；域由路由族决定。
 */
class RuleController extends CrudController
{
    /** @var class-string<Model> */
    protected string $modelClass = AdminRule::class;

    /** @var class-string<FormRequest> */
    protected string $formClass = RuleForm::class;

    protected int $perPage = 200;

    /** 当前管理的域（后台规则 / 前台规则）；⚠️ 按请求现取 —— 控制器实例会跨请求复用（Laravel 把它缓存在 Route 对象上），构造期定下的域会在第二个请求里过期。 */
    protected function domain(): RbacDomain
    {
        return RbacDomain::fromRequest();
    }

    /** 模型类随域变 —— 后台规则表与前台规则表是两个模型（删除守卫查的授权单元不同）；⚠️ 覆写方法而不是属性（属性在构造期定下，跨请求复用会过期）。 */
    protected function modelClass(): string
    {
        return $this->domain()->key === RbacDomain::USER ? UserRule::class : AdminRule::class;
    }

    /**
     * 校验通过后把 view-only 的 `type` 字段摘掉；⚠️ 不能在 `RuleForm::normalizeInput()` 里 unset —— 它的返回值就是校验数据，在那里 unset → `'type' => required` 永远失败 → 新增规则整张表单 422。
     */
    protected function validateScenario(Request $request, FormAction $scenario): array
    {
        $data = parent::validateScenario($request, $scenario);

        unset($data['type']);

        return $data;
    }

    protected function indexQuery(array $data): Builder
    {
        $model = $this->modelClass();
        $q = $model::query();

        if (! empty($data['search'])) {
            $s = $data['search'];
            $q->where(function (Builder $x) use ($s) {
                $x->where('name', 'like', "%{$s}%")
                    ->orWhere('title', 'like', "%{$s}%");
            });
        }

        if (! empty($data['guard'])) {
            $q->where('guard', $data['guard']);
        }

        // ⚠️ `is_menu` 只有后台规则表有 → 排序键按域切
        return $q->orderBy('guard')
            ->orderByDesc($this->modelClass() === AdminRule::class ? 'is_menu' : 'id')
            ->orderBy('parent_id')
            ->orderBy('sort')
            ->orderBy('id');
    }

    /**
     * 树形列表（JSON）：全量规则（不分页）按 parent_id 构树，children 挂 `_children`；⚠️ **筛选在服务端做** —— 命中节点 + 其全部祖先都保留 → 树形路径不断。
     * ⚠️ Guard 下拉**没有「全部」项**（必须选一个端）→ 参数缺省时用本域第一个端，与前端下拉的默认项同源（{@see RuleGuardService}）。
     */
    public function tree(Request $request): JsonResponse
    {
        $domain = $this->domain();
        $guard = trim((string) $request->query('guard', ''));
        if ($guard === '') {
            $candidates = app(RuleGuardService::class)->guards($domain);
            $guard = (string) ($candidates[0] ?? '');
        }

        $conds = [
            'q' => trim((string) $request->query('q', '')),
            'status' => trim((string) $request->query('status', '')),
            'owner' => trim((string) $request->query('owner', '')),
            'guard' => $guard,
        ];

        // ⚠️ 整棵树的响应体缓存（key 带 RBAC 版本号 → 规则一变立刻失效）—— 构树 792 个节点要 **30+ ms CPU**（逐节点多语言解析 + 归属解析）；只缓存「默认筛选」，带筛选的键空间无界（file 驱动又不删过期条目 → 缓存目录只涨不落），而搜索本来就该现算。
        $cacheable = $conds['q'] === '' && $conds['status'] === '' && $conds['owner'] === '';

        $key = 'rbac:rule-tree:v'.app(RbacEngine::class)->cacheVersion().':'.$domain->key.':'.$guard;

        $build = function () use ($conds, $domain) {
            [$rows, $hitIds] = RuleTree::filterByConditions(RuleTree::rows($domain), $conds);

            return [
                'items' => RuleTree::build($rows, $hitIds),
                'total' => $rows->count(),
                // 本次**实际生效**的筛选条件 —— 前端拿它跟当前检索项比对，一致就不必重拉。
                'params' => array_filter($conds, fn ($v) => $v !== ''),
                // 「归属」下拉的选项来源 —— 用**未过滤**的全量算（系统 + 本地插件），否则搜索一下选项就跟着变。
                'owners' => app(RuleOwnerService::class)->options(),
            ];
        };

        $payload = $cacheable
            ? Cache::remember($key, (int) config('app.cache_ttl.rbac', 300), $build)
            : $build();

        return ApiResponse::success($payload);
    }

    /** 表单页视图变量 —— 父节点下拉的候选项（平铺 + 树线缩进 + 端标识）。 */
    private function withParentTree(?Model $rule): void
    {
        $this->view->with('parentOptions', $this->parentOptions($rule?->getKey()));
    }

    /** 表单页视图变量 —— 下拉候选 + 特殊回显值（**自己往 view 里写**，基类不再代劳）。 */
    protected function renderForm(Request $request, $model, string $viewKind): View
    {
        // create = null（全部候选）/ edit = 实例（剔除自身及其后代，防 parent_id 成环）
        $this->withParentTree($model);

        $this->view->withMany([
            // ⚠️ 用 typeOptions()（**已翻译**的选项）而不是常量本身（const 里不能调 __() → 直接用会让下拉显示英文）。
            'typeOptions' => RuleForm::typeOptions(),
            // ⚠️ Guard 选项 = **本域默认端 + 本域规则表里出现过的端**（默认在前），与列表页的筛选下拉同源（{@see RuleGuardService} 是唯一真源）；不用 GuardOptions::map()（那是**全部**已注册端，含别的域的端）→ 后台域的表单里会出现 web / api，提交后落进后台表 = 跨域脏数据。
            'guardOptions' => app(RuleGuardService::class)->options($this->domain()),
            // 「归属」—— 系统 + **已启用**的本地插件（存标识、展示名称）。
            'ownerOptions' => $this->ownerOptions($model),
            'statusOptions' => $this->modelClass()::statusList(),
            // 「展开」—— 顶级菜单的二级菜单在侧栏按一级平铺（全站最多一个）
            'isExpandOptions' => $this->modelClass()::expandList(),

            // 「归属」回填 = 规则名里的插件标识（框架规则 = 'system'）。
            'ownerValue' => $model
                ? app(RuleOwnerService::class)->identifierOf((string) $model->name)
                : RuleOwnerService::SYSTEM,
        ]);

        // ⚠️ **菜单字段只有后台规则表有** —— 前台规则表是纯能力规则表
        if ($this->modelClass() === AdminRule::class) {
            $this->view->withMany([
                'typeValue' => $model && $model->is_menu ? 'menu' : 'file',
                // ⚠️ 必须转 int —— 模型是 boolean cast，false 传给下拉组件选不中任何 option（strval(false) = ''）→ 界面显示第一项「展开」→ 保存后真被展开。
                'isExpandValue' => $model ? (int) $model->is_expand : 0,
            ]);
        }

        return parent::renderForm($request, $model, $viewKind);
    }

    /**
     * 「归属」下拉的候选项 —— 系统 + **已启用**的本地插件；⚠️ **当前归属不在候选里**（归属的插件已停用）→ 补回原值，否则下拉会静默变成「系统」，提交后规则名被改写（`addon.x.…` → `admin.…`），插件那条规则就脱管了。
     *
     * @return array<string,string>
     */
    protected function ownerOptions(?Model $model = null): array
    {
        $owners = app(RuleOwnerService::class);

        $options = $owners->options(true);

        $currentName = (string) ($model?->name ?? '');
        if ($currentName !== '') {
            $identifier = $owners->identifierOf($currentName);
            if (! isset($options[$identifier])) {
                $options[$identifier] = $owners->optionLabel($identifier);
            }
        }

        return $options;
    }

    /** 列表页 / 表单页的页面级配置 → 前端（`window.__config`）；⚠️ Guard 筛选下拉的选项不写死在 mod JS 里 —— Guard 集合是后端的业务事实。 */
    protected function pageConfig(): array
    {
        return [
            'rbacRule' => $this->ruleGuardConfig(),
        ];
    }

    /**
     * Guard 筛选下拉的选项 —— 前端两个规则页各自读自己的配置键；⚠️ 选项 = **本域默认的端打头**（后台 admin；前台 web、api），**再补表里实际出现过的端**，与表单的 guard 下拉**同源**（{@see RuleGuardService}）。
     */
    protected function ruleGuardConfig(): array
    {
        $domain = $this->domain();

        return [
            'searchList' => app(RuleGuardService::class)->options($domain),
            'domain' => $domain->key,
        ];
    }

    /**
     * 父节点候选项 —— 供表单的下拉单选渲染；⚠️ 候选项带**端标识**（`guard`）—— 前端切「Guard」时按它过滤候选。
     *
     * @return array<int, array{id:int,label:string,guard:string,level:int}>
     */
    protected function parentOptions(?int $excludeId = null): array
    {
        $rows = RuleTree::rows($this->domain());

        if ($excludeId !== null) {
            $excluded = RuleTree::descendantIds($rows, $excludeId);
            $rows = $rows->reject(fn ($r) => in_array((int) $r->id, $excluded, true))->values();
        }

        return RuleTree::toOptions(RuleTree::build($rows));
    }
}
