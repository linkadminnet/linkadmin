{{-- x-radio —— radio 单选字段；⚠️ 原生 input 仍是视觉隐藏的、不要改成可见的原生 input（那样会多出一条）。 --}}

@props([
    'name'     => null,
    'value'    => null,
    'label'    => null,
    'checked'  => false,
    'disabled' => false,
    'readonly' => false,
    'required' => false,
    'extend'   => [],
])

@php
    $extraAttrs = [];
    if (is_string($extend)) {
        $decoded = json_decode($extend, true);
        $extraAttrs = is_array($decoded) ? $decoded : [];
    } elseif (is_array($extend)) {
        $extraAttrs = $extend;
    }
@endphp

<label class="inline-flex items-center gap-2 text-sm cursor-pointer {{ $attributes->get('class') }}">
    <input
        type="radio"
        name="{{ $name }}"
        value="{{ $value }}"
        @checked($checked)
        @disabled($disabled)
        @if ($readonly) readonly @endif
        @if ($required) required @endif
        {{-- ⚠️ **同时给 data-parsley-required** —— 表单带 novalidate → 浏览器的原生必填**不生效**；
             只留原生 required 的话必填在前端完全不拦（只靠服务端 422）。同名 radio 会被 Parsley 合成一个 FieldMultiple → 语义是「这一组至少选一个」。 --}}
        @if ($required) data-parsley-required="true" @endif
        @foreach ($extraAttrs as $__k => $__v) {{ $__k }}="{{ $__v }}" @endforeach
        {{ $attributes->except(['name', 'value', 'label', 'checked', 'disabled', 'readonly', 'required', 'extend', 'class'])->merge(['class' => 'peer sr-only']) }}
    >
    <span
        class="relative flex size-4 shrink-0 items-center justify-center rounded-full border border-slate-500 bg-surface transition-colors peer-checked:border-primary peer-checked:bg-primary peer-disabled:cursor-not-allowed peer-disabled:opacity-60 after:content-[''] after:absolute after:size-1.5 after:rounded-full after:bg-white after:opacity-0 after:transition-opacity peer-checked:after:opacity-100"
    ></span>
    @if ($label || ! $slot->isEmpty())
        {{-- label = 纯文本；slot = 富文本（如带提示图标的文案）—— 两者可只用其一，也可拼在一起 --}}
        <span>{{ $label }}{{ $slot }}</span>
    @endif
</label>
