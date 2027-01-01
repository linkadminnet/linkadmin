<?php

namespace App\Common\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Auditable —— 自动填审计列。
 * ⚠️ 列名按身份域分：`created_aid`/`updated_aid` → 管理员 id，`created_uid`/`updated_uid` → 用户 id，`created_by`/`updated_by` → 两者皆可（双身份域表）；判据 = 表里真有的那一对列（不存在就跳过），且本 trait 只管 `*_by`/`*_aid`/`*_uid` 列，`created_at`/`updated_at` 仍由 Eloquent 负责。
 */
trait Auditable
{
    /**
     * 表 → 列是否存在（进程内缓存，避免每次写入都查 information_schema）。
     *
     * @var array<string, bool>
     */
    protected static array $auditColumnCache = [];

    /** 注册审计事件。 */
    public static function bootAuditable(): void
    {
        static::creating(function (Model $model): void {
            $model->applyAuditActor('creating');
        });

        static::updating(function (Model $model): void {
            $model->applyAuditActor('updating');
        });
    }

    /**
     * 写审计列 —— 列不存在就跳过。
     *
     * @param  string  $event  `creating` / `updating`
     */
    protected function applyAuditActor(string $event): void
    {
        $actor = $this->auditActor();

        if ($actor === null) {
            // 没有登录态（CLI / 队列 / 定时任务）→ 留 NULL（= 操作人未知）
            return;
        }

        [$createdColumn, $updatedColumn, $actorId] = $actor;

        if ($event === 'creating') {
            // ⚠️ 不覆盖已有值 —— 种子 / 导入常常显式指定「这条是某人建的」（例：`$doc->created_by = 1;`），覆盖成当前登录用户就把那份数据改错了。
            foreach ([$createdColumn, $updatedColumn] as $column) {
                if (! $this->hasAuditColumn($column)) {
                    continue;
                }
                if ($this->getAttribute($column) !== null) {
                    continue;
                }
                $this->forceFill([$column => $actorId]);
            }

            return;
        }

        // updating：本次修改的操作人 —— 总是覆盖（哪怕上一条也是他）
        if ($this->hasAuditColumn($updatedColumn)) {
            $this->forceFill([$updatedColumn => $actorId]);
        }
    }

    /**
     * 这张表的审计列 + 操作人 id。
     * ⚠️ 按列名反推身份域：`created_aid` → 管理员 id · `created_uid` → 用户 id · `created_by` → 当前身份域 id。
     *
     * @return array{0:string,1:string,2:int}|null 没有审计列 / 没有登录态 → null
     */
    protected function auditActor(): ?array
    {
        if ($this->hasAuditColumn('created_aid')) {
            $actorId = admin_user_id();
            $columns = ['created_aid', 'updated_aid'];
        } elseif ($this->hasAuditColumn('created_uid')) {
            $actorId = web_user_id() ?? api_user_id();
            $columns = ['created_uid', 'updated_uid'];
        } elseif ($this->hasAuditColumn('created_by')) {
            $actorId = $this->currentAuditorId();
            $columns = ['created_by', 'updated_by'];
        } else {
            return null;
        }

        if ($actorId === null || $actorId <= 0) {
            return null;
        }

        return [$columns[0], $columns[1], $actorId];
    }

    /**
     * 当前身份域的操作人 id（双身份域表 = `created_by` / `updated_by` 用这个）。
     * ⚠️ 顺序有讲究：后台请求登录的是 `admin` guard，前台是 `web`，API 是 Bearer token —— 三者互不共享登录态。
     */
    protected function currentAuditorId(): ?int
    {
        return current_user_id();
    }

    /** 这张表有没有这个审计列（进程内缓存）。 */
    protected function hasAuditColumn(string $column): bool
    {
        $table = $this->getTable();
        $key = $table.'.'.$column;

        if (! array_key_exists($key, static::$auditColumnCache)) {
            try {
                static::$auditColumnCache[$key] = Schema::hasColumn($table, $column);
            } catch (\Throwable) {
                // 连不上库（迁移期 / 单元测试）→ 当作「没有」，不写属性
                static::$auditColumnCache[$key] = false;
            }
        }

        return static::$auditColumnCache[$key];
    }
}
