{{-- 框架默认注册表单（用户名 + 邮箱 + 密码）；⚠️ 外层间距由容器组件承担，这里只留间距类；⚠️ la-auth-form = 输入框高度对齐后台登录。 --}}
@inject('captchaManager', \App\Common\Support\Captcha\CaptchaManager::class)

<form method="POST" action="{{ route('web.register.attempt') }}" class="la-auth-form space-y-4" data-validate="parsley">
    @csrf

    {{-- 注册完跳回原处 --}}
    @if (!empty($redirect))
        <input type="hidden" name="redirect" value="{{ $redirect }}">
    @endif

    <div class="la-field">
        <label class="la-field__label" for="reg-username">{{ __('common.user.username') }}<em>*</em></label>
        <div class="la-input-wrap">
            <i class="ti ti-user"></i>
            <input
                id="reg-username"
                name="username"
                type="text"
                value="{{ old('username') }}"
                required
                maxlength="64"
                pattern="[A-Za-z0-9_.\-]+"
                autocomplete="username"
                placeholder="{{ __('web.ui.enter_username') }}"
                class="la-input"
            >
        </div>
        <div class="parsley-error-slot"></div>
        <span class="la-field__help">{{ __('web.ui.sign_short_memorable') }}</span>
        @error('username')
            <span class="la-field__error">{{ $message }}</span>
        @enderror
    </div>

    <div class="la-field">
        <label class="la-field__label" for="reg-email">{{ __('common.ui.email') }}<em>*</em></label>
        <div class="la-input-wrap">
            <i class="ti ti-mail"></i>
            <input
                id="reg-email"
                name="email"
                type="email"
                value="{{ old('email') }}"
                required
                maxlength="32"
                autocomplete="email"
                placeholder="{{ __('web.ui.sign_password_recovery') }}"
                class="la-input"
            >
        </div>
        <div class="parsley-error-slot"></div>
        @error('email')
            <span class="la-field__error">{{ $message }}</span>
        @enderror
    </div>

    <div class="la-field">
        <label class="la-field__label" for="reg-password">{{ __('common.administrator.password') }}<em>*</em></label>
        <div class="la-input-wrap">
            <i class="ti ti-lock"></i>
            <input
                id="reg-password"
                name="password"
                type="password"
                required
                minlength="6"
                maxlength="32"
                {{-- ⚠️ 密码强度口径与其余「设密码」入口一致（字母 + 数字，6-32 位）—— 服务端同一条规则在 RegisterController::register() --}}
                pattern="(?=.*[A-Za-z])(?=.*\d).{6,32}"
                data-parsley-pattern-message="{{ __('web.auth.6_32_characters_include_letters_digits') }}"
                autocomplete="new-password"
                placeholder="{{ __('web.auth.least_6_characters_mix_letters_digits') }}"
                class="la-input"
            >
        </div>
        <div class="parsley-error-slot"></div>
        @error('password')
            <span class="la-field__error">{{ $message }}</span>
        @enderror
    </div>

    <div class="la-field">
        <label class="la-field__label" for="reg-password-confirm">{{ __('web.ui.confirm_password') }}<em>*</em></label>
        <div class="la-input-wrap">
            <i class="ti ti-lock"></i>
            <input
                id="reg-password-confirm"
                name="password_confirmation"
                type="password"
                required
                minlength="6"
                maxlength="32"
                data-parsley-equalto="#reg-password"
                data-parsley-equalto-message="{{ __('common.user.two_passwords_match') }}"
                autocomplete="new-password"
                placeholder="{{ __('web.ui.enter_password_again') }}"
                class="la-input"
            >
        </div>
        <div class="parsley-error-slot"></div>
        @error('password_confirmation')
            <span class="la-field__error">{{ $message }}</span>
        @enderror
    </div>

    {{-- 人机验证（框架内置字符验证码 / 插件 captcha —— 插件会整体替换这段 widget） --}}
    @if ($captchaManager->enabledFor('web', 'register'))
        {!! $captchaManager->provider('web')?->renderWidget(['area' => 'web']) !!}
    @endif

    {{-- 协议勾选：包一层 .la-field + slot —— Parsley 对复选框把错误信息插在**父元素**（这里是 label）里，不给 slot 的话「必填项」会落进 label（点它 = 勾选 / 取消勾选）。
         ⚠️ 只在 `web.auth.register.show_agreement` 为真时渲染 —— 服务端的校验口径同源 → 不展示就不校验，两边永远一致。 --}}
    @if (config('web.auth.register.show_agreement', false))
        <div class="la-field">
            <x-form.checkbox name="agree" value="1" :required="true" class="items-start text-sm text-slate-600">
                <span>
                    {{ __('web.ui.read_agree') }}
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
                </span>
            </x-form.checkbox>
            <div class="parsley-error-slot"></div>
        </div>
    @endif

    <button type="submit" class="la-btn la-btn--primary la-btn--lg la-btn--block">{{ __('web.ui.register') }}</button>
</form>
