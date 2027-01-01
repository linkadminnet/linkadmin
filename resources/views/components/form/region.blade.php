{{-- x-form.region —— 地区选择（省 / 市 / 区 / 街道 四级）；⚠️ **数据源 = 服务端 `sys_region` 表**（AJAX 懒加载：点哪一级拉哪一级），端点 = `admin.region.tree` / `web.region.tree`。
⚠️ **值的口径由 `value-type` 决定**（默认 code）：`name` → 显示文本（原值直接放可见输入框）；`code` / `id` → **原值放隐藏域**、可见输入框只显示文本 —— 要 code / id 就监听 `cp:updated` 事件。 --}}

@props([
    'name'        => null,
    'value'       => null,
    'level'       => 'district',   // province | city | district | street（最深可选到哪一级）
    'simple'      => false,        // true → 显示时去掉「省 / 市 / 自治区」后缀
    'valueType'   => 'code',       // name | code | id
    'source'      => null,         // 数据源 URL（null = 取页面级配置 region.url，按端自动选）
    'placeholder' => null,
    'disabled'    => false,
    'readonly'    => false,
    'required'    => false,
    'rules'       => [],
])

@php
    // 1. required=true 快捷方式 → 注入 'required' 到 rules
    if ($required && !in_array('required', $rules, true)) {
        $rules = array_merge(['required'], $rules);
    }

    // 2. rules → Parsley data-parsley-* attrs（全仓唯一的翻译点）
    //    ⚠️ 别在这里重抄一份 —— min/max 的语义随类型变、integer 不能译成 digits，抄歪一处就是「合法值被前端误拒」。
    $parsleyAttrs = \App\Common\Helpers\ParsleyAttrs::fromRules((array) $rules);

    // 3. 原值 → 显示文本：name 口径原值就是文本；code / id 口径要反查整条链拼出「省 / 市 / 区 / 街道」。
    $rawValue = $value === null ? '' : (string) $value;
    $display  = $rawValue;

    if ($valueType !== 'name' && $rawValue !== '') {
        $chain = $valueType === 'id'
            ? \App\Common\Models\Region::chainOf((int) $rawValue)
            : \App\Common\Models\Region::chainByCode($rawValue);

        $display = collect($chain)
            ->map(fn ($r) => $simple ? \App\Common\Models\Region::plainName($r->name) : $r->name)
            ->implode(' / ');
    } elseif ($simple && $display !== '') {
        $display = collect(explode(' / ', $display))
            ->map(fn ($p) => \App\Common\Models\Region::plainName(trim($p)))
            ->implode(' / ');
    }
@endphp

@if ($valueType === 'name')
    {{-- name 口径：原值 = 文本 → 可见输入框自己就是提交域 --}}
    <input
        type="text"
        id="f-{{ $name }}"
        name="{{ $name }}"
        value="{{ $display }}"
        placeholder="{{ $placeholder ?? __('common.ui.select_region') }}"
        data-toggle="region"
        data-level="{{ $level }}"
        data-simple="{{ $simple ? 'true' : 'false' }}"
        data-value-type="{{ $valueType }}"
        @if ($source) data-source="{{ $source }}" @endif
        @disabled($disabled)
        @if ($readonly) readonly @endif
        @foreach ($parsleyAttrs as $__k => $__v) {{ $__k }}="{{ $__v }}" @endforeach
        {{
    $attributes->except([
            'name', 'value', 'level', 'simple', 'valueType', 'source', 'placeholder', 'disabled', 'readonly', 'required', 'rules',
        ])->merge(['class' => 'la-input w-full'])
}}
    >
@else
    {{-- code / id 口径：**隐藏域提交原值**（name 归它），可见输入框只显示文本（不提交，避免同名两值） --}}
    <input type="hidden" id="f-{{ $name }}-value" name="{{ $name }}" value="{{ $rawValue }}" data-region-value>
    <input
        type="text"
        id="f-{{ $name }}"
        value="{{ $display }}"
        placeholder="{{ $placeholder ?? __('common.ui.select_region') }}"
        data-toggle="region"
        data-level="{{ $level }}"
        data-simple="{{ $simple ? 'true' : 'false' }}"
        data-value-type="{{ $valueType }}"
        @if ($source) data-source="{{ $source }}" @endif
        @disabled($disabled)
        @if ($readonly) readonly @endif
        @foreach ($parsleyAttrs as $__k => $__v) {{ $__k }}="{{ $__v }}" @endforeach
        {{
    $attributes->except([
            'name', 'value', 'level', 'simple', 'valueType', 'source', 'placeholder', 'disabled', 'readonly', 'required', 'rules',
        ])->merge(['class' => 'la-input w-full'])
}}
    >
@endif
