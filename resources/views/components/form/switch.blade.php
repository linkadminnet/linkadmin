{{-- x-form.switch —— 开关字段（**左右结构**：左标题 + 说明 / 右开关）；⚠️ 提交「开 = 1 / 关 = 0」；**不套边框**（它是「常规左右结构」的一行，不是卡片）。
⚠️ hidden 的 0 必须排在 checkbox **前面**（同名时后提交的那个覆盖前面的）—— 关掉时才能提交 0。 --}}

@props([
    'name'     => null,
    'label'    => null,
    'help'     => null,
    'value'    => 0,
    'disabled' => false,
])

@php
    $on = in_array((string) $value, ['1', 'true', 'on', 'yes'], true);
@endphp

<div {{ $attributes->except(['name', 'label', 'help', 'value', 'disabled'])->merge(['class' => 'flex items-center justify-between gap-4']) }}>
    @if ($label || $help)
        <div class="min-w-0">
            @if ($label)
                <p class="text-sm font-medium text-fg">{{ $label }}</p>
            @endif
            @if ($help)
                <p class="mt-1 text-xs text-muted">{{ $help }}</p>
            @endif
        </div>
    @endif

    <label class="relative inline-flex shrink-0 cursor-pointer">
        <input type="hidden" name="{{ $name }}" value="0">
        <input
            type="checkbox"
            name="{{ $name }}"
            value="1"
            @checked($on)
            @disabled($disabled)
            class="peer sr-only"
        >
        {{-- ⚠️ 轨道要带定位上下文 —— 滑块是它的 ::after，绝对定位的参照物必须是轨道，否则滑块会按整行定位。
        ⚠️ 滑块用浅色（不能用表面色）—— 暗色下深色滑块压在深色轨道上几乎看不见。 --}}
        <span
            class="relative w-10 h-5 bg-line rounded-full peer-checked:bg-primary peer-focus:ring-2 peer-focus:ring-primary/20 transition after:content-[''] after:absolute after:top-0.5 after:left-0.5 after:bg-white after:rounded-full after:h-4 after:w-4 after:transition-all peer-checked:after:translate-x-5"
        ></span>
    </label>
</div>
