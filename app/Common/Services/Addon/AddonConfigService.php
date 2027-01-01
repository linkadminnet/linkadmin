<?php

namespace App\Common\Services\Addon;

use App\Common\Models\AddonConfig;
use App\Common\Services\Config\ConfigBaking;
use App\Common\Services\Config\TableSnapshot;
use Illuminate\Support\Facades\DB;
use LinkAdmin\AddonEngine\Engine\AddonConfigDefinition;
use LinkAdmin\AddonEngine\Engine\AddonManager;

/**
 * 插件配置 service —— facade-style 静态门面，镜像 `SettingsService` 形状。
 * ⚠️ **没有「按插件+键取一个值」的方法** —— 读值统一走 `addon_config()` / `addon_configs()`（`AddonConfigReader`），按插件 `config.php` 的字段类型 cast。
 */
class AddonConfigService
{
    private const CACHE_TTL = 1800;

    /** 整表快照的缓存键前缀（**按数据库分桶**，见 `TableSnapshot::cacheKey()`）。 */
    private const SNAPSHOT_PREFIX = 'addon-config:snapshot:v1';

    /**
     * 读一个 addon 的字段类型 —— **来自插件的 `config.php`**（字段定义的唯一真源）。
     * ⚠️ 表里不再存 type 列 → 类型只能从文件取；插件没装 / 没有 config.php → 空数组（读侧走启发式 cast）。
     *
     * @return array<string, string> key => type
     */
    public static function getTypes(string $addon): array
    {
        try {
            return AddonConfigDefinition::parse(app(AddonManager::class)->path($addon))->types();
        } catch (\Throwable) {
            return [];
        }
    }

    /** 读一个 addon 的全部配置**值**（字段定义在插件的 `config.php` 里）。
     * ⚠️ **源是整表快照**（`AddonConfigReader` 的请求级 memo）—— 不是逐插件的缓存文件。
     *
     * @return array<string, array<string, mixed>>
     */
    public static function getAllFields(string $addon): array
    {
        $out = [];

        foreach (app(AddonConfigReader::class)->rawValues($addon) as $key => $value) {
            $out[(string) $key] = ['value' => $value];
        }

        return $out;
    }

    /** 取某插件的**表里原始值**（不 cast）—— 框架内部用（存储插件取原始值兜底）。
     * @return array<string, string>
     */
    public static function getAllRaw(string $addon): array
    {
        // ⚠️ **烘焙期间返回空** —— 投影器见到空值就只用插件 `config.php` 的出厂默认 → 烘焙文件里不带 DB 值。
        if (ConfigBaking::isBaking()) {
            return [];
        }

        return app(AddonConfigReader::class)->rawValues($addon);
    }

    /**
     * 某插件的「当前配置视图」—— 出厂默认 + 表里的值（**按字段类型 cast**）。
     * ⚠️ **与 `addon_config()` / `addon_configs()` 同一条链**（同一个 `AddonConfigReader`）—— 引擎的投影器取源也用它 ⇒ 两边看到的值**永远一致**。
     *
     * @return array<string, mixed>
     */
    public static function mergedValues(string $addon): array
    {
        $reader = app(AddonConfigReader::class);

        return ConfigBaking::isBaking()
            ? $reader->defaults($addon)
            : $reader->all($addon);
    }

    public static function set(string $addon, string $key, mixed $value, ?int $userId = null): AddonConfig
    {
        $row = AddonConfig::upsert($addon, $key, $value, $userId);
        self::forgetCache($addon);

        return $row;
    }

    /** 批量写。事务回滚时不清缓存（DB 也未变）；事务外清一次。
     * @param  array<string, mixed>  $kv
     */
    public static function setMany(string $addon, array $kv, ?int $userId = null): void
    {
        if ($kv === []) {
            return;
        }

        DB::transaction(function () use ($addon, $kv, $userId) {
            foreach ($kv as $key => $value) {
                AddonConfig::upsert($addon, (string) $key, $value, $userId);
            }
        });

        self::forgetCache($addon);
    }

