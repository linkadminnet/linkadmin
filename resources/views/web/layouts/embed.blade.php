{{-- web::layouts.embed —— web 端「聚焦视图」布局。
@stack 钩子跟 web::layouts.app 对齐（head / head_meta / libs / scripts / body_end），保证子视图 @push 内容兼容（特别是微信弹窗 body_end）。 --}}
<!DOCTYPE html>
<html lang="{{ \App\Common\Support\Locale\LocaleTag::of() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    {{-- ★ 页面级配置（window.__config）+ csrf / upload 两个对外契约 meta
    ⚠️ 必须排在 @vite 之前：vite 注入的是 type="module"（defer），晚于 inline script。 --}}
    <x-layout.page-config />
    @php
        $pageTitle = (string) ($title ?? __('web.ui.document_editor'));
        $siteTitle = (string) setting('site_title');
    @endphp
    <title>{{ $pageTitle === $siteTitle ? $siteTitle : $pageTitle.' — '.$siteTitle }}</title>
    {{-- 站点图标（favicon）—— 与 web 顶栏、后台同一个图标（sys_setting · basic/site_icon，读法 site_icon()）。 --}}
    @if ($siteIcon = site_icon())
        <link rel="icon" href="{{ $siteIcon }}">
    @endif

    {{--Vite 多入口（admin/web 物理隔离：web.css + web/app.js） --}}
    @vite(['resources/css/web.css', 'resources/js/web/app.js'])

    {{--资源分层：插件自己编译的 Tailwind 产物（框架 CSS 不含插件的类）。 --}}
    <x-layout.addon-css />
    @stack('addon_styles')

    {{-- RemixIcon 4.9.1（来自 linkadmin ui-design-draft），让 ri-* 类显示图标 --}}
    <link rel="stylesheet" href="{{ \App\Common\Support\Asset\TablerIcons::cssUrl() }}">
    {{--插件**自有图标集**（addon.json 的 `icons` 段）。 --}}
    <x-layout.addon-icons />
    @stack('addon_icons')

    {{-- 子视图按需 @push libs（如 editor.js 用的 marked / codemirror / jquery） --}}
    @stack('libs')

    {{-- 子视图的 <head> 扩展（meta / link） --}}
    @stack('head')

    {{-- 框架/业务解耦：OG meta / canonical 等业务 head 扩展点。
    ⚠️ 本 embed 布局不挂 web::layouts.app 的 composer —— 想要 OG meta 需在子视图显式 @pushOnce('head_meta')。 --}}
    @stack('head_meta')
</head>
<body class="bg-slate-50 text-slate-900 antialiased">
    {{-- 聚焦视图：仅主区域 — 无 nav / footer --}}
    <main class="min-h-screen">
        @yield('content')
    </main>

    {{-- 框架/业务解耦：业务 JS bundle 扩展点（业务 mods 兜底加载 / 第三方 SDK 等）。
     业务 addon 在自己的 View::composer 里 push 到这里；disable center 时栈为空。 --}}
    @stack('app_scripts')

    {{-- 插件通用前端资源（addon.json 的 assets 段）；根 components 命名空间 → 任何部署形态都在 --}}
    @include('components.layout.addon-assets')

    {{-- 子模板注入的脚本片段（如 devdocs editor.js） --}}
    @stack('scripts')

    {{-- 框架/业务解耦：业务 modal / popup / 自动登录 IIFE 等 body 尾部扩展点。
     disable center 时栈为空。 --}}
    @stack('body_end')

    {{-- 注：web::layouts.app 末尾的 web/app.js boot({...}) 在 embed 布局下不强制需要 —
     子视图如需 web 模块机制(@webModule),可在本布局也加一段 type="module" 启动器。 --}}
</body>
</html>
