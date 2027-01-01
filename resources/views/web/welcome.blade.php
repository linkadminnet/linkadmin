@php
    // 框架/业务解耦：framework 自己的首页（只有 center 禁用时显示）：顶部完整 header（logo + 登录/注册）+ 中间 lite 版式（hero 大图 + 3 张功能卡）；
    // enable center 后 WelcomeController 智能 forward 到 center home，本页完全不渲染。
    $siteName = $site ?? config('app.name');
@endphp

{{-- 显式声明本页无模块 —— 本页是纯静态 hero（无 tab / 无交互），不需要任何 mod；
     ⚠️ 必须显式声明：否则 core.js 按 URL 推导「/ → home」→ 去 import 已被 center 迁走的 home mod → 404 + console error。 --}}
@webModule('')

@extends('web::layouts.app', [
    // 首页的标题栏 = **网站标题**（site_title）；顶栏品牌名 = **应用名称**（app_name）。
    'title'   => setting('site_title'),
    'site'    => $siteName,
    'minimal' => false,
])

@section('content')
    {{-- Hero --}}
    <section class="la-hero">
        <div class="la-hero__grid"></div>
        <div class="la-container relative py-14 sm:py-20">
            <h1 class="la-hero__title">{{ __('web.common.modular_extensible') }}<br><em>{{ __('web.common.admin_system') }}</em></h1>
            <p class="la-hero__desc">
                {{ __('web.common.linkadmin_built_laravel_plugin_based') }}
            </p>
            {{-- 已登录用户不该再看到「立即注册 / 登录」—— 换成进用户中心。 --}}
            <div class="mt-10 flex flex-wrap gap-3">
                @auth('web')
                    <a href="{{ route('web.user.index') }}" class="la-btn la-btn--primary la-btn--lg">
                        <i class="ti ti-home"></i> {{ __('web.common.go_user_center') }}
                    </a>
                @else
                    <a href="{{ route('web.register') }}" class="la-btn la-btn--primary la-btn--lg">
                        <i class="ti ti-user-plus"></i> {{ __('web.common.sign_up') }}
                    </a>
                    <a
                        href="{{ route('web.login') }}"
                        class="la-btn la-btn--secondary la-btn--lg !border-white/30 !bg-transparent !text-white"
                    >
                        <i class="ti ti-login"></i> {{ __('web.common.account_log') }}
                    </a>
                @endauth
            </div>
        </div>
    </section>

    {{-- 核心功能 --}}
    <section class="la-section la-section--inner">
        <div class="la-container">
            <div class="mb-10 text-center">
                <h2 class="la-section__title">{{ __('web.common.core_features') }}</h2>
                <p class="la-section__sub">{{ __('web.common.complete_account_capabilities_sign_up') }}</p>
            </div>
            <div class="grid gap-5 sm:grid-cols-3">
                <div class="la-card la-card__body">
                    <span class="text-2xl text-brand-600"><i class="ti ti-id-badge"></i></span>
                    <h3 class="mt-3 text-base font-bold">{{ __('common.administrator.profile') }}</h3>
                    <p class="mt-1.5 text-sm leading-relaxed text-slate-500">{{ __('web.common.nickname_email_bio_up_date_any_time') }}</p>
                </div>
                <div class="la-card la-card__body">
                    <span class="text-2xl text-brand-600"><i class="ti ti-lock"></i></span>
                    <h3 class="mt-3 text-base font-bold">{{ __('web.common.account_security') }}</h3>
                    <p class="mt-1.5 text-sm leading-relaxed text-slate-500">{{ __('web.common.change_password_yourself_rotating') }}</p>
                </div>
                <div class="la-card la-card__body">
                    <span class="text-2xl text-brand-600"><i class="ti ti-mail-forward"></i></span>
                    <h3 class="mt-3 text-base font-bold">{{ __('web.common.password_recovery') }}</h3>
                    <p class="mt-1.5 text-sm leading-relaxed text-slate-500">{{ __('web.common.forgot_password_reset_seconds_email') }}</p>
                </div>
            </div>
        </div>
    </section>
@endsection
