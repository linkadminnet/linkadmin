<?php

namespace App\Admin\Controllers\User;

use App\Admin\Controllers\Rbac\RuleController as RbacRuleController;

/** 用户规则管理 —— 前台端（web / api）的规则表 `sys_user_rule`（域由路由族决定）；⚠️ 与「权限规则」（{@see RbacRuleController}）是两个独立模块，前台端没有「菜单」概念 → 表单与列表不出现节点类型 / 菜单 / 图标 / 权重。 */
class RuleController extends RbacRuleController
{
    /** 视图路径 —— 用户规则自己的视图目录（不复用「权限规则」那套）；⚠️ 必须显式声明：按类名推导会去找 `admin/user/rule/`（不存在）。 */
    protected ?string $viewPath = 'admin.user_rule';

    /** 列表视图路径 —— 同上。 */
    protected ?string $indexViewPath = 'admin.user_rule.index';

    /** 启用哪些 CRUD action —— ⚠️ **有 `sort`**：前台规则列表同样是树形表，与后台「权限规则」共用 `rule-lib.js` 的拖动手柄（同一层级内换位）。 */
    protected array $actions = ['index', 'create', 'update', 'delete', 'bulk', 'sort'];

    /** 页面级配置 —— 自己的配置键（`rbacUserRule`），前端 `mods/user/rule.js` 只读自己那一份（不与「权限规则」共用）。 */
    protected function pageConfig(): array
    {
        return [
            'rbacUserRule' => $this->ruleGuardConfig(),
        ];
    }
}
