{{-- x-form-item —— 表单字段单元（label + 控件 + help）；⚠️ layout 默认从父 x-form 继承（@aware）—— 整页横排只要在 [x-form] 上写一次。 --}}

@aware(['layout' => 'vertical'])

@props([
    'label'    => null,
    'name'     => null,
    'required' => false,
    'help'     => null,
    'error'    => null,
    'class'    => '',
    'layout'   => null,
    // ⚠️ label 的 for 指向的控件 id —— 不传就退回 name（多数控件的 id 是 `f-{name}`，两者不一致时点击 label 聚焦不到控件）。
    'for'      => null,
    // ⚠️ 字段错误槽位的**映射键**（如 `values.app_name`）—— 给了就渲染一个空的 [data-error-for] 槽位，供 AJAX 的 422 错误按 key 填进去。
    'errorFor' => null,
])

@php
    // horizontal = label 与控件同一行；vertical = label 在控件上方（默认）
    $horizontal = ($layout === 'horizontal');

    // ⚠️ 错误提示两种形态：带 errorFor → **空槽位**（红字由前端 JS 填），不带 → 服务端直接把错误文案渲染出来。
    $errorSlot = $errorFor !== null
        ? '<p class="la-error" data-error-for="'.$errorFor.'"'.($error ? ' data-show="true"' : '').'>'.e($error).'</p>'
        : ($error ? '<p class="mt-1 text-xs text-red-500">'.e($error).'</p>' : '');
@endphp

<div
    {{
$attributes->except(['label', 'name', 'required', 'help', 'error', 'class', 'layout', 'errorFor'])
        ->merge(['class' => ($horizontal ? 'la-form-item ' : '') . $class])
    }}
>
    @if ($label)
        <label
            for="{{ $for ?? $name }}"
            class="{{ $horizontal ? 'la-form-label' : 'block text-sm font-medium text-fg mb-1' }}"
        >
            @if ($horizontal)
                {{-- 横排：红星在文字**前**（配 .la-form-label::after 的自动冒号 → 「*昵称:」） --}}
                @if ($required)
                    <span class="la-req" title="{{ __('common.administrator.required') }}">*</span>
                @endif
                {{ $label }}
            @else
                {{-- ★ 竖排：红星同样在文字**前**（全站一条口径：*昵称）--}}
                @if ($required)
                    <span class="text-red-500" title="{{ __('common.administrator.required') }}">*</span>
                @endif
                {{ $label }}
            @endif
        </label>
    @endif

    @if ($horizontal)
        {{-- 横排：控件 + help + error 收进**第二列**（可收缩，防长内容撑破栅格） --}}
        <div class="min-w-0">
            {{ $slot }}

            {{-- ⚠️ **Parsley 错误落点** —— 客户端（Parsley）与服务端（422 回填）都落这里 → 同一个字段只会出现一处红字；
                 没有它：Parsley 把错误插在 input 后面、服务端的列表挂在容器末尾 → 两处红字。 --}}
            <div class="parsley-error-slot"></div>

            @if ($help && !$error)
                <p class="mt-1 text-xs text-muted">{{ $help }}</p>
            @endif

            {!! $errorSlot !!}
        </div>
    @else
        {{ $slot }}

        {{-- ⚠️ Parsley 错误落点（横排版的同一个位置，见上） --}}
        <div class="parsley-error-slot"></div>

        @if ($help && !$error)
            <p class="mt-1 text-xs text-muted">{{ $help }}</p>
        @endif

        {!! $errorSlot !!}
    @endif
</div>
