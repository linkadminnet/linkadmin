<?php

namespace App\Common\Services\Config;

use App\Common\Models\Setting;
use LinkAdmin\AddonEngine\Engine\AddonConfigDefinition;

/**
 * 系统设置 facade-style 门面 —— ⚠️ **`sys_setting` 是纯 KV 表**（`key` + `value`），字段定义在 `config/setting.php`，本服务只管**值**的读写与出厂值兜底；**取值按声明的类型 cast**（转不了就原样返回，**不兜底**成 0 / false），**空串在 cast 之前就走兜底**（空 = 没填）；⚠️ **读侧一次查询读整表**（快照缓存 30 分钟，**写/删即作废**）。
 */
class SettingsService
{
    private const CACHE_TTL = 1800;

    /** 整表快照的缓存键前缀（**按数据库分桶** —— file 缓存目录全机共享，不分桶时切库会读到另一个库的值）。 */
    private const SNAPSHOT_PREFIX = 'settings:snapshot:v1';

    /**
     * 取一个设置值 —— **表里的实际值 → 空值走默认值 → 按声明的类型 cast**；⚠️ **按数据库里的实际值返回**：`value` 列可以是 NULL → 返回 `null`；是空串 → 返回 `''`；**空值不进 cast**，**cast 转不了 → 抛异常**（不兜底成 0 / false）。
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        $schema = app(SettingSchemaService::class);
        $field = $schema->field($key);

        // 文件里没声明这个字段 → 表里有没有值都当没有
        if ($field === null) {
            return $default;
        }

        $row = self::row($key);

        // ⚠️ 表里有行 → **原样**取它的值（null 保持 null、'' 保持 ''）；没行 → 文件里的出厂值
        $value = $row === null ? $field['default'] : $row['value'];

        // 空（null / ''）→ 有默认值就用它；没有就**保持原样**（null 还是 null、'' 还是 ''）
        if ($value === null || $value === '') {
            $def = self::fieldDefault($key, $default);

            if ($def !== null) {
                $value = $def;
            }
        }

        return self::cast($key, $value, $field);
    }

    /**
     * 「默认值」—— 空值（null / ''）时用它顶上；⚠️ **就是调用方传的那个 `$default`**（没有 → null → 空值保持原样）；`site_title` 例外 —— 网站标题不能是空的。
     */
    protected static function fieldDefault(string $key, mixed $default): mixed
    {
        return match ($key) {
            'site_title' => (string) (config('app.name') ?: 'LinkAdmin'),
            default => $default,
        };
    }

    /**
     * 按 `config/setting.php` 声明的类型 cast —— **转不了就原样返回**（不兜底）；⚠️ 没声明类型 → 当字符串（不猜）；语义与插件配置一致（引擎的 `AddonConfigDefinition::castValue()`）。
     *
     * @param  array<string, mixed>  $field  调用方已取到的字段定义（省掉第二次 schema 解析）
     */
    protected static function cast(string $key, mixed $value, array $field): mixed
    {
        // ⚠️ **空值不进 cast** —— 空串转成 0 就分不清「没填」和「填了 0」了
        if ($value === null || $value === '') {
            return $value;
        }

        $cast = $field['cast'] ?? '';

        if ($cast === '') {
            return $value;
        }

        // ⚠️ 转不了 → **抛异常**（不兜底成 0 / false）—— 这是**取值时**的路径（不是 boot 期）→ 数据脏了 → 响亮地炸出来，只影响这一个键。
        return AddonConfigDefinition::castValue((string) $value, $cast, $key, true);
    }

    /**
     * **只读表里的值** —— 没有这一行就返回 `null`（**不回落文件里的出厂值**）；⚠️ **出厂值不参与投影** —— 拿它去投影 config 会**盖掉 `.env`**（如 `app_name` 的出厂值会顶掉 `APP_NAME`）。
     */
    public static function stored(string $key): ?string
    {
        $row = self::row($key);

        if ($row === null) {
            return null;
        }

        return $row['value'] === null ? null : (string) $row['value'];
    }

