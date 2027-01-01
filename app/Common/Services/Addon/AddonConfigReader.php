<?php

namespace App\Common\Services\Addon;

use App\Common\Services\Config\TableSnapshot;
use LinkAdmin\AddonEngine\Engine\AddonConfigDefinition;
use LinkAdmin\AddonEngine\Engine\AddonManager;

/**
 * 插件配置读取器 —— 全局函数 `addon_config()` / `addon_configs()` 的底层。
 * ⚠️ 值真源 = `sys_addon_config`（表里没行才回落 `config.php` 出厂默认，类型也来自 `config.php`）；**必须绑容器单例** —— 否则请求级 memo 每次都空。
 */
class AddonConfigReader
{
    /** 快照机制（持有请求级 memo）—— 与系统设置共用 {@see TableSnapshot}。 */
    private ?TableSnapshot $table = null;

    /**
     * 请求级 memo —— 各插件 `config.php` 的字段清单（`addon => fields`）。
     * ⚠️ **为什么自己记一份** —— `AddonConfigDefinition::parse()` 虽已按路径 memo，但**取路径**每次都要做路径归一 + 越界校验（~1.3µs/次）。
     */
    private array $declared = [];

    public function __construct(
        protected readonly AddonManager $manager,
    ) {}

    /**
     * 按 (插件, 键) 取配置值。
     * ⚠️ **(插件, 键) 唯一** → 取值不带分组（`group` 列只是配置页的分组标记，不参与定位）。
     *
     * @param  string  $addon  插件名（`addons/<name>`）
     * @param  string  $key  配置键（插件 `config.php` 里的字段名）
     * @param  mixed  $default  取不到时的默认值
     */
    public function valueOf(string $addon, string $key, mixed $default = null): mixed
    {
        $addon = trim($addon);
        $key = trim($key);

        if ($addon === '' || $key === '') {
            return $default;
        }

        // ① 字段声明 —— **来自插件的 config.php**（表里不再存 type 列）
        $field = $this->declaredFields($addon, $key)[0] ?? null;

        if (! $field) {
            return $default;
        }

        // ② 取值 —— **整表快照**（请求级 memo，一次请求内只读一次共享缓存）
        // ⚠️ **异常安全**：表还没迁移（安装向导阶段）/ DB 断 → 回落出厂默认，不抛
        try {
            $value = $this->rawValues($addon)[$key] ?? null;
        } catch (\Throwable $e) {
            $value = null;
        }

        // ⚠️ **按数据库里的实际值取**（null 保持 null、'' 保持 ''）；表里没这一行 → 出厂默认
        $value = $value !== null ? $value : ($field['value'] ?? null);

        // 空（null / ''）→ 有默认值就用它；没有就**保持原样**（null 还是 null、'' 还是 ''）
        if ($value === null || $value === '') {
            if ($default !== null) {
                $value = $default;
            }
        }

        return $this->cast($key, $value, (string) ($field['cast'] ?: $field['type']));
    }

