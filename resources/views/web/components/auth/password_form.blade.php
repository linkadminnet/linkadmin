{{-- 框架默认找回密码表单（邮箱 + 邮箱验证码 + 新密码）；⚠️ 外层间距由容器组件承担，这里只留间距类。 --}}
<form method="POST" action="{{ route('web.password.reset.email') }}" class="space-y-5" data-validate="parsley">
    @csrf

    <div class="la-field">
        <label class="la-field__label" for="forgot-email">{{ __('common.ui.email') }}<em>*</em></label>
        <div class="la-input-wrap">
            <i class="ti ti-mail"></i>
            <input
                id="forgot-email"
                name="email"
                type="email"
                value="{{ old('email', $email ?? '') }}"
                required
                maxlength="32"
                autocomplete="email"
                placeholder="{{ __('web.ui.enter_email_address') }}"
                class="la-input"
            >
        </div>
        <div class="parsley-error-slot"></div>
        @error('email')
            <span class="la-field__error">{{ $message }}</span>
        @enderror
    </div>

    <div class="la-field">
        <label class="la-field__label" for="forgot-code">{{ __('web.user.email_verification_code') }}<em>*</em></label>
        {{-- input + button（flex 行）的错误位置硬编码，避免错误被夹在中间 --}}
        <div class="flex gap-3">
            <input
                id="forgot-code"
                name="code"
                type="text"
                required
                maxlength="6"
                minlength="6"
                inputmode="numeric"
                pattern="\d{6}"
                data-parsley-pattern-message="{{ __('web.ui.enter_6_digit_verification_code') }}"
                class="la-input min-w-0 flex-1"
                placeholder="{{ __('web.user.6_digit_code') }}"
            >
            <button
                type="button"
                class="la-btn la-btn--secondary shrink-0 whitespace-nowrap"
                data-sendcode="email"
                data-sendcode-scene="reset"
                data-sendcode-target="forgot-email"
            >
                {{ __('web.user.send_code') }}
            </button>
        </div>
        <div class="parsley-error-slot"></div>
        <span
            class="la-field__help">{{ __('web.ui.code_valid_minutes_minutes_check_spam', ['minutes' => email_code_ttl_minutes()]) }}</span>
        @error('code')
            <span class="la-field__error">{{ $message }}</span>
        @enderror
    </div>

    <div class="la-field">
        <label class="la-field__label" for="forgot-new-pwd">{{ __('common.auth.new_password') }}<em>*</em></label>
        <div class="la-input-wrap">
            <i class="ti ti-lock"></i>
            {{-- ⚠️ **密码强度口径与「令牌重置」页完全一致**（pattern + 提示文案）—— 找回密码页与令牌重置页此前一个管一个不管 → 用户在两页看到的规则不一样；
                 服务端口径同步收紧（ForgotPasswordController 的 password 规则）。 --}}
            <input
                id="forgot-new-pwd"
                name="password"
                type="password"
                required
                minlength="6"
                maxlength="32"
                pattern="(?=.*[A-Za-z])(?=.*\d).{6,32}"
                data-parsley-pattern-message="{{ __('web.auth.6_32_characters_include_letters_digits') }}"
                autocomplete="new-password"
                placeholder="{{ __('web.auth.least_6_characters_mix_letters_digits') }}"
                class="la-input"
            >
        </div>
        <div class="parsley-error-slot"></div>
        <span class="la-field__help">{{ __('web.auth.mix_upper_lower_case_letters_digits') }}</span>
        @error('password')
            <span class="la-field__error">{{ $message }}</span>
        @enderror
    </div>

    <div class="la-field">
        <label class="la-field__label" for="forgot-new-pwd2">{{ __('common.auth.confirm_new_password') }}<em>*</em></label>
        <div class="la-input-wrap">
            <i class="ti ti-lock"></i>
            <input
                id="forgot-new-pwd2"
                name="password_confirmation"
                type="password"
                required
                minlength="6"
                maxlength="32"
                data-parsley-equalto="#forgot-new-pwd"
                data-parsley-equalto-message="{{ __('common.user.two_passwords_match') }}"
                autocomplete="new-password"
                placeholder="{{ __('web.auth.enter_new_password_again') }}"
                class="la-input"
            >
        </div>
        <div class="parsley-error-slot"></div>
        @error('password_confirmation')
            <span class="la-field__error">{{ $message }}</span>
        @enderror
    </div>

    <button type="submit" class="la-btn la-btn--primary la-btn--lg la-btn--block">{{ __('common.auth.reset_password') }}</button>
</form>
