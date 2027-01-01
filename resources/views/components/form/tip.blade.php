{{-- x-form.tip —— 字段 label 旁的「问号」说明（hover / focus 弹出）。
     ⚠️ 浮层由 shared/overlay/tip.js 挂到 body 并在视口内夹紧 / 上下翻转 —— 纯 CSS 绝对定位的 tips 在弹窗 iframe 里会被裁掉一半。 --}}

@props([
    'text',
    'label' => null,
])

@php
    $label = $label ?: __('common.ui.help');
@endphp

<span
    class="inline-flex"
    tabindex="0"
    aria-label="{{ $label }}"
    data-tip="{{ $text }}"
>
    <span class="inline-flex size-4 items-center justify-center rounded-full border border-line text-[10px] font-semibold leading-none text-muted">?</span>
</span>
