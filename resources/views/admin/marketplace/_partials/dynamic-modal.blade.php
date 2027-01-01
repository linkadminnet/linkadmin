{{-- 通用 dynamic modal —— 对齐 addons.js 的 A.modal.open({title, html}) 模式；⚠️ 行为代码在独立文件里（static/admin/mods/marketplace/dynamic-modal.js）。 --}}

@php

    // 页面文案（服务端翻译）→ 前端 JS 用。
    // 本 partial 在子视图里被 include（Laravel 先渲子视图）→ 这里填的值一定赶得上 layout head 里页面级配置组件的那一次输出。

    \App\Common\Support\PageConfig::instance()->setStrings('modal', [
        'hint' => __('admin.marketplace.hint'),
    ]);
@endphp

<div id="addons-dynamic-modal"
     data-size="md"
     class="hs-overlay hidden fixed top-0 left-0 w-full h-full z-50 overflow-y-auto bg-slate-900/50 backdrop-blur-sm"
     role="dialog"
     tabindex="-1"
     aria-labelledby="addons-dynamic-modal-title">

    {{-- ⚠️ 弹窗上下左右居中 —— 别用内层 mt-14（距顶 56px）：那是 preline 的默认「顶部留白」惯例，但后台弹窗看着就是「吊在上面」。 --}}
    <div class="flex min-h-full items-center justify-center p-3 sm:p-6">

        <div data-mk-modal-card
             class="w-full rounded-md border border-line bg-surface shadow-xl overflow-hidden opacity-0 ease-out transition-all hs-overlay-open:opacity-100 hs-overlay-open:duration-500">

            <div class="flex items-center justify-between px-5 py-3 border-b border-line">
                <h3 id="addons-dynamic-modal-title" class="text-base font-semibold text-fg">Title</h3>
                <button type="button" data-mk-cancel
                        class="size-8 inline-flex justify-center items-center rounded text-muted hover:bg-surface-2 transition disabled:opacity-40 disabled:hover:bg-transparent">
                    <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12"/></svg>
                </button>
            </div>

            <div id="addons-dynamic-modal-body"></div>

        </div>
    </div>
</div>

{{-- 行为代码在独立文件里（type=module → defer 到解析完再跑，DOM 骨架此时已在文档里）；?v= 带资产版本号，改了文件版本号就变。 --}}
<script type="module" src="{{ asset('static/admin/mods/marketplace/dynamic-modal.js') }}?v=@assetVersion"></script>
