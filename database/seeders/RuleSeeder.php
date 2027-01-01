<?php

namespace Database\Seeders;

use App\Common\Support\Rbac\BuiltinRuleService;
use Illuminate\Database\Seeder;

/** RBAC 系统级 seed。⚠️ 原内置 `editor` 角色已删（连同 `rbac.editor_rule_names`）—— 需要「只读内容权限」的角色由管理员在后台自建。 */
class RuleSeeder extends Seeder
{
    public function run(): void
    {
        $svc = app(BuiltinRuleService::class);

        // 1. 同步框架规则树（菜单 + 动作权限，parent_id 一次建好）
        $svc->syncRules();

        // 2. 同步内置**角色**（后台侧 · `sys_admin_role`）+ 权限绑定
        $svc->syncRoles();

        // 3. 同步内置**用户组**（前台侧 · `sys_user_group`）—— 与后台角色是两套体系，各建各的。
        //    ⚠️ 别调 `syncRoleGroups()` —— 该方法早已不存在，每次 `db:seed` 都会抛「undefined method」，全新安装走不完。
        $svc->syncGroups();
    }
}
