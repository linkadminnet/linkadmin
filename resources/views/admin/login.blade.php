@extends('admin::layouts.app', ['title' => __('common.ui.log')])

@inject('captchaManager', \App\Common\Support\Captcha\CaptchaManager::class)

@section('content')
    <div
        class="min-h-screen flex items-center justify-center bg-gradient-to-br from-slate-900 via-[#1e293b] to-blue-900 p-4"
    >
        <div class="w-full max-w-sm">
            {{-- 头部：站点图标 + 欢迎回来 + 「登录 {站点名} 控制台」—— 卡片外、竖排居中；⚠️ 底色是深色渐变 → 文字必须用浅色（深色系文字落在渐变上等于隐形）。 --}}
            <div class="mb-6 flex flex-col items-center text-center">
                {{-- 站点图标（sys_setting · basic/site_icon）—— 与 web 顶栏、后台侧栏同一个组件；没配时回落站点名首字母方块。 --}}
                <x-layout.site-logo size="lg" class="shadow-lg" />
                <h1 class="mt-4 text-xl font-bold text-white">{{ __('admin.administrator.welcome_back') }}</h1>
                <p class="mt-1 text-sm text-slate-300">
                    {{ __('admin.administrator.sign_site_console', ['site' => config('app.name')]) }}
                </p>
            </div>

            <div class="bg-surface rounded shadow-2xl p-8">
                {{-- 一键登录 banner（跨端入口 → 统一组件；判端规则只有一份） --}}
                <x-layout.cross-login-banner
                    from="web"
                    button="px-3 py-1 rounded bg-primary hover:bg-[color:color-mix(in_oklab,var(--primary)_88%,black)] text-white text-xs font-medium whitespace-nowrap"
                />

                {{-- 非 AJAX 降级路径(JS 失败时浏览器原生提交走 back()+withErrors 渲染这里) --}}
                @if ($errors->any())
                    <div class="mb-4 p-3 rounded bg-red-50 dark:bg-red-500/10 border border-red-200 dark:border-red-500/30 text-red-700 dark:text-red-300 text-sm">
                        {{ $errors->first() }}
                    </div>
                @endif

                <form
                    method="POST"
                    action="{{ route('admin.login.attempt') }}"
                    class="space-y-4"
                    data-validate="parsley"
                >
                    @csrf

                    {{-- return_url 参数用于安全回跳（LoginController::safeRedirectUrl 校验）；form.js submitAsync 拿 data.data.redirect 跳转 --}}
                    @if (request('return_url'))
                        <input type="hidden" name="return_url" value="{{ request('return_url') }}">
                    @endif

                    <div>
                        <label for="login" class="block text-sm font-medium text-fg mb-2">{{ __('common.administrator.account') }}</label>
                        <input
                            id="login"
                            type="text"
                            name="login"
                            value="{{ old('login') }}"
                            required
                            autofocus
                            autocomplete="username"
                            placeholder="{{ \App\Common\Support\Auth\PhoneAuth::loginPlaceholder(__('admin.administrator.email_username_phone_number'), __('admin.administrator.email_username')) }}"
                            class="w-full px-3 py-2 rounded border border-line bg-surface text-fg placeholder:text-faint focus:border-primary focus:ring-2 focus:ring-primary/20 outline-none transition text-sm leading-6"
                        >
                    </div>

                    <div>
                        <label
                            for="password"
                            class="block text-sm font-medium text-fg mb-2">{{ __('common.administrator.password') }}</label>
                        <input
                            id="password"
                            type="password"
                            name="password"
                            required
                            autocomplete="current-password"
                            placeholder="{{ __('common.administrator.password') }}"
                            class="w-full px-3 py-2 rounded border border-line bg-surface text-fg placeholder:text-faint focus:border-primary focus:ring-2 focus:ring-primary/20 outline-none transition text-sm leading-6"
                        >
                    </div>

                    {{-- captcha slot：provider 启用时渲染 widget；LoginController 已自动加 captcha_token rule --}}
                    @if ($captchaManager->enabledFor('admin', 'login'))
                        {!! $captchaManager->provider('admin')?->renderWidget(['area' => 'admin']) !!}
                    @endif

                    <div class="flex items-center justify-between text-sm">
                        <x-form.checkbox name="remember" value="1" :label="__('common.administrator.remember')" class="text-muted" />
                        <a
                            href="{{ route('admin.password.forgot') }}"
                            class="font-medium text-primary hover:text-primary/80">{{ __('common.administrator.forgot_password') }}</a>
                    </div>

                    <button
                        type="submit"
                        class="w-full py-2 px-4 bg-primary hover:bg-[color:color-mix(in_oklab,var(--primary)_88%,black)] text-white font-medium rounded shadow-sm transition focus:ring-2 focus:ring-primary/30"
                    >
                        {{ __('common.ui.log') }}
                    </button>
                </form>

                <p class="mt-6 text-center text-sm">
                    <a href="/" class="font-medium text-primary hover:text-primary/80">{{ __('admin.administrator.back_front_end') }}</a>
                </p>
            </div>
        </div>
    </div>
@endsection

@adminModule('auth/login', 'index')
