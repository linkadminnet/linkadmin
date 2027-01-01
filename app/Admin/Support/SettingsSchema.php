<?php

namespace App\Admin\Support;

/**
 * 设置页「分组 → 字段」定义的标准解析器（框架系统设置页用）。
 * `'group_key' => ['label', 'desc', 'fields' => [...]]`，字段键：label / type / rules / options / default / maxlength 等。
 */
final class SettingsSchema
{
    /** 字段名统一前缀。 */
    public const PREFIX = 'values';

    /** 分组定义 + 当前值 → 视图用的 group spec。$urlFor = 分组提交地址。 */
    public static function viewSpec(array $groups, array $values, callable $urlFor): array
    {
        $out = [];

        foreach ($groups as $gKey => $g) {
            $g = (array) $g;
            $fields = [];

            foreach ((array) ($g['fields'] ?? []) as $fKey => $f) {
                $f = (array) $f;
                $type = $f['type'] ?? 'string';

                // notice 不是输入控件 —— 只渲染提示文字，不参与校验
                if ($type === 'notice') {
                    $fields[] = [
                        'key' => (string) $fKey,
                        'type' => 'notice',
                        'desc' => $f['desc'] ?? '',
                        'tone' => $f['tone'] ?? 'info',
                    ];

                    continue;
                }

                $fields[] = [
                    'key' => (string) $fKey,
                    'label' => $f['label'] ?? $fKey,
                    'type' => $type,
                    'value' => $values[$fKey] ?? ($f['default'] ?? ''),
                    'desc' => $f['desc'] ?? null,
                    'options' => (array) ($f['options'] ?? []),
                    'required' => in_array('required', (array) ($f['rules'] ?? []), true),
                    // ⚠️ 规则一并带出 —— 面板要交给字段组件（前端 Parsley 也要用）
                    'rules' => (array) ($f['rules'] ?? []),
                    'visible' => $f['visible'] ?? null,
                    'maxlength' => $f['maxlength'] ?? null,
                    'min' => $f['min'] ?? null,
                    'max' => $f['max'] ?? null,
                    'step' => $f['step'] ?? null,
                    'rows' => $f['rows'] ?? null,
                    'placeholder' => $f['placeholder'] ?? null,
                ];
            }

            $out[] = [
                'key' => (string) $gKey,
                'label' => $g['label'] ?? $gKey,
                'desc' => $g['desc'] ?? null,
                'url' => $urlFor((string) $gKey),
                'fields' => $fields,
            ];
        }

        return $out;
    }

    /** 分组定义 → Laravel 校验规则（key 形如 `values.app_name`）。 */
    public static function rules(array $groups, string $group, string $prefix = self::PREFIX): array
    {
        $rules = [];

        foreach ((array) ($groups[$group]['fields'] ?? []) as $fKey => $f) {
            $f = (array) $f;

            if (($f['type'] ?? 'string') === 'notice') {
                continue;
            }

            // ⚠️ **空规则数组要兜底** —— 空规则 = 该字段既不校验、又从 validated 里被丢掉 → 提交的值存不进去
            $rules[self::key($prefix, $fKey)] = (array) ($f['rules'] ?? []) ?: ['nullable', 'string', 'max:255'];
        }

        return $rules;
    }

    /**
     * 规则 / 消息 / 属性名的 key —— 带前缀时是 `values.app_name`，不带时是 `app_name`。
     * ★ 老页面提交扁平字段名、新页面是 `values[app_name]` → 校验 key 必须能切换前缀。
     */
    private static function key(string $prefix, string $field): string
    {
        return $prefix === '' ? $field : $prefix.'.'.$field;
    }

    /** 校验规则的中文提示（逐字段生成，不用 `*` 通配 —— 通配在自定义消息里不保证命中）。 */
    public static function messages(array $groups, string $group, string $prefix = self::PREFIX): array
    {
        $messages = [];

        foreach ((array) ($groups[$group]['fields'] ?? []) as $fKey => $f) {
            $f = (array) $f;
            $prefix = self::key($prefix, $fKey).'.';
            $type = $f['type'] ?? 'string';

            $messages[$prefix.'required'] = __('admin.setting.attribute_field_required');
            $messages[$prefix.'string'] = __('admin.setting.attribute_field_string');
            $messages[$prefix.'integer'] = __('admin.setting.attribute_field_integer');
            $messages[$prefix.'numeric'] = __('admin.setting.attribute_field_number');
            $messages[$prefix.'boolean'] = __('admin.setting.attribute_field_invalid_value');
            $messages[$prefix.'email'] = __('admin.setting.attribute_field_valid_email_address');
            $messages[$prefix.'in'] = __('admin.setting.validation_in_allowed_values');

            if (in_array($type, ['integer', 'number'], true)) {
                $messages[$prefix.'max'] = __('admin.setting.attribute_field_greater_max');
                $messages[$prefix.'min'] = __('admin.setting.attribute_field_less_min');
            } else {
                $messages[$prefix.'max'] = __('admin.setting.attribute_field_longer_max_characters');
                $messages[$prefix.'min'] = __('admin.setting.attribute_field_shorter_min_characters');
            }
        }

        return $messages;
    }

    /** 校验规则的中文属性名（把 `values.app_name` 映射成「应用名称」）。 */
    public static function attributes(array $groups, string $group, string $prefix = self::PREFIX): array
    {
        $attributes = [];

        foreach ((array) ($groups[$group]['fields'] ?? []) as $fKey => $f) {
            $f = (array) $f;

            if (($f['type'] ?? 'string') === 'notice') {
                continue;
            }

            $attributes[self::key($prefix, $fKey)] = $f['label'] ?? (string) $fKey;
        }

        return $attributes;
    }
}
