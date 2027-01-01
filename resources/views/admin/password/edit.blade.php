@extends('admin::layouts.embed', ['title'     => $title, 'active'    => $active])

@section('content')
    <div class="space-y-4">
        @if (session('status'))
            <div class="rounded border border-emerald-200 dark:border-emerald-500/30 bg-emerald-50 dark:bg-emerald-500/10 px-4 py-2 text-sm text-emerald-700 dark:text-emerald-300">
                {{ session('status') }}
            </div>
        @endif

        {{-- ⚠️ 用 <x-form>（走 form.js 的 AJAX 提交）—— 改密码页是弹窗承载的；校验失败返 422 → form.js 会把字段级错误渲染到输入框下方。 --}}
        <x-form method="POST" :action="route('admin.password.update')" class="space-y-4">
            <div>
                <label class="block text-sm font-medium text-fg mb-1">{{ __('common.user.current_password') }}</label>
                <input
                    name="current_password"
                    type="password"
                    required
                    autocomplete="current-password"
                    class="w-full px-3 py-2 rounded border border-line bg-surface text-fg placeholder:text-faint focus:border-primary focus:ring-2 focus:ring-primary/20 outline-none transition text-sm"
                >
            </div>

            <div>
                <label class="block text-sm font-medium text-fg mb-1">{{ __('common.auth.new_password') }}</label>
                <input
                    name="password"
                    type="password"
                    required
                    minlength="6"
                    autocomplete="new-password"
                    class="w-full px-3 py-2 rounded border border-line bg-surface text-fg placeholder:text-faint focus:border-primary focus:ring-2 focus:ring-primary/20 outline-none transition text-sm"
                >
                <p class="mt-1 text-xs text-muted">{{ __('admin.auth.least_6_characters_mix_letters_digits') }}</p>
            </div>

            <div>
                <label class="block text-sm font-medium text-fg mb-1">{{ __('common.auth.confirm_new_password') }}</label>
                <input
                    name="password_confirmation"
                    type="password"
                    required
                    minlength="6"
                    autocomplete="new-password"
                    class="w-full px-3 py-2 rounded border border-line bg-surface text-fg placeholder:text-faint focus:border-primary focus:ring-2 focus:ring-primary/20 outline-none transition text-sm"
                >
            </div>

            <x-slot:actions>
                <a
                    href="{{ route('admin.console') }}"
                    class="inline-flex justify-center items-center px-4 py-2 rounded bg-surface border border-line text-fg hover:bg-surface-2 text-sm font-medium transition"
                >
                    {{ __('admin.auth.back_dashboard') }}
                </a>
            </x-slot:actions>
        </x-form>
    </div>
@endsection

{{-- 显式声明本页无模块 —— 否则 Admin.boot() 按 URL 推导，会去 import 一个已不存在的 mod（404 + console error）。 --}}
@adminModule('')
