<?php

namespace App\Common\Models;

use App\Common\Traits\SerializesDateTimes;

/**
 * 管理员 ↔ 角色关联模型。表 `sys_admin_role_assign`。
 * ⚠️ `admin_id` 关联 `sys_admin.id`（不是 `sys_user.id`）；`created_aid` 记的是管理员 id。
 */
class AdminRoleAssign extends BaseModel
{
    use SerializesDateTimes;

    protected $table = 'sys_admin_role_assign';

    protected $primaryKey = 'id';

    public $incrementing = true;

    public $timestamps = true;

    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = null;

    protected $fillable = [
        'admin_id',
        'role_id',
        'created_aid',
        'created_at',
    ];

    protected $casts = [
        'admin_id' => 'integer',
        'role_id' => 'integer',
        'created_aid' => 'integer',
        'created_at' => 'datetime',
    ];
}
