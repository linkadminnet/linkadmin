<?php

namespace App\Common\Services\Log;

use App\Common\Models\Admin;
use App\Common\Models\AuditLog;
use App\Common\Models\User;
use App\Common\Services\Auth\AuthLinkService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/** 操作日志写入服务 —— 自动从 `AuthLinkService::activeUser()` + `request()` 抓 user/IP/UA/method/path/route。 */
class OperationLogService
{
    /** 记录被临时关掉的深度（`withoutRecording()` 用；0 = 没关）。 */
    protected static int $suppressed = 0;

    /**
     * 这段代码里**模型自己的审计钩子不要记**（调用方自己记一条带上下文的）。
     * ⚠️ 用计数而不是布尔 —— 嵌套调用不会互相误解开。
     */
    public static function withoutRecording(callable $callback): mixed
    {
        self::$suppressed++;
        try {
            return $callback();
        } finally {
            self::$suppressed--;
        }
    }

    /** 记录一条操作日志。
     * @param  array  $extra  `method_extra` 字段 + 也可含 `'label'` 作 `target_label` override
     * @param  bool  $status  true=成功 / false=失败
     * @param  string|null  $error  失败时的错误消息（异常第一行）
     */
    public static function record(
        string $action,
        string $resource,
        ?Model $target = null,
        array $extra = [],
        bool $status = true,
        ?string $error = null
    ): void {
        if (self::$suppressed > 0) {
            return;
        }

        try {
            // admin 操作是写操作主流来源；两 guard 拆开后默认 = web，admin-only 登录时会取到 null，故显式走 activeUser()。
            $user = app(AuthLinkService::class)->activeUser();
            $request = request();

            $labelOverride = $extra['label'] ?? null;
            unset($extra['label']);

            // RBAC：当前用户持有的 role + permission 名字快照
            $roleKeys = [];
            $permissionKeys = [];
            if ($user && method_exists($user, 'getRoleNames')) {
                try {
                    $roleKeys = $user->getRoleNames()->values()->all();
                } catch (\Throwable $e) {
                }
            } elseif ($user && method_exists($user, 'getGroupNames')) {
                // ⚠️ 前台用户挂的是**用户组** —— 没有角色，只有组
                try {
                    $roleKeys = $user->getGroupNames()->values()->all();
                } catch (\Throwable $e) {
                }
            }
            if ($user && method_exists($user, 'getAllPermissions')) {
                try {
                    $permissionKeys = $user->getAllPermissions()->pluck('name')->all();
                } catch (\Throwable $e) {
                }
            }

            $attrs = [
                'account_id' => $user?->id,
                // ⚠️ **主体类型** —— 后台操作记的是管理员 id、前台记的是用户 id，两套 id 空间独立 → 必须能分辨这一行属于哪一域。
                'account_type' => $user instanceof Admin ? 'admin' : 'user',
                'account_name' => self::displayNameOf($user),
                'account_email' => $user?->email,
                'role_keys' => $roleKeys ?: null,
                'permission_keys' => $permissionKeys ?: null,
                'action' => $action,
                'resource' => $resource,
                'target_type' => $target ? get_class($target) : null,
                'target_id' => $target?->getKey() ?? ($extra['id'] ?? null),
                'target_label' => $labelOverride ?? self::labelOf($target),
                'method' => $request->method(),
                'path' => substr($request->path(), 0, 255),
                'route_name' => optional($request->route())->getName(),
                'ip' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 255),
                'method_extra' => $extra ?: null,
                'status' => $status ? 1 : 0,
                'error_message' => $error ? self::trimError($error) : null,
                /* ⚠️ 框架表的 created_at 是 **datetime**（插件表才是 int unix 秒）→ 直接传 Carbon。 */
                'created_at' => now(),
            ];

            AuditLog::query()->create($attrs);
        } catch (\Throwable $e) {
            // 操作日志写入失败不能让业务崩；记录到 laravel.log 让运维能追
            try {
                Log::error('OperationLog::record failed: '.$e->getMessage(), [
                    'action' => $action,
                    'resource' => $resource,
                ]);
            } catch (\Throwable) {
            }
        }
    }

    /**
     * 操作人展示名（写进 account_name 快照列，varchar(100)）。
     * ⚠️ 不能取 `$user?->name` —— `sys_user` **没有 name 列**（只有 username / nickname / email）→ 恒为 null → 后台「操作用户」列整列空白。
     */
    private static function displayNameOf(?Model $user): ?string
    {
        if ($user === null) {
            return null;
        }
        foreach (['nickname', 'username'] as $field) {
            $value = $user->{$field};
            if (is_string($value) && trim($value) !== '') {
                return substr(trim($value), 0, 100);
            }
        }

        return null;
    }

    /** 目标对象的可读标签：优先 name/title/email/key，否则 `(id:N)`。 */
    private static function labelOf(?Model $target): ?string
    {
        if ($target === null) {
            return null;
        }
        foreach (['name', 'title', 'email', 'key', 'label'] as $field) {
            if (isset($target->{$field}) && $target->{$field}) {
                return substr((string) $target->{$field}, 0, 255);
            }
        }

        return '(id:'.$target->getKey().')';
    }

    /** 异常消息只取第一行 + 截断 500。 */
    private static function trimError(string $msg): string
    {
        return substr((string) strtok($msg, "\n"), 0, 500);
    }
}
