@extends('admin::layouts.embed', ['title' => $title])

@php

    // 页面级配置的服务端装配（单点）：改造前这一整段是内联 script，现在由页面级配置组件在 head 里输出一段 window.__config。
    // ⚠️ 端点清单只在这里改一处 —— 前端（browse.js / upload.js）统一从 window.__config.market.urls 读。

    \App\Common\Support\PageConfig::instance()->set('market', [
        'ajaxURL' => $ajaxURL,
        'csrf'    => csrf_token(),
        'urls'    => [
            'install'    => route('admin.marketplace.install'),

            // ⚠️ 插件名走 query（?name=xxx），不拼进 path —— path 里放 {name} 会和字面量路径撞名 → 静默 404

            'dependencies' => route('admin.marketplace.plugins.dependencies'),

            // 已安装插件的依赖清单（读本地 addon.json 的 requires 段）—— 与 dependencies 是两个端点：那个是「装之前」（读市场包内），这个是「装好了」（读本地，不必回市场拉包）。

            'installedDependencies' => route('admin.marketplace.plugins.installed.dependencies'),

            // 谁依赖这个插件（禁用 / 卸载前弹窗提示用；用户点「继续」→ 带 force 照做）。

            'dependents' => route('admin.marketplace.plugins.dependents'),
            'enable'     => route('admin.marketplace.plugins.enable'),
            'disable'    => route('admin.marketplace.plugins.disable'),
            'upgrade'    => route('admin.marketplace.plugins.upgrade'),
            'uninstall'  => route('admin.marketplace.plugins.uninstall'),

            // 卸载弹窗要按插件实际情况给勾选项 → 先问「它有没有配置 / 有哪些表」

            'uninstallInfo' => route('admin.marketplace.plugins.uninstall.info'),
            'configPage' => route('admin.marketplace.plugins.config'),
            'login'      => url('admin/marketplace/login'),
            // 市场登录的图形验证码（市场端出题 → 框架代理 → 浏览器内联 data URI）
            'captcha'    => url('admin/marketplace/captcha'),
            'logout'     => url('admin/marketplace/logout'),

            // 市场用户信息（实时「已购插件数」+ 已购插件页绝对地址）—— 会员信息弹窗用

            'userinfo'   => url('admin/marketplace/user'),

            // 市场站点级信息（站点地址 / 注册地址 / 插件分类）—— 一个接口拿全；懒加载：首屏不等它（跨主机时最多 5s，不能拖住页面渲染）

            'marketConfig' => route('admin.marketplace.market.config'),

            // 「已购插件」清单端点（登录市场账号后才用）—— 返回形状与 market/list 同构 → 前端换数据源时表格不用改。

            'owned'      => route('admin.marketplace.my-addons'),

            // 本地安装（市场页里的「本地安装」弹窗 + 独立的「本地安装」页共用）

            'uploadStore'   => route('admin.marketplace.upload.store'),
            'uploadInstall' => route('admin.marketplace.upload.install'),
        ],
        'systemVersion' => $systemVersion,

        // 插件「无图标时」的替代头像配色白名单 —— 框架 AddonIconPalette 是唯一权威（market.js 只认表内的渐变，表外的值回落到 defaultGradient）。

        'gradients' => \App\Common\Services\Addon\AddonIconPalette::GRADIENTS,
        'defaultGradient' => \App\Common\Services\Addon\AddonIconPalette::DEFAULT_GRADIENT,

        // ⚠️ 没有「市场站点地址」的本地默认值 —— 站点地址 / 注册地址只有市场自己知道 → 市场不可达时前端不显示登录 / 注册入口。

        'adminAuth' => auth('admin')->check(),
        'adminLoginUrl' => route('admin.login').'?redirect='.urlencode(url()->current()),
    ]);

    // 「有插件依赖它」提示窗文案（禁用 / 卸载前弹一次）—— 服务端翻译，前端从 window.__config.strings.dependents 读。

    \App\Common\Support\PageConfig::instance()->setStrings('dependents', [
        'title'        => __('admin.marketplace.dependency_warning'),
        'disableLead'  => __('admin.marketplace.following_plugins_depend_label_disabling'),
        'uninstallLead' => __('admin.marketplace.following_plugins_depend_label'),
        'plugins'      => __('admin.marketplace.plugin_dependencies'),
        'abilities'    => __('admin.marketplace.plugins_depending_capabilities_provides'),
        'continue'     => __('admin.marketplace.continue_anyway'),
        'cancel'       => __('common.marketplace.cancel'),
    ]);
