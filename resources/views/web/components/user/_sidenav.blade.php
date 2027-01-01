{{-- user/_sidenav —— 用户中心左侧导航卡（框架最简版）：aside + la-card（头像 + 昵称）+ la-sidenav。 --}}

@php
    $sidenavUser = $user ?? auth('web')->user();
    $displayName = $sidenavUser?->nickname ?: ($sidenavUser?->username ?? __('common.auth.user'));
    $activeKey   = $active ?? 'index';

    // ★ 菜单项 = 框架自带的两项 + 插件登记的项（App\Web\Registries\UserNavRegistry）。
    //   顺序由各自的 sort 决定（框架两项 = 10 / 20），插件可自由插在任意位置。
    //   ⚠️ 项的字段都是**渲染期**求值的闭包 → locale / route 都是当下的值。
    $sidenavItems = app(\App\Web\Registries\UserNavRegistry::class)->items();
@endphp

<aside class="w-full flex-shrink-0 lg:w-56">
    <div class="la-card p-3">
        <div class="flex items-center gap-3 border-b border-slate-100 px-3 pb-4 pt-2">
            {{-- 头像 —— 与顶栏右上角同一个组件（<x-user.avatar>），只是尺寸档不同（md=40 / 顶栏 sm=28）。 --}}
            <x-user.avatar :user="$sidenavUser" size="md" />
            <div class="min-w-0">
                <div class="truncate text-sm font-bold text-slate-900">{{ $displayName }}</div>
            </div>
        </div>

        <nav class="la-sidenav mt-2">
            @foreach ($sidenavItems as $item)
                <a
                    href="{{ $item['href'] }}"
                    class="la-sidenav__link{{ $activeKey === $item['key'] ? ' la-sidenav__link--active' : '' }}"
                >
                    <span><i class="{{ $item['icon'] }}"></i></span> {{ $item['label'] }}
                </a>
            @endforeach

            {{-- 退出登录：GET 到 web.logout（controller 检测到后台同账号在登时会转 logout/confirm） --}}
            {{-- 纯跳转，不需要 form 包裹 —— 直接一个退出链接。 --}}
            <div class="mt-2 border-t border-slate-100 pt-3">
                <a href="{{ route('web.logout') }}" class="la-sidenav__link w-full text-left text-red-600">
                    <span><i class="ti ti-logout"></i></span> {{ __('common.ui.log_out') }}
                </a>
            </div>
        </nav>
    </div>
</aside>
