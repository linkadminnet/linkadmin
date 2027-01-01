@php
    //(lite 对齐) 忘记密码页。
    //   去掉「邮箱找回 / 手机号找回」双 tab，改成 lite 的**单表单 4 字段**一页闭环
    //     （邮箱 / 验证码 / 新密码 / 确认密码）
    //   去掉左侧品牌栏，改成**单列居中**，与登录 / 注册页同构
    //   - **用邮箱找回**（用户明确要求）：POST web.password.reset.email + web.password.code.send
    //   - 邮箱链接重置链路（web.password.forgot.send + /password/reset?token=…）后端保留，
    //     手机验证码链路（web.password.reset.sms）也保留 —— 都只是本页不再暴露入口。
@endphp

@extends('web::layouts.app', [
    'title'   => __('common.auth.password_reset_action'),
    'site'    => $site,
    'minimal' => true,  // 用简化 header（Logo + 返回首页）
])

@section('content')
    <div class="la-container py-14">
        {{-- ============ 表单（单列居中，与登录 / 注册页同构） ============ --}}
        <section class="mx-auto w-full max-w-sm">
            <div class="la-card p-8">
                <h2 class="text-2xl font-extrabold tracking-tight">{{ __('common.auth.password_reset_action') }}</h2>
                <p class="mt-2 text-sm text-slate-500">
                    {{ __('web.auth.remembered_password') }}
                    <a
                        href="{{ route('web.login') }}"
                        class="font-semibold text-brand-600 hover:underline">{{ __('web.auth.sign_directly') }}</a>
                </p>

                {{-- 认证方式容器：默认只有「邮箱找回」；插件注册了 auth method 时追加 tab。
                     表单本体在 web::components.auth.password_form —— 零插件时与改造前逐字段一致。 --}}
                @include('web::components.auth.methods', [
                    'scene'        => 'password',
                    'defaultLabel' => __('web.auth.email'),
                    'defaultView'  => 'web::components.auth.password_form',
                ])
            </div>
        </section>
    </div>
@endsection

{{-- 交互逻辑在 /static/web/mods/password.js#forgot()（验证码倒计时） --}}
@webModule('password', 'forgot')
