<?php

namespace App\Common\Drivers\Addon;

use App\Common\Services\Log\OperationLogService;
use LinkAdmin\AddonEngine\Contracts\AddonOperationLogger;

/**
 * 插件引擎契约 → 框架操作日志的适配层。
 * 引擎记录的是「插件」这种非 Eloquent 资源 → `target` 恒为 null，契约里也没有 target 参数（不把框架的 Model 基类泄漏进包）。
 */
class OperationLoggerAdapter implements AddonOperationLogger
{
    public function record(
        string $action,
        string $resource,
        array $extra = [],
        bool $status = true,
        ?string $error = null,
    ): void {
        OperationLogService::record($action, $resource, null, $extra, $status, $error);
    }
}