@endphp

@push('head')
    {{-- 插件管理 SPA（Tabulator 渲染） --}}
    <link rel="stylesheet" href="{{ asset('static/ext/tabulator/tabulator-6.5.3.min.css') }}">
    <link rel="stylesheet" href="{{ asset('static/ext/tabulator/tabulator-tailwind.css') }}">
@endpush

@push('scripts')
    <script src="{{ asset('static/ext/tabulator/tabulator-6.5.3.min.js') }}" defer></script>
@endPush

@section('content')
{{-- 插件管理 SPA —— data-mk-* 协议 / splitBtn / 客户端 setFilter；登录/账户/配置弹窗统一走 __addonsDynamicModal 动态注入，inline script 全部下沉到 market.js --}}
<div id="addons-market">

    <div class="la-panel">

        <div class="la-panel-heading">
            <div class="la-panel-lead">
                <p class="la-panel-title">{{ __('common.marketplace.plugin_management') }}</p>
            </div>
            <div data-mk-tabs class="la-nav" role="tablist"></div>
        </div>

        {{-- 市场不可用提示条（默认隐藏，JS 按服务端 market_available 字段点亮） --}}
        <div data-mk-market-banner class="hidden border-b border-line px-4 py-3"></div>

        <div class="flex flex-wrap items-center gap-x-3 gap-y-2.5 border-b border-line px-4 py-4">

            {{-- ★ 刷新按钮放在「免费 / 付费」分段左侧（筛选行的第一个元素）—— 与框架列表页标准一致；data-crud-refresh-icon → 点刷新时图标转圈。 --}}
            <button data-mk-refresh data-crud-refresh-icon="la-table-refresh-icon" class="la-btn-default h-9 px-2 text-sm">
                <svg id="la-table-refresh-icon" class="size-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0l3.181 3.183a8.25 8.25 0 0 0 13.803-3.7M4.031 9.865a8.25 8.25 0 0 1 13.803-3.7l3.181 3.182m0-4.991v4.99"/></svg>
                {{ __('admin.marketplace.refresh') }}
            </button>

            <div class="inline-flex items-center rounded border border-line bg-surface-2/60 p-0.5" role="group">
                <button data-mk-price="all"  class="rounded px-3.5 py-1.5 text-xs font-medium text-muted transition hover:text-fg">{{ __('admin.marketplace.all') }}</button>
                <button data-mk-price="free" class="rounded px-3.5 py-1.5 text-xs font-medium text-muted transition hover:text-fg">{{ __('admin.marketplace.free') }}</button>
                <button data-mk-price="paid" class="rounded px-3.5 py-1.5 text-xs font-medium text-muted transition hover:text-fg">{{ __('admin.marketplace.paid') }}</button>
            </div>

            <div class="inline-flex items-center rounded border border-line bg-surface-2/60 p-0.5" role="group">
                <button data-mk-type="all" class="rounded px-3.5 py-1.5 text-xs font-medium text-muted transition hover:text-fg">{{ __('admin.marketplace.all') }}</button>
                <button data-mk-type="ext" class="rounded px-3.5 py-1.5 text-xs font-medium text-muted transition hover:text-fg">{{ __('admin.marketplace.extensions') }}</button>
                <button data-mk-type="app" class="rounded px-3.5 py-1.5 text-xs font-medium text-muted transition hover:text-fg">{{ __('admin.marketplace.applications') }}</button>
            </div>

            {{-- ⚠️ 本地插件 chip 的叉叉是两层 span：外层只挂 hidden（显隐靠它），内层才挂 flex 等排版类 —— 同一个元素上 hidden 与 flex 同挂时会被 flex 盖掉。 --}}
            <button data-mk-local
                    class="relative inline-flex items-center gap-1.5 rounded-full border border-line bg-surface px-3 py-1.5 text-xs font-medium text-muted transition hover:text-fg">
                <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M9 17.25v1.007a3 3 0 0 1-.879 2.122L7.5 21h9l-.621-.621A3 3 0 0 1 15 18.257V17.25m6-12V15a2.25 2.25 0 0 1-2.25 2.25H5.25A2.25 2.25 0 0 1 3 15V5.25A2.25 2.25 0 0 1 5.25 3h13.5A2.25 2.25 0 0 1 21 5.25z"/></svg>
                {{ __('admin.marketplace.local_plugins') }}
                <span data-mk-clear="local" class="absolute -right-1 -top-1 hidden">
                    <span class="flex h-4 w-4 items-center justify-center rounded-full border border-line bg-surface text-primary shadow-sm">
                        <svg class="h-2.5 w-2.5" fill="none" viewBox="0 0 24 24" stroke-width="3" stroke="currentColor" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
                    </span>
                </span>
            </button>

            <span class="mx-1 h-5 border-l border-line"></span>

            {{-- ⚠️ 本地安装的三个端点共用 admin.marketplace.upload 一条规则 → 按钮按这条判权限；规则在库里还不存在 → 照常显示（fail-open）。 --}}
            <button data-mk-upload data-perm="admin.marketplace.upload" class="la-btn-info px-2 py-2 text-xs">
                <svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5m-13.5-9L12 3m0 0 4.5 4.5M12 3v13.5"/></svg>
                {{ __('common.marketplace.local_install') }}
            </button>
            <button data-mk-account data-perm="admin.marketplace.market.public" class="la-btn-warn px-2 py-2 text-xs">
                <svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 6a3.75 3.75 0 1 1-7.5 0 3.75 3.75 0 0 1 7.5 0zM4.501 20.118a7.5 7.5 0 0 1 14.998 0A17.933 17.933 0 0 1 12 21.75c-2.676 0-5.216-.584-7.499-1.632z"/></svg>
                <span data-mk-account-label>{{ __('admin.marketplace.member_information') }}</span>
            </button>

            {{-- ⚠️「已购插件」按钮（就在「市场账号」右侧）—— 隐藏用 hidden（utilities 层）：它压在按钮的 display 之上。 --}}
            <button type="button" data-mk-owned data-perm="admin.marketplace.market.public" class="la-btn-default relative hidden px-2 py-2 text-xs">
                <svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z"/></svg>
                {{ __('admin.marketplace.purchased_plugins') }}
                <span data-mk-clear="owned" class="absolute -right-1 -top-1 hidden">
                    <span class="flex h-4 w-4 items-center justify-center rounded-full border border-line bg-surface text-primary shadow-sm">
                        <svg class="h-2.5 w-2.5" fill="none" viewBox="0 0 24 24" stroke-width="3" stroke="currentColor" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
                    </span>
                </span>
            </button>

            {{-- 搜索：左侧 SVG + la-input（宽度收窄；有内容时右侧出现清空按钮，样式同「本地插件」选中后的叉）。 --}}
            <div class="relative ml-auto w-full sm:w-48">
                <svg class="pointer-events-none absolute left-3 top-1/2 size-3.5 -translate-y-1/2 text-faint" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607z"/></svg>
                <input data-mk-search type="text" placeholder="{{ __('admin.marketplace.search_plugins') }}" class="la-input h-9 w-full pl-8 pr-8 text-xs">
                {{-- ⚠️ 同样是两层 span：外层只挂 hidden（显隐靠它），排版类挂在内层 —— 同一个元素上 hidden 与 flex 同挂会被 flex 盖掉。 --}}
                <span data-mk-search-clear class="absolute right-2 top-1/2 -translate-y-1/2 hidden">
                    <button type="button" title="{{ __('admin.marketplace.clear_search') }}" aria-label="{{ __('admin.marketplace.clear_search') }}"
                            class="flex h-4 w-4 items-center justify-center rounded-full border border-line bg-surface text-muted shadow-sm transition hover:text-fg">
                        <svg class="h-2.5 w-2.5" fill="none" viewBox="0 0 24 24" stroke-width="3" stroke="currentColor" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
                    </button>
                </span>
            </div>
        </div>

        {{-- 表格区（市场浏览公开，登录状态不影响渲染） --}}
        <div class="px-4 py-4">
            <div id="addons-market-table"></div>
        </div>
    </div>
</div>



{{-- 通用 dynamic modal（account / config 等弹窗都走它） --}}
@include('admin::marketplace._partials.dynamic-modal')

{{-- 卸载弹窗 —— 卸载前的危险操作确认（替代原生 confirm），完成后自动关闭 --}}
@include('admin::marketplace._partials.uninstall-dialog')

{{-- 本地安装 modal（独立流程，zip 上传）—— 骨架与「本地安装」整页共用一份（variant=modal → root #addons-upload-modal） --}}
@include('admin::marketplace._partials.upload-ui', ['variant' => 'modal', 'maxMb' => $maxMb])

{{-- 显式声明模块 JS：core.js boot() 会 import mods/marketplace/browse.js#index() --}}
@adminModule('marketplace/browse', 'index')

@endsection
