@php
    $minimal = $minimal ?? false;  // 登录/注册页用简化版（只 Logo + 返回首页）

    // 品牌区可被**业务**覆盖 —— 插件自带的门户页要用框架的顶栏骨架，但保留自己的 logo / 站名 / 首页链接
    //   $homeUrl —— logo 点的链接（默认框架首页）；$brandHtml —— 整个 logo 区（传了就整块替换）
    $homeUrl   = $homeUrl ?? route('web.home');
    $brandHtml = $brandHtml ?? null;

    // 框架/业务解耦：framework nav 不感知业务，所有顶部 items 由业务通过 @stack('nav_top_items') 注入
    //   → disable center 后栈为空，nav 完全无顶部链接（只剩 logo + 用户菜单）。
    $active = $active ?? '';

    // 该端多语言关闭 → 可切换语言列表为空 → **所有语言入口都不渲染**（简化 header / 桌面端切换器 / 移动端菜单里的「语言」行 —— 三处共用这一个判据）。
    $hasLocaleSwitcher = count(app(\App\Common\Services\Locale\LocaleService::class)
        ->switchableLocales(\App\Common\Services\Locale\LocaleService::AREA_WEB)) > 0;
@endphp

@if ($minimal)
    {{-- 简化 Header（登录/注册/忘记密码） --}}
    <header class="sticky top-0 z-50 border-b border-slate-200/70 bg-white/90 backdrop-blur">
        {{-- ⚠️ 宽度口径：简化 header 用和首页 header 主区域一样的常规宽度（la-container 满宽）—— 登录 / 注册 / 找回密码三页统一，
        → logo 落在主体内容区左线、「返回首页」落在右线，两侧对称。 --}}
        <div class="la-container flex h-16 items-center justify-between">
            <a href="{{ $homeUrl }}" class="flex items-center gap-2.5">
                @if ($brandHtml)
                    {!! $brandHtml !!}
                @else
                    {{-- 站点图标（后台登录页 / 后台侧栏同一个组件）—— 没配时回落站点名首字母方块 --}}
                    <x-layout.site-logo size="md" />
                    <span
                        class="text-[17px] font-extrabold tracking-tight text-slate-900">{{ $site ?? config('app.name') }}</span>
                @endif
            </a>
            {{-- i18n：语言切换（登录 / 注册 / 找回密码页也要切语言）；⚠️ 竖线必须跟着语言切换器走 —— 该端多语言关闭（或只剩一种语言）时切换器整体不渲染，竖线留着就成了「返回首页」左边一条无主的竖线。 --}}
            @php
                // ⚠️ $hasLocaleSwitcher 在文件头已算好（简化 header / 桌面端 / 移动端共用）
            @endphp
            <div class="flex items-center gap-3">
                @if ($hasLocaleSwitcher)
                    <x-nav.locale-switcher variant="web" layout="dropdown" />
                    <span class="hidden h-4 w-px bg-slate-200 sm:block"></span>
                @endif
                {{-- ⚠️ < sm 只剩箭头：必须给足点击区（36×36）+ aria-label（文字被 hidden 后读屏没有可读名字）。 --}}
                <a
                    href="{{ route('web.home') }}"
                    aria-label="{{ __('web.common.back_home') }}"
                    class="inline-flex h-9 w-9 items-center justify-center gap-1.5 rounded text-sm text-slate-500 transition hover:bg-slate-100 hover:text-brand-600 sm:h-auto sm:w-auto sm:px-2"
                >
                    <i class="ti ti-arrow-left"></i><span class="hidden sm:inline">{{ __('web.common.back_home') }}</span>
                </a>
            </div>
        </div>
    </header>
