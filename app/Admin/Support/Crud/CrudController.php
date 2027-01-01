<?php

namespace App\Admin\Support\Crud;

use App\Common\Http\ApiResponse;
use App\Common\Services\Addon\AddonViewNamespace;
use App\Common\Services\Log\OperationLogService;
use App\Common\Support\Schema\SchemaProbe;
use App\Common\Traits\HasViewBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use LinkAdmin\AddonEngine\Engine\AddonManager;

/** CrudController —— LinkAdmin 自研风格 CRUD 基类；⚠️ **不要在模型里自己覆写 `delete()`** —— 软删统一用框架自带的 trait。 */
abstract class CrudController
{
    /** 视图构建器（`$this->view->make(...)`）—— 见 {@see HasViewBuilder}。 */
    use HasViewBuilder;

    public function __construct()
    {
        // 只装视图构建器（**不**强制 init auth）；⚠ 子类自定义 __construct 且不调 parent::__construct() 时由 __get() 兜底（见 trait）。
        $this->initViewBuilder();
    }

    /** @var class-string<Model> */
    protected string $modelClass;

    /** 本控制器操作的**模型类**；⚠️ **为什么是方法而不是属性** —— 控制器实例会被**跨请求复用** → 构造期定下的值会过期。 */
    protected function modelClass(): string
    {
        return $this->modelClass;
    }

    /**
     * create + update 共用同一个 **Form 类**（类内用 isUpdate()/isCreate() 分支）；⚠️ 叫 `formClass` 不叫 `requestClass` —— 它是「表单规则与归一化」的载体，不是「HTTP 请求」的载体（基类用 `new ()` 绕开容器构造它）。
     */
    protected string $formClass;

    /** 表单视图路径的 **base 前缀**（create/edit 视图 = `<base>.create` / `<base>.edit`）；留空 = 由 `CrudViewResolver` 自动推导，只有推导不出来时才需显式声明。 */
    protected ?string $viewPath = null;

    /** 列表视图路径 —— 留空 = 自动推导（推导不出则回落到表单视图的同目录兄弟）。 */
    protected ?string $indexViewPath = null;

    /** 路由名前缀 —— **留空 = 自动推导**：插件控制器 → `<端>.addon.<插件名>.`；框架控制器 → `admin.`；⚠️ 与引擎的路由名规则同源（`AddonManager::routeName()`）。 */
    protected ?string $routeNamePrefix = null;

    /** 每页条数（可被子类 override） */
    protected int $perPage = 10;

    /** 启用哪些 CRUD action —— 未声明的 method 触发时 abort(404)（路由层不注册 + method 顶部 guard 双层防御）。 */
    protected array $actions = ['index', 'create', 'update', 'delete', 'sort', 'bulk'];

    /** 允许**批量修改**的列 —— 批量更新只认这里列出的字段（取值范围在 `bulkRules()` 里收紧）；⚠️ 这是**端点白名单**，**不是**「批量修改」弹窗的字段列表（那是 `$bulkEditFields`）。 */
    protected array $bulkFields = ['status'];

    /**
     * 「批量修改」弹窗的字段 —— **空 = 不挂这个入口**；形状：`['weight']`（纯字段名，label 取模型 `labels()`，类型按「模型有 `<字段>List()`」判定）/ `['weight' => ['label' => '权重', 'type' => 'text', 'rule' => ['integer']]]`（带定义，覆写 label / type / options / rule）。
     * ⚠️ 声明的字段**自动进端点白名单**（`bulkFields()` 是两者并集）；⚠️ **候选项要查库**（如用户组）→ 属性只能写字面量 ⇒ **覆写 `bulkEditFields()` 方法**。
     */
    protected array $bulkEditFields = [];

    /** 本控制器挂着的路由名（每个请求算一次） */
    protected ?array $ownRouteNamesCache = null;

    /** `bulkFields()` 的结果（按请求 memo，见该方法） */
    private ?array $bulkFieldsCache = null;

    /** memo 绑定的那次请求 —— 换了请求对象就重算 */
    private ?Request $bulkFieldsCacheFor = null;

    /** 推导出的模块 key（每个请求算一次） */
    protected ?string $resolvedModuleKey = null;

    /** 排序字段名 —— 「拖动排序」写哪一列。⚠️ 表里没这一列时 sort() 直接 abort(404)。 */
    protected string $sortField = 'sort';

    /** GET/POST 同 URL —— 客户端不需要写 @method('PUT') 之类 */
    public function create(Request $request)
    {
        if (! in_array('create', $this->actions, true)) {
            abort(404);
        }
        if ($request->isMethod('post')) {
            return $this->handleSave($request, null);
        }

        return $this->renderCreateForm($request);
    }

    /** GET 显示预填表单 + POST 提交更新 */
    public function update(Request $request, $id)
    {
        if (! in_array('update', $this->actions, true)) {
            abort(404);
        }
        $model = $this->modelClass()::query()->findOrFail($id);

        if ($request->isMethod('post')) {
            return $this->handleSave($request, $model);
        }

        return $this->renderEditForm($request, $model);
    }

