{{-- x-checkbox —— checkbox 字段；⚠️ 原生 input 仍是视觉隐藏的、不要改成可见的原生 input（那样会多出一条）。 --}}

@props([
    'name'     => null,
    'value'    => null,
    'label'    => null,
    'checked'  => false,
    'disabled' => false,
    'readonly' => false,
    'required' => false,
    'extend'   => [],   // array —— 任何额外 HTML 属性
])

@php
    // extend → HTML attribute bag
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
        type="checkbox"
        name="{{ $name }}"
        value="{{ $value ?? 'on' }}"
        @checked($checked)
        @disabled($disabled)
        @if ($readonly) readonly @endif
        {{-- ⚠️ **多选组（name 以 [] 结尾）不给原生 required** —— 原生 required 落在每个框上 = 「每一个都要勾」，
             而多选的语义是「至少勾一个」→ 只能靠 Parsley（同名 checkbox 会被合成一个 FieldMultiple → 判「勾了 ≥1 个」）；单个 checkbox 才用原生 required。 --}}
        @if ($required && ! str_ends_with((string) $name, '[]')) required @endif
        {{-- 表单带 novalidate → 浏览器原生必填不生效 → 同时给 Parsley 一份 --}}
        @if ($required) data-parsley-required="true" @endif
        @foreach ($extraAttrs as $__k => $__v) {{ $__k }}="{{ $__v }}" @endforeach
        {{ $attributes->except(['name', 'value', 'label', 'checked', 'disabled', 'readonly', 'required', 'extend', 'class'])->merge(['class' => 'peer sr-only']) }}
    >
    <span
        class="flex size-4 shrink-0 items-center justify-center rounded border border-slate-500 bg-surface text-white transition-colors peer-checked:border-primary peer-checked:bg-primary peer-disabled:cursor-not-allowed peer-disabled:opacity-60 peer-checked:[&>svg]:opacity-100"
    >
        <svg
            class="size-3 opacity-0 transition-opacity"
            viewBox="0 0 16 16"
            fill="none"
            stroke="currentColor"
            stroke-width="2.5"
            stroke-linecap="round"
            stroke-linejoin="round"
            aria-hidden="true"
        >
            <path d="M12.207 4.793a1 1 0 010 1.414l-5 5a1 1 0 01-1.414 0l-2-2a1 1 0 011.414-1.414L6.5 9.086l4.293-4.293a1 1 0 011.414 0z" />
        </svg>
    </span>
    @if ($label || ! $slot->isEmpty())
        {{-- label = 纯文本；slot = 富文本（如「我已阅读并同意 <a>服务条款</a>」）—— 两者可只用其一，也可拼在一起 --}}
        <span>{{ $label }}{{ $slot }}</span>
    @endif
</label>
