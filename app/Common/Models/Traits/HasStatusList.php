<?php

namespace App\Common\Models\Traits;

/**
 * 「启用 / 停用」状态下拉选项。⚠️ `CrudController` 用 `method_exists($modelClass, 'statusList')` 探测它 —— 方法名是后台状态列的契约，别随便改。
 */
trait HasStatusList
{
    /** 状态下拉选项 [值 => 文案]。 */
    public static function statusList(): array
    {
        return [1 => __('common.region.enabled'), 0 => __('common.user.disabled')];
    }
}
