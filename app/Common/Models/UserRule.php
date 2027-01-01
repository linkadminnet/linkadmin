<?php

namespace App\Common\Models;

/**
 * 前台权限规则模型。表 `sys_user_rule`。
 * ⚠️ 前台侧（`web` / `api` 端）只有能力规则 —— 没有菜单字段（`is_menu` / `is_expand` / `menu_icon` …）。
 */
class UserRule extends BaseRule
{
    protected $table = 'sys_user_rule';
}
