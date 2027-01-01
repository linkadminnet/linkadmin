<?php

namespace App\Common\Models;

/**
 * 后台权限规则模型。表 `sys_admin_rule`。⚠️ `guard` = `admin` 或其它自定义端；前台侧的规则在 `sys_user_rule`（见 {@see UserRule}）；`name` 是 path-style。
 */
class AdminRule extends BaseRule
{
    protected $table = 'sys_admin_rule';

    /** 后台规则**多一整套菜单字段**（菜单节点才有意义）。 */
    protected $fillable = [
        'parent_id',
        'name',
        'title',
        'title_i18n',
        'guard',
        'condition',
        'note',
        'is_menu',
        'status',
        'is_expand',
        'menu_icon',
        'menu_route',
        'menu_url',
        'sort',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'parent_id' => 'integer',
        'is_menu' => 'boolean',
        'status' => 'boolean',
        'is_expand' => 'boolean',
        'title_i18n' => 'array',
        'sort' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public static function labels(): array
    {
        return array_merge(parent::labels(), [
            'is_menu' => __('common.administrator.menu_node'),
            'is_expand' => __('common.rbac.expand'),
            'menu_icon' => __('common.administrator.icon'),
            'menu_route' => __('common.rbac.route'),
            'menu_url' => 'URL',
        ]);
    }

    /** @return array<int, string> */
    public static function treeColumns(): array
    {
        return array_merge(parent::treeColumns(), ['is_menu', 'is_expand', 'menu_icon']);
    }
}
