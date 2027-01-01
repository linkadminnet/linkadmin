{{-- x-form —— 表单容器（走 form.js 统一提交，默认带 submit 按钮，支持弹窗 footer 转发）；⚠️ 书写约定：指令用 @@ 转义、组件写 [x-...]。 --}}

@props([
    'method'     => 'POST',
    'action'     => '',
    'id'         => null,
    'class'      => 'space-y-4',
    'enctype'    => null,
    'validate'   => 'parsley',
    'noValidate' => true,
    'form'       => null,
    // ★ layout：字段排布模式，被内部的 x-form-field / x-form-item 通过 @aware 继承
    //   'vertical'（默认，label 在控件上方）/ 'horizontal'（label 与控件同一行）；写一次即整页生效
    'layout'     => 'vertical',
    // ★ CRUD 默认 —— 底部自带一个主操作 save 按钮
    'showSubmit'  => true,
    'submitLabel' => null,
    'submitClass' => 'rounded bg-primary px-5 py-2 text-sm font-medium text-primary-foreground hover:bg-primary/90',
    // ★ 重置按钮（排在保存之后）
    'showReset'   => true,
    'resetLabel'  => null,
    'resetClass'  => 'rounded border border-line bg-surface px-5 py-2 text-sm font-medium text-fg hover:bg-surface-2',
])

@php
    // 只支持 GET / POST（后端没有 PUT / PATCH / DELETE 路由）—— 其余一律按 POST 发。
    $realMethod = strtoupper($method) === 'GET' ? 'GET' : 'POST';
    // ⚠️ 按钮文案**默认走 `__()`**—— 不能把 `__('Save')` 写进 props 的默认值：
    //   那是**常量表达式**位置，PHP 不允许函数调用。所以默认给 null，在模板里再解析。
    $submitLabel = $submitLabel ?? __('common.user.save');
    $resetLabel  = $resetLabel  ?? __('common.user.reset');
@endphp

<form
    id="{{ $id }}"
    method="{{ $realMethod }}"
    action="{{ $action }}"
    data-form-shell
    @if ($validate) data-validate="{{ $validate }}" @endif
    @if ($noValidate) novalidate @endif
    @if ($enctype) enctype="{{ $enctype }}" @endif
    {{ $attributes->except(['method', 'action', 'id', 'class', 'enctype', 'validate', 'noValidate', 'form', 'showSubmit', 'submitLabel', 'submitClass'])->merge(['class' => $class]) }}
>
    @if ($realMethod !== 'GET')
        @csrf
    @endif

    {{ $slot }}

    {{-- ★ 弹窗 footer 转发：容器 data-form-actions 被 modal.js 扫描到后克隆 button 到弹窗 footer、原容器隐藏；
    即使 showSubmit=false，只要 form 内有 [data-form-actions] 容器也能触发。 --}}
    @if ($showSubmit)
        {{-- 按钮行**居中**、保存在前重置在后 —— 与弹窗 footer 接管后的排布一致 --}}
        <div data-form-actions class="flex flex-wrap items-center justify-center gap-3 border-t border-line pt-5 mt-6">
            <button type="submit" class="{{ $submitClass }}">{{ $submitLabel }}</button>

            {{-- ★重置按钮 —— type="reset" 走原生 HTML form reset，data-form-reset 留作后续自定义 JS hook；排在保存之后 --}}
            @if ($showReset)
                <button type="reset" data-form-reset class="{{ $resetClass }}">{{ $resetLabel }}</button>
            @endif

            {{-- 命名插槽 actions:额外按钮(排在保存 / 重置之后) --}}
            {{ $actions ?? '' }}
        </div>
    @endif
</form>