    /**
     * 表里这一行的原始值；⚠️ **必须区分「表里没这一行」和「这一行的值是 NULL」** —— 整表快照存的是字符串，两者都变成 `null` 就分不清了。
     *
     * @return array{exists: bool, value: mixed}|null null = 表里没这一行
     */
    protected static function row(string $key): ?array
    {
        $snapshot = self::snapshot();

        // ⚠️ **用 array_key_exists 而不是 isset** —— `value` 列可以是 NULL，
        //    isset 会把「值是 null」和「键不存在」混成同一个（false）。
        if (! array_key_exists($key, $snapshot)) {
            return null;
        }

        return ['value' => $snapshot[$key]];
    }

    /**
     * 写一条设置（**按 schema 归一** —— 开关存 '0'/'1'、数字存数字串）。
     *
     * @param  mixed  $value  提交值（原始形态）
     */
    public static function set(string $key, mixed $value): Setting
    {
        $stored = app(SettingSchemaService::class)->normalizeValue($key, $value);

        $row = Setting::query()->where('key', $key)->first();

        if ($row) {
            $row->value = $stored;
            $row->save();
        } else {
            $row = Setting::query()->create([
                'key' => $key,
                'value' => $stored,
            ]);
        }

        // ⚠️ **作废共享快照** —— 谁写谁作废 → 所有进程下一次读即见新值
        self::flush();

        return $row;
    }

    /**
     * @param  array<string, mixed>  $kv
     */
    public static function bulkSet(array $kv): void
    {
        foreach ($kv as $key => $value) {
            self::set((string) $key, $value);
        }
    }

    /** 删一条设置（**按 key 全局删** —— key 唯一，没有第二行可留）。 */
    public static function forget(string $key): void
    {
        Setting::query()->where('key', $key)->delete();

        self::flush();
    }

    /**
     * 作废整表快照的缓存（**唯一的失效点**）—— 下次读重新查库；⚠️ 写 / 删 / 批量改完都要调它 —— 否则别的进程最长 30 分钟读不到新值。
     */
    public static function flush(): void
    {
        self::tableSnapshot()->forgetShared();

        // ⚠️ **请求内的副本也要作废** —— 否则写完库，同请求内 `setting('k')` 仍读到旧值（静默失效）。
        app(SettingsReader::class)->forget();
    }

    // ── 整表快照 ──────────────────────────────────────────────

    /**
     * 整表快照 —— **一次查询**读出所有 key + value（共享缓存 30 分钟）；⚠️ **请求级副本在 `SettingsReader`（容器单例）里** —— 别的进程作废共享缓存后，本进程**下一次读**照样 miss → 立刻见新值；**不要在这里放进程级（static）memo**。
     */
    protected static function snapshot(): array
    {
        return app(SettingsReader::class)->snapshot();
    }

    /**
     * 快照机制（共享缓存 + 按库分桶 + 请求级 memo）—— 与插件配置共用 {@see TableSnapshot}；⚠️ 设置侧**不排序**、形状扁平 `key => value`、形状守卫只要求是数组（与插件配置的三处差异由参数表达）。
     */
    public static function tableSnapshot(): TableSnapshot
    {
        return new TableSnapshot(
            prefix: self::SNAPSHOT_PREFIX,
            ttl: self::CACHE_TTL,
            fetch: fn (): array => self::fetchSnapshot(),
        );
    }

    /**
     * 整表快照的**共享缓存**读法 —— **不做任何进程内 memo**（`SettingsReader` 才做请求级的那层）。
     *
     * @return array<string, string|null> key => 表里的原始值
     */
    public static function snapshotValues(): array
    {
        return self::tableSnapshot()->shared();
    }

    /**
     * 一次查询读出整表（只 select key + value 两列）。
     *
     * @return array<string, string|null>
     */
    protected static function fetchSnapshot(): array
    {
        try {
            $rows = Setting::query()->get(['key', 'value']);
        } catch (\Throwable) {
            return [];   // 表还不存在（安装向导阶段）/ DB 不可用 → 走文件里的出厂值
        }

        $out = [];
        foreach ($rows as $row) {
            // ⚠️ **原样存**（null 保持 null）—— `value` 列可以是 NULL，转成 '' 就分不清「值是 null」和「值是空串」。
            $out[(string) $row->key] = $row->value;
        }

        return $out;
    }
}
