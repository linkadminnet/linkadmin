{{-- checkbox（多选）—— 每项一个 [x-form.checkbox] --}}
@php
    $content = (array) ($item['content'] ?? []);
    // value 可能是 array（多选）或 string（单个）
    $current = is_array($value) ? $value : (($value === null || $value === '') ? [] : [(string) $value]);
    $current = array_map('strval', $current);
@endphp
<div class="flex flex-wrap gap-4" data-config-input="{{ $item['name'] ?? '' }}">
    {{-- ⚠️ hidden 空标记：多选一个都没勾时浏览器不会提交任何同名 input → 后端分不清「用户清空了」和「这个字段没渲染」。 --}}
    <input type="hidden" name="{{ $name }}[]" value="">
    @foreach ($content as $optValue => $optLabel)
        <x-form.checkbox
            name="{{ $name }}[]"
            :value="$optValue"
            :label="$optLabel"
            :checked="in_array((string) $optValue, $current, true)"
            :required="! empty($item['required'])"
        />
    @endforeach
</div>
