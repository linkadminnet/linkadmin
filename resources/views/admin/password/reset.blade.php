@extends('admin::layouts.app', ['title' => __('common.auth.reset_password')])

@section('content')
    <div
        class="min-h-screen flex items-center justify-center bg-gradient-to-br from-slate-900 via-[#1e293b] to-blue-900 p-4"
    >
        <div class="w-full max-w-sm">
            <div class="text-center mb-8">
                <x-layout.site-logo size="xl" class="mb-4 shadow-lg shadow-primary/30" />
                <h1 class="text-2xl font-bold text-white">{{ __('common.auth.set_new_password') }}</h1>
                <p class="text-slate-300 text-sm mt-1">
                    {{ $email ? __('admin.auth.set_new_password_account_email', ['email' => $email]) : __('common.auth.set_new_password') }}
                </p>
            </div>

            <div class="bg-surface rounded-card shadow-2xl p-8">
                @if ($errors->any())
                    <div class="mb-4 p-3 rounded bg-red-50 dark:bg-red-500/10 border border-red-200 dark:border-red-500/30 text-red-700 dark:text-red-300 text-sm">
                        {{ $errors->first() }}
                    </div>
                @endif

                <form method="POST" action="{{ route('admin.password.reset.store') }}" class="space-y-4">
                    @csrf
                    {{-- ⚠️ 只有 token —— 账号由服务端按 token 反查（表单里不再带 email） --}}
                    <input type="hidden" name="token" value="{{ $token }}">
                    <div>
                        <label
                            for="password"
                            class="block text-sm font-medium text-fg mb-2">{{ __('common.auth.new_password') }}</label>
                        <input
                            id="password"
                            type="password"
                            name="password"
                            required
                            minlength="6"
                            autofocus
                            autocomplete="new-password"
                            class="w-full px-3 py-2 rounded border border-line bg-surface text-fg placeholder:text-faint focus:border-primary focus:ring-2 focus:ring-primary/20 outline-none transition text-sm leading-6"
                        >
                    </div>
                    <div>
                        <label
                            for="password_confirmation"
                            class="block text-sm font-medium text-fg mb-2">{{ __('common.auth.confirm_new_password') }}</label>
                        <input
                            id="password_confirmation"
                            type="password"
                            name="password_confirmation"
                            required
                            minlength="6"
                            autocomplete="new-password"
                            class="w-full px-3 py-2 rounded border border-line bg-surface text-fg placeholder:text-faint focus:border-primary focus:ring-2 focus:ring-primary/20 outline-none transition text-sm leading-6"
                        >
                    </div>
                    <button
                        type="submit"
                        class="w-full py-2 px-4 bg-primary hover:bg-primary/90 text-white font-medium rounded shadow-sm transition focus:ring-2 focus:ring-primary/30"
                    >
                        {{ __('common.auth.reset_password') }}
                    </button>
                </form>
            </div>
        </div>
    </div>
@endsection

{{-- 显式声明本页无模块 —— 否则 Admin.boot() 按 URL 推导，会去 import 一个已不存在的 mod（404 + console error）。 --}}
@adminModule('')
