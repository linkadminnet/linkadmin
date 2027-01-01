<?php

namespace App\Admin\Models;

use App\Admin\Controllers\System\OperationLogController;
use App\Common\Models\AuditLog as CommonAuditLog;

/**
 * 后台操作日志模型 —— `sys_audit_log` 的后台 CRUD 视图；⚠️ 不能挂「写库后记一条审计」的事件（append-only，会自递归）。
 *
 * @see OperationLogController
 */
class AuditLog extends CommonAuditLog {}
