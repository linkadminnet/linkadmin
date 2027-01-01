<?php

namespace App\Common\Support\Rbac;

use App\Common\Models\AdminRule;
use App\Common\Models\UserRule;
use LinkAdmin\AddonEngine\Contracts\AddonRuleInspector;

/**
 * 规则**只读**查询 —— 引擎体检（`ext:doctor`）问它「库里有哪些规则名」「这条是不是框架核心菜单」；⚠️ 引擎包不认 `App\` 命名空间 → 查表 / 判命名规范只能由宿主回答；两张规则表都要查。
 */
class RuleInspector implements AddonRuleInspector
{
    /**
     * 库里**全部规则名**（两张规则表的 `name` union）；⚠️ 表没迁移 / DB 不可用 → 跳过那张表（不抛异常；体检不该因为缺表而中断）。
     *
     * @return array<int, string>
     */
    public function ruleNames(): array
    {
        $names = [];

        foreach ([AdminRule::class, UserRule::class] as $model) {
            try {
                $names = array_merge($names, $model::query()->pluck('name')->all());
            } catch (\Throwable $e) {
                // 表没迁移 / DB 不可用 → 跳过这张表
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * 是不是**框架核心菜单规则**（`admin.<资源>.menu`）—— 判据在 {@see RuleNaming}；⚠️ 插件规则（`admin.addon.<x>.…`）不算框架核心菜单。
     */
    public function isFrameworkMenuRule(string $ruleName): bool
    {
        return RuleNaming::isFrameworkMenuName($ruleName);
    }
}
