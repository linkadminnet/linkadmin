@php
    $strValue = (string) $value;
@endphp
{{-- ⚠️ class 保留 la-input：字段级红框靠 `.la-input[aria-invalid="true"]`（data-form.js 标的）。 --}}
<x-form.input
    type="password"
    :name="$name"
    :value="old(str_replace(['[',']'],['.',''], $name), $strValue)"
    autocomplete="new-password"
    :placeholder="$item['placeholder'] ?? ''"
    class="la-input font-mono"
    :extend="$parsleyAttrs ?? []"
    data-config-input="{{ $item['name'] ?? '' }}"
/>
