@extends('admin::layouts.app', ['title' => __('common.administrator.forgot_password')])

@section('content')
    <div
        class="min-h-screen flex items-center justify-center bg-gradient-to-br from-slate-900 via-[#1e293b] to-blue-900 p-4"
    >
        <div class="w-full max-w-sm">
            <div class="text-center mb-8">
                <x-layout.site-logo size="xl" class="mb-4 shadow-lg shadow-primary/30" />
                <h1 class="text-2xl font-bold text-white">{{ __('common.auth.password_reset_action') }}</h1>
                <p class="text-slate-300 text-sm mt-1">{{ __('admin.auth.enter_registered_email_reset_link_sent') }}</p>
            </div>

            <div class="bg-surface rounded-card shadow-2xl p-8">
                @if (session('status'))
                    <div class="mb-4 p-3 rounded bg-emerald-50 dark:bg-emerald-500/10 border border-emerald-200 dark:border-emerald-500/30 text-emerald-700 dark:text-emerald-300 text-sm">
                        {{ session('status') }}
                    </div>
                @endif
                @if ($errors->any())
                    <div class="mb-4 p-3 rounded bg-red-50 dark:bg-red-500/10 border border-red-200 dark:border-red-500/30 text-red-700 dark:text-red-300 text-sm">
                        {{ $errors->first() }}
                    </div>
                @endif

                <form method="POST" action="{{ route('admin.password.forgot.send') }}" class="space-y-4">
                    @csrf
                    <div>
                        <label for="email" class="block text-sm font-medium text-fg mb-2">{{ __('common.ui.email') }}</label>
                        <input
                            id="email"
                            type="email"
                            name="email"
                            value="{{ old('email', $email) }}"
                            required
                            maxlength="32"
                            autofocus
                            class="w-full px-3 py-2 rounded border border-line bg-surface text-fg placeholder:text-faint focus:border-primary focus:ring-2 focus:ring-primary/20 outline-none transition text-sm leading-6"
                        >
                    </div>
                    <button
                        type="submit"
                        class="w-full py-2 px-4 bg-primary hover:bg-primary/90 text-white font-medium rounded shadow-sm transition focus:ring-2 focus:ring-primary/30"
                    >
                        {{ __('admin.auth.send_reset_link') }}
                    </button>
                </form>

                <div class="mt-6 pt-6 border-t border-line text-center">
                    <a
                        href="{{ route('admin.login') }}"
                        class="text-sm text-muted hover:text-primary">{{ __('common.auth.back_sign') }}</a>
                </div>
            </div>
        </div>
    </div>
@endsection

{{-- 显式声明本页无模块 —— 否则 Admin.boot() 按 URL 推导，会去 import 一个已不存在的 mod（404 + console error）。 --}}
@adminModule('')
