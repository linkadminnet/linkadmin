<?php

namespace App\Common\Support\Rbac;

use App\Common\Support\Area\AreaRegistry;

/**
 * Guard 选项（值 → 显示名）。
 * ⚠️ 显示名暂用端名原值（guard 是技术标识，不是面向用户的词）；取值集合 = 已注册的端（{@see AreaRegistry}）→ 插件声明的端自动出现在下拉里。
 */
class GuardOptions
{
    /**
     * guard → 显示名。
     *
     * @return array<string,string>
     */
    public static function map(): array
    {
        $map = [];

        foreach (array_keys(AreaRegistry::all()) as $area) {
            $map[$area] = $area;
        }

        return $map;
    }
}
