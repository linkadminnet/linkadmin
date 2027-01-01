@php
    //(lite 对齐) 登出确认页。
    //   版式 = la-card 居中卡片 + la-btn 按钮组（对标 linkadmin-web-lite 的 logout_confirm.html）
    //   场景：web 端已退出，但 admin 端仍以同一账号登录 —— 让用户决定是否一并退出。
@endphp

@extends('web::layouts.app', ['title' => __('common.administrator.confirm_sign_out'), 'site' => $site])

@section('content')
    <div class="la-container" style="max-width: 420px">
        <section class="py-12 sm:py-16">
            <div class="la-card p-8 text-center">
                <div
                    class="mx-auto mb-3 inline-flex h-14 w-14 items-center justify-center rounded-card bg-amber-500 text-2xl font-bold text-white"
                >
                    !
                </div>
                <h1 class="text-2xl font-extrabold tracking-tight">
                    {{ __('web.common.signed_out_user_center') }}
                </h1>
                <p class="mt-1.5 text-sm text-slate-500">
                    {!! __('web.common.admin_panel_signed_account', ['account' => '<b>' . e($adminUser->nickname ?: $adminUser->username) . '</b>']) !!}
                </p>

                <div class="space-y-3">
                    <a
                        href="{{ route('web.logout.all') }}"
                        class="la-btn la-btn--danger la-btn--block font-normal mt-6">{{ __('web.common.sign_out_everywhere_user_center_admin') }}</a>

                    <a
                        href="{{ route('web.home') }}"
                        class="la-btn la-btn--secondary la-btn--block font-normal">{{ __('web.common.other_session_return_user_center') }}</a>
                </div>
            </div>
        </section>
    </div>
@endsection

{{-- /logout/confirm 的 URL 推导会落到 logout.js#confirm（不存在）→ 显式指向 user mod 的 logout action --}}
@webModule('user', 'logout')