    /**
     * 取**整个插件**的配置 [键 => 值]（出厂默认 + 表里的值，表里为准）。
     * ⚠️ 与 `addon_configs('<name>')` 的差别：这里**不依赖插件是否启用**（直接从表 + 文件取）。
     *
     * @return array<string, mixed>
     */
    public function all(string $addon): array
    {
        $addon = trim($addon);

        if ($addon === '') {
            return [];
        }

        $out = [];
        $casts = [];

        // 出厂默认（config.php 的 fields）+ **有效 cast**（`cast` ?? `type`；表里不再存 type 列）
        foreach ($this->allDeclaredFields($addon) as $field) {
            $name = (string) ($field['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $casts[$name] = (string) ($field['cast'] ?: $field['type']);
            $out[$name] = $this->cast($name, $field['value'] ?? null, $casts[$name]);
        }

        // 表里的值（权威）覆盖出厂默认
        // ⚠️ **异常安全**：表还没迁移 / DB 断 → 只给出厂默认，不抛
        try {
            foreach ($this->rawValues($addon) as $name => $value) {
                $name = (string) $name;

                // ⚠️ **空值保持原样**（没有调用方默认值时）
                if ($value === null || $value === '') {
                    continue;
                }

                $out[$name] = $this->cast($name, $value, $casts[$name] ?? '');
            }
        } catch (\Throwable $e) {
        }

        return $out;
    }

    /**
     * 某插件的**表里原始值**（`[键 => 原始值]`）—— **请求级 memo**。
     * ⚠️ **源是共享缓存的整表快照**（不是逐插件的缓存文件）—— 一份快照服务全部插件 → 一次请求内只读一次。
     *
     * @return array<string, mixed>
     */
    public function rawValues(string $addon): array
    {
        $snapshot = $this->snapshot();

        return $snapshot[$addon] ?? [];
    }

    /**
     * 整表原始值 —— **请求级 memo**（一次请求内只读一次共享缓存）。
     * ⚠️ **按「当前库」分桶**（判据 = 库名，不是连接名）；分桶口径必须与 {@see TableSnapshot} 的共享缓存键一致。
     *
     * @return array<string, array<string, mixed>> addon => [键 => 原始值]
     */
    public function snapshot(): array
    {
        // ⚠️ memo 里存的是**整表快照**（`['values' => …]`）—— 对外只给值部分。
        return $this->table()->memo()['values'] ?? [];
    }

    /**
     * 作废请求内的快照 —— **写侧调**（`AddonConfigService::set()` / `setMany()` 之后）。
     * ⚠️ 必须调：写完库若还留着旧副本 → 同请求内 `addon_config()` 读到旧值（静默失效）。
     */
    public function forgetSnapshot(): void
    {
        $this->table()->forgetMemo();
    }

    private function table(): TableSnapshot
    {
        return $this->table ??= AddonConfigService::tableSnapshot();
    }

    /**
     * config.php 里这个键的声明（可能有多条 —— 同名键声明在多个分组里）。
     *
     * @return array<int, array<string, mixed>>
     */
    protected function declaredFields(string $addon, string $key): array
    {
        $out = [];

        foreach ($this->allDeclaredFields($addon) as $field) {
            if ((string) ($field['name'] ?? '') === $key) {
                $out[] = $field;
            }
        }

        return $out;
    }

    /**
     * config.php 里声明的**全部字段**。
     *
     * @return array<int, array<string, mixed>>
     */
    protected function allDeclaredFields(string $addon): array
    {
        // ⚠️ **请求级 memo** —— 见 `$declared` 的注释（省掉每次调用重算插件路径）。
        return $this->declared[$addon] ??= AddonConfigDefinition::parse($this->manager->path($addon))->fields();
    }

    /**
     * 某插件的**出厂默认值**（`config.php` 的 `fields[].value`，按字段类型 cast）——
     * 表里没这一行时取它。
     *
     * @return array<string, mixed>
     */
    public function defaults(string $addon): array
    {
        $addon = trim($addon);

        if ($addon === '') {
            return [];
        }

        $out = [];

        foreach ($this->allDeclaredFields($addon) as $field) {
            $name = (string) ($field['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $out[$name] = $this->cast($name, $field['value'] ?? null, (string) ($field['cast'] ?: $field['type']));
        }

        return $out;
    }

    /**
     * 按类型 cast —— 与引擎 overlay 同一口径。
     * ⚠️ **空值不进 cast**（空串转成 0 就分不清「没填」和「填了 0」）；**转不了 → 抛异常**（不兜底成 0 / false）。
     */
    protected function cast(string $key, mixed $value, string $type): mixed
    {
        if ($value === null || $value === '') {
            return $value;
        }

        if ($type === '') {
            return $value;   // ⚠️ 没声明类型 → 当字符串（不猜）
        }

        // ⚠️ **数组值不能强转字符串** —— 多选字段的出厂默认就是数组 ⇒ `(string) []` 抛「Array to string conversion」⇒ **整条读取链炸掉**。
        if (is_array($value)) {
            return $value;
        }

        // ⚠️ 这是**取值时**的路径（不是 boot 期）→ 转不了 = 数据脏了 → 响亮地炸出来，只影响这一个键。
        return AddonConfigDefinition::castValue((string) $value, $type, $key, true);
    }
}
