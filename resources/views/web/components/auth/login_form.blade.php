{{-- 框架默认登录表单（账号 + 密码）；⚠️ 外层间距由容器组件承担，这里只留间距类；⚠️ la-auth-form = 输入框高度对齐后台登录。 --}}
@inject('captchaManager', \App\Common\Support\Captcha\CaptchaManager::class)

<form
    method="POST"
    action="{{ route('web.login.attempt') }}"
    class="la-auth-form space-y-4"
    data-validate="parsley"
    id="auth-login-form"
>
    @csrf

    {{-- 登录后跳回原处（未登录点收藏 / 立即购买时带过来的目标地址） --}}
    @if (!empty($redirect))
        <input type="hidden" name="redirect" value="{{ $redirect }}">
    @endif

    <div class="la-field">
        <label class="la-field__label" for="login-account">{{ __('common.administrator.account') }}<em>*</em></label>
        <div class="la-input-wrap">
            <i class="ti ti-user"></i>
            <input
                id="login-account"
                name="login"
                type="text"
                value="{{ old('login') }}"
                required
                maxlength="255"
                autocomplete="username"
                placeholder="{{ \App\Common\Support\Auth\PhoneAuth::loginPlaceholder(__('web.ui.enter_username_email_phone_number'), __('web.ui.enter_username_email')) }}"
                class="la-input"
            >
        </div>
        <div class="parsley-error-slot"></div>
        @error('login')
            <span class="la-field__error">{{ $message }}</span>
        @enderror
    </div>

    <div class="la-field">
        <label class="la-field__label" for="login-password">{{ __('common.administrator.password') }}<em>*</em></label>
        <div class="la-input-wrap">
            <i class="ti ti-lock"></i>
            <input
                id="login-password"
                name="password"
                type="password"
                required
                {{-- ⚠️ **登录页不校验密码强度** —— 强度是「设密码时」的事（注册 / 改密 / 找回密码）；
                     此处原先写 minlength → 存量短密码的用户**在登录页就被前端拦死**，而服务端是认这个密码的 → 用户永远登不进去。 --}}
                autocomplete="current-password"
                placeholder="{{ __('web.ui.password_enter_current') }}"
                class="la-input"
            >
        </div>
        <div class="parsley-error-slot"></div>
        @error('password')
            <span class="la-field__error">{{ $message }}</span>
        @enderror
    </div>

    {{-- 人机验证（框架内置字符验证码 / 插件 captcha —— 插件会整体替换这段 widget） --}}
    @if ($captchaManager->enabledFor('web', 'login'))
        {!! $captchaManager->provider('web')?->renderWidget(['area' => 'web']) !!}
    @endif

    <div class="flex items-center justify-between text-sm">
        <x-form.checkbox name="remember" value="1" :label="__('common.administrator.remember')" class="text-slate-600" />
        <a
            href="{{ route('web.password.forgot') }}"
            class="font-medium text-brand-600 hover:underline">{{ __('common.administrator.forgot_password') }}</a>
    </div>

    <button type="submit" class="la-btn la-btn--primary la-btn--lg la-btn--block">{{ __('common.ui.log') }}</button>
</form>
