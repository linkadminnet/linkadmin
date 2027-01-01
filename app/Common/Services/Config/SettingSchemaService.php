<?php

namespace App\Common\Services\Config;

use App\Common\Helpers\RegexPattern;

/**
 * 系统设置 schema —— 读 `config/setting.php`（**字段定义的唯一真源**）；⚠️ **只管 schema，不管值** —— 值在 `sys_setting` 表（纯 KV），读写走 `SettingsService`；**类型词表 = x-form 组件的类型名** —— 渲染直接交给 `<x-form.field>`。
 */
class SettingSchemaService
{
    /** 进程内 memo —— `config('setting')` 运行期不变，构建一次即可。 */
    private static ?array $memo = null;

    /**
     * 分组定义 —— key => ['label' => …, 'desc' => …, 'hidden' => bool]；⚠️ 顺序 = 文件声明顺序（页签顺序）。
     *
     * @return array<string, array<string, mixed>>
     */
    public function groups(): array
    {
        return self::memo()['groups'];
    }

    /**
     * 可见分组（`hidden` 的剔除）—— 设置页只渲染这些。
     *
     * @return array<string, array<string, mixed>>
     */
    public function visibleGroups(): array
    {
        return array_filter(self::memo()['groups'], fn (array $g): bool => empty($g['hidden']));
    }

    /**
     * 某分组的字段定义 —— key => 字段定义。
     *
     * @return array<string, array<string, mixed>>
     */
    public function fieldsOf(string $group): array
    {
        return self::memo()['fieldsByGroup'][$group] ?? [];
    }

    /**
     * 全部字段定义（key => 定义）—— 含隐藏组。
     *
     * @return array<string, array<string, mixed>>
     */
    public function fieldMap(): array
    {
        return self::memo()['fields'];
    }

    /**
     * 单个字段定义（文件没声明 → null）。
     *
     * @return array<string, mixed>|null
     */
    public function field(string $key): ?array
    {
        return self::memo()['fields'][$key] ?? null;
    }

    /**
     * 出厂默认值（文件里声明的 `value`）—— 文件没声明 → null；⚠️ **空串是合法出厂值**（如 `mail_*` 留空 = 沿用 .env）→ 用 `null` 表示「没有声明」。
     */
    public function defaultValue(string $key): ?string
    {
        $field = $this->field($key);

        if ($field === null) {
            return null;
        }

        $value = $field['default'];

        return $value === null ? null : (string) $value;
    }

    /**
     * 写侧归一 —— 按字段的 type 把提交值转成**入库形态**（一律字符串）；⚠️ `switch` → '0' / '1'；`number` → 数字串；`checkbox` → JSON 数组文本；**空串原样保留** —— 对 `mail_*` 而言「空」是业务语义（沿用 .env）。
     */
    public function normalizeValue(string $key, mixed $raw): string
    {
        $type = $this->field($key)['type'] ?? 'text';

        return match ($type) {
            'switch' => in_array(strtolower((string) $raw), ['1', 'true', 'yes', 'on'], true) ? '1' : '0',
            'number' => is_numeric($raw)
                ? (string) (str_contains((string) $raw, '.') ? (float) $raw : (int) $raw)
                : (string) $raw,
            'checkbox' => (string) json_encode(
                array_values(array_filter(array_map(
                    fn ($v) => is_scalar($v) ? (string) $v : '',
                    (array) $raw
                ), fn (string $v): bool => $v !== '')),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ),
            default => is_array($raw) ? implode(',', array_map('strval', $raw)) : (string) $raw,
        };
    }

    /**
     * 构建 memo —— 把文件里的扁平清单拆成「分组 / 字段」两张表；⚠️ 字段定义统一成 `SettingsSchema` 的形状 → 设置页的规则生成、消息、属性名可以复用它。
     */
    private static function memo(): array
    {
        if (self::$memo !== null) {
            return self::$memo;
        }

        $raw = (array) config('setting', []);

        $groups = [];
        foreach ((array) ($raw['groups'] ?? []) as $gKey => $g) {
            $g = (array) $g;
            $groups[(string) $gKey] = [
                'label' => (string) ($g['label'] ?? $gKey),
                'desc' => isset($g['desc']) ? (string) $g['desc'] : null,
                'hidden' => (bool) ($g['hidden'] ?? false),
            ];
        }

        $fields = [];
        $fieldsByGroup = [];
        foreach ((array) ($raw['fields'] ?? []) as $f) {
            $f = (array) $f;
            $name = (string) ($f['name'] ?? '');

            if ($name === '') {
                continue;
            }

            $group = (string) ($f['group'] ?? 'default');
            $type = (string) ($f['type'] ?? 'text');
            $rules = RegexPattern::splitRules((string) ($f['rules'] ?? ''));

            // ⚠️ 没写规则 → 按 type 推导宽松规则（**恒非空** —— 空规则数组会让该字段既不校验、又从 validated 里被丢掉）
            if ($rules === []) {
                $rules = array_values(array_filter(
                    explode('|', match ($type) {
                        'number' => 'nullable|numeric',
                        'email' => 'nullable|email',
                        'switch' => 'nullable|boolean',
                        default => 'nullable|string|max:65535',
                    }),
                    fn (string $r): bool => $r !== ''
                ));
            }

            $fields[$name] = [
                'label' => (string) ($f['title'] ?? $name),
                'type' => $type,
                // ⚠️ **有效 cast = 显式声明的 `cast` ?? 字段的 `type`** —— 字段可以声明「这个值按什么类型存/取」。
                'cast' => (string) ($f['cast'] ?? '') ?: $type,
                'group' => $group,
                'rules' => $rules,
                'options' => (array) ($f['content'] ?? []),
                'default' => $f['value'] ?? null,
                'desc' => isset($f['desc']) ? (string) $f['desc'] : null,
                'maxlength' => $f['maxlength'] ?? null,
                'minlength' => $f['minlength'] ?? null,
                'min' => $f['min'] ?? null,
                'max' => $f['max'] ?? null,
                'step' => $f['step'] ?? null,
                'rows' => $f['rows'] ?? null,
                'placeholder' => $f['placeholder'] ?? null,
                'visible' => $f['visible'] ?? null,
                'value_type' => $f['value_type'] ?? null,
                'accept' => $f['accept'] ?? null,
                'scope' => $f['scope'] ?? null,
                'max_size' => $f['max_size'] ?? null,
                // ⚠️ `related` —— 这个设置**关联到 config 的哪个路径**（投影用）；形态：字符串（纯路径）或数组（`path` / `fallback` / `empty_is_value`）。
                'related' => $f['related'] ?? null,
            ];

            $fieldsByGroup[$group][$name] = $fields[$name];
        }

        return self::$memo = [
            'groups' => $groups,
            'fields' => $fields,
            'fieldsByGroup' => $fieldsByGroup,
        ];
    }
}
