<?php

namespace App\Admin\Models;

use App\Admin\Models\Traits\RegistersRuleHooks;
use App\Common\Models\UserGroup;
use App\Common\Models\UserRule as CommonUserRule;

/**
 * 前台权限规则模型 —— `sys_user_rule` 的后台 CRUD 视图；规则表按身份域拆开（后台侧见 {@see AdminRule}）；⚠️ 两者的删除守卫查的授权单元不同：后台侧查角色，前台侧查用户组。
 */
class UserRule extends CommonUserRule
{
    use RegistersRuleHooks;

    protected static function booted(): void
    {
        parent::booted();

        static::registerRuleHooks(UserGroup::class, 'admin.common.rule_referenced_by_group', 'group');
    }
}