    /** 删一个 addon 全部配置 + 清缓存。 */
    public static function purge(string $addon): int
    {
        $count = AddonConfig::purgeAddon($addon);
        self::forgetCache($addon);

        return $count;
    }

    /**
     * 播种：把插件 `config.php` 的字段定义写进表；**值不覆盖**（`$force = false`）—— 管理员改过的值不动。
     *
     * @param  array<int, array<string, mixed>>  $fields
     * @return int 实际写入行数
     */
    public static function seed(string $addon, array $fields, bool $force = false): int
    {
        if ($fields === []) {
            return 0;
        }

        $count = AddonConfig::seed($addon, $fields, $force);

        if ($count > 0) {
            self::forgetCache($addon);
        }

        return $count;
    }

    // ── 整表快照─────────────────────────────────────────────

    /**
     * 整表快照：**一次查询**读出所有插件的原始值，按 addon 分组。
     * ⚠️ 键**按数据库分桶**（不分桶时切库会读到另一个库的插件配置）；**不做进程内（static）memo** —— 长驻进程持有副本会看不见别的进程改的值，**共享缓存作废 = 唯一的失效点**。
     *
     * @return array{values: array<string, array<string, mixed>>}
     */
    protected static function snapshot(): array
    {
        return self::tableSnapshot()->shared();
    }

    /**
     * 快照机制（共享缓存 + 按库分桶 + 请求级 memo）—— 与系统设置共用 {@see TableSnapshot}。
     * ⚠️ 插件配置侧**必须排序**（键序参与按序合并）、形状是 `['values' => …]` —— 三处差异由参数表达，别为了「统一」抹掉。
     */
    public static function tableSnapshot(): TableSnapshot
    {
        return new TableSnapshot(
            prefix: self::SNAPSHOT_PREFIX,
            ttl: self::CACHE_TTL,
            fetch: fn (): array => self::fetchSnapshot(),
            valid: fn ($snap): bool => isset($snap['values']),
        );
    }

    /**
     * 整表快照的**值部分**（`addon => [键 => 原始值]`）—— 共享缓存读法，**不做任何进程内 memo**。
     *
     * @return array<string, array<string, mixed>>
     */
    public static function snapshotValues(): array
    {
        return self::snapshot()['values'] ?? [];
    }

    /** 一次查询读出整表，按 addon 分组（只 select 3 列 —— 表里只剩 addon / key / value）。
     * @return array{values: array<string, array<string, mixed>>}
     */
    protected static function fetchSnapshot(): array
    {
        $values = [];

        try {
            // ⚠️ **必须排序**：快照是全表扫描 → 按 addon / key 序；不显式排序会让同一 addon 的键序与旧口径不同（按序合并，序变了结果就可能变）。
            $rows = AddonConfig::query()
                ->orderBy('addon')
                ->orderBy('key')
                ->get(['addon', 'key', 'value']);
        } catch (\Throwable) {
            // 表未迁移 / DB 故障 — 空快照（引擎侧会静默用 file config 默认值）
            return ['values' => []];
        }

        foreach ($rows as $row) {
            $values[(string) $row->addon][(string) $row->key] = $row->value;
        }

        return ['values' => $values];
    }

    /** 写侧作废 —— 只有整表快照这一层（逐插件 / 逐键的旧缓存键已无写者，不再清）。 */
    private static function forgetCache(string $addon): void
    {
        // 整表快照：任何插件的配置写入都会让它失效 → 必须清（缓存后端未就绪不抛）
        self::tableSnapshot()->forgetShared();

        // ⚠️ **请求内的副本也要清** —— 否则写完库，同请求内 `addon_config()` 仍读到旧值（静默失效）。
        app(AddonConfigReader::class)->forgetSnapshot();
    }

    /**
     * **刷新插件配置快照** —— 让本进程下一次读插件配置拿到**当前库里的值**。
     * ⚠️ 清**共享缓存**（跨进程）+ **请求内副本**（本进程）。
     */
    public static function refreshSnapshot(): void
    {
        self::tableSnapshot()->forgetShared();

        app(AddonConfigReader::class)->forgetSnapshot();
    }
}
