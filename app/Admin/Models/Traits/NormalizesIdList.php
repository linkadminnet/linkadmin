<?php

namespace App\Admin\Models\Traits;

/** id 列表归一化 —— 表单给的「一组 id」的统一入口。 */
trait NormalizesIdList
{
    /**
     * @param  mixed  $raw  表单传来的原始值（数组 / 逗号串 / 单值）
     * @return array<int, int>
     */
    protected function normalizeIdList(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = $raw === '' ? [] : explode(',', $raw);
        }

        if (! is_array($raw)) {
            $raw = [$raw];
        }

        $ids = [];
        foreach ($raw as $value) {
            $id = (int) $value;
            if ($id > 0) {
                $ids[$id] = true;
            }
        }

        return array_keys($ids);
    }
}
