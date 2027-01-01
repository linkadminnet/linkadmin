<?php

namespace App\Admin\Forms\System;

use App\Admin\Support\Crud\FormAction;
use App\Admin\Support\Crud\HandlesScenario;
use App\Admin\Support\Crud\HasFieldConstraints;
use App\Common\Models\Region;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * 行政区划请求 —— 单一 FormRequest，4 场景分支。
 * ⚠️ 类型归一化放 normalizeInput()，不用 `CrudController::beforeSave` —— 那个钩子在基类里没被调用，靠它会静默失效。
 */
class RegionForm extends FormRequest
{
    use HandlesScenario;
    use HasFieldConstraints;

    /**
     * 当前记录 id（编辑态）—— 基类 validateScenario 用 `new ()` 跳过容器，FormRequest 没绑路由 → 靠 normalizeInput() 注入。
     * 用途：unique 规则排除自身（否则改区划代码时会被自己挡住）。
     */
    protected ?int $currentId = null;

    /**
     * 本次提交的父级 id —— ⚠️ **不能从请求里读**（`new ()` 出来的 FormRequest 没绑请求 → input() 恒空），靠 normalizeInput() 记下来；rules() 在它之后跑。
     */
    protected ?int $parentId = null;

    public function rules(): array
    {
        if ($this->scenario() === FormAction::Index->value) {
            return [
                'search' => 'nullable|string|max:100',
                'level' => 'nullable|string',
                'status' => 'nullable|integer',
                'page' => 'sometimes|integer|min:1',
                // ⚠️ 级联筛选（省 → 市 → 区 整组算一个输入）**必须在这里声明**，否则 `Validator::validate()` 只返回「有规则的字段」→ 该参数被整条丢掉 → 前端发了 ?region_id= 服务端当没这回事（筛选永远不生效）
                'region_id' => 'nullable|integer|min:1',
            ];
        }

        if ($this->scenario() === FormAction::Delete->value) {
            return ['id' => 'required|integer|min:1'];
        }

        $required = $this->isCreate() ? 'required' : 'sometimes';

        // 区划编号唯一（sys_region.code 上有 unique 索引）—— 重复时直接 INSERT 抛 SQL 异常（整页 500，看不出哪个字段重了）→ 提前拦下给可读提示；编辑态排除自身。
        $unique = Rule::unique(Region::tableName(), 'code');
        if ($this->currentId !== null) {
            $unique = $unique->ignore($this->currentId);
        }

        return [
            'code' => [$required, 'string', 'max:12', $unique],
            'name' => [$required, 'string', 'max:64'],
            // ★ 级别**由父级决定**（只能是父级之下的等级；顶级只能是「省」）—— 前端已联动，这里再兜一道底；⚠️ 必须**摊平**（Rule::in 是规则对象，不能再套一层数组 → 会被当成「隐式规则 + 参数」）。
            'level' => array_merge([$required, 'string'], $this->levelRule()),
            'parent_id' => ['nullable', 'integer', 'min:0'],
            // 权重：排序按 weight 倒序（大的在前）—— 只影响展示顺序，不参与拖动排序。
            'weight' => ['nullable', 'integer', 'min:0'],
            'status' => [$required, 'boolean'],
        ];
    }

    /** 级别取值范围 —— **父级之下的所有等级**（父级是省 → 市 / 区 / 街道）；没有父级 = 「省」或「市」（直辖市）；⚠️ 父级不存在 / 父级是街道（下面没有等级）→ 取值范围为空 → 任何取值都过不了（而不是放行一个错的级别）。 */
    protected function levelRule(): array
    {
        $parentId = (int) ($this->parentId ?? 0);

        if ($parentId <= 0) {
            return [Rule::in(['province', 'city'])];
        }

        $parentLevel = Region::query()->where('id', $parentId)->value('level');
        if (! is_string($parentLevel)) {
            return [Rule::in([])];
        }

        return [Rule::in(Region::levelsBelow($parentLevel))];
    }

    /** 输入归一化（基类 validateScenario 在跑校验前调用）—— select 提交的 '0' / '1' 字符串转成真 int，让 status 在取消勾选时不整条丢失。 */
    public function normalizeInput(array $input, mixed $currentId = null): array
    {
        $this->currentId = $currentId !== null ? (int) $currentId : null;

        if ($this->scenario() === FormAction::Index->value
            || $this->scenario() === FormAction::Delete->value) {
            return $input;
        }

        $this->parentId = (int) ($input['parent_id'] ?? 0);

        if (array_key_exists('status', $input)) {
            $input['status'] = (int) filter_var($input['status'], FILTER_VALIDATE_BOOLEAN);
        }

        foreach (['weight', 'parent_id'] as $intField) {
            if (isset($input[$intField]) && $input[$intField] !== '') {
                $input[$intField] = (int) $input[$intField];
            }
        }

        // sys_region.parent_id 是 NOT NULL 且没有 DB 默认值 —— 顶级(省)必须显式写 0；表单里「父级」留空是合法输入，这里兜成 0
        if (! array_key_exists('parent_id', $input) || $input['parent_id'] === null) {
            $input['parent_id'] = 0;
        }

        // ★ weight 同样兜 0（「地区不能新增」的真凶）：`sys_region.weight` 是 NOT NULL，DB 的 default 0 只在「不写这一列」时生效；normalizeInput 显式写成 null → INSERT 显式传 NULL → MySQL strict 模式 1048 → 整条新增失败
        if (! array_key_exists('weight', $input) || $input['weight'] === null) {
            $input['weight'] = 0;
        }

        return $input;
    }

    public function messages(): array
    {
        return [
            'code.required' => __('admin.common.fill_region_number'),
            'code.max' => __('admin.common.region_number_most_12_characters'),
            'code.unique' => __('admin.common.region_number_exists'),
            'name.required' => __('admin.user.fill_name'),
            'name.max' => __('admin.common.name_most_64_characters'),
            'level.required' => __('admin.common.select_level'),
            'level.in' => __('admin.common.level_allowed_selected_parent_top_level'),
        ];
    }

    public function attributes(): array
    {
        return Region::labels();
    }
}
