{{-- x-form.slider —— 滑块（preline range-slider + nouislider）⚠️ nouislider 是它的 peer 依赖（dist 里是 external），没有它插件不可用。 --}}

@props([
    'name'      => null,
    'value'     => 0,
    'min'       => 0,
    'max'       => 100,
    'step'      => 1,
    'range'     => false,   // true → 双滑块（区间选择）
    'prefix'    => '',
    'postfix'   => '',
    'showValue' => true,    // 是否在右侧显示当前值
    'disabled'  => false,
    'required'  => false,
    'rules'     => [],
])

@php
    // 1. 起止值（区间模式下 value 允许只给一个 → 另一个取 min/max）
    $min = (float) $min;
    $max = (float) $max;
    $step = (float) $step > 0 ? (float) $step : 1;

    if ($range) {
        $raw = is_array($value) ? array_values($value) : [$value, $value];
        $start = [(float) ($raw[0] ?? $min), (float) ($raw[1] ?? $max)];
    } else {
        $start = [(float) (is_array($value) ? (array_values($value)[0] ?? $min) : $value)];
    }

    // 2. preline range-slider 配置
    // ⚠️ **cssClasses 必须给**（哪怕空对象）：preline 的 processClasses() 直接
    //    Object.keys(dataOptions.cssClasses) → 缺这个键直接抛
    //    "Cannot convert undefined or null to object" → 滑块整个不渲染（零报错）。
    $config = [
        'cssClasses' => new \stdClass(),
        'start'   => $start,
        'connect' => $range ? true : 'lower',
        'step'    => $step,
        'range'   => ['min' => $min, 'max' => $max],
    ];
    if ($prefix !== '' || $postfix !== '') {
        $config['formatter'] = ['prefix' => $prefix, 'postfix' => $postfix];
    }
    if ($disabled) {
        $config['disabled'] = true;
    }

    // 3. rules → Parsley data-parsley-* attrs（隐藏域也要能被校验）
    if ($required && !in_array('required', $rules, true)) {
        $rules = array_merge(['required'], $rules);
    }
    //    ⚠️ 滑块的值是**数值** → min/max 按数值判（不是字符串长度）—— 详见 App\Common\Helpers\ParsleyAttrs
    $parsleyAttrs = \App\Common\Helpers\ParsleyAttrs::fromRules((array) $rules, 'number');

    $hiddenValue = is_array($value) ? implode(',', array_map('strval', $value)) : (string) $value;
@endphp

<div class="hs-range-slider-wrapper" data-slider data-slider-step="{{ $step }}">
    <input
        type="hidden"
        name="{{ $name }}"
        value="{{ $hiddenValue }}"
        data-slider-input
        @foreach ($parsleyAttrs as $__k => $__v) {{ $__k }}="{{ $__v }}" @endforeach
    >
    <div data-hs-range-slider='@json($config)' data-slider-track class="la-range-slider mt-2"></div>
    @if ($showValue)
        <span class="hs-range-slider-current-value text-sm text-muted" data-slider-output></span>
    @endif
</div>
