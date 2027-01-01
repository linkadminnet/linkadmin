<?php

namespace App\Admin\Forms\System;

use App\Admin\Support\Crud\FormAction;
use App\Admin\Support\Crud\HandlesScenario;
use App\Admin\Support\Crud\HasFieldConstraints;
use Illuminate\Foundation\Http\FormRequest;

/** 操作日志请求 —— index 场景（筛选条件全部走 `indexQuery()`，关键字 `q` 由基类归一化到 `search`）+ delete 场景（只有 id）。 */
class OperationLogForm extends FormRequest
{
    use HandlesScenario;
    use HasFieldConstraints;

    /** 只有 index 与 delete 两个场景（delete 由基类的 `validateScenario()` 强制指定）。 */
    public function scenario(): string
    {
        return $this->forcedScenario ?? FormAction::Index->value;
    }

    public function rules(): array
    {
        // ⚠️ 删除场景只有 id —— 基类逐条校验（批量删除会把 ids 拆成一条条单删）。
        if ($this->scenario() === FormAction::Delete->value) {
            return ['id' => 'required|integer|min:1'];
        }

        return [
            'search' => 'nullable|string|max:100',
            // 关键词类型（与 OperationLogController::SEARCH_COLUMNS 同源；空 = 全列模糊搜）
            // ⚠️ 不用 in: 白名单 —— 非法类型一律**忽略**（退回全列搜），不让整个列表 422
            'type' => 'nullable|string|max:32',
            'account_id' => 'nullable|integer',
            'resource' => 'nullable|string|max:64',
            'action' => 'nullable|string|max:64',
            'status' => 'nullable|integer',
            /*
             * 时间范围：只校验「是个字符串」，不用 date 规则 —— 非法条件应该「忽略这个条件」而不是让整个列表 422 / 302；真正的日期校验在 OperationLogController::dateBound()。
             */
            'from' => 'nullable|string|max:32',
            'to' => 'nullable|string|max:32',
            'page' => 'sometimes|integer|min:1',
        ];
    }

    public function normalizeInput(array $input, mixed $currentId = null): array
    {
        if (isset($input['status']) && $input['status'] !== '') {
            $input['status'] = (int) $input['status'];
        }

        return $input;
    }
}
