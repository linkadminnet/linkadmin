{{-- text —— 多行 textarea --}}
@php
    $strValue = is_array($value) || is_object($value)
        ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
        : (string) $value;
@endphp
<textarea
    name="{{ $name }}"
    rows="4"
    placeholder="{{ $item['placeholder'] ?? '' }}"
    class="la-input font-mono"
@foreach (($parsleyAttrs ?? []) as $__k => $__v) {{ $__k }}="{{ $__v }}" @endforeach
    data-config-input="{{ $item['name'] ?? '' }}">{{ old(str_replace(['[',']'],['.',''], $name), $strValue) }}</textarea>
