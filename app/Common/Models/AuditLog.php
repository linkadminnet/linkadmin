<?php

namespace App\Common\Models;

use App\Common\Services\Log\OperationLogLabels;
use App\Common\Traits\SerializesDateTimes;

/**
 * 后台操作日志（append-only），由 `OperationLogService::record()` 集中写。类名对齐表名 `sys_audit_log`。
 */
class AuditLog extends BaseModel
{
    use SerializesDateTimes;

    protected $table = 'sys_audit_log';

    /** 主体类型 = 前台用户。 */
    public const ACCOUNT_USER = 'user';

    /** 主体类型 = 后台管理员。 */
    public const ACCOUNT_ADMIN = 'admin';

    /**
     * 序列化成 JSON 时附带动作 / 资源的语义化文字。
     * ⚠️ 库里存的是机器码（action=create / resource=users）→ 直接给前端就是内部口径。
     */
    protected $appends = ['action_label', 'resource_label'];

    // append-only：只维护 created_at，不要 updated_at
    public $timestamps = false;

    /**
     * 时间戳口径：datetime（框架表口径，插件表才是 int unix 秒）。
     * ⚠️ `$fillable` 里必须带 created_at —— `$timestamps=false` 不自动补，漏了它传入的时间会被 mass-assignment 静默丢弃。
     */
    protected $fillable = [
        'account_id',
        'account_type',
        'account_name',
        'account_email',
        'role_keys',
        'permission_keys',
        'action',
        'resource',
        'target_type',
        'target_id',
        'target_label',
        'method',
        'path',
        'route_name',
        'ip',
        'user_agent',
        'method_extra',
        'status',
        'error_message',
        'created_at',
    ];

    protected $casts = [
        'method_extra' => 'array',
        'role_keys' => 'array',
        'permission_keys' => 'array',
        'status' => 'boolean',
        'created_at' => 'datetime',
    ];

    /**
     * 动作的语义化文字；未知码返回 null（前端回落到机器码，别显示空白）。
     * ⚠️ `method_extra.action` 是次级动作（如拖动排序记的 'sort'）—— 比主动作更具体，优先用它。
     */
    public function getActionLabelAttribute(): ?string
    {
        $sub = $this->method_extra['action'] ?? null;

        return OperationLogLabels::actionLabel($this->action, is_string($sub) ? $sub : null);
    }

    /** 资源的语义化文字；未知码返回 null。 */
    public function getResourceLabelAttribute(): ?string
    {
        return OperationLogLabels::resourceLabel($this->resource);
    }
}
