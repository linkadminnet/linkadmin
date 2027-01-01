{{-- x-icon —— 图标字段：字形图标（网格选择 / 手动填写）
⚠️ 注释里绝不能出现嵌套的注释标记 —— Blade 的注释正则非贪婪，遇到第一个闭标记就闭合 → 后面的内容变成正文 → 里面的 include 指令会被真的执行 → 无限递归 → 整页 500。 --}}

@props([
    'name'        => null,
    'value'       => null,
    'placeholder' => null,
    'disabled'    => false,
    'readonly'    => false,
    'required'    => false,
    'rules'       => [],
    'help'        => null,
    'extend'      => [],
    // 图标清单（图标名，不含 `ti` 前缀）—— 缺省 = 框架固定图标集
    'icons'       => null,
])

@php
    // ===== 图标清单 =====
    // ⚠️ 用**生成产物** `resources/css/tabler-icons.json`（= 固定清单裁出来的子集）——
    //    里面的名字才是字体里**真有字形**的那些；清单外的名字 → 静默空白。
    // ⚠️ 默认清单**整页只输出一份**（下方 @once → `<script id="la-icon-list">`），不再每个实例内联一遍；
    //    只有显式传了 `icons` 的实例才自带 data-icon-list（页面级那份不覆盖它）。
    $customIcons = is_array($icons) ? array_values($icons) : null;

    $value = (string) ($value ?? '');

    // ⚠️ 给 x-form.input 挂**定位标记**（shared/widgets/icon-picker.js 靠它找输入框）——
    //   x-form.input 没有「透传任意 attribute」的口子之外的通道，extend 就是那个口子。
    $extend = is_array($extend) ? $extend : [];
    $extend['data-icon-input'] = '';
@endphp

<div
    data-icon-field
    data-form-keep-enabled
    @if ($customIcons !== null) data-icon-list="{{ json_encode($customIcons) }}" @endif
    data-icon-readonly="{{ ($readonly || $disabled) ? '1' : '' }}"
>
    <div class="flex flex-wrap items-center gap-2">
        {{-- 预览（JS 按值渲染字形图标） --}}
        <span
            data-icon-preview
            class="inline-flex size-9 shrink-0 items-center justify-center rounded border border-line bg-surface-2 text-muted"
        ></span>

        <x-form.input
            :name="$name"
            :value="$value"
            :placeholder="$placeholder ?? __('common.ui.icon_name_e_g_ti_ti_home')"
            :disabled="$disabled"
            :readonly="$readonly"
            :required="$required"
            :rules="$rules"
            :extend="$extend"
            class="min-w-0 flex-1"
        />

        @unless ($readonly || $disabled)
            <button
                type="button"
                data-icon-choose
                class="shrink-0 rounded border border-line bg-surface px-3 py-2 text-sm text-fg hover:bg-surface-2"
            >
                {{ __('common.ui.icon_pick') }}
            </button>

            <button
                type="button"
                data-icon-clear
                class="shrink-0 rounded border border-line bg-surface px-3 py-2 text-sm text-muted hover:bg-surface-2"
            >
                {{ __('common.ui.clear') }}
            </button>
        @endunless
    </div>

    @if ($help)
        <p class="mt-2 text-xs text-muted">{{ $help }}</p>
    @endif

    {{-- 字形图标网格浮层 --}}
    <div data-icon-modal class="fixed inset-0 z-[80] hidden items-center justify-center p-4">
        <div data-icon-modal-cancel class="fixed inset-0 bg-slate-900/50"></div>

        <div class="relative z-10 flex max-h-[90vh] w-full max-w-2xl flex-col rounded-md bg-surface shadow-xl">
            <div class="flex items-center justify-between border-b border-line px-5 py-3">
                <h3 class="text-base font-semibold text-fg">{{ __('common.ui.pick_icon') }}</h3>
                <button
                    type="button"
                    data-icon-modal-cancel
                    class="rounded p-1 text-faint hover:bg-surface-2 hover:text-fg"
                >
                    <svg class="size-5" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" /></svg>
                </button>
            </div>

            <div class="border-b border-line px-5 py-3">
                <input
                    type="text"
                    placeholder="{{ __('common.ui.search_icons') }}"
                    class="w-full rounded border border-line bg-surface text-fg placeholder:text-faint px-3 py-1.5 text-sm focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"
                    data-icon-search
                >
            </div>

            <div class="flex-1 overflow-y-auto px-5 py-4">
                <p data-icon-empty class="hidden py-12 text-center text-sm text-muted">{{ __('common.ui.no_matching_icon') }}</p>
                <div data-icon-grid class="grid grid-cols-6 gap-1 sm:grid-cols-9 md:grid-cols-12"></div>
            </div>

            <div class="flex items-center justify-between border-t border-line px-5 py-3">
                <p class="text-xs text-muted">
                    {{ __('common.ui.icon_outside_set_blank') }}
                </p>
                <button
                    type="button"
                    data-icon-modal-cancel
                    class="rounded border border-line bg-surface px-3 py-1.5 text-sm text-fg hover:bg-surface-2"
                >
                    {{ __('common.marketplace.cancel') }}
                </button>
            </div>
        </div>
    </div>

    {{-- 默认图标清单整页只输出一份（实例显式传了 icons 时用自己那份 data-icon-list，见文件上方的 php 块） --}}
    @once('la-icon-list')
        @php
            $laIconList = array_keys(\App\Common\Support\Asset\TablerIcons::names());
            sort($laIconList);
        @endphp
        <script type="application/json" id="la-icon-list">{!! json_encode($laIconList, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
    @endonce
</div>
