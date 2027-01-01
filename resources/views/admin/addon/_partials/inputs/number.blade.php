@php
    $numValue = is_numeric($value) ? $value : '';
@endphp
{{-- ⚠️ class 保留 la-input：字段级红框靠 .la-input[aria-invalid="true"]（data-form.js 标的）；parsley 属性走 extend，不传 rules，否则组件会按 type=number 重译 min/max。 --}}
<x-form.input
    type="number"
    :name="$name"
    :value="old(str_replace(['[',']'],['.',''], $name), $numValue)"
    step="any"
    :placeholder="$item['placeholder'] ?? ''"
    class="la-input"
    :extend="$parsleyAttrs ?? []"
    data-config-input="{{ $item['name'] ?? '' }}"
/>
