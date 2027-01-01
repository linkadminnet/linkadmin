{{-- x-form.datepicker —— HSDatepicker 日期选择（preline 5 + vanilla-calendar-pro）；⚠️ 书写约定：指令用 @@ 转义、组件写 [x-...]。 --}}
{{-- 懒加载（JS + vanilla-calendar-pro.css）由 resources/js/shared/widgets/datepicker.js 负责 —— 首次出现 [data-hs-datepicker] 才加载。 --}}

@props([
    'name'      => null,
    'value'     => null,
    'disabled'  => false,
    'readonly'  => false,
    'required'  => false,
    'rules'     => [],
    'extend'    => [],   // string|array —— data-hs-datepicker JSON 配置
])

@php
    // 1. required=true 快捷方式 → 注入 'required' 到 rules
    if ($required && !in_array('required', $rules, true)) {
        $rules = array_merge(['required'], $rules);
    }

    // 2. extend → data-hs-datepicker JSON
    $dpConfig = [];
    if (is_string($extend)) {
        $decoded = json_decode($extend, true);
        $dpConfig = is_array($decoded) ? $decoded : [];
    } elseif (is_array($extend)) {
        $dpConfig = $extend;
    }

    // 3. value → selectedDates（preline HSDatepicker 期望数组形式）
    // 优先级：extend.selectedDates > value（string 转 [value]）
    if ($value !== null && $value !== '' && empty($dpConfig['selectedDates'])) {
        $dpConfig['selectedDates'] = is_array($value) ? $value : [$value];
    }

    // 3.1 dateMin 默认值：⚠️ preline 的 HSDatepicker **默认 dateMin = 今天** → 过去的日期**根本选不了**，
    //    这里给一个「足够早」的下界；调用方自己写了 dateMin 就不动。
    if (empty($dpConfig['dateMin'])) {
        $dpConfig['dateMin'] = '1970-01-01';
    }

    // 4. rules → Parsley data-parsley-* attrs（全仓唯一的翻译点）
    //    ⚠️ 别在这里重抄一份 —— min/max 的语义随类型变、integer 不能译成 digits，抄歪一处就是「合法值被前端误拒」。
    $parsleyAttrs = \App\Common\Helpers\ParsleyAttrs::fromRules((array) $rules);
@endphp

@php
    // 圆角默认 4px（对齐 .la-input / .la-select-toggle）；调用方自己写了任意圆角 → 不注入默认值。
    $__callerClass = $attributes->get('class', '');
    if (is_array($__callerClass)) {
        $__callerClass = implode(' ', $__callerClass);
    }
    $__hasOwnRadius = (bool) preg_match('/(?:^|[\s:])rounded(?:-[^\s]+)?(?:\s|$)/', (string) $__callerClass);
    $__inputClass = implode(' ', array_filter([
        'hs-datepicker', 'py-3', 'px-4', 'pl-9', 'block', 'w-full', 'leading-none',
        'border', 'border-line', 'bg-surface', 'text-fg', 'placeholder:text-faint',
        $__hasOwnRadius ? '' : 'rounded',
        'text-sm', 'focus:border-primary', 'focus:ring-primary/20',
        'disabled:opacity-50', 'disabled:pointer-events-none',
    ]));
@endphp

<div class="relative">
    <input
        id="f-{{ $name }}"
        name="{{ $name }}"
        type="text"
        placeholder="{{ __('common.ui.select_date') }}"
        readonly
        @disabled($disabled)
        @if ($readonly) readonly @endif
        value="{{ is_array($value) ? implode(', ', $value) : $value }}"
        @foreach ($parsleyAttrs as $__k => $__v) {{ $__k }}="{{ $__v }}" @endforeach
        data-hs-datepicker='@json($dpConfig)'
        {{
$attributes->except([
            'name', 'value', 'disabled', 'readonly', 'required', 'rules', 'extend',
        ])->merge(['class' => $__inputClass])
}}
    >
    {{-- 日历图标：用百分比定位相对 input 高度垂直居中；⚠️ 别再改成固定偏移 —— input 的 padding / 行高一变就错位。 --}}
    <svg
        class="absolute left-2 top-1/2 -translate-y-1/2 size-4 text-faint pointer-events-none shrink-0"
        fill="none"
        stroke="currentColor"
        stroke-width="2"
        viewBox="0 0 24 24"
        stroke-linecap="round"
        stroke-linejoin="round"
        aria-hidden="true"
    >
        <path d="M8 7V3m8 4V3M3 11h18M5 21h14a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2z"></path>
    </svg>
</div>

