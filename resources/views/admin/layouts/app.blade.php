{{-- admin::layouts.app —— 未登录页布局（登录 / 忘记密码 / 重置密码 / 登出确认）。⚠️ 文件名不能改 —— admin::layouts.app 是 addon 对外契约。 --}}
    <!DOCTYPE html>
    <html lang="{{ \App\Common\Support\Locale\LocaleTag::of() }}" data-theme="{{ config('admin.default_theme', 'blue') }}" class="h-full">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        {{-- 页面级配置（window.__config）+ csrf / upload 两个对外契约 meta
         ⚠️ 必须排在 vite 引入之前：vite 注入的是 type="module"（defer），晚于 inline script。 --}}
        <x-layout.page-config />
        <title>{{ $title ?? __('common.ui.admin_panel') }} · {{ config('app.name') }}</title>
        {{-- 站点图标（favicon）—— 与 web 端同一个图标（sys_setting · basic/site_icon） --}}
        @if ($siteIcon = site_icon())
            <link rel="icon" href="{{ $siteIcon }}">
        @endif
        <link rel="stylesheet" href="{{ \App\Common\Support\Asset\TablerIcons::cssUrl() }}">
        {{-- 插件自有图标集（addon.json 的 icons 段）。 --}}
        <x-layout.addon-icons />
        @stack('addon_icons')
        {{-- ⚠️ 前端字典地址（window.__config.langUrl）已由上面的 page-config 组件统一输出（字典由 shared/core/i18n.js 启动时 ajax 拉取）。 --}}
        @vite(['resources/css/admin.css', 'resources/js/admin/app.js'])
        @stack('libs')
    </head>
    <body class="bg-page font-sans text-fg antialiased">
        {{-- 语言切换器（未登录页没有壳 → 这里补一个）；⚠️ 不加背景色（用户要求）→ 但按钮浮在深色渐变上。 --}}
        <div class="fixed top-4 right-4 z-50">
            <x-nav.locale-switcher variant="admin" layout="dropdown"
                               text-class="text-slate-300" hover-class="hover:bg-white/10" />
        </div>
        @yield('content')
        @stack('scripts')
        @include('components.layout.addon-assets')
    </body>
    </html>
