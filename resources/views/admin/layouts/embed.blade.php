<!DOCTYPE html>
{{-- embed layout 用于 iframe 内的 admin 路由；加 data-theme + h-full 让 la-* token 在 iframe 内正确解析（暗色模式也生效）。 --}}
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

    {{-- ⚠️ Tabler 图标字体必须引：embed layout 是独立文档（iframe 内），不继承外壳样式表，漏了 → 图标静默渲染成空白。 --}}
    <link rel="stylesheet" href="{{ \App\Common\Support\Asset\TablerIcons::cssUrl() }}">
    {{-- 插件自有图标集（addon.json 的 icons 段）。 --}}
    <x-layout.addon-icons />
    @stack('addon_icons')


    {{-- nouislider（preline range-slider 的 peer 依赖）—— ⚠️ 必须用同步 script 且排在 vite 引入之前：preline 在模块求值那一刻就决定要不要注册，晚到 → 插件永远是 null → 滑块永远空白。 --}}
    <script src="{{ asset('static/ext/nouislider/nouislider.min.js') }}"></script>

    @vite(['resources/css/admin.css', 'resources/js/admin/app.js'])

    {{-- 资源分层：插件自己编译的 Tailwind 产物（框架 CSS 不含插件的类）；归属由 addon 引擎的 AddonContext 中间件标记（靠路由名反推不可靠），插件额外要推 CSS 走 addon_styles 栈。 --}}
    <x-layout.addon-css />
    @stack('addon_styles')

    {{-- Tabulator 主题对齐（由子视图往 head 栈注入 CSS，JS 由子视图自己引） --}}
    @stack('head')

    {{-- 按需加载 —— 子视图往 libs 栈声明自己依赖的 JS 库；push 顺序必须如此，否则 window.__form 还没定义、crudXxx 注册会失败。 --}}
    @stack('libs')

    {{-- preline UMD 由 resources/js/admin/app.js 顶部 ?url import 注入 --}}
</head>
<body class="bg-surface-2 text-fg antialiased">

{{-- iframe 内容用此布局：纯内容，不带侧栏 / 顶栏 / 页头（侧栏在 console 外壳里） --}}
<main class="p-4">
    {{-- flash 提示条整站只挂这一处（[x-layout.flash]）—— 各内容页不要再自己写 success 块。 --}}
    <x-layout.flash />
    @yield('content')
</main>

{{-- 子模板注入的脚本片段 —— 必须在 core.js 之前 emit；⚠️ adminModule 指令不再往这个栈里吐 script。 --}}
@stack('scripts')

{{-- 插件通用前端资源（addon.json 的 assets 段） --}}
@include('components.layout.addon-assets')

{{-- body 尾部扩展点（共享弹窗骨架等）—— 与 web 布局同一个栈名。 --}}
@stack('body_end')

</body>
</html>