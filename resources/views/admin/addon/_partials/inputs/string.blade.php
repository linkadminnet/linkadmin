@php
    $strValue = is_array($value) || is_object($value)
        ? json_encode($value, JSON_UNESCAPED_UNICODE)
        : (string) $value;
@endphp
{{-- ⚠️ class 保留 la-input：字段级红框靠 `.la-input[aria-invalid="true"]`（data-form.js 标的）。 --}}
<x-form.input
    type="text"
    :name="$name"
    :value="old(str_replace(['[',']'],['.',''], $name), $strValue)"
    :placeholder="$item['placeholder'] ?? ''"
    class="la-input"
    :extend="$parsleyAttrs ?? []"
    data-config-input="{{ $item['name'] ?? '' }}"
/>