    /** 列表 —— 同一 URL 两种模式：默认 HTML 渲染 view；?format=json（或 ajax）→ JSON 输出。每页条数只认 ?size=。 */
    public function index(Request $request)
    {
        if (! in_array('index', $this->actions, true)) {
            abort(404);
        }
        $data = $this->indexFilterData($request);

        // 每页条数 —— Tabulator 的分页参数名；夹到 1~100（非数字回落子类默认值）
        $size = $request->query('size');
        $perPage = is_numeric($size) ? max(1, min(100, (int) $size)) : $this->perPage;

        $query = $this->indexQuery($data);

        /* ★ 列排序 —— Tabulator 的 ?sort[0][field]=xx&sort[0][dir]=asc；⚠️ sort 参数必须真的读 —— 后端不读时点列头箭头服务端收不到 → 排序永远没反应（静默失败）。 */
        $sort = $this->resolveTableSort($request);
        if ($sort) {
            $query->reorder()->orderBy($sort['field'], $sort['dir']);
            if ($sort['field'] !== 'id') {
                $query->orderBy('id');   // 同值时按 id 兜底，保证分页稳定
            }
        }

        $items = $query
            ->paginate($perPage)
            ->withQueryString();

        if ($this->isJsonRequest($request)) {
            return $this->jsonList($items);
        }

        // 页面级配置 → 前端（`window.__config`）—— 子类覆写 `pageConfig()` 提供。
        $this->view->configMany($this->pageConfig());
        $this->view->configMany(['crud' => $this->crudConfig()]);

        return $this->view->make($this->indexView(), [
            'module' => $this->moduleKey(),
            'items' => $items,
            'filters' => $data,
            'statusList' => method_exists($this->modelClass(), 'statusList')
                ? $this->modelClass()::statusList()
                : [],
            // Tabulator 用 ajaxURL 拉数据 —— 加 ?format=json 走 jsonList 分支
            'ajaxURL' => route($this->routeNamePrefix().$this->moduleKey().'.'.FormAction::Index->value, ['format' => 'json']),
        ]);
    }

    /** 列表场景的筛选数据 —— `index()` 与批量「**全部匹配行**」共用同一份口径；⚠️ `q` → `search` 的归一化在这里做（**子类的 `indexQuery()` 只读 `search`**）。 */
    private function indexFilterData(Request $request): array
    {
        $data = $this->validateScenario($request, FormAction::Index);

        /* Tabulator wrapper 发的 ?q= 归一化到 $data['search']（子类 `indexQuery()` 只读 search）；⚠️ **必须从「请求」取，不能从 `$data` 取** —— 很多 Form 的 index 规则没声明 `q` → 从 `$data` 取会拿到空 → **关键词筛选整个失效**；且用 `input()` 而不是 `query()`（「全部匹配行」那档的筛选条件是**合并进请求体**的）。 */
        if (empty($data['search'])) {
            $q = $request->input('q');

            if (! is_string($q)) {
                $q = '';
            }

            if (trim($q) !== '') {
                $data['search'] = trim($q);
            }
        }

        return $data;
    }

