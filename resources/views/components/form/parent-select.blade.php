{{-- x-form.parent-select —— 父节点单选（[x-form.select] / preline HSSelect）—— **通用件**；⚠️ 候选项带 `level`（父级自己的级别）→ 前端据此定「子级只能是父级的下一级」；候选项有几百条 → 开下拉内搜索（hasSearch）。
     ⚠️ HSSelect 构造时把 option 快照进内部，改 option 不生效 → 换候选时拿 `data-parent-options` 这份 JSON 用 `Admin.libs.select.rebuild()` 换元素重建。 --}}

@props([
    'options' => [],   // array<int, array{id:int,label:string,level?:string}>
    'value'  => 0,
    'topLabel' => null,   // 顶级项（parent_id = 0）的文案；留空 = 「顶级（无父节点）」
    'name' => 'parent_id',
    'searchPlaceholder' => null,
])

@php
    $current = (int) old($name, $value);

    $selectOptions = [0 => $topLabel ?? __('common.ui.top_level_no_parent_node')];
    foreach ($options as $option) {
        $selectOptions[(int) $option['id']] = $option['label'];
    }
@endphp

<x-form.select
    id="{{ $name }}"
    name="{{ $name }}"
    :options="$selectOptions"
    :value="$current"
    :extend="['hasSearch' => true, 'searchPlaceholder' => $searchPlaceholder ?? __('common.ui.search'), 'searchNoResultText' => __('common.ui.no_matching_results')]"
    :data-parent-options="json_encode($options)"
    data-parent-select
/>
