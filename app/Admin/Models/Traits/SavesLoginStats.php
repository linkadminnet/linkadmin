<?php

namespace App\Admin\Models\Traits;

use App\Common\Models\UserLoginStat;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * 登录次数统计（非主表列）的落库助手 —— 管理员 / 用户两个模型共用。
 * ⚠️ 模型侧落库：`fill()` 摘下、`saved` 事件里写 → 与主表落库同处一个事务。
 */
trait SavesLoginStats
{
    /** 本次提交带来的登录次数统计（列名 => 值）；null = 本次提交没有这些字段。 */
    protected ?array $loginStatSelection = null;

    /** 从表单数据里摘出「登录次数统计」—— 它们不是主表列，留在属性里会被 `fill()` 当未知属性丢掉。 */
    protected function captureLoginStats(array $attributes): void
    {
        $cols = [];

        foreach (UserLoginStat::FIELD_MAP as $field => $column) {
            if (array_key_exists($field, $attributes)) {
                $cols[$column] = max(0, (int) $attributes[$field]);
            }
        }

        $this->loginStatSelection = $cols === [] ? null : $cols;
    }

    /** 写登录次数统计；⚠️ 只写表单里真改了的字段 —— `normalizeInput()` 已按 `<field>_orig` 过滤。 */
    protected function writeLoginStats(): void
    {
        if ($this->loginStatSelection === null) {
            return;
        }

        try {
            $this->writeLoginStatRow($this->loginStatSelection);
        } catch (\Throwable $e) {
            Log::error('login stat save failed: '.$e->getMessage());

            throw ValidationException::withMessages([
                'login_count_total' => __('admin.ui.failed_save_login_failure_statistics'),
            ]);
        }
    }

    /** 落库动作 —— 用户 / 管理员各写各的表。 */
    abstract protected function writeLoginStatRow(array $columns): void;
}