    /** 解析 Tabulator 的列排序参数 → [field, dir]；⚠️ **字段必须过白名单**（`sortColumnAllowed()`：表里真实存在的列）—— 否则会按任意列名排序。 */
    protected function resolveTableSort(Request $request): ?array
    {
        $sort = $request->query('sort');
        $field = null;
        $dir = null;

        if (is_array($sort)) {
            $first = is_array($sort[0] ?? null) ? $sort[0] : $sort;
            $field = $first['field'] ?? null;
            $dir = $first['dir'] ?? null;
        } elseif (is_string($sort) && $sort !== '') {
            $dir = str_starts_with($sort, '-') ? 'desc' : 'asc';
            $field = ltrim($sort, '-');
        }

        if (! is_string($field) || $field === '') {
            return null;
        }
        // 字段名只允许「字母/数字/下划线」—— 其余直接丢弃
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $field)) {
            return null;
        }
        $dir = strtolower((string) $dir) === 'desc' ? 'desc' : 'asc';

        return $this->sortColumnAllowed($field) ? ['field' => $field, 'dir' => $dir] : null;
    }

    /** 排序字段白名单 —— 表里真实存在的列（列清单只查一次，见 {@see SchemaProbe::columns()}）。 */
    protected function sortColumnAllowed(string $field): bool
    {
        $table = $this->modelClass()::query()->getModel()->getTable();

        return in_array($field, SchemaProbe::columns($table), true);
    }

    /** 检测 Tabulator / ajax 请求：?format=json，或 XHR + Accept: application/json。 */
    protected function isJsonRequest(Request $request): bool
    {
        if ($request->query('format') === 'json' || $request->format === 'json') {
            return true;
        }
        if ($request->ajax() && $request->acceptsJson()) {
            return true;
        }

        return false;
    }

    /** Paginator 转 JSON（Tabulator / 其他 ajax 客户端）；⚠️ **统一信封** {code:0, message, data:{items,total,per_page,current_page,last_page}}，Tabulator 从 `data` 里取。 */
    protected function jsonList(LengthAwarePaginator $page, array $fields = []): JsonResponse
    {
        return $this->listEnvelope($page, $this->mapListItems($page, $fields));
    }

    /**
     * 分页行 → 数组（子类覆写它追加**合成字段**，别再把信封整块抄走）。
     *
     * @return array<int, array<string, mixed>>
     */
    protected function mapListItems(LengthAwarePaginator $page, array $fields = []): array
    {
        return collect($page->items())->map(function ($item) use ($fields) {
            $arr = method_exists($item, 'toArray') ? $item->toArray() : (array) $item;
            if ($fields) {
                $arr = array_intersect_key($arr, array_flip($fields));
            }

            return $arr;
        })->all();
    }

    /**
     * 列表信封 —— `items` + 分页四件套（Tabulator 远端分页消费）。
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    protected function listEnvelope(LengthAwarePaginator $page, array $items): JsonResponse
    {
        return ApiResponse::success([
            'items' => $items,
            'total' => $page->total(),
            'per_page' => $page->perPage(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
        ]);
    }

    /** 子类可重写 —— 加 join / 关联 / 额外 where */
    protected function indexQuery(array $data): Builder
    {
        $q = $this->modelClass()::query();

        if (! empty($data['search'])) {
            $q->where(function ($x) use ($data) {
                $x->where('title', 'like', "%{$data['search']}%")
                    ->orWhere('body', 'like', "%{$data['search']}%");
            });
        }
        if (isset($data['status']) && $data['status'] !== null && $data['status'] !== '') {
            $q->where('status', (int) $data['status']);
        }

        return $q->orderByDesc('id');
    }

    /** 删除 —— 先校验 id（存在才校验），findOrFail 后再做删除权限校验 */
    public function delete(Request $request)
    {
        if (! in_array('delete', $this->actions, true)) {
            abort(404);
        }

        // ⚠️ 批量删除:crud-table 的 bulk-delete 发的是 { ids: [...] } 或 { all: true, filters: {...} }，而各 Form 的 delete 规则写死 'id' => required(单条) → 直接进校验会 422；这里在 validateScenario 之前拦下。
        if ($this->isBatchRequest($request)) {
            $ok = $this->deleteMany($request, $this->resolveBatchIds($request));

            return $this->respond($request, __('admin.ui.bulk_deleted_count_records', ['count' => $ok]), ['affected' => $ok]);
        }

        $data = $this->validateScenario($request, FormAction::Delete);

        $model = $this->modelClass()::query()->findOrFail($data['id']);

        $model->delete();

        return redirect()
            ->route($this->routeNamePrefix().$this->moduleKey().'.'.FormAction::Index->value)
            ->with('success', __('admin.ui.deleted_id', ['id' => $model->getKey()]));
    }

    /** 批量操作的**服务端上限**（`ids` 元素个数 / 「全部匹配行」命中行数都不得超过）；⚠️ 超限**直接 422，绝不静默截断** —— 截断 = 用户以为全删了，实际只删了前 N 条。 */
    public const BATCH_ALL_MAX = 500;

    /** 批量请求的两种范围：① `ids` = 勾选的具体行；② `all` = true（可带 `filters`）= 当前筛选条件命中的**全部行**（跨页）。 */
    private function isBatchRequest(Request $request): bool
    {
        $ids = $request->input('ids');

        if (is_array($ids) && count($ids) > 0) {
            return true;
        }

        return filter_var($request->input('all', false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * 批量操作的**目标行 id** —— ① `ids`（勾选的具体行）→ 原样去重取整；② `all=true` + `filters`（当前列表的筛选条件）→ **命中该条件的全部行**，走 **index 场景的校验 + 同一个 `indexQuery()`** → 与列表口径完全一致；⚠️ `filters` 里**必须**写进模块 Form 的 index 规则 —— 没写规则的字段会被校验丢掉。
     *
     * @return array<int,int>
     */
    private function resolveBatchIds(Request $request): array
    {
        $all = filter_var($request->input('all', false), FILTER_VALIDATE_BOOLEAN);

        if (! $all) {
            $ids = array_values(array_unique(array_map('intval', (array) $request->input('ids'))));
            $ids = array_values(array_filter($ids, fn (int $id): bool => $id > 0));

            if ($ids === []) {
                throw ValidationException::withMessages(['ids' => __('admin.ui.select_items_first')]);
            }

            // ⚠️ 批量删除那条路**不走** `bulkRules()` → 上限在这里统一兜住（手搓请求可以打任意多 id）
            Validator::make(['ids' => $ids], ['ids' => 'array|max:'.self::BATCH_ALL_MAX])->validate();

            return $ids;
        }

        $filters = $request->input('filters');
        $filters = is_array($filters) ? $filters : [];

        // 把筛选条件搬到顶层 → 走 index 场景的校验（多余的键被忽略）
        $req = $request->duplicate();
        $req->merge($filters);

        $data = $this->indexFilterData($req);

        $model = $this->modelClass();
        /* ⚠️ `modelClass()` 返回的是**类名字符串** —— 取限定主键名要拿**实例** */
        $key = (new $model)->getQualifiedKeyName();

        $query = $this->indexQuery($data)->reorder();

        // 多取一条只为判「超限」—— 超限时报**命中总数**并拒绝，绝不静默截断成前 N 条
        $ids = (clone $query)
            ->limit(self::BATCH_ALL_MAX + 1)
            ->pluck($key)
            ->map(fn ($v) => (int) $v)
            ->all();

        if (count($ids) > self::BATCH_ALL_MAX) {
            throw ValidationException::withMessages([
                'all' => __('admin.ui.bulk_all_rows_exceeded', [
                    'count' => (clone $query)->count(),
                    'max' => self::BATCH_ALL_MAX,
                ]),
            ]);
        }

        return $ids;
    }

    /**
     * 批量删除 —— 逐条走 `delete()`（模型守卫 / 事件照常触发），单条失败不阻断其余（只记进日志）；⚠️ 与单条删除**同一条权限规则**（`<模块>.delete`），载荷换成 `{ids: [...]}`。
     *
     * @param  array<int, mixed>  $ids
     * @return int 实际删掉的条数
     */
    protected function deleteMany(Request $request, array $ids): int
    {
        $ok = 0;
        foreach ($ids as $one) {
            $oneRequest = $request->duplicate();
            $oneRequest->merge(['id' => $one]);
            try {
                $data = $this->validateScenario($oneRequest, FormAction::Delete);
                $model = $this->modelClass()::query()->findOrFail($data['id']);
                $model->delete();
                $ok++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $ok;
    }

    // ─────────────── 排序（列表拖动排序的写端点） ───────────────

    /**
     * 修改排序 —— `POST /{module}/sort`（父节点下的兄弟行）；⚠️ **不用 FormRequest 场景校验**（那 4 个场景是给表单准备的，排序是**列表操作**，塞进场景会污染每个模块的 FormRequest）。
     */
    public function sort(Request $request): JsonResponse
    {
        if (! in_array('sort', $this->actions, true)) {
            abort(404);
        }

        $field = $this->sortField;
        if (! $this->sortColumnExists($field)) {
            abort(404);
        }

        $validator = Validator::make($request->all(), [
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|min:1',
            'parent_id' => 'nullable|integer|min:0',
        ]);
        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        /** @var array<int,int> $ids —— 去重 + 转 int + 丢掉非法值 */
        $ids = array_values(array_unique(array_map('intval', (array) $request->input('ids', []))));
        $ids = array_values(array_filter($ids, fn (int $id): bool => $id > 0));
        if ($ids === []) {
            throw ValidationException::withMessages(['ids' => __('admin.ui.no_sort_data')]);
        }

        $query = $this->modelClass()::query()->whereIn('id', $ids);

        $models = $query->get()->keyBy(fn ($m) => (int) $m->getKey());

        /* ★ **同级限定（默认）** —— 树形表的前端拖动时带 `parent_id` → 只允许在**同一个父节点**下重排；平铺表不带 parent_id → 不限定；⚠️ 限定列固定是 `parent_id`（不用配置项声明，表里没这列就不限定），跨层级拖 → **明确报错**（静默只排一部分 → 看着像「拖了没反应」）。 */
        $scopeColumn = $this->sortScopeColumn();
        $parentId = $request->input('parent_id');

        if ($scopeColumn !== null && $parentId !== null && $parentId !== '') {
            $outside = $models->filter(fn ($m) => (int) $m->{$scopeColumn} !== (int) $parentId);

            if ($outside->isNotEmpty()) {
                throw ValidationException::withMessages(['ids' => __('admin.ui.items_only_sorted_same_level')]);
            }

            $models = $models->filter(fn ($m) => (int) $m->{$scopeColumn} === (int) $parentId);
        }

        // 新顺序 = 前端给的 ids（只保留真实存在的行）。
        $ordered = [];
        foreach ($ids as $id) {
            if ($models->has($id)) {
                $ordered[] = $id;
            }
        }

        if ($ordered === []) {
            return ApiResponse::success(['updated' => 0], __('admin.ui.updated_sort_order_count_records', ['count' => 0]));
        }

        /* ★ **置换排序值，不重新编号** —— 排序值 = 建行 id（见 `HasSortById`），拖一行 = 两行的值对调；⚠️ 重新编号会把「排序值 = 建行顺序」这条约定冲掉 → 以后新增的行位置全乱。 */
        $rows = $models->values()->sort(function ($a, $b) use ($field) {
            return [(int) $a->{$field}, (int) $a->getKey()] <=> [(int) $b->{$field}, (int) $b->getKey()];
        })->values();

        /** @var array<int,int> $values —— 当前顺序下的排序值 */
        $values = $rows->map(fn ($m) => (int) $m->{$field})->values()->all();

        $updated = 0;

        // 逐行 save —— 模型事件照常触发（副作用如清 RBAC 缓存 + 审计日志逐行记）
        foreach ($ordered as $i => $id) {
            $model = $models->get($id);
            $value = $values[$i] ?? (int) $model->{$field};

            if ((int) $model->{$field} === $value) {
                continue;   // 值没变 → 不写库（避免无谓的 updated 事件）
            }

            $model->{$field} = $value;
            $model->save();
            $updated++;
        }

        return ApiResponse::success(['updated' => $updated], __('admin.ui.updated_sort_order_count_records', ['count' => $updated]));
    }

    /** 排序的**同级限定列** —— 表里有 `parent_id` 列时返回它，否则 null（不限定）；⚠️ 列清单走 {@see SchemaProbe::columns()}（按表缓存，进程内只查一次）。 */
    protected function sortScopeColumn(): ?string
    {
        $table = $this->modelClass()::query()->getModel()->getTable();

        return in_array('parent_id', SchemaProbe::columns($table), true) ? 'parent_id' : null;
    }

    /** 排序字段所在的列是否真实存在（没有排序概念的模块 → 404）。 */
    private function sortColumnExists(string $field): bool
    {
        $table = $this->modelClass()::query()->getModel()->getTable();

        return in_array($field, SchemaProbe::columns($table), true);
    }

    /**
     * 批量更新（单字段）—— `POST {module}/bulk-update`；载荷两种范围：① `{ ids: [...], field: 'status', value: 2 }` 勾选的具体行；② `{ all: true, filters: {...}, ... }` 当前筛选命中的**全部行**；⚠️ 规则名 = 路由名 → 权限规则 `<模块>.bulk-update`（批量删除不单开规则，走 `<模块>.delete`），且只认 `$bulkFields` 里列出的列 + 表里真实存在的列，取值范围由 `bulkRules()` 收紧。
     */
    public function bulk(Request $request)
    {
        if (! in_array('bulk', $this->actions, true)) {
            abort(404);
        }

        $data = Validator::make($request->all(), $this->bulkRules())->validate();
        $field = (string) $data['field'];
        $value = $data['value'];

        if (! $this->sortColumnAllowed($field)) {
            throw ValidationException::withMessages(['field' => __('admin.ui.batch_update_field_not_allowed')]);
        }

        // ★ 值域**按字段**收（候选值来自模型，弹窗形态下拉给的就是这些候选值）—— `bulkRules()` 这里只管「有值」
        $fields = $this->bulkFields();
        $def = $fields[$field] ?? null;

        if ($def === null) {
            throw ValidationException::withMessages(['field' => __('admin.ui.batch_update_field_not_allowed')]);
        }

        if (($def['type'] ?? 'text') === 'select') {
            $allowed = array_map('strval', array_keys((array) ($def['options'] ?? [])));

            if (! in_array((string) $value, $allowed, true)) {
                throw ValidationException::withMessages(['value' => __('admin.ui.bulk_value_invalid')]);
            }
        } elseif (! empty($def['rule'])) {
            // 文本型字段 → 按字段声明的规则再收一道（类型 / 长度）
            $vv = Validator::make(['value' => $value], ['value' => $def['rule']]);

            if ($vv->fails()) {
                throw new ValidationException($vv);
            }
        }

        /** @var array<int,int> $ids —— 勾选的具体行，或「全部匹配行」 */
        $ids = $this->resolveBatchIds($request);
        $models = $this->modelClass()::query()->whereIn('id', $ids)->get()->keyBy(fn ($m) => (int) $m->getKey());

        $affected = 0;
        $skipped = 0;

        foreach ($ids as $id) {
            $model = $models->get($id);
            if (! $model) {
                continue;
            }
            try {
                // ★ **值本就相同 → 跳过**（不写库）—— 提示里要分开报「改了几条 / 跳过几条」
                if ($this->sameValue($model->getAttribute($field), $value)) {
                    $skipped++;
                    continue;
                }

                // forceFill：field 已由 bulkRules 白名单保证合法，不走 $fillable；⚠️ **审计只记一条** —— 模型自己的 `saved` 钩子在这条路径上闭嘴（withoutRecording），由这里记带批量上下文的那一条，否则带钩子的模型一次批量改 = 两条审计。
                OperationLogService::withoutRecording(fn () => $model->forceFill([$field => $value])->save());
                OperationLogService::record('update', $this->moduleKey(), $model, ['bulk' => true, 'field' => $field, 'value' => $value]);
                $affected++;
            } catch (\Throwable $e) {
                // 模型守卫拦下的行（如超管账号不可编辑）跳过，不阻断其余 —— 与 deleteMany() 同口径
                report($e);
            }
        }

        return $this->respond(
            $request,
            __('admin.ui.bulk_updated_count_records', ['count' => $affected, 'skipped' => $skipped]),
            ['affected' => $affected, 'skipped' => $skipped],
        );
    }

    /**
     * 批量更新的校验规则 —— 字段范围 = `bulkFields()` 的键；⚠️ `ids` 与 `all` **二选一**（`ids` = 勾选的具体行；`all=true` = 当前筛选命中的全部行），`ids` 个数上限 = {@see self::BATCH_ALL_MAX}；子类要**额外**约束值（类型 / 长度）就覆写本方法改 `value` 那条 —— 字段取值域仍由 `bulk()` 兜底。
     *
     * @return array<string, mixed>
     */
    protected function bulkRules(): array
    {
        return [
            'ids' => 'required_without:all|array|min:1|max:'.self::BATCH_ALL_MAX,
            'ids.*' => 'integer|min:1',
            'all' => 'nullable|boolean',
            'filters' => 'nullable|array',
            'field' => ['required', 'string', Rule::in(array_keys($this->bulkFields()))],
            'value' => ['required'],
        ];
    }

    /**
     * **可批量修改的字段定义** —— 端点白名单（`$bulkFields`）∪ 弹窗字段（`bulkEditFields()`）；候选值按「模型有 `<字段>List()` 静态方法」自动取（`status` → `statusList()`），没有对应 List 方法的字段 → 文本型；⚠️ 子类要改候选值就**覆写本方法**（返回同样的形状）。
     *
     * @return array<string, array{label:string, type:string, options?:array, rule?:array}>
     */
    protected function bulkFields(): array
    {
        // ⚠️ 一次 bulk 请求里 `bulkRules()` 与 `bulk()` 各调一次 → 按请求 memo；控制器实例会被跨请求复用 → 换了请求对象必须重算。
        $request = request();
        if ($this->bulkFieldsCache !== null && $this->bulkFieldsCacheFor === $request) {
            return $this->bulkFieldsCache;
        }

        $out = [];

        foreach ($this->bulkFields as $key => $value) {
            [$field, $override] = $this->bulkFieldSpec($key, $value);
            $out[$field] = $this->bulkFieldDef($field, $override);
        }

        foreach ($this->bulkEditFields() as $key => $value) {
            [$field, $override] = $this->bulkFieldSpec($key, $value);
            $out[$field] = $this->bulkFieldDef($field, $override);
        }

        $this->bulkFieldsCacheFor = $request;

        return $this->bulkFieldsCache = $out;
    }

    /**
     * **「批量修改」弹窗的字段声明** —— 默认取属性 `$bulkEditFields`；⚠️ **候选项要查库**（如「批量改用户组」）→ 属性只能写字面量 ⇒ 这类模块**覆写本方法**。
     *
     * @return array<string, array{label?:string,type?:string,options?:array,rule?:array}|string>
     */
    protected function bulkEditFields(): array
    {
        return $this->bulkEditFields;
    }

    /**
     * **「批量修改」弹窗的字段定义** —— **空 = 不挂这个入口**（见 `bulkEditFields()`）；⚠️ 声明里的覆写（label / type / options / rule）盖在自动推导的定义上。
     *
     * @return array<string, array{label:string, type:string, options?:array, rule?:array}>
     */
    protected function bulkEditFieldDefs(): array
    {
        // 声明里的覆写（label / type / options / rule）已在 `bulkFields()` 里生效 → 这里只挑出弹窗声明的那几个字段
        $all = $this->bulkFields();
        $fields = [];

        foreach ($this->bulkEditFields() as $key => $value) {
            [$field] = $this->bulkFieldSpec($key, $value);
            $fields[$field] = true;
        }

        return array_intersect_key($all, $fields);
    }

    /**
     * 属性项归一 —— `['status']`（纯列表）或 `['status' => ['type' => 'select']]`（带定义）。
     *
     * @return array{0:string, 1:array} [字段名, 覆写]
     */
    private function bulkFieldSpec(mixed $key, mixed $value): array
    {
        return is_array($value)
            ? [(string) $key, $value]
            : [(string) $value, []];
    }

    /**
     * 单个字段的定义 —— 默认按「模型有 `<字段>List()`」判定 select / text，可按字段覆写；⚠️ **文本型字段不给默认 rule** —— 值的**类型**由模块自己的 `bulkRules()` 说了算（硬塞 `string` 会把数字值判失败 → **批量改权重直接 422**）。
     *
     * @param array{label?:string,type?:string,options?:array,rule?:array} $override
     * @return array{label:string, type:string, options?:array, rule?:array}
     */
    private function bulkFieldDef(string $field, array $override = []): array
    {
        $model = $this->modelClass();
        $labels = method_exists($model, 'labels') ? $model::labels() : [];

        $def = [
            'label' => (string) ($labels[$field] ?? $field),
            'type' => 'text',
        ];

        $listMethod = $field.'List';

        if (method_exists($model, $listMethod)) {
            $def['type'] = 'select';
            $def['options'] = (array) $model::{$listMethod}();
        }

        foreach (['label', 'type', 'options', 'rule'] as $k) {
            if (array_key_exists($k, $override)) {
                $def[$k] = $override[$k];
            }
        }

        return $def;
    }

    /** 值是否**本就相同**（相同 → 跳过，不写库、不触发 updated 事件）；⚠️ 不能用 `===` 直接比 —— 表单传的是字符串（'1'），模型取值可能是 int / bool。 */
    private function sameValue(mixed $current, mixed $value): bool
    {
        if (is_bool($current)) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN) === $current;
        }

        if (is_numeric($current) && is_numeric($value)) {
            return (float) $current === (float) $value;
        }

        return (string) $current === (string) $value;
    }

    // ─────────────── 核心 save 流程（create + update 共用管道） ───────────────

    /** 场景化校验：用 new () 跳过容器手动构造 FormRequest；⚠️ 不能用 `app($class)->setScenario()` —— 容器解析 FormRequest 时会立刻锁死 validator。 */
    protected function validateScenario(Request $request, FormAction $scenario): array
    {
        $req = new ($this->formClass)();
        $req->setScenario($scenario);

        // ⚠️ 表单的 unique 规则要「排除自身」→ 把当前行 id 喂给能接的表单（`setRecordId()` 是可选约定：只有需要的表单才实现它）。
        if (method_exists($req, 'setRecordId') && $request->route('id')) {
            $req->setRecordId((int) $request->route('id'));
        }

        $data = $request->all();
        if (method_exists($req, 'normalizeInput')) {
            $data = $req->normalizeInput($data, $request->route('id'));
        }

        return Validator::make(
            $data,
            $req->rules(),
            $req->messages(),
            $req->attributes()
        )->validate();
    }

    /**
     * 补「插件视图命名空间」前缀 —— 已带前缀的原样返回（`Addons\Center\…` → `addons-center::admin.cms.article.form`）。
     *
     * @see AddonViewNamespace
     */
    protected function withViewNamespace(string $path): string
    {
        if ($path === '' || str_contains($path, '::')) {
            return $path;
        }

        $prefix = AddonViewNamespace::forClass(static::class);

        return $prefix === null ? $path : $prefix.'::'.$path;
    }

    /** 列表视图路径（已解析）；⚠️ 「推导」排在「继承」前面 —— 父类声明的是**一族控制器的默认值**。 */
    protected function indexView(): string
    {
        $own = $this->ownPropertyValue('indexViewPath');

        if ($own !== null) {
            return $this->withViewNamespace($own);
        }

        $derived = CrudViewResolver::derive(static::class, CrudViewResolver::INDEX);

        if ($derived !== null) {
            return $this->withViewNamespace($derived);
        }

        $inherited = (string) $this->indexViewPath;

        if ($inherited === '') {
            throw new \LogicException(sprintf(
                '%s：推导不出列表视图（候选目录 %s 里没有 index.blade.php）—— 请显式声明 $indexViewPath',
                static::class,
                implode(' / ', CrudViewResolver::viewDirCandidates(static::class))
            ));
        }

        return $this->withViewNamespace($inherited);
    }

    /** 新增表单视图路径（已解析）：`$viewPath` 已声明 → 视为 base + '.create'；否则按控制器推导；⚠️ 显式声明的 `$viewPath` 语义是「create/edit 的 base 前缀」。 */
    protected function createView(): string
    {
        return $this->formViewOf(CrudViewResolver::CREATE);
    }

    /** 编辑表单视图路径（已解析）：同 `createView()` 的优先级。 */
    protected function editView(): string
    {
        return $this->formViewOf(CrudViewResolver::EDIT);
    }

    /** 表单视图路径（create/edit 两视图）。优先级：自己声明 `$viewPath`（base）→ 自动推导 → 继承；⚠️ 推导不出来就**抛异常**（不静默回落）。 */
    protected function formViewOf(string $kind): string
    {
        $own = $this->ownPropertyValue('viewPath');

        if ($own !== null) {
            return $this->withViewNamespace($own.'.'.$kind);
        }

        $derived = CrudViewResolver::derive(static::class, $kind);

        if ($derived !== null) {
            return $this->withViewNamespace($derived);
        }

        $inherited = (string) $this->viewPath;

        if ($inherited === '') {
            throw new \LogicException(sprintf(
                '%s：推导不出%s视图（候选目录 %s 里没有 %s.blade.php）—— 请显式声明 $viewPath',
                static::class,
                $kind,
                implode(' / ', CrudViewResolver::viewDirCandidates(static::class)),
                $kind
            ));
        }

        return $this->withViewNamespace($inherited.'.'.$kind);
    }

    /** 路由名前缀（已解析）：本类自己声明优先 → 否则按插件/框架自动推导；⚠️ **插件侧前缀 = `<端>.addon.<插件名>.`** —— 路由名与插件规则名**逐字对应**。 */
    protected function routeNamePrefix(): string
    {
        $own = $this->ownPropertyValue('routeNamePrefix');

        if ($own !== null) {
            return $own;
        }

        $addon = AddonViewNamespace::addonName(static::class);

        if ($addon === null) {
            return 'admin.';
        }

        // ⚠️ **直接问引擎要前缀**（`AddonManager::routeName()`）—— 引擎注册路由用的就是它，自己拼会与实际注册的路由名**对不上**（插件覆盖 `name_prefix` 时尤其明显）。
        return app(AddonManager::class)->routeName($addon, 'admin');
    }

    /** 取「**本类自己声明**」的属性值 —— 继承来的算 null（走自动推导）；⚠️ 不能直接读 `$this->xxx` —— 父类声明的值会被子类「继承」，推导就永远轮不上。 */
    private function ownPropertyValue(string $property): ?string
    {
        if (! property_exists(static::class, $property)) {
            return null;
        }

        $reflection = new \ReflectionProperty(static::class, $property);

        if ($reflection->getDeclaringClass()->getName() !== static::class) {
            return null;
        }

        $reflection->setAccessible(true);
        $value = $reflection->getValue($this);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** 渲染新增表单（create 时 $model = null）；⚠️ 子类要往表单页塞「非表单字段」的数据 → 覆写 `renderForm()`（create / edit 共用入口）。 */
    protected function renderCreateForm(Request $request): View
    {
        return $this->renderForm($request, null, CrudViewResolver::CREATE);
    }

    protected function renderEditForm(Request $request, $model): View
    {
        return $this->renderForm($request, $model, CrudViewResolver::EDIT);
    }

    /**
     * 渲染表单（create/edit 共用入口）：view 接收 `$form` / `$formAction`；⚠️ **下拉候选 / 特殊回显值不再由基类推导** —— 需要就自己往 view 里写（覆写本方法）。
     */
    protected function renderForm(Request $request, $model, string $viewKind): View
    {
        // 同列表页那份（子类覆写 `pageConfig()`）
        $this->view->configMany($this->pageConfig());
        $this->view->configMany(['crud' => $this->crudConfig()]);

        $form = $this->buildFormData($model);

        $view = $viewKind === CrudViewResolver::CREATE
            ? $this->createView()
            : $this->editView();

        return $this->view->make($view, [
            'form' => $form,
            'formAction' => $this->buildFormAction($model),
        ]);
    }

    /**
     * **页面级配置** → 前端（`window.__config`）；⚠ 键名请带命名空间（`'rbacRole'`）—— `window.__config` 顶层还有框架自带键。
     *
     * @return array<string,mixed>
     */
    protected function pageConfig(): array
    {
        return [];
    }

    /**
     * **CRUD 通用配置** → 前端（`window.__config.crud`）；⚠️ 与 `pageConfig()` 分开 —— 后者是**每个模块自己**的键，这一份是**所有 CRUD 模块共用**的（`bulkFields` = 「批量修改」弹窗的字段，**空 = 不挂该入口**；`bulkUpdateUrl` = 批量更新端点）。
     */
    protected function crudConfig(): array
    {
        $config = [];

        if (in_array('bulk', $this->actions, true)) {
            $name = $this->routeNamePrefix().$this->moduleKey().'.bulk-update';

            if (Route::has($name)) {
                $config['bulkFields'] = $this->bulkEditFieldDefs();
                $config['bulkUpdateUrl'] = route($name);
            }
        }

        return $config;
    }

    /** 构造 form action URL：update → /module/update/{id}；create → /module/create */
    protected function buildFormAction($model): string
    {
        $module = $this->moduleKey();
        $action = $model ? FormAction::Update : FormAction::Create;
        $args = $model ? ['id' => $model->getKey()] : [];

        return route($this->routeNamePrefix().$module.'.'.$action->value, $args);
    }

    /** 构造 FormData —— 只打包 entity/schema/labels（options 与特殊回显值不进 FormData）。 */
    protected function buildFormData($model): FormData
    {
        // Schema 派生：显式 setScenario 避免依赖 route 上下文
        $req = new ($this->formClass)();
        $req->setScenario($model ? FormAction::Update : FormAction::Create);

        return new FormData(
            entity: $model,
            schema: $req->schema(),
            labels: $this->resolveFormLabels(),
        );
    }

    /** 默认从 Model::labels() 拿字段中文 map；子类可重写 */
    protected function resolveFormLabels(): array
    {
        if (method_exists($this->modelClass(), 'labels')) {
            return $this->modelClass()::labels();
        }

        return [];
    }

    /** 单入口 save：create 时 $model = null，update 时 $model = 实例 */
    private function handleSave(Request $request, $model): RedirectResponse|JsonResponse
    {
        $isCreate = $model === null;

        $data = $this->validateScenario($request, $isCreate ? FormAction::Create : FormAction::Update);

        /* ★ **主表落库与「非列字段」落库同处一个事务** —— 非列字段（角色 / 登录统计 / 个人简介…）由**模型事件**写（模型事件在 `save()` 内部触发）⇒ 把 `save()` 放进事务，副作用就跟着主表一起回滚；⚠️ 原来 `afterSave()` 钩子在 `save()` **之后**另开事务 —— 主表已提交，钩子里抛错只回滚了钩子自己的写入 → 用户看到「保存失败」，主表却已改了一半。 */
        $saved = DB::transaction(function () use ($model, $data, $isCreate): array {
            if ($isCreate) {
                // ⚠️ `create()` 走 `save()`，监听器否决时它照样返回实例 → 用 `exists` 判「真的写进去了没」
                $created = $this->modelClass()::query()->create($data);

                return [$created->exists, $created];
            }

            $model->fill($data);

            return [$model->save(), $model];
        });

        [$saved, $model] = $saved;

        if (! $saved) {
            /* ⚠️ 监听器否决 → **压根没写进去** → 不能再回「已创建 #id」：那会让前端把一次没保存的提交报成成功（静默假成功）。 */
            return $this->respond($request, __('admin.ui.record_saved'), null, false);
        }

        $verb = $isCreate ? 'created' : 'updated';

        return $this->respond(
            $request,
            $this->saveMessage($model, $verb),
            null,
            true,
            $this->redirectUrlAfterSave($model),
        );
    }

    /**
     * 写端点的**统一出口** —— AJAX 回信封（恒 200，成败看 `code`）/ 普通 POST 回 302 + flash；⚠️ 判据统一成 `expectsJson() || ajax()`，flash key 统一 `success` / `error`（与 [x-layout.flash] 对齐）。
     * ⚠️ AJAX 分支**不落 flash** —— 弹窗保存后不整页刷新，flash 留着会在下次刷新时冒成重复绿条；别退回「两种请求都回 302」→ AJAX 的 fetch 会跟到那段 HTML（没有 `code` 键）→ 前端只能「无 code 即当成功」兜着，**真失败也会被吞成成功**。
     */
    private function respond(Request $request, string $message, mixed $data = null, bool $ok = true, ?string $redirectTo = null): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson() || $request->ajax()) {
            return $ok ? ApiResponse::success($data, $message) : ApiResponse::error($message, 1);
        }

        if (! $ok) {
            return back()->with('error', $message)->withInput();
        }

        return redirect()
            ->to($redirectTo ?? route($this->routeNamePrefix().$this->moduleKey().'.'.FormAction::Index->value))
            ->with('success', $message);
    }

    /**
     * 保存成功后回哪儿 —— 该记录的编辑页；⚠️ **兜底链**：编辑页 → 列表页 → 仪表盘（压根没注册 `*.update` 路由的模块 → `route()` 抛 `RouteNotFoundException` → **整页 500，而数据已经写进去了**）。
     */
    protected function redirectUrlAfterSave($model): string
    {
        $module = $this->moduleKey();
        $prefix = $this->routeNamePrefix();

        $update = $prefix.$module.'.'.FormAction::Update->value;
        if (Route::has($update)) {
            return route($update, ['id' => $model->getKey()]);
        }

        $index = $prefix.$module.'.'.FormAction::Index->value;
        if (Route::has($index)) {
            return route($index);
        }

        // 连列表页都没有（模块没装 / 路由没注册）→ 回仪表盘，总得有个去处
        return Route::has('admin.dashboard') ? route('admin.dashboard') : url('/admin');
    }

    private function saveMessage($model, string $verb): string
    {
        return $verb === 'created'
            ? __('admin.ui.created_id', ['id' => $model->getKey()])
            : __('admin.ui.updated_id', ['id' => $model->getKey()]);
    }

    // ─────────────── 模块 key ───────────────

    /** 模块 key —— **CRUD 路由名的模块段**（`routeNamePrefix . moduleKey . '.' . action`）；⚠️ 优先用本控制器自己的 `.index` 路由名（`ownRouteNames()`）反推，当前路由名只作兜底。 */
    protected function moduleKey(): string
    {
        if ($this->resolvedModuleKey !== null) {
            return $this->resolvedModuleKey;
        }

        $prefix = $this->routeNamePrefix();

        // ① 控制器自己的 CRUD index 路由（最准）
        foreach ($this->ownRouteNames() as $name) {
            if (str_ends_with($name, '.index') && str_starts_with($name, $prefix)) {
                $key = substr($name, strlen($prefix), -strlen('.index'));

                // ⚠️ 路由名就是 `<前缀>.index`（模块段为空）→ 交给下面的规则
                if ($key !== '') {
                    return $this->resolvedModuleKey = $key;
                }
            }
        }

        // ② 当前路由名（去掉前缀与末段）
        $routeName = request()->route()?->getName();
        if (is_string($routeName) && $routeName !== '' && str_starts_with($routeName, $prefix)) {
            $rest = substr($routeName, strlen($prefix));
            $parts = explode('.', $rest);
            $key = count($parts) > 1 ? implode('.', array_slice($parts, 0, -1)) : $rest;

            if ($key !== '') {
                return $this->resolvedModuleKey = $key;
            }
        }

        // ③ 回落：类名（ArticleController → "article"）
        $class = class_basename(static::class);
        $class = preg_replace('/(CrudController|Controller)$/', '', $class);

        return $this->resolvedModuleKey = strtolower($class);
    }

    /** 挂在**本控制器**上的路由名（每个请求算一次）；⚠️ **不用 `Route::has()`** —— 它查的是 `RouteCollection::$nameList`（按名字查），判不了归属。 */
    private function ownRouteNames(): array
    {
        if ($this->ownRouteNamesCache !== null) {
            return $this->ownRouteNamesCache;
        }

        $names = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uses = $route->getAction('uses');

            if (is_string($uses) && str_contains($uses, '@')) {
                $uses = explode('@', $uses);
            }

            if (! is_array($uses) || ! isset($uses[0])) {
                continue;
            }

            // ⚠️ 路由文件里写 `\Addons\Cms\...\ArchiveController::class` 时，`::class` 会**保留那个开头的反斜杠** → 直接比字符串永远不相等 → 控制器认不出自己的路由。
            if (ltrim((string) $uses[0], '\\') !== static::class) {
                continue;
            }

            if ($name = $route->getName()) {
                $names[] = $name;
            }
        }

        return $this->ownRouteNamesCache = $names;
    }
}
