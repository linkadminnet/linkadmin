<?php

namespace App\Admin\Controllers\System;

use App\Admin\Forms\System\RegionForm;
use App\Admin\Models\Region;
use App\Admin\Support\Crud\CrudController;
use App\Common\Http\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** 地区管理 —— CRUD-MODULE-PATTERN（FormCrud）；省 / 市 / 区 / 街道行政区划数据（表 `sys_region`）。 */
class RegionController extends CrudController
{
    /** @var class-string<Model> */
    protected string $modelClass = Region::class;

    /** @var class-string<FormRequest> */
    protected string $formClass = RegionForm::class;

    protected int $perPage = 20;

    /**
     * 启用哪些 CRUD action —— ⚠️ **没有 `sort`**：地区列表不拖动排序，顺序由「权重」列决定（weight 倒序、id 兜底）。
     */
    protected array $actions = ['index', 'create', 'update', 'delete', 'bulk'];

    /**
     * 级联筛选的参数名（省 → 市 → 区 整组算一个输入）；⚠️ 与视图里的 `data-crud-cascade-param` 必须逐字一致。
     */
    public const CASCADE_PARAM = 'region_id';

    /** 列表 eager load parent（列表要显示 parent_name，避免 N+1）。 */
    protected function indexQuery(array $data): Builder
    {
        $q = Region::query()->with('parent:id,name');

        if (! empty($data['search'])) {
            $s = $data['search'];
            $q->where(function (Builder $x) use ($s) {
                $x->where('name', 'like', "%{$s}%")
                    ->orWhere('code', 'like', "%{$s}%");
            });
        }

        if (! empty($data['level'])) {
            $q->where('level', $data['level']);
        }

        if (isset($data['status']) && $data['status'] !== '' && $data['status'] !== null) {
            $q->where('status', (int) $data['status']);
        }

        /* ⚠️ 级联筛选（省 / 市 / 区）—— 选了哪一级就筛它的**全部下级**，选中的那一个自己不再出现在列表里；⚠️ 走 id 白名单（`whereIn`）而不是拼 parent_id 条件 —— MySQL 5.7 没有递归 CTE。 */
        $regionId = (int) ($data[self::CASCADE_PARAM] ?? 0);
        if ($regionId > 0) {
            $q->whereIn('id', Region::descendantIds($regionId));
        }

        /* ⚠️ 先按权重倒序（大的在前）再按 id —— 权重相同时按建行顺序兜底，排序稳定。 */
        return $q->orderByDesc('weight')->orderBy('id');
    }

    /**
     * 级联筛选的候选项 —— `GET /admin/region/options?parent_id=<id>&level=<level>`。⚠️ `parent_id` 省略或传 0 = 取**顶级**（省 / 直辖市），给了 = 取它的直接下级；只回**启用**的地区。
     *
     * @return array<int,array{id:int,name:string,code:string,level:string}>
     */
    public function options(Request $request): JsonResponse
    {
        $parentId = (int) $request->query('parent_id', 0);
        $level = trim((string) $request->query('level', ''));

        $q = Region::query()->where('status', true);

        if ($parentId > 0) {
            $q->where('parent_id', $parentId);
        } else {
            $q->where('parent_id', 0);
        }

        if ($level !== '') {
            $q->where('level', $level);
        }

        $items = $q->orderBy('code')->get(['id', 'name', 'code', 'level'])
            ->map(fn (Region $r) => [
                'id' => (int) $r->id,
                'name' => (string) $r->name,
                'code' => (string) $r->code,
                'level' => (string) $r->level,
            ])->all();

        return ApiResponse::success($items);
    }

    /**
     * 地区选择器组件的数据源 —— `GET /admin/region/tree`。⚠️ **一个端点两种用法**：`?parent_id=0` → **顶级**列表；`?parent_id=<id>` → 直接子级（懒加载）；`?code=` / `?id=` → 到该节点的**整条链**（把存下来的值还原成显示文本）；只回**启用**的地区。
     *
     * @return array<int,array{id:int,name:string,code:string,level:string}>
     */
    public function tree(Request $request): JsonResponse
    {
        return ApiResponse::success(Region::pickerPayload(
            (string) $request->query('code', ''),
            (int) $request->query('id', 0),
            (int) $request->query('parent_id', 0)
        ));
    }

    /**
     * 表单页视图变量 —— level / parent_id / status 的下拉选项（create + update 共用）；⚠️ **自己往 view 里写**（基类不再代劳）。
     */
    protected function renderForm(Request $request, $model, string $viewKind): View
    {
        $this->view->withMany([
            'levelOptions' => Region::levelList(),
            // ⚠️ 父级候选要**剔除自身**（编辑态）—— 否则能把自己挂成自己的父级。
            'parentIdOptions' => Region::parentCandidates($model?->getKey()),
            'statusOptions' => Region::statusList(),
        ]);

        return parent::renderForm($request, $model, $viewKind);
    }
}
