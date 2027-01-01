@extends('admin::layouts.app', ['title' => __('common.administrator.confirm_sign_out')])

@section('content')
    <div
        class="min-h-screen flex items-center justify-center bg-gradient-to-br from-slate-900 via-[#1e293b] to-blue-900 p-4"
    >
        <div class="w-full max-w-sm">
            <div class="bg-surface rounded-card shadow-2xl p-8">
                <div class="text-center mb-6">
                    <div
                        class="inline-flex items-center justify-center w-14 h-14 rounded-card bg-amber-500 text-white text-2xl font-bold mb-4 shadow-lg shadow-amber-500/30"
                    >
                        !
                    </div>
                    <h1 class="text-2xl font-bold text-fg">{{ __('admin.administrator.signed_out_admin_panel') }}</h1>
                    <p class="text-muted text-sm mt-1">
                        {!! __('admin.administrator.user_center_signed_account', ['account' => '<b>' . e($webUser->nickname ?: $webUser->username) . '</b>']) !!}
                    </p>
                </div>

                <div class="space-y-3">
                    <a
                        href="{{ route('admin.logout.all') }}"
                        class="block w-full py-2 px-4 bg-red-600 hover:bg-red-700 text-white rounded shadow-sm transition text-sm text-center"
                    >
                        {{ __('admin.administrator.sign_out_everywhere_admin_panel_user') }}
                    </a>

                    <a
                        href="{{ route('admin.login') }}"
                        class="block w-full py-2 px-4 bg-surface-2 text-fg rounded transition text-sm text-center"
                    >
                        {{ __('admin.administrator.other_session_return_admin_panel') }}
                    </a>
                </div>
            </div>
        </div>
    </div>
@endsection

{{-- 显式声明本页无模块 —— 否则 Admin.boot() 按 URL 推导，会去 import 一个已不存在的 mod（404 + console error）。 --}}
@adminModule('')
