{{-- x-input —— input 基础字段；⚠️ 书写约定：指令用 @@ 转义、组件写 [x-...]。 --}}

@props([
    'name'        => null,
    'id'          => null,   // 控件 id —— 不传就按 `f-{name}` 推
    'type'        => 'text',
    'value'       => null,
    'placeholder' => null,
    'disabled'    => false,
    'readonly'    => false,
    'required'    => false,
    'rules'       => [],
    'extend'      => [],   // array —— 额外 HTML 属性（maxlength / min / max / step / pattern / ...）
])

@php
    // 1. required=true 快捷方式 → 注入 'required' 到 rules
    if ($required && !in_array('required', $rules, true)) {
        $rules = array_merge(['required'], $rules);
    }

    // 2. extend → HTML attribute bag（任何额外属性）
    $extraAttrs = [];
    if (is_string($extend)) {
        $decoded = json_decode($extend, true);
        $extraAttrs = is_array($decoded) ? $decoded : [];
    } elseif (is_array($extend)) {
        $extraAttrs = $extend;
    }

    // 2.1 圆角：默认 4px —— 对齐 .la-input 与 .la-select-toggle。
    //   ⚠️ 调用方自己写了任意圆角 → 不注入默认值：Tailwind 同优先级 utility 看的是样式表顺序，
    //      两个都写的话「谁的圆角生效」取决于编译顺序，不可控 —— 只能二选一。
    $callerClass = $attributes->get('class', '');
    if (is_array($callerClass)) {
        $callerClass = implode(' ', $callerClass);
    }
    $hasOwnRadius = (bool) preg_match('/(?:^|[\s:])rounded(?:-[^\s]+)?(?:\s|$)/', (string) $callerClass);
    $radiusClass   = $hasOwnRadius ? '' : 'rounded';

    // 颜色一律走设计 token —— 写死 slate/blue 的话换主题色板时输入框不跟着变，暗色下还是白底深字。
    $defaultClass = implode(' ', array_filter([
        'w-full', 'px-3', 'py-2', $radiusClass,
        'border', 'border-line', 'bg-surface', 'text-sm', 'text-fg',
        'placeholder:text-faint', 'focus:border-primary', 'focus:ring-2',
        'focus:ring-primary/20', 'focus:outline-none',
        'disabled:opacity-60', 'disabled:cursor-not-allowed',
    ]));

    // 3. rules → Parsley data-parsley-* attrs（全仓唯一的翻译点）
    //    ⚠️ 别在这里重抄一份 —— min/max 的语义随类型变、integer 不能译成 digits，抄歪一处就是「合法值被前端误拒」。
    $parsleyAttrs = \App\Common\Helpers\ParsleyAttrs::fromRules((array) $rules, (string) $type);
@endphp

<input
    id="{{ $id ?? 'f-'.$name }}"
    name="{{ $name }}"
    type="{{ $type }}"
    value="{{ $value }}"
    @if ($placeholder) placeholder="{{ $placeholder }}" @endif
    @disabled($disabled)
    @if ($readonly) readonly @endif
    @if ($required) required @endif
    @foreach ($parsleyAttrs as $__k => $__v) {{ $__k }}="{{ $__v }}" @endforeach
    @foreach ($extraAttrs as $__k => $__v) {{ $__k }}="{{ $__v }}" @endforeach
    {{
$attributes->except([
        'name', 'type', 'value', 'placeholder', 'disabled', 'readonly',
        'required', 'rules', 'extend',
    ])->merge(['class' => $defaultClass])
}}
>