@else
    {{-- 完整 Header（所有其它页面） --}}
    <header class="sticky top-0 z-50 border-b border-slate-200/70 bg-white/90 backdrop-blur">
        <nav class="la-container flex h-16 items-center justify-between gap-4">
            {{-- 左组：logo + 业务注入的靠左导航组；⚠️ logo 与导航组必须放进同一个 flex 容器（外层 justify-between 只剩「左组 / 右组」两段）；
            ⚠️ 左组可收缩 + 站名截断 —— 窄屏 / 长站名下由站名让位，不把整条顶栏撑出横向滚动。 --}}
            <div class="flex min-w-0 items-center gap-6">
                <a href="{{ $homeUrl }}" class="flex min-w-0 items-center gap-2.5">
                    @if ($brandHtml)
                        {!! $brandHtml !!}
                    @else
                        {{-- 站点图标（后台登录页 / 后台侧栏同一个组件）—— 没配时回落站点名首字母方块 --}}
                        <x-layout.site-logo size="md" />
                        <span
                            class="truncate text-[17px] font-extrabold tracking-tight text-slate-900">{{ $site ?? config('app.name') }}</span>
                    @endif
                </a>

                {{-- Desktop menu —— 框架 nav 完全不感知业务：这里只提供空栈，由业务自己 push。 --}}
                <div class="la-nav hidden md:flex items-center gap-1">
                    @stack('nav_top_items')
                </div>
            </div>

            <div class="flex items-center gap-2 shrink-0">
                {{-- 业务可注入的顶栏右侧动作（全局搜索等）；⚠️ 单独开一个槽而不是塞进 nav_top_items —— 那一组是居中排布的。 --}}
                @stack('nav_top_actions')

                {{-- 语言切换放在顶栏右侧，且排在「登录/注册」「头像」前面 —— 放用户下拉里游客根本看不到；桌面端直接显示，< sm 收进汉堡菜单。
                     ⚠️ 多语言关闭 → 整块不渲染（切换器自己不出东西，留个空 div 也没意义）。 --}}
                @if ($hasLocaleSwitcher)
                    <div class="hidden sm:block">
                        <x-nav.locale-switcher variant="web" layout="dropdown" />
                    </div>
                @endif

                @auth('web')
                    @php
                        $navUser = auth('web')->user();
                        $navDisplay = $navUser->nickname ?: $navUser->username;
                        // 框架/业务解耦：nav 不含"我的主页 / 个人中心 / 已购插件 / 我的订单 /
                        // 我的收藏 / 我的推广 / 通知 / 账户设置"等业务菜单项,也不反向调用业务代码；
                        // 业务自己用 View::composer 把菜单项 + 通知铃铛 push 到 @stack('nav_user_extra') —— 框架层只保留:头像 + 可注入菜单 + 管理后台 + 退出登录。
                    @endphp

                    {{-- 业务可注入的快捷入口(通知铃铛 / 我的推广角标等)；disable center 时栈为空,nav 干净。 --}}
                    @stack('nav_user_extra')

                    <div class="relative" id="user-menu">
                        <button
                            type="button"
                            id="user-menu-button"
                            class="inline-flex items-center gap-2 px-2 sm:px-3 py-2 rounded text-sm hover:bg-slate-100"
                            aria-haspopup="true"
                            aria-expanded="false"
                            aria-controls="user-menu-dropdown"
                        >
                            {{-- 头像 —— ⚠️ 不挂等级角标：积分等级只在「用户中心侧栏」（SidenavLevelComposer）与「积分页等级卡」以纯文字展示。
                                 渲染统一走 [x-user.avatar]（顶栏 / 用户中心侧栏 / 账户设置页同一套样式，只是尺寸档不同）。 --}}
                            <x-user.avatar :user="$navUser" size="sm" />
                            {{-- 昵称可能很长 → 限宽 + 省略号（title 保留全文，鼠标悬停可见） --}}
                            <span class="hidden max-w-20 min-w-0 truncate sm:inline" title="{{ $navDisplay }}">{{ $navDisplay }}</span>
                            <svg class="w-4 h-4 text-slate-400" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path d="M19 9l-7 7-7-7" /></svg>
                        </button>
                        <div
                            id="user-menu-dropdown"
                            class="hidden opacity-0 transition-opacity absolute right-0 mt-2 w-56 bg-white shadow-lg rounded-card border border-slate-200 py-1.5 z-30 before:content-[''] before:absolute before:left-0 before:right-0 before:-top-2 before:h-2"
                        >
                            {{-- 框架/业务解耦：框架必显示的个人中心类菜单（framework 路由，disable center 也能用）—— 用户中心永远显示。 --}}
                            <a
                                href="{{ route('web.user.index') }}"
                                class="flex items-center gap-2 px-4 py-2 text-sm text-slate-700 hover:bg-slate-100 rounded-md mx-1"
                            >
                                <i class="ti ti-home text-slate-400"></i> {{ __('common.common.user_center') }}
                            </a>
                            @if (config('web.user.settings.nav_item', true))
                                <a
                                    href="{{ route('web.user.settings') }}"
                                    class="flex items-center gap-2 px-4 py-2 text-sm text-slate-700 hover:bg-slate-100 rounded-md mx-1"
                                >
                                    <i class="ti ti-settings text-slate-400"></i> {{ __('web.common.account_settings') }}
                                </a>
                            @endif

                            {{-- 业务可注入菜单（订单 / 收藏 / 推广 / 已购插件等），disable center 时栈为空不渲染；分隔线只放在「区块」之间。 --}}
                            @stack('nav_dropdown_extra')

                            {{-- 插件登记的用户中心菜单项里勾了 dropdown 的那些（可选，默认不出现）；⚠️ 与用户中心左侧栏是同一张表、同一套顺序（同一个 sort）→ 插件登记一次两处都出现。 --}}
                            @foreach (app(\App\Web\Registries\UserNavRegistry::class)->dropdownItems() as $item)
                                <a
                                    href="{{ $item['href'] }}"
                                    class="flex items-center gap-2 px-4 py-2 text-sm text-slate-700 hover:bg-slate-100 rounded-md mx-1"
                                >
                                    <i class="{{ $item['icon'] }} text-slate-400"></i> {{ $item['label'] }}
                                </a>
                            @endforeach


                            {{-- 管理员后台（仅 staff 用户可见，target=_blank 保留 web 端上下文）；⚠️ 跨端入口：admin 端关闭时 route('admin.console') 不存在。 --}}
                            @if ($navUser->isAdmin() && \App\Common\Support\EntryGate::enabled('admin'))
                                <div class="my-1 border-t border-slate-100 mx-3"></div>

                                <a
                                    href="{{ route('admin.console') }}"
                                    target="_blank"
                                    rel="noopener"
                                    class="flex items-center gap-2 px-4 py-2 text-sm text-slate-700 hover:bg-slate-100 rounded-md mx-1"
                                >
                                    <i class="ti ti-lock text-amber-500"></i>
                                    <span class="flex-1">{{ __('common.ui.admin_panel') }}</span>
                                    <i class="ti ti-external-link text-xs text-slate-400"></i>
                                </a>
                            @endif

                            {{-- 退出登录（始终置底 + 红色视觉分割）；那条边线是「拉伸线」（按钮撑满菜单宽度），属于系统区块内部。 --}}
                            <a
                                href="{{ route('web.logout') }}"
                                class="mx-0 w-full text-left flex items-center gap-2 px-4 py-2 text-sm text-rose-600 hover:bg-rose-50 border-t border-slate-100 mt-1 pt-2.5 rounded-b-lg"
                            >
                                <i class="ti ti-logout"></i> {{ __('common.ui.log_out') }}
                            </a>
                        </div>
                    </div>
                    {{-- hover 展开 / Esc 关闭 —— 交互在 resources/js/web/nav.js（走 web 端统一 bundle）。 --}}
                @else
                    {{-- 按钮样式：登录 = ghost（淡蓝底）+ ti-login 图标，注册 = primary + ti-user-plus 图标。
                         ⚠️ < md 收起（汉堡菜单里有同一组按钮，全宽只出现一次）—— 否则顶栏最小宽度约 370px（英文 408px），360 / 390 宽的手机横向溢出。 --}}
                    <a href="{{ route('web.login') }}" class="la-btn la-btn--ghost la-btn--sm hidden md:inline-flex">
                        <i class="ti ti-login"></i> {{ __('common.ui.log') }}
                    </a>
                    <a href="{{ route('web.register') }}" class="la-btn la-btn--primary la-btn--sm hidden md:inline-flex">
                        <i class="ti ti-user-plus"></i> {{ __('web.ui.register') }}
                    </a>
                @endauth

                {{-- Mobile menu button —— 开合 + aria-expanded + 图标切换在 resources/js/web/nav.js#bindMobileMenu。 --}}
                <button
                    type="button"
                    id="mobile-menu-button"
                    aria-controls="mobile-menu"
                    aria-expanded="false"
                    class="md:hidden p-2 rounded text-slate-600 hover:bg-slate-100"
                    aria-label="{{ __('web.ui.menu') }}"
                >
                    <svg data-menu-icon="open" class="w-6 h-6" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path d="M4 6h16M3 12h18M3 18h18" /></svg>
                    <svg data-menu-icon="close" class="hidden w-6 h-6" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path d="M6 18L18 6M6 6l12 12" /></svg>
                </button>
            </div>
        </nav>

        {{-- Mobile menu —— 移动端 items 走 nav_top_items_mobile，business 自己负责 mobile 样式；disable center 后栈为空 → 不显示任何链接。 --}}
        <div id="mobile-menu" class="hidden md:hidden border-t border-slate-200 bg-white">
            <div class="la-container py-2">
                @stack('nav_top_items_mobile')
                @guest('web')
                    <div class="border-t border-slate-100 my-2"></div>
                    <div class="grid grid-cols-2 gap-2 px-2">
                        <a href="{{ route('web.login') }}" class="la-btn la-btn--ghost la-btn--sm">{{ __('common.ui.log') }}</a>
                        <a href="{{ route('web.register') }}" class="la-btn la-btn--primary la-btn--sm">{{ __('web.ui.register') }}</a>
                    </div>
                @endguest

                {{-- 移动端的语言切换（顶栏那处在 < sm 被隐藏了）；放在登录/注册之后 —— 游客先看到注册按钮再看到语言，不抢主 CTA；
                     ⚠️ **多语言关闭时整行不渲染** —— 否则菜单里留一条空的「语言」行（切换器自己不出东西，只有标题）。 --}}
                @if ($hasLocaleSwitcher)
                    <div class="mt-2 flex items-center justify-between border-t border-slate-100 px-2 pt-2 sm:hidden">
                        <span class="text-xs text-slate-400">{{ __('common.ui.language') }}</span>
                        <x-nav.locale-switcher variant="web" layout="dropdown" />
                    </div>
                @endif
            </div>
        </div>
    </header>
@endif
