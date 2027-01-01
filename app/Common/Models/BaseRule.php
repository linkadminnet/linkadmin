<?php

namespace App\Common\Models;

use App\Common\Models\Traits\HasStatusList;
use App\Common\Traits\HasSortById;
use App\Common\Traits\SerializesDateTimes;

/**
 * 权限规则模型的公共骨架（后台 `sys_admin_rule` / 前台 `sys_user_rule` 共用）。⚠️ 两张表列结构不同：后台规则带菜单字段，前台规则只有能力规则（无菜单字段）→ 菜单字段在 `AdminRule` 子类里声明。
 */
abstract class BaseRule extends BaseModel
{
    use HasStatusList;
    use HasSortById;
    use SerializesDateTimes;

    public $timestamps = true;

    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = 'updated_at';

    protected $fillable = [
        'parent_id',
        'name',
        'title',
        'title_i18n',
        'guard',
        'condition',
        'note',
        'status',
        'sort',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'parent_id' => 'integer',
        'status' => 'boolean',
        'title_i18n' => 'array',
        'sort' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /** CRUD-MODULE-PATTERN：字段中文 label（`<x-form.field>` 经 FormData 自动取）。 */
    public static function labels(): array
    {
        return [
            'name' => __('common.rbac.route'),
            'title' => __('common.user.name'),
            // 「节点类型」是 view-only 字段（表里只有 is_menu）—— label 必须给，否则下拉没有标题、与 Guard 那一栏对不齐。
            'type' => __('common.common.node_type'),
            'guard' => 'Guard',
            'parent_id' => __('common.rbac.parent_node'),
            // 「说明」改名「备注」—— 它就是一句备注，不是说明书。
            'note' => __('common.common.remark'),
            'owner' => __('common.common.ownership'),
            'status' => __('common.administrator.status'),
        ];
    }

    /** 「展开」枚举 —— 只对顶级菜单节点有意义（其二级菜单在侧栏按一级平铺）。 */
    public static function expandList(): array
    {
        return [1 => __('common.common.expanded_second_level_items_flattened'), 0 => __('common.common.expanded')];
    }

    /**
     * 构树要取的列 —— 按表路由（前台规则表没有菜单字段，多取会报 Unknown column）。
     *
     * @return array<int, string>
     */
    public static function treeColumns(): array
    {
        return ['id', 'parent_id', 'name', 'title', 'guard', 'note', 'status', 'sort'];
    }
}
