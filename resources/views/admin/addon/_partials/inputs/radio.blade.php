{{-- radio —— 每项一个 [x-form.radio] --}}
@php
    $content = (array) ($item['content'] ?? []);
    $current = (string) $value;
@endphp
<div class="flex flex-wrap gap-4" data-config-input="{{ $item['name'] ?? '' }}">
    @foreach ($content as $optValue => $optLabel)
        <x-form.radio
            :name="$name"
            :value="$optValue"
            :label="$optLabel"
            :checked="(string) $optValue === $current"
            :required="! empty($item['required'])"
        />
    @endforeach
</div>
