@php
    // 框架/业务解耦：framework 注册页（基础版）。
    //   - 版式：**与登录页统一** —— 「max-w-sm 单列居中」，与 web::auth.login 完全同构
    //   - 字段对齐 lite 的 register.html：只保留 用户名 / 邮箱 / 密码 / 确认密码 + 协议勾选
    //     （去掉昵称 / 手机号 / 验证码 —— lite 都没有）
    //   - 去掉邀请码输入框（URL `?ref=XYZ` 仍由 ClearInviteRefOnRegister listener 自动绑定）
    //   - 协议：有业务协议页路由时链过去；没有（disable center）才渲染框架兜底弹窗
    //
    // 注：后端 register() 的 nickname / phone / code 字段仍然接受（center 业务版注册页
    //     可能用到），框架最简页只是不再展示；code 已降级为 nullable。
    $hasAgreementPage = \Illuminate\Support\Facades\Route::has('web.agreement.show');
@endphp

@extends('web::layouts.app', [
    'title'   => __('web.auth.create_account'),
    'active'  => 'register',
    'site'    => $site ?? config('app.name'),
    'minimal' => true,
])

@section('content')
    <div class="la-container py-14">
        {{-- ============ 注册表单（单列居中，与登录页同构） ============ --}}
        <section class="mx-auto w-full max-w-sm">
            <div class="la-card p-8">
                <h2 class="text-2xl font-extrabold tracking-tight">{{ __('web.auth.account_create_action') }}</h2>
                <p class="mt-2 text-sm text-slate-500">
                    {{ __('web.auth.account') }}
                    <a
                        href="{{ route('web.login') }}"
                        class="font-semibold text-brand-600 hover:underline">{{ __('web.auth.go_sign') }}</a>
                </p>

                {{-- 认证方式容器：默认只有「用户名+邮箱注册」；插件注册了 auth method 时追加 tab。
                     表单本体在 web::components.auth.register_form —— 零插件时与改造前逐字段一致。 --}}
                @include('web::components.auth.methods', [
                    'scene'        => 'register',
                    'defaultLabel' => __('web.auth.sign_up'),
                    'defaultView'  => 'web::components.auth.register_form',
                ])
            </div>
        </section>
    </div>

    {{-- 协议弹窗（仅在业务未提供协议页时兜底渲染）—— ⚠️ 只在注册页**展示了协议勾选框**时才渲染
         （`show_agreement` 为假 → 没有触发弹窗的入口 → 渲染了也是死代码）。 --}}
    @if (config('web.auth.register.show_agreement', false))
        @unless ($hasAgreementPage)
            @include('web::components.terms_dialog')
        @endunless
    @endif
@endsection

{{-- 交互逻辑在 /static/web/mods/auth.js#register() --}}
@webModule('auth', 'register')
