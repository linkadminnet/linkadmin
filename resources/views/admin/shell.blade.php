{{-- 后台壳页（admin::shell）—— 框架自有多 Tab + iframe 控制台；⚠️ 壳的运行时整体归框架。 --}}
<!DOCTYPE html>
<html lang="{{ \App\Common\Support\Locale\LocaleTag::of() }}" data-theme="{{ config('admin.default_theme', 'blue') }}" class="h-full">
<head>
  <meta charset="UTF-8">
  {{-- 站点图标（favicon）—— 与 web 端同一个图标（sys_setting · basic/site_icon）；⚠️ 没配时整行不渲染 —— 写 data:, 会让浏览器不再回落到 /favicon.ico。 --}}
  @if ($siteIcon = site_icon())
    <link rel="icon" href="{{ $siteIcon }}">
  @endif
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  {{-- 页面级配置（window.__config）+ csrf / upload 两个对外契约 meta；⚠️ 必须排在 vite 引入之前（vite 注入的是 module 脚本，晚于 inline script）。 --}}
  <x-layout.page-config />
  <title>{{ config('app.name') }} · {{ __('admin.administrator.admin_console') }}</title>

  {{-- 壳页自检：自己被塞进 iframe（= 登录后跳控制台）→ 立刻跳回「打开的标签页」，别在里面再套一整个后台；⚠️ 必须内联且排在 vite 引入之前（要在解析期就中止加载）。
       ⚠️ 三条判据全过才跳：在 iframe 里 · 拿得到标签地址（data-tab-href）· 目标不是控制台自己（否则自跳死循环）；拿不到标签地址 → 照常渲染，不乱跳。 --}}
  <script>
    (function () {
      if (window.parent === window) return; // 顶层 → 正常渲染
      var href = "";
      try {
        var el = window.frameElement;
        href = (el && el.dataset) ? (el.dataset.tabHref || "") : "";
      } catch (e) {
        href = ""; // 跨源访问 frameElement 会抛
      }
      if (!href) return; // 拿不到标签地址 → 正常渲染
      var self = {!! json_encode(array_map(fn ($n) => parse_url(route($n), PHP_URL_PATH), ['admin.console', 'admin.console.alias'])) !!};
      if (self.indexOf(href.split("?")[0]) !== -1) return; // 目标就是控制台自己 → 会自跳死循环 → 放弃
      window.location.replace(href); // 跳回该标签页
    })();
  </script>

  {{-- 壳的资源：框架自己的 admin.css（Tailwind 4 + la-* 设计系统）+ 壳启动入口 --}}
  @vite(['resources/css/admin.css', 'resources/js/admin/shell-entry.js'])

  {{-- 资源分层：插件自己编译的 Tailwind 产物（框架 CSS 不含插件的类）。 --}}
  <x-layout.addon-css />
  @stack('addon_styles')

  {{-- Tabler 图标字体（框架全局子集）—— 侧栏菜单的图标是 Tabler 类名；⚠️ 漏了这一行 → 壳页的图标静默渲染成空白。 --}}
  <link rel="stylesheet" href="{{ \App\Common\Support\Asset\TablerIcons::cssUrl() }}">

  {{-- 插件自有图标集（addon.json 的 icons 段）。 --}}
  <x-layout.addon-icons />
  @stack('addon_icons')
</head>
<body class="h-full overflow-hidden bg-page font-sans text-fg antialiased lg:flex" data-shell-page>

