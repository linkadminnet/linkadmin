@php
    // 框架/业务解耦：framework 用户中心首页（framework 最简版）。
    //   文案 =「用户中心」（route name 仍是 web.user.index，不动）。
    //   disable center 时显示;enable center 后由 center view 接管(走 config hook)。
    //   (lite 对齐) 版式 = 左侧 la-sidenav 卡片侧栏 + 右侧 la-hero 欢迎横幅 + la-stat 统计块。
    $displayName = $user->nickname ?: $user->username;
    $initial     = mb_substr($displayName, 0, 1);
    // ⚠️ created_at 是 datetime 列 → 直接格式化，**不要 (int) 强转**
    //    （`(int) '2025-03-14 10:00:00'` = 2025 → 会渲染成 1970-01-01）
    $registeredAt = $user->created_at ? $user->created_at->format('Y-m-d') : '—';

    // 安全等级：按「距上次改密天数」估算（> 180 天 → 需加强）
    // ⚠️ **diffInDays 的参数顺序决定符号** —— Carbon 3 返回的是「后一个 − 前一个」的有符号差：
    //    `now()->diffInDays(过去)` = 过去 − 现在 = **负数** → floor(-0.77) = **-1**
    //    → 页面显示「已更换密码 -1 天」，而且 `-1 <= 180` 恒真 ⇒ 「需加强」永远不触发。
    //    ⇒ 顺序反过来：**过去 → 现在** = 正数。
    $pwdAgeDays = $user->password_changed_at
        ? (int) floor($user->password_changed_at->diffInDays(now()))
        : null;
    $securityLevel  = ($pwdAgeDays === null || $pwdAgeDays <= 180) ? __('web.user.good') : __('web.user.attention');
    $securityTrend  = ($pwdAgeDays === null)
        ? __('web.user.consider_changing_password_regularly')
        : ($pwdAgeDays <= 90
            ? __('web.user.password_changed_days_days_ago', ['days' => $pwdAgeDays])
            : __('web.user.consider_changing_password_every_90_days'));
    $securityColor  = ($pwdAgeDays === null || $pwdAgeDays <= 180) ? 'text-emerald-600' : 'text-amber-600';
@endphp

@extends('web::layouts.app', [
    'title'   => __('common.common.user_center'),
    'active'  => $active ?? 'index',
    'site'    => $site ?? config('app.name'),
    'minimal' => false,
])

@section('content')
    <div class="la-container py-10">
        <div class="flex flex-col gap-6 lg:flex-row lg:gap-8">
            {{-- ============ 左侧用户中心侧栏 ============ --}}
            @include('web::components.user._sidenav', ['user' => $user, 'active' => $active ?? 'index'])

            {{-- ============ 主内容 ============ --}}
            <div class="min-w-0 flex-1">
                {{-- 欢迎横幅 --}}
                <div class="la-hero rounded-card px-8 py-8">
                    <div class="la-hero__grid"></div>
                    <div class="relative flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <h1 class="text-2xl font-extrabold text-white">
                                {{ __('web.user.welcome_back_name', ['name' => $displayName]) }}
                                <i class="ti ti-mood-happy"></i>
                            </h1>
                            <p class="mt-1.5 text-sm text-slate-300">{{ __('web.user.manage_profile_account_security_2') }}</p>
                        </div>
                        <a href="{{ route('web.user.settings') }}" class="la-btn la-btn--primary">
                            <i class="ti ti-edit mr-1"></i> {{ __('web.user.edit_profile') }}
                        </a>
                    </div>
                </div>

                {{-- 数据概览 --}}
                <div class="mt-6 grid gap-5 sm:grid-cols-2 xl:grid-cols-3">
                    <div class="la-card la-stat">
                        <div class="la-stat__label"><i class="ti ti-users"></i> {{ __('web.user.account_status') }}</div>
                        <div class="la-stat__value text-xl">
                            {{ $user->isActive() ? __('web.user.active') : __('common.user.disabled') }}
                        </div>
                        <div class="la-stat__trend {{ $user->isActive() ? 'text-emerald-600' : 'text-red-600' }}">
                            {{ $user->isActive() ? __('web.user.activated') : __('web.user.contact_administrator') }}
                        </div>
                    </div>
                    <div class="la-card la-stat">
                        <div class="la-stat__label"><i class="ti ti-calendar-check"></i> {{ __('common.user.registered') }}</div>
                        <div class="la-stat__value text-xl">{{ $registeredAt }}</div>
                        <div class="la-stat__trend text-slate-400">{{ __('web.user.account_created') }}</div>
                    </div>
                    <div class="la-card la-stat">
                        <div class="la-stat__label"><i class="ti ti-shield-check"></i> {{ __('web.user.security_level') }}</div>
                        <div class="la-stat__value text-xl">{{ $securityLevel }}</div>
                        <div class="la-stat__trend {{ $securityColor }}">{{ $securityTrend }}</div>
                    </div>
                </div>

                {{-- 最近登录记录（从「账户设置」页搬过来，样式与文案与原账户设置版一致）
                     数据来自 sys_login_log，由 UserController@index 取最新 5 条（$recentLogins）。 --}}
                <div class="la-card mt-6">
                    <div class="la-card__header">
                        <h2 class="la-card__title">{{ __('web.user.recent_sign_records') }}</h2>
                        <span
                            class="text-xs text-slate-400">{{ __('web.user.change_password_immediately') }}</span>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="la-table">
                            <thead>
                                <tr>
                                    <th>{{ __('common.common.time') }}</th>
                                    <th>{{ __('web.user.device') }}</th>
                                    <th>{{ __('web.user.ip') }}</th>
                                    <th>{{ __('web.user.sign_method') }}</th>
                                    <th>{{ __('web.user.result') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($recentLogins as $log)
                                    <tr>
                                        <td class="text-slate-500">{{ $log['time'] }}</td>
                                        <td>{{ $log['device'] }}</td>
                                        <td class="font-mono text-xs">{{ $log['ip'] }}</td>
                                        <td class="text-xs text-muted">{{ $log['channel'] ?? '—' }}</td>
                                        <td>
                                            @if ($log['status'] === 'success')
                                                <span class="la-tag la-tag--green">{{ __('web.user.success') }}</span>
                                            @else
                                                <span class="la-tag la-tag--red">{{ __('web.user.failed') }}</span>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="5" class="py-6 text-center text-sm text-slate-400">
                                            {{ __('web.user.no_sign_records') }}
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
