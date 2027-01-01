{{-- 语言切换器（i18n 机制层，框架横切组件）；⚠️ 别再把按钮上的地球图标去掉 —— 那是把「下拉语言前不需要图标」读成了「整个按钮不要图标」。 --}}
@php
    $variant = $variant ?? 'admin';
    $layout  = $layout ?? 'list';           // list | dropdown | details
    $isAdmin   = $variant !== 'web';
    $isDropdown = $layout === 'dropdown';
    $isDetails  = $layout === 'details';

    /** @var \App\Common\Services\Locale\LocaleService $localeService */
    $localeService = app(\App\Common\Services\Locale\LocaleService::class);

    // 该端多语言关闭 → 可切换语言列表为空 → 整体不渲染
    $area    = $isAdmin ? \App\Common\Services\Locale\LocaleService::AREA_ADMIN
                        : \App\Common\Services\Locale\LocaleService::AREA_WEB;
    $items   = $localeService->switchableLocales($area);
    $current = app()->getLocale();
    $action  = $action ?? null;

    // list 版式（竖排语言项）的配色
    $btnClass  = $isAdmin
        ? 'flex w-full items-center gap-2 rounded px-3 py-2 text-xs transition hover:bg-surface-2'
        : 'flex w-full items-center gap-2 px-4 py-2 text-sm rounded-md mx-1 transition hover:bg-surface-2';
    $onClass   = 'text-primary font-semibold';
    $offClass  = '';

    $checkClass = 'text-primary';

    // dropdown / details 版式（触发按钮 + 面板）的配色
    // ⚠️ `$textClass` / `$hoverClass` 用于**深色背景**的页面（后台登录页：按钮浮在深色渐变上）：
    //    默认的 text-muted / text-fg 是深色 → 看不见；默认的 hover:bg-surface-2 是**近白底**
    //    → 深底上浅字、hover 时浅字压浅底，**两种状态都看不清**。
    //    深色页面传 text-class（浅色文字）+ hover-class（同色系半透明底），
    //    **文字色在常态与 hover 下保持一致**，两种状态都可读。
    //    ⚠️ 按钮 = **图标 + 文字**（明确要保留图标）：
    //       图标走按钮自己的颜色（text-muted），文字走 label 的颜色（text-fg）→ 两段颜色分开；
    //       深色页面传 text-class 时两段一起变浅。
    $ddBtnClass   = $isAdmin
        ? 'flex items-center gap-1.5 rounded p-2 transition ' . ($hoverClass ?? 'hover:bg-surface-2') . ' ' . ($textClass ?? 'text-muted')
        : 'flex items-center gap-1.5 rounded p-2 text-muted transition hover:bg-surface-2';
    $ddLabelClass = $isAdmin
        ? 'hidden text-xs font-medium md:block ' . ($textClass ?? 'text-fg')
        : 'hidden text-xs font-medium text-fg sm:block';
    // 面板：dropdown 版式走 preline（要 hidden 类，由 JS 摘掉）；
    // details 版式不用 hidden（details 的显隐由 CSS 的 [open] 规则管，见 locale.css）
    $ddPanelClass = $isAdmin
        ? 'locale-dd-panel w-44 rounded-card border border-line bg-surface p-1.5 shadow-card-lg'
        : 'locale-dd-panel w-44 rounded-md border border-line bg-surface p-1.5 shadow-lg';
    if ($isDropdown) {
        $ddPanelClass = 'hs-dropdown-menu hidden ' . $ddPanelClass;
    }
    // 容器：dropdown 版式挂 preline 的 hs-dropdown；details 版式挂原生 details
    $ddWrapClass = $isDropdown
        ? 'locale-dd hs-dropdown relative inline-flex'
        : 'locale-dd locale-dd-details relative inline-flex';
    // 触发按钮上的**地球图标**（内联 SVG，不依赖图标字体子集）——
    //按钮要「图标 + 文字」，图标在语言名**前面**；
    //   下拉**面板里**的语言项才是不带图标、只有文字。
    $globe = '<svg class="h-5 w-5 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 21a9 9 0 100-18 9 9 0 000 18z" /><path stroke-linecap="round" stroke-linejoin="round" d="M3.6 9h16.8M3.6 15h16.8" /><path stroke-linecap="round" stroke-linejoin="round" d="M12 3a13.5 13.5 0 000 18 13.5 13.5 0 000-18z" /></svg>';
@endphp

@if (count($items) > 1)
    @php
        // 路由名在渲染期才解析：多语言关闭时组件整体不渲染，这里根本不会执行
        $action = $action ?: route($isAdmin ? 'admin.locale.switch' : 'web.locale.switch');
    @endphp

    @if ($isDropdown || $isDetails)
        {{-- 触发按钮 = **图标 + 文字**（按钮要保留图标）。
             面板里的语言项 = 只有文字（没有图标）+ 当前语言对勾。 --}}
        @if ($isDetails)
            {{-- 原生 details 版式：不引 Preline 的页面用（安装向导）。零 JS 依赖。 --}}
            <details class="{{ $ddWrapClass }}" data-locale-switcher data-locale-details>
                <summary
                    class="{{ $ddBtnClass }} list-none"
                    title="{{ __('common.ui.language') }}"
                    aria-label="{{ __('common.ui.language') }}"
                >
                    {!! $globe !!}
                    <span class="{{ $ddLabelClass }}">{{ $localeService->labelFor($current) }}</span>
                </summary>
                <div class="{{ $ddPanelClass }}">
                    {{-- 面板内容 = list 版式。子组件显式传 layout="list" → 不会递归回 dropdown。 --}}
                    <x-nav.locale-switcher :variant="$variant" layout="list" />
                </div>
            </details>
        @else
            {{-- preline 下拉版式 --}}
            <div class="{{ $ddWrapClass }}" data-locale-switcher data-hs-dropdown='{"placement": "bottom-right"}'>
                <button
                    type="button"
                    title="{{ __('common.ui.language') }}"
                    aria-label="{{ __('common.ui.language') }}"
                    class="{{ $ddBtnClass }}"
                >
                    {!! $globe !!}
                    <span class="{{ $ddLabelClass }}">{{ $localeService->labelFor($current) }}</span>
                </button>
                <div class="{{ $ddPanelClass }}">
                    {{-- 面板内容 = list 版式。子组件显式传 layout="list" → 不会递归回 dropdown。 --}}
                    <x-nav.locale-switcher :variant="$variant" layout="list" />
                </div>
            </div>
        @endif
    @else
        <div>
            @foreach ($items as $code)
                <a
                    href="{{ $action }}?locale={{ urlencode($code) }}"
                    class="{{ $btnClass }} {{ $code === $current ? $onClass : $offClass }}"
                    @if ($code === $current) aria-current="true" @endif
                >
                    <span class="flex-1 text-left">{{ $localeService->labelFor($code) }}</span>
                    @if ($code === $current)
                        {{-- 选中标记用内联 SVG（不依赖图标字体子集） --}}
                        <svg
                            class="h-3.5 w-3.5 shrink-0 {{ $checkClass }}"
                            fill="none"
                            viewBox="0 0 24 24"
                            stroke-width="2"
                            stroke="currentColor"
                            aria-hidden="true"
                        >
                            <path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75l6 6 9-13.5" />
                        </svg>
                    @endif
                </a>
            @endforeach
        </div>
    @endif
@endif