<div id="la-shell" class="min-h-screen w-full lg:flex">

  <aside id="la-sidebar"
    class="fixed inset-y-0 left-0 z-50 flex w-60 shrink-0 -translate-x-full flex-col transition-[width,transform] duration-200 lg:static lg:translate-x-0 data-[sidebar-collapsed=1]:lg:w-14"
    data-sidebar-collapsed="0">
    <!-- 品牌区（折叠态整块可点 = 展开菜单） -->
    <div data-shell-brand title="{{ __('admin.administrator.collapse_expand_menu') }}" class="flex h-[50px] shrink-0 items-center justify-center gap-2.5 border-b px-4">
      <!-- 折叠态 Logo 图标（展开时隐藏，CSS 随 data-sidebar-collapsed 切换）—— 与 web 顶栏同一个组件 -->
      <div data-brand-icon class="hidden shrink-0 items-center justify-center">
        <x-layout.site-logo size="sm" />
      </div>
      <div data-menu-label class="min-w-0">
        <div class="truncate text-sm font-bold">{{ config('app.name') }}</div>
      </div>
    </div>

    <!-- 菜单树（Admin.menu 渲染） -->
    <nav class="flex-1 overflow-y-auto pt-2" id="la-sidebar-menu">
      <p class="px-4 py-6 text-center text-xs">{{ __('admin.administrator.loading_menu') }}</p>
    </nav>
  </aside>

  <div id="la-sidebar-backdrop" class="fixed inset-0 z-40 hidden bg-slate-900/50 lg:hidden"></div>

  <div class="flex h-screen min-w-0 flex-1 flex-col">

    <header class="flex h-[50px] shrink-0 items-center gap-3 border-b border-line bg-surface px-2">
      <button type="button" id="la-sidebar-toggle" class="rounded p-1.5 text-muted transition hover:bg-surface-2 lg:hidden">
        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5M3.75 12h16.5m-16.5 5.25h16.5" /></svg>
      </button>

      <!-- 顶栏左侧工具组（layuiAdmin 式）：折叠 / 刷新当前页 / 用户链接（新窗口） -->
      <div class="flex items-center gap-0.5">
        <button type="button" id="la-header-collapse" class="hidden rounded p-2 text-muted transition hover:bg-surface-2 lg:block" title="{{ __('admin.administrator.collapse_expand_sidebar') }}">
          <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5m-16.5 5.25h16.5M3.75 12h16.5m-16.5 5.25h16.5" /></svg>
        </button>
        <button type="button" id="la-header-refresh" class="rounded p-2 text-muted transition hover:bg-surface-2" title="{{ __('admin.administrator.refresh_current_page_iframe') }}">
          <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0l3.181 3.183a8.25 8.25 0 0013.803-3.7M4.031 9.865a8.25 8.25 0 0113.803-3.7l3.181 3.182m0-4.991v4.99" /></svg>
        </button>
        <a id="la-header-home" href="#" target="_blank" class="rounded p-2 text-muted transition hover:bg-surface-2" title="{{ __('admin.administrator.front_end_home_new_window') }}">
          <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 12l8.954-8.955c.44-.439 1.152-.439 1.591 0L21.75 12M4.5 9.75v10.125c0 .621.504 1.125 1.125 1.125H9.75v-4.875c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125V21h4.125c.621 0 1.125-.504 1.125-1.125V9.75M8.25 21h8.25" /></svg>
        </a>
      </div>

      {{-- 面包屑（菜单路径）—— 顶栏高度只有 50px，字号用 12px；14px 偏大、抢视觉。 --}}
      <nav id="la-breadcrumb" class="hidden items-center gap-1.5 text-xs md:flex" aria-label="{{ __('admin.administrator.breadcrumb') }}"></nav>

      <div class="ml-auto flex items-center gap-1.5">
        <!-- 菜单搜索（ghost 触发钮 + 命令面板式下拉）
             ⚠ 锚点要带 relative、面板要绝对定位 —— 面板若留在 flex 流里，hidden→block 会让父级多出一个 gap → 顶栏右上角的搜索按钮整排横跳 =「闪」。 -->
        <div class="relative hidden items-center gap-1.5 md:flex" id="la-search-wrap-anchor">
          <button type="button" id="la-search-btn" title="{{ __('admin.administrator.search_menu_ctrl_k') }}"
            class="group flex h-9 w-44 items-center gap-2 rounded border border-line bg-surface-2/60 px-2.5 text-left text-xs text-faint transition hover:border-primary/40 hover:bg-surface hover:text-muted xl:w-56">
            <svg class="h-3.5 w-3.5 shrink-0 text-faint transition group-hover:text-primary" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z" /></svg>
            <span class="flex-1 truncate">{{ __('admin.administrator.search_menu') }}</span>
            <kbd class="shrink-0 rounded border border-line bg-surface px-1 py-0.5 font-sans text-[10px] leading-none text-faint">Ctrl K</kbd>
          </button>
          <div id="la-search-wrap" class="absolute right-0 top-1/2 hidden">
            <!-- 焦点遮罩：点击空白处关闭 -->
            <div data-search-mask class="fixed inset-0 z-[60] bg-slate-900/20"></div>
            <div data-search-panel class="absolute right-0 top-full z-[70] mt-2 w-80 overflow-hidden rounded-card border border-line bg-surface shadow-card-lg">
              <div class="flex items-center gap-2 border-b border-line px-3">
                <svg class="h-4 w-4 shrink-0 text-faint" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z" /></svg>
                <input type="text" placeholder="{{ __('admin.administrator.search_menu') }}" data-search-input
                  class="w-full border-0 bg-transparent py-2.5 text-sm text-fg placeholder:text-faint focus:outline-none focus:ring-0" />
              </div>
              <div data-search-list class="max-h-72 overflow-y-auto p-1.5"></div>
              <div class="flex items-center gap-3 border-t border-line bg-surface-2/60 px-3 py-1.5 text-[10px] text-faint">
                <span><kbd class="font-sans">↑↓</kbd> {{ __('common.administrator.select') }}</span>
                <span><kbd class="font-sans">Enter</kbd> {{ __('admin.administrator.open') }}</span>
                <span><kbd class="font-sans">Esc</kbd> {{ __('common.administrator.close') }}</span>
              </div>
            </div>
          </div>
        </div>

        {{-- 语言切换（i18n 机制层）：每个语言一个独立链接，不依赖 JS；
        ⚠️ 只配了一种语言 / 后台多语言被关闭（config('locale.enabled.admin')）时不渲染。 --}}
        <x-nav.locale-switcher variant="admin" layout="dropdown" />

        <button type="button" id="la-fullscreen-btn" class="rounded p-2 text-muted transition hover:bg-surface-2" title="{{ __('admin.administrator.toggle_fullscreen') }}">
          <svg data-fs-open class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 3.75v4.5m0-4.5h4.5m-4.5 0L9 9M3.75 20.25v-4.5m0 4.5h4.5m-4.5 0L9 15M20.25 3.75h-4.5m4.5 0v4.5m0-4.5L15 9m5.25 11.25h-4.5m4.5 0v-4.5m0 4.5L15 15" /></svg>
          <svg data-fs-close class="hidden h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M9 9V4.5M9 9H4.5M9 9L3.75 3.75M9 15v4.5M9 15H4.5M9 15l-5.25 5.25M15 9h4.5M15 9V4.5M15 9l5.25-5.25M15 15h4.5M15 15v4.5m0-4.5l5.25 5.25" /></svg>
        </button>

        <button type="button" id="la-theme-btn" class="rounded p-2 text-muted transition hover:bg-surface-2" title="{{ __('admin.administrator.appearance_settings') }}">
          <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M4.098 19.902a3.75 3.75 0 005.304 0l6.401-6.402M6.75 21A3.75 3.75 0 013 17.25V4.125C3 3.504 3.504 3 4.125 3h5.25c.621 0 1.125.504 1.125 1.125v4.072M6.75 21a3.75 3.75 0 003.75-3.75V8.197M6.75 21h13.125c.621 0 1.125-.504 1.125-1.125v-5.25c0-.621-.504-1.125-1.125-1.125h-4.072M10.5 8.197l2.88-2.88c.438-.439 1.15-.439 1.59 0l3.712 3.713c.44.44.44 1.152 0 1.59l-2.879 2.88M6.75 17.25h.008v.008H6.75v-.008z" /></svg>
        </button>

        {{-- 清除缓存下拉 —— 下拉项由后端 CacheManager 单点定义（label / desc / commands），前端与服务端白名单不会漂移；点一项 → POST /admin/cache/clear；
        ⚠️ 按权限显隐（服务端不渲染）：无 admin.cache.clear 的账号不该看到这个入口。 --}}
        @if (admin_can('admin.cache.clear'))
        <div class="hs-dropdown relative inline-flex" data-hs-dropdown='{"placement": "bottom-right"}'>
          <button type="button" id="la-cache-btn" title="{{ __('common.administrator.clear_cache') }}"
            class="flex items-center gap-1.5 rounded p-2 text-muted transition hover:bg-surface-2">
            <svg class="h-5 w-5 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 13.5l10.5-11.25L12 10.5h8.25L9.75 21.75 12 13.5H3.75z" />
            </svg>
          </button>
          <div class="hs-dropdown-menu hidden w-64 rounded-card border border-line bg-surface p-1.5 shadow-card-lg">
            @foreach ($cacheTypes as $key => $ct)
              <button type="button" data-cache-clear="{{ $key }}" data-cache-label="{{ $ct['label'] }}"
                      data-cache-url="{{ route('admin.cache.clear') }}"
                class="flex w-full items-start gap-2 rounded px-3 py-2 text-left transition hover:bg-surface-2">
                <span class="min-w-0 flex-1">
                  <span class="block text-xs font-medium {{ $ct['danger'] ? 'text-red-500' : 'text-fg' }}">{{ $ct['label'] }}</span>
                  <span class="block truncate text-[10px] text-faint">{{ $ct['desc'] }}</span>
                </span>
              </button>
            @endforeach
          </div>
        </div>
        @endif

        <div class="hs-dropdown relative inline-flex" data-hs-dropdown='{"placement": "bottom-right"}'>
          <button type="button" class="flex items-center gap-2 rounded p-1.5 transition hover:bg-surface-2">
            {{-- 头像 —— ⚠️ 不挂等级角标（等级只在用户中心侧栏以纯文字标签展示）；有头像图显示图，没有则显示昵称首字（白字蓝底）。 --}}
            <span class="inline-flex flex-shrink-0">
              @if (! empty($admin['avatar_url']))
                <img src="{{ $admin['avatar_url'] }}" alt=""
                     class="h-8 w-8 rounded-full border border-line object-cover">
              @else
                <div class="flex h-8 w-8 items-center justify-center rounded-full bg-primary text-xs font-bold text-white">{{ $admin['initial'] }}</div>
              @endif
            </span>
            {{-- 只显示**一个昵称**（不要把角色名也显示出来 —— 一个下拉里两行名字会认错） --}}
            <span class="hidden max-w-[10rem] truncate text-sm font-medium text-fg md:block">{{ $admin['name'] !== '' ? $admin['name'] : __('common.administrator.administrator') }}</span>
            <svg class="h-3.5 w-3.5 text-faint" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5" /></svg>
          </button>
          <div class="hs-dropdown-menu hidden w-52 rounded-card border border-line bg-surface p-1.5 shadow-card-lg">
            {{-- ⚠️ 右上角操作按权限规则显隐（服务端不渲染）：「个人资料」= admin.profile.view，「修改密码」= admin.password.update。 --}}
            @if (admin_can('admin.profile.view'))
            <a href="{{ route('admin.profile.edit') }}" data-tab-open data-tab-title="{{ __('common.administrator.profile') }}"
            class="flex items-center gap-2 rounded px-3 py-2 text-xs text-fg transition hover:bg-surface-2">
            <svg class="h-4 w-4 text-faint" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M17.982 18.725A7.488 7.488 0 0012 15.75a7.488 7.488 0 00-5.982 2.975m11.963 0a9 9 0 10-11.963 0m11.963 0A8.966 8.966 0 0112 21a8.966 8.966 0 01-5.982-2.275M15 9.75a3 3 0 11-6 0 3 3 0 016 0z" /></svg>
            {{ __('common.administrator.profile') }}
            </a>
            @endif
            {{-- 修改密码：弹窗，不是 Tab —— URL 挂在 data-url 上，shell.js 的 bootShell() 读它开弹窗。 --}}
            @if (admin_can('admin.password.update'))
            <button type="button" id="la-user-password" data-url="{{ route('admin.password.edit') }}"
            class="flex w-full items-center gap-2 rounded px-3 py-2 text-xs text-fg transition hover:bg-surface-2">
            <svg class="h-4 w-4 text-faint" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 10-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 002.25-2.25v-6.75a2.25 2.25 0 00-2.25-2.25H6.75a2.25 2.25 0 00-2.25 2.25v6.75a2.25 2.25 0 002.25 2.25z" /></svg>
            {{ __('admin.administrator.update_password') }}
            </button>
            @endif
            <button type="button" id="la-logout" class="flex w-full items-center gap-2 rounded px-3 py-2 text-xs text-red-500 transition hover:bg-red-50 dark:hover:bg-red-500/10">
              <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0013.5 3h-6a2.25 2.25 0 00-2.25 2.25v13.5A2.25 2.25 0 007.5 21h6a2.25 2.25 0 002.25-2.25V15m3 0l3-3m0 0l-3-3m3 3H9" /></svg>
              {{ __('admin.administrator.sign_out') }}
            </button>
          </div>
        </div>
      </div>
    </header>

    <!-- 多 Tab 栏（滚动区 + 右侧固定"关闭标签"动作钮；data-tabbar 供 rect 方形样式改底色） -->
    <div data-tabbar class="flex h-[40px] shrink-0 items-center border-b border-line bg-surface">
      <nav id="la-tabbar"
        class="flex h-10 min-w-0 flex-1 items-center gap-1.5 overflow-x-auto px-3"
        aria-label="{{ __('admin.administrator.console_tabs') }}"></nav>
      <div class="relative flex h-full shrink-0 items-center border-l border-line pl-px">
        <!-- 标签过多时的"更多"下拉（溢出才显示） -->
        <button id="la-tabbar-overflow" type="button"
          class="hidden h-full w-9 items-center justify-center text-muted transition hover:bg-surface-2 hover:text-fg"
          aria-label="{{ __('admin.administrator.more_tabs') }}" title="{{ __('admin.administrator.more_tabs') }}">
          <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5"/></svg>
        </button>
        <div id="la-tabbar-overflow-menu" class="absolute right-10 top-full z-[70] hidden w-56 rounded-card border border-line bg-surface py-1 shadow-card-lg"></div>
        <!-- 固定"标签操作"钮 -->
        <button id="la-tabbar-more" type="button"
          class="flex h-full w-9 items-center justify-center text-muted transition hover:bg-surface-2 hover:text-fg"
          aria-label="{{ __('admin.administrator.tab_actions') }}" title="{{ __('admin.administrator.tab_actions') }}">
          <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6.75 12a.75.75 0 11-1.5 0 .75.75 0 011.5 0zM12.75 12a.75.75 0 11-1.5 0 .75.75 0 011.5 0zM18.75 12a.75.75 0 11-1.5 0 .75.75 0 011.5 0z"/></svg>
        </button>
        <div id="la-tabbar-menu" class="absolute right-1 top-full z-[70] hidden w-32 rounded-card border border-line bg-surface py-1 shadow-card-lg">
          <button type="button" data-tab-act="close-current" class="flex w-full items-center gap-2 px-3 py-1.5 text-xs text-muted transition hover:bg-surface-2 hover:text-fg">{{ __('admin.administrator.close_current') }}</button>
          <button type="button" data-tab-act="close-others" class="flex w-full items-center gap-2 px-3 py-1.5 text-xs text-muted transition hover:bg-surface-2 hover:text-fg">{{ __('admin.administrator.close_others') }}</button>
          <button type="button" data-tab-act="close-all" class="flex w-full items-center gap-2 px-3 py-1.5 text-xs text-red-500 transition hover:bg-surface-2">{{ __('admin.administrator.close_all') }}</button>
        </div>
      </div>
    </div>

    <!-- iframe 池（keep-alive：display 切换，不销毁） -->
    <main id="la-frames" class="relative min-h-0 flex-1"></main>
  </div>
</div>

<div id="la-loading" class="fixed inset-0 z-[100] flex items-center justify-center bg-page">
  <div class="flex flex-col items-center gap-3">
    <div class="h-8 w-8 animate-spin rounded-full border-2 border-line border-t-primary"></div>
    <p class="text-xs text-faint">{{ __('admin.administrator.loading_workspace') }}</p>
  </div>
</div>


{{-- 后台 shell 级扩展槽（通用契约，与 web layout 的 body_end 对齐）：业务插件把自己的 DOM / 脚本 push 到这里，整个工作台只有一份，切换 tab 不重建。 --}}
@stack('admin_body_end')
</body>
</html>
