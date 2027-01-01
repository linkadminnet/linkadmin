{{-- 框架页脚 —— lite 极简版式（对齐 linkadmin-web-lite 静态稿）；⚠️ startPush($stack, $content) 的 $content 不能是空串（会让 Laravel 报错）。 --}}

@php
    // ⚠️ 先取内容再决定渲染哪个：栈为空 → $customFooter 为 '' → 走框架默认页脚。
    //    不能写成 `@stack('footer')` + `@if`，那样会把栈内容渲染两遍。
    $customFooter = $__env->yieldPushContent('footer');
@endphp
{!! $customFooter !!}
@if (trim($customFooter) === '')
    <footer class="border-t border-slate-200 bg-white">
        <div class="la-container py-6">
            @stack('footer_extra')
            <div class="text-center text-sm text-slate-500">
                <span>© {{ date('Y') }} {{ $site ?? config('app.name') }} · {{ __('web.ui.all_rights_reserved') }}</span>
            </div>
        </div>
    </footer>
@endif
