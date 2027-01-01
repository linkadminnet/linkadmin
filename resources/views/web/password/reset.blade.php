@php
    // (lite 对齐) 设置新密码页（邮箱链接链路第 2 步）。
    //   邮箱链路是「发链接 → 跳本页」两步；本页沿用 lite 的 la-card 版式，
    //   与登录 / 找回页视觉一致。
@endphp

@extends('web::layouts.app', [
    'title'   => __('common.auth.set_new_password'),
    'site'    => $site,
    'minimal' => true,  // 用简化 header
])

@section('content')
    <div class="la-container py-14">
        <section class="mx-auto w-full max-w-sm">
            <div class="la-card p-8">
                <h2 class="text-2xl font-extrabold tracking-tight">{{ __('common.auth.set_new_password') }}</h2>
                <p class="mt-2 text-sm text-slate-500">
                    {{ $email ? __('web.auth.set_new_password_account', ['account' => $email]) : __('common.auth.set_new_password') }}
                </p>

                <form
                    method="POST"
                    action="{{ route('web.password.reset.store') }}"
                    class="mt-7 space-y-5"
                    data-validate="parsley"
                >
                    @csrf
                    {{-- ⚠️ 只有 token —— 账号由服务端按 token 反查（表单里不再带 email） --}}
                    <input type="hidden" name="token" value="{{ $token }}">

                    <div class="la-field">
                        <label class="la-field__label" for="reset-password">{{ __('common.auth.new_password') }}<em>*</em></label>
                        <div class="la-input-wrap">
                            <i class="ti ti-lock"></i>
                            <input
                                id="reset-password"
                                name="password"
                                type="password"
                                required
                                minlength="6"
                                maxlength="32"
                                pattern="(?=.*[A-Za-z])(?=.*\d).{6,32}"
                                data-parsley-pattern-message="{{ __('web.auth.6_32_characters_include_letters_digits') }}"
                                autofocus
                                autocomplete="new-password"
                                class="la-input"
                                placeholder="{{ __('web.auth.least_6_characters_mix_letters_digits') }}"
                            >
                            <div class="parsley-error-slot"></div>
                        </div>
                        <span
                            class="la-field__help">{{ __('web.auth.mix_upper_lower_case_letters_digits') }}</span>
                        @error('password')
                            <span class="la-field__error">{{ $message }}</span>
                        @enderror
                    </div>

                    <div class="la-field">
                        <label
                            class="la-field__label"
                            for="reset-password-confirm">{{ __('common.auth.confirm_new_password') }}<em>*</em></label>
                        <div class="la-input-wrap">
                            <i class="ti ti-lock"></i>
                            <input
                                id="reset-password-confirm"
                                name="password_confirmation"
                                type="password"
                                required
                                minlength="6"
                                maxlength="32"
                                data-parsley-equalto="#reset-password"
                                data-parsley-equalto-message="{{ __('common.user.two_passwords_match') }}"
                                autocomplete="new-password"
                                class="la-input"
                                placeholder="{{ __('web.auth.enter_new_password_again') }}"
                            >
                            <div class="parsley-error-slot"></div>
                        </div>
                        @error('password_confirmation')
                            <span class="la-field__error">{{ $message }}</span>
                        @enderror
                    </div>

                    <button type="submit" class="la-btn la-btn--primary la-btn--lg la-btn--block">
                        {{ __('common.auth.reset_password') }}
                    </button>

                    <div class="text-center text-sm text-slate-500">
                        <a
                            href="{{ route('web.login') }}"
                            class="font-semibold text-brand-600 hover:underline">{{ __('common.auth.back_sign') }}</a>
                    </div>
                </form>
            </div>
        </section>
    </div>
@endsection

{{-- 重置页地址是 /password/reset?token=…（token 走 query，不是路径段）→ 显式指定 action=reset  --}}
@webModule('password', 'reset')
