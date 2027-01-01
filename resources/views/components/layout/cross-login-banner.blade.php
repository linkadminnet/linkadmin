{{-- cross-login-banner —— 跨端一键登录 banner（两端登录页共用）；⚠️ 注释示例里绝对不能出现注释闭标记（两个连字符接两个大括号）：外层注释会在第一个闭标记处提前闭合。 --}}
@props([
    'from'    => 'admin',
    'variant' => 'light',
    'button'  => '',
    'class'   => '',   {{-- 额外类（如上边距 mt-5）—— banner 自身只有 mb-4 --}}
])

@php
    // from = 对端，to = 本端
    $fromGuard = $from === 'web' ? 'web' : 'admin';
    $toGuard   = $fromGuard === 'admin' ? 'web' : 'admin';

    // ⚠️ **需求 26113080** —— 两端是**两个账号体系**（`sys_admin` / `sys_user`）→
    //    「是不是同一个人」靠**绑定关系**（`sys_admin.user_id`）判，不能比 id。
    $authLink = app(\App\Common\Services\Auth\AuthLinkService::class);

    $otherUser = $fromGuard === 'admin' ? $authLink->adminUser() : $authLink->webUser();
    $selfUser  = $toGuard   === 'admin' ? $authLink->adminUser() : $authLink->webUser();

    // 两端登的**不是同一个人**时不能显示 —— 点了会把本端已登录的 A
    // 覆盖成对端的 B（历史坑：banner 的 B 覆盖 admin 已登录的 A session）。
    // ⚠️ **还要判「绑定关系」在不在**（需求 26113080）：对端登录了但**没绑**本端账号时，
    //    横幅不能显示 —— 点了 controller 只会把人弹回登录页（点了也白点）。
    $show = \App\Common\Support\EntryGate::crossLoginAvailable($fromGuard)
        && $otherUser !== null
        && ($selfUser === null || $authLink->isSameUserOnBothGuards())
        && $authLink->canSwitchTo($toGuard);

    // ⚠️ 这里只取**路由名**（普通字符串），不调 route() ——
    //    对端关闭时那条路由**没注册**，route() 会抛 RouteNotFoundException → 整页 500。
    //    真正的 route() 调用放在下面的 @if 里（那时已经确认过开关了）。
    $action = $toGuard === 'admin'
        ? 'admin.login.switch-from-web'
        : 'web.login.switch-from-admin';

    $containerClass = $variant === 'dark'
        ? 'mb-4 p-3 rounded bg-primary/20 border border-primary text-primary-foreground text-sm flex items-center justify-between gap-3'
        : 'mb-4 p-3 rounded bg-primary-soft border border-primary/30 text-primary text-sm flex items-center justify-between gap-3';

    $buttonClass = $button !== ''
        ? $button
        : 'px-3 py-1 rounded bg-primary hover:bg-primary/90 text-white text-xs font-medium whitespace-nowrap';

    // 文案：已在<对端>以 X 登录，是否一键登录<本端>？
    // ⚠️ 整句拆成两段翻译，中间夹用户名（要加粗）—— 翻译里不塞 HTML。
    $fromLabel = $fromGuard === 'admin' ? __('common.ui.admin_panel') : __('common.common.user_center');
    $toLabel   = $toGuard === 'admin' ? __('common.ui.admin_panel') : __('common.common.user_center');
@endphp

@if ($show)
    <div class="{{ $containerClass }} {{ $class }}">
        <span>{{ __('common.ui.signed', ['from' => $fromLabel]) }}
        <b>{{ $otherUser->nickname ?: $otherUser->username }}</b>
        {{ __('common.ui.sign', ['to' => $toLabel]) }}</span>
        <a href="{{ route($action) }}" class="{{ $buttonClass }}">{{ __('common.ui.sign_one_click') }}</a>
    </div>
@endif
