<!DOCTYPE html>
<html lang="{{ \App\Common\Support\Locale\LocaleTag::of() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    {{-- ★ 页面级配置（window.__config）+ csrf / upload 两个对外契约 meta；⚠️ 必须排在 vite 引入之前（vite 注入的是 module 脚本，晚于 inline script）。 --}}
    <x-layout.page-config />
    @php
        // ⚠️ **网站标题 ≠ 应用名称**：标题栏用 site_title，顶栏 / 页脚的品牌名用 app_name。两者相同就不重复拼「—」。
        $pageTitle = (string) ($title ?? __('web.ui.home'));
        $siteTitle = (string) setting('site_title');
    @endphp
    <title>{{ $pageTitle === $siteTitle ? $siteTitle : $pageTitle.' — '.$siteTitle }}</title>
    @if ($siteDesc = (string) setting('site_description'))
        <meta name="description" content="{{ $siteDesc }}">
    @endif
    {{-- 站点图标（favicon）—— 与后台登录页同一个图标（读法 site_icon()：设置里存的是裸 path，这里解析成可显示地址）。没配就不输出这一行。 --}}
    @if ($siteIcon = site_icon())
        <link rel="icon" href="{{ $siteIcon }}">
    @endif

{{-- ⚠️ 上传端点、编辑器上传端点、登录页地址、前端字典地址已由上面的 page-config 组件统一输出 —— 那里是全站唯一的配置出口。 --}}
    @vite(['resources/css/web.css', 'resources/js/web/app.js'])

    {{-- 资源分层：插件自己编译的 Tailwind 产物（框架 CSS 不含插件的类）；归属由 addon 引擎的 AddonContext 中间件标记。插件额外要推 CSS 走 @stack('addon_styles')。 --}}
    <x-layout.addon-css />
    @stack('addon_styles')
    {{-- Tabler 图标改用子集版（内容哈希文件名，天然破缓存）；⚠️ 清单外的图标会静默渲染成空白 → 后台图标输入框已加 TablerIconRule 校验。
    ⚠️ preload 的 href 必须和 CSS 里 @font-face 的 url() 逐字一致，否则浏览器认为是两个不同资源、会下载两次，preload 白做。 --}}
    <link rel="preload" as="font" type="font/woff2" crossorigin
          href="{{ \App\Common\Support\Asset\TablerIcons::fontUrl() }}">
    {{--引入 Tabler Icons 3.49.0，让 ti ti-* 类显示图标（ti 基础类必须有，缺了静默空白） --}}
    <link rel="stylesheet" href="{{ \App\Common\Support\Asset\TablerIcons::cssUrl() }}">
    {{-- 插件**自有图标集**（addon.json 的 `icons` 段）：同族 + 窄 unicode-range，与框架的全局子集码点不相交 → 与加载顺序无关。 --}}
    <x-layout.addon-icons />
    @stack('addon_icons')
    {{-- web 端不加载表单 / 上传相关库；子视图如需表单校验 / 上传 / Tabulator，由子视图 @pushOnce('libs') 声明依赖。 --}}
    @stack('libs')
    {{-- preline UMD 改由 resources/js/web/app.js 顶部 ?url import 注入（替代原 layout defer script） --}}
    @stack('head')
    {{-- 框架/业务解耦：OG meta / canonical 等业务 head 扩展点；业务 addon 用 View::composer('web::layouts.app', ...) push 到这里。 --}}
    @stack('head_meta')
</head>
{{-- ⚠️ body 是纵向 flex（满屏高 + main 撑开）：内容短时页脚贴视口底部。
     别改回固定最小高 —— 顶栏在文档流里占 64px，页脚会被挤到首屏以下。 --}}
<body class="flex min-h-dvh flex-col bg-slate-50 text-slate-900 antialiased">

@include('web::components.nav', [
    'active'  => $active ?? '',
    'site'    => $site ?? config('app.name'),
    'minimal' => $minimal ?? request()->routeIs('web.login', 'web.register', 'web.register.attempt', 'web.password.*'),
])

<main class="flex-1">
    {{-- ★ **flash 提示条** —— web 端也要能看到 `redirect()->with('success' / 'error' / 'info', …)` 的文案；⚠️ 用 `info` 而不是 `error` 走「未登录」提示（中间件不认 `info` → 不会 code=1 → `form.js` 仍然照常跳 `data.redirect`）。
         ⚠️ **首页不渲染任何 session flash** —— 首页是「登录 / 注册成功」的默认落地页，那条提示在首页只是一条多余的绿条（页面自己已有 toast）。 --}}
    @unless (request()->routeIs('web.home'))
        <x-layout.flash wrap="mx-auto w-full max-w-6xl px-4 pt-4 sm:px-6 lg:px-8" />
    @endunless
    @yield('content')
</main>

@include('web::components.footer', ['site' => $site ?? config('app.name')])

{{-- 框架/业务解耦：业务 JS bundle 扩展点（业务 mods 兜底加载 / 第三方 SDK 等）；业务 addon 在自己的 View::composer 里 push 到这里；disable center 时栈为空。 --}}
@stack('app_scripts')

{{-- 插件通用前端资源（addon.json 的 assets 段）；根 components 命名空间 → 任何部署形态都在 --}}
@include('components.layout.addon-assets')

{{-- 业务 mod 分发扩展点 —— 必须在 core.js 的 Web.boot() 之前 emit；
⚠️ 常规路径不用它：插件视图里写 @webModule('market', 'detail')，指令自己把相对名解析成 /addons/<插件>/web/mods/market。 --}}
@stack('web_module')

{{-- 子模板注入的脚本片段 —— 必须在 core.js 之前 emit --}}
@stack('scripts')

{{-- 框架/业务解耦：业务 modal / popup / 自动登录 IIFE 等 body 尾部扩展点（业务 addon 用 View::composer push 到本栈）。 --}}
@stack('body_end')



</body>
</html>
