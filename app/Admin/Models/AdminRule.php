<?php

namespace App\Admin\Models;

use App\Admin\Models\Traits\RegistersRuleHooks;
use App\Common\Models\AdminRole;
use App\Common\Models\AdminRule as CommonAuthRule;

/** 后台权限规则模型 —— `sys_admin_rule` 的后台 CRUD 视图；⚠️ 插件规则同步（`RuleRegistrar`）走 Common 版 —— 引擎写规则不该产生后台审计日志。 */
class AdminRule extends CommonAuthRule
{
    use RegistersRuleHooks;

    protected static function booted(): void
    {
        parent::booted();

        static::registerRuleHooks(AdminRole::class, 'admin.common.rule_referenced_role_role_remove_role', 'role');
    }
}
