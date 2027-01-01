<?php

namespace App\Common\Support\Schema;

use Illuminate\Database\ConnectionResolverInterface;

/**
 * 迁移台账（`sys_migration`）—— 旧表名 `sys_migrations` 的**一次性自愈**。
 * ⚠️ 必须在台账被第一次读取之前做物理改名 —— 台账表不存在时 `MigrateCommand` 会先建一张空表 → `getRan()` 判空 → 整条迁移链被当成「未执行」全部重跑。
 */
class MigrationLedger
{
    /** 旧台账表名 → 新台账表名。 */
    public const LEGACY_TABLE = 'sys_migrations';

    /**
     * 旧台账表存在而新表不存在 → 改名（数据、批次号全保留）。
     * ⚠️ 改名失败直接抛异常（不吞）—— 吞掉的话 Laravel 会建一张空台账 → 迁移链重跑；但「库连不上」不是改名失败 → 跳过（这条回调在 `migration.repository` 被解析那一刻就跑，任何 artisan 命令都会走到这里）。
     */
    public static function renameLegacyTable(ConnectionResolverInterface $db, ?string $table): void
    {
        if (! $table || $table === self::LEGACY_TABLE) {
            return;
        }

        $connection = $db->connection();

        // 库不可用（连不上 / 库不存在 / 账号密码错）→ 无从谈起改名 → 跳过；
        // 后面真正要跑迁移的命令会自己报更清楚的错。
        try {
            $connection->getPdo();
        } catch (\Throwable) {
            return;
        }

        $schema = $connection->getSchemaBuilder();

        if ($schema->hasTable($table) || ! $schema->hasTable(self::LEGACY_TABLE)) {
            return;
        }

        $connection->statement('RENAME TABLE `'.self::LEGACY_TABLE.'` TO `'.$table.'`');
    }
}
