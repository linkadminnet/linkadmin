@php
    // 框架/业务解耦：framework 登录页（基础版）。
    //   版式：**单列居中** —— 表单区 `max-w-sm`，卡片宽度按框架来
    //     （注册页 / 找回密码页同款单列居中）。
    //   精简：去掉「短信登录」tab + 「其他登录方式」(微信扫码) 两块，只留密码登录
    //   - 保留 admin 一键登录 banner（框架横切）
    //   - 协议：有业务协议页路由时链过去；没有（disable center）才渲染框架兜底弹窗
    //
    // 交互（条款弹窗）统一在 public/static/web/mods/auth.js#login() —— 视图只负责结构。

    $hasAgreementPage = \Illuminate\Support\Facades\Route::has('web.agreement.show');
@endphp

@extends('web::layouts.app', [
    'title'   => __('common.common.sign'),
    'site'    => $site,
    'minimal' => true,  // 用简化 header（Logo + 返回首页）
])

@section('content')
    <div class="la-container py-14">
        {{--单列 max-w-sm；左侧品牌栏不放（框架登录页只给表单） --}}
        <section class="mx-auto w-full max-w-sm">
            <div class="la-card p-8">
                {{-- admin 一键登录 banner（跨端入口 → 统一组件；判端规则只有一份） --}}
                <x-layout.cross-login-banner from="admin" button="la-btn la-btn--primary la-btn--sm" />

                <h2 class="text-2xl font-extrabold tracking-tight">{{ __('common.common.sign') }}</h2>
                <p class="mt-2 text-sm text-slate-500">
                    {{ __('web.auth.no_account') }}
                    <a
                        href="{{ route('web.register', !empty($redirect) ? ['redirect' => $redirect] : []) }}"
                        class="font-semibold text-brand-600 hover:underline">{{ __('web.auth.sign_up_free') }}</a>
                </p>

                {{-- 认证方式容器：默认只有「账号密码登录」；插件注册了 auth method 时追加 tab。
                     表单本体在 web::components.auth.login_form —— 零插件时与改造前逐字段一致。 --}}
                @include('web::components.auth.methods', [
                    'scene'        => 'login',
                    'defaultLabel' => __('web.auth.password_sign'),
                    'defaultView'  => 'web::components.auth.login_form',
                ])

                {{-- 第三方账号登录图标行（如微信）—— 零插件时不渲染 --}}
                @if (count(app(\App\Web\Registries\SocialAccountRegistry::class)->available()))
                    <div class="mt-7 flex items-center gap-4 text-xs text-slate-400">
                        <span class="h-px flex-1 bg-slate-100"></span>
                        {{ __('web.auth.other_sign_methods') }}
                        <span class="h-px flex-1 bg-slate-100"></span>
                    </div>
                    <div class="mt-4">
                        <x-auth.social-login-buttons />
                    </div>
                @endif

                {{-- 协议 --}}
                <div class="mt-7 border-t border-slate-100 pt-5 text-center text-xs leading-relaxed text-slate-400">
                    {{ __('web.auth.signing_agree') }}
                    @if ($hasAgreementPage)
                        <a
                            href="{{ route('web.agreement.show', ['type' => 'service']) }}"
                            class="text-brand-600 hover:underline">{{ __('web.ui.terms_service') }}</a>
                        {{ __('common.rbac.and') }}
                        <a
                            href="{{ route('web.agreement.show', ['type' => 'privacy']) }}"
                            class="text-brand-600 hover:underline">{{ __('web.ui.privacy_policy') }}</a>
                    @else
                        <a
                            href="#"
                            data-dialog-open="dlg-terms"
                            class="text-brand-600 hover:underline">{{ __('web.ui.terms_service') }}</a>
                        {{ __('common.rbac.and') }}
                        <a
                            href="#"
                            data-dialog-open="dlg-privacy"
                            class="text-brand-600 hover:underline">{{ __('web.ui.privacy_policy') }}</a>
                    @endif
                </div>
            </div>
        </section>
    </div>

    {{-- 协议弹窗（仅在业务未提供协议页时兜底渲染） --}}
    @unless ($hasAgreementPage)
        @include('web::components.terms_dialog')
    @endunless
@endsection

{{-- 交互逻辑在 /static/web/mods/auth.js#login()（协议弹窗） --}}
@webModule('auth', 'login')
