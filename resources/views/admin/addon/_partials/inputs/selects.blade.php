{{-- selects — 多选下拉（preline HSSelect 的 multiple 形态，与 `<x-form.field>` 的 isMultiple 同一套口径）。 --}}
@php
    // 值可能是数组（框架按 `selects` cast）或字符串（老数据 / 逗号串）—— 两种都归一成数组
    $current = is_array($value)
        ? array_map('strval', $value)
        : (($value === null || $value === '') ? [] : array_map('trim', explode(',', (string) $value)));

    // 校验失败重渲染时回填上次提交的值（多选提交上来是数组）
    $old = old(str_replace(['[', ']'], ['.', ''], $name));
    if (is_array($old)) {
        $current = array_map('strval', $old);
    }

    // ★ **候选项三种来源**：static（字段自己的 content）/ 变量（addon_config_var ⇒ 插件监听器现算）/ url（远程搜索）
    $source = (array) ($item['source'] ?? []);
    $isUrl  = ($source['type'] ?? 'static') === 'url';

    $content = $isUrl ? [] : (array) ($item['content'] ?? []);

    // ⚠️ 同单选：远程来源首屏没有真 option —— 把已保存的值渲染成同名 option（label 先用值本身），
    //    否则提交时该字段一个值都带不上（多选则整个字段不进表单 → 靠「没提交就保留现值」兜着）。
    if ($isUrl && $current !== []) {
        $content = array_combine($current, $current);
    }

    // 远程来源 → 映射到 select 组件的 extend（→ data-hs-select JSON）。
    // ⚠️ **不自己写 fetch** —— 下拉的「单选 / 多选 / 搜索 / 分页」都是 preline HSSelect 自己的。
    $extend = ['isMultiple' => true, 'placeholder' => __('admin.addon.select')];

    if ($isUrl) {
        $extend += [
            'apiUrl' => (string) ($source['url'] ?? ''),
            'apiDataPart' => (string) ($source['dataPart'] ?? 'data'),
            'apiFieldsMap' => [
                'val' => (string) ($source['fields']['val'] ?? 'id'),
                'title' => (string) ($source['fields']['title'] ?? 'name'),
            ],
            'apiSearchQueryKey' => (string) ($source['searchParam'] ?? 'q'),
            'apiQuery' => (string) ($source['query'] ?? ''),
            'hasSearch' => (bool) ($source['hasSearch'] ?? true),
            'minSearchLength' => (int) ($source['minSearchLength'] ?? 0),
        ];
    }
@endphp
<x-form.select
    {{-- ⚠️ name 补 `[]` —— 否则浏览器提交重复名（`a=1&a=2`），PHP 只保留最后一个 → **多选静默只剩一项**。 --}}
    :name="$name.'[]'"
    :value="$current"
    :options="$content"
    :extend="$extend"
    data-config-input="{{ $item['name'] ?? '' }}"
/>
