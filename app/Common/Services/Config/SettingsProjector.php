<?php

namespace App\Common\Services\Config;

use LinkAdmin\AddonEngine\Engine\AddonConfigDefinition;

/**
 * 设置投影器 —— 把 `sys_setting` 里的值投影到 `config()` 的**声明路径**（`config/setting.php` 的 `related` 键）；⚠️ **优先级 = DB > `.env` > config 文件默认**（投影**只在 DB 有值时覆盖**），**只投影「表里的值」**（出厂值会**盖掉 `.env`**）。
 * ⚠️ **boot 期一律宽松**（cast 转不了 → 保留原值）；严格转换在**取值时**做（`setting()`）。
 */
class SettingsProjector
{
    /**
     * 执行投影（幂等 —— 重复调用只是把同一批值再写一遍）。
     *
     * @return array<string, array{value: mixed, source: string}> 路径 → 投影结果（调试用）
     */
    public function apply(): array
    {
        // ⚠️ **烘焙期间不投影** —— `config:cache` 会把 config 仓库原样写进缓存文件；
        //    投影写进去的 DB 值会被冻成「文件默认值」，DB 清空后旧值原地留存。
        if (ConfigBaking::isBaking()) {
            return [];
        }

        $applied = [];
        $config = app('config');

        foreach ($this->schema() as $key => $field) {
            $relation = $this->relation($field);

            if ($relation === null) {
                continue;   // 这个字段不关联任何 config 路径
            }

            $path = $relation['path'];
            $value = $this->storedValue($key);

            // ⚠️ 表里没这一行 → 不投影（`.env` 赢）；值是空串 → 也不投影（除非字段显式声明 `empty_is_value`）
            if ($value === null || ($value === '' && ! $relation['empty_is_value'])) {
                $this->applyFallback($config, $relation, $applied);

                continue;
            }

            $casted = $this->cast($key, $field, $value);

            $config->set($path, $casted);
            $applied[$path] = ['value' => $casted, 'source' => $key];
        }

        return $applied;
    }

    /**
     * 兜底 —— 目标 config 路径**当前为空**时，用另一个设置的值顶上。
     * ⚠️ **`.env` 优先于兜底** —— 目标已有值 → **不动**；兜底源取不到 / 转不了 → 放弃（不抛）。
     *
     * @param  array<string, array{value: mixed, source: string}>  $applied
     */
    protected function applyFallback(mixed $config, array $relation, array &$applied): void
    {
        $fallbackKey = $relation['fallback'];

        if ($fallbackKey === '') {
            return;
        }

        $path = $relation['path'];
        $current = $config->get($path);

        // ⚠️ 目标已有值 → 不动（`.env` 优先）
        if ($current !== null && $current !== '') {
            return;
        }

        try {
            $value = setting($fallbackKey);
        } catch (\Throwable) {
            return;   // 兜底源的值是脏的（cast 失败）→ 放弃，不让整个投影挂掉
        }

        if ($value === null || $value === '') {
            return;
        }

        $config->set($path, $value);
        $applied[$path] = ['value' => $value, 'source' => $fallbackKey];
    }

    /**
     * 字段定义（schema）—— **抽成方法是为了能注入假的做单测**（投影逻辑只认「声明 + 值」两件事）。
     *
     * @return array<string, array<string, mixed>>
     */
    protected function schema(): array
    {
        return app(SettingSchemaService::class)->fieldMap();
    }

    /**
     * 表里的值（**没有这一行 = null**）—— 同上，抽成方法是为了能注入假的做单测。
     */
    protected function storedValue(string $key): ?string
    {
        return SettingsService::stored($key);
    }

    /**
     * 归一化字段的 `related` 声明。
     * 两种形态：纯路径字符串，或数组（`path` / `fallback` / `empty_is_value`）。
     *
     * @return array{path: string, fallback: string, empty_is_value: bool}|null null = 不投影
     */
    protected function relation(array $field): ?array
    {
        $related = $field['related'] ?? null;

        if ($related === null || $related === '' || $related === []) {
            return null;
        }

        if (is_string($related)) {
            $related = ['path' => $related];
        }

        if (! is_array($related)) {
            return null;
        }

        $path = trim((string) ($related['path'] ?? ''));

        if ($path === '') {
            return null;
        }

        return [
            'path' => $path,
            'fallback' => trim((string) ($related['fallback'] ?? '')),
            // ⚠️ **不用 `(bool)` 直接转** —— 字符串 `'false'` / `'0'` 在 PHP 里是真值 → 配置文件里手写成 `'false'` 会变成「开」。
            'empty_is_value' => filter_var($related['empty_is_value'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /**
     * 按字段声明的类型 cast —— **宽松**（转不了保留原值，不抛）。
     * ⚠️ 复用引擎的 `AddonConfigDefinition::castValue()`（与插件配置、取值时同一套口径）。
     */
    protected function cast(string $key, array $field, string $value): mixed
    {
        $cast = (string) ($field['cast'] ?? '');

        if ($cast === '') {
            return $value;   // 没声明类型 → 当字符串（不猜）
        }

        // ⚠️ 第四个参数 false = **宽松**（转不了保留原值）—— boot 期不能因为一个脏值把站点搞挂
        return AddonConfigDefinition::castValue($value, $cast, $key, false);
    }
}
