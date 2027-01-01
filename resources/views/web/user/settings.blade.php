@php
    // 框架的「账户设置」页 —— 资料 + 账户安全（弹窗）+ 最近登录。
    //   版式对齐 center 的账户设置页（addons-center::web.user.settings），但只保留框架自己的最小集合。
    //   插件扩展点：① 往「账户安全」追加行 → App\Web\Registries\UserSettingsRegistry；
    //              ② 整页接管 → config('web.user.settings.view_path' + controller_class)。
    $displayName = $user->nickname ?: $user->username;
    $hasAvatar   = ! empty($user->avatar_url);
    $avatarUrl   = $hasAvatar ? $user->avatar_url : null;   // accessor 已处理「相对路径 → 完整 URL」
    $genderValue = (int) ($user->gender ?? 0);
@endphp

@extends('web::layouts.app', [
    'title'   => __('web.common.account_settings'),
    'active'  => $active ?? 'settings',
    'site'    => $site ?? config('app.name'),
    'minimal' => false,
])

@section('content')
    <div class="la-container py-10">
        <div class="flex flex-col gap-6 lg:flex-row lg:gap-8">
            {{-- ============ 左侧用户中心侧栏 ============ --}}
            @include('web::components.user._sidenav', ['user' => $user, 'active' => $active ?? 'settings'])

            {{-- ============ 主内容 ============ --}}
            <div class="min-w-0 flex-1">
                <div class="mb-6">
                    <h1 class="text-2xl font-extrabold tracking-tight">{{ __('web.common.account_settings') }}</h1>
                    <p class="mt-1.5 text-sm text-slate-500">{{ __('web.user.manage_profile_account_security') }}</p>
                </div>

                {{-- ============ 一、个人资料 ============ --}}
                <form
                    id="profile-form"
                    class="la-card"
                    method="POST"
                    action="{{ route('web.user.profile.update') }}"
                    data-validate="parsley"
                    data-avatar-target
                >
                    @csrf

                    <div class="la-card__header">
                        <h2 class="la-card__title">{{ __('common.administrator.profile') }}</h2>
                    </div>

                    <div class="la-card__body space-y-7">
                        {{-- 头像：点击选择文件 → mod 内存 POST /upload → 拿到 url 写入 hidden avatar_url，点「保存修改」才真正落库；无头像时显示昵称首字母的默认头像。
                        ⚠️ la-field--center —— label 默认带 padding-top:11px（对齐 40px 高的 input），头像 / 用户名这些非 input 控件用它才能与控件同一水平线。 --}}
                        <div class="la-field la-field--inline la-field--center">
                            <span class="la-field__label">{{ __('common.user.avatar') }}</span>
                            <button
                                type="button"
                                class="la-avatar-hover"
                                data-avatar-block
                                data-avatar-target
                                title="{{ __('common.user.click_change_avatar') }}"
                            >
                                <span data-avatar-display>
                                    <x-user.avatar :user="$user" size="lg" />
                                </span>
                                <template data-avatar-initial>
                                    <x-user.avatar :user="null" :name="$displayName" size="lg" />
                                </template>
                                <span class="la-avatar-overlay"><i class="ti ti-upload"></i></span>
                            </button>
                            <input type="hidden" name="avatar_url" value="{{ $avatarUrl }}">
                        </div>

                        {{-- 用户名（只读） --}}
                        <div class="la-field la-field--inline la-field--center">
                            <span class="la-field__label">{{ __('common.user.username') }}</span>
                            <span class="text-sm text-slate-700">{{ $user->username }}</span>
                        </div>

                        {{-- 昵称 --}}
                        <div class="la-field la-field--inline">
                            <label class="la-field__label" for="profile-nickname">{{ __('common.user.nickname') }}</label>
                            <input
                                id="profile-nickname"
                                name="nickname"
                                type="text"
                                maxlength="128"
                                value="{{ old('nickname', $user->nickname) }}"
                                placeholder="{{ __('web.user.enter_nickname') }}"
                                class="la-input max-w-md"
                            >
                        </div>

                        {{-- 性别 --}}
                        <div class="la-field la-field--inline la-field--center">
                            <span class="la-field__label">{{ __('common.user.gender') }}</span>
                            <div class="flex gap-6 text-sm text-slate-600">
                                <x-form.radio name="gender" value="0" :label="__('common.user.prefer')" :checked="$genderValue === 0" />
                                <x-form.radio name="gender" value="1" :label="__('common.user.male')" :checked="$genderValue === 1" />
                                <x-form.radio name="gender" value="2" :label="__('common.user.female')" :checked="$genderValue === 2" />
                            </div>
                        </div>

                        {{-- 个人简介 —— 提示语包在控件下面：作为 la-field--inline 的直接子节点会被「右侧垂直居中」规则带到输入框右边。 --}}
                        <div class="la-field la-field--inline">
                            <label class="la-field__label" for="profile-bio">{{ __('web.user.bio') }}</label>
                            <div class="max-w-md flex-1">
                                <textarea
                                    id="profile-bio"
                                    name="bio"
                                    rows="4"
                                    maxlength="200"
                                    placeholder="{{ __('web.user.tell_about_yourself') }}"
                                    class="la-textarea">{{ old('bio', $profileRecord->bio ?? '') }}</textarea>
                                <span class="la-field__help mt-1.5 block">{{ __('web.user.bio_max_length_hint') }}</span>
                            </div>
                        </div>

                        {{-- sm:pl-28 = label 列 96px + 间距 16px —— 桌面端按钮与输入框左对齐（手机上没有 label 列，不用缩进）。 --}}
                        <div class="flex gap-3 border-t border-slate-100 pt-6 sm:pl-28">
                            <button type="submit" class="la-btn la-btn--primary">{{ __('web.user.save_changes') }}</button>
                            <button type="reset" class="la-btn la-btn--secondary">{{ __('common.user.reset') }}</button>
                        </div>
                    </div>
                </form>

                {{-- ============ 二、账户安全 ============ --}}
                <div class="la-card mt-6">
                    <div class="la-card__header">
                        <h2 class="la-card__title">{{ __('web.common.account_security') }}</h2>
                    </div>
                    <div class="divide-y divide-slate-100">
                        @foreach ($securityRows as $row)
                            @php $act = (array) ($row['action'] ?? []); @endphp
                            <div class="flex items-center justify-between gap-4 px-6 py-5">
                                <div class="flex min-w-0 items-start gap-4">
                                    <span class="text-2xl"><i class="{{ $row['icon'] ?? 'ti ti-settings' }}"></i></span>
                                    <div class="min-w-0">
                                        <div class="text-sm font-bold text-slate-900">
                                            {{ $row['title'] ?? '' }}
                                            @if (! empty($row['status']))
                                                <span
                                                    class="la-tag la-tag--{{ $row['status']['tone'] ?? 'slate' }} ml-1">{{ $row['status']['text'] ?? '' }}</span>
                                            @endif
                                        </div>
                                        <div class="mt-0.5 text-xs text-slate-400">{{ $row['desc'] ?? '' }}</div>
                                    </div>
                                </div>
                                @if (($act['type'] ?? '') === 'link')
                                    <a
                                        href="{{ $act['href'] ?? '#' }}"
                                        class="la-btn la-btn--primary la-btn--sm shrink-0">{{ $act['label'] ?? __('web.user.go') }}</a>
                                @else
                                    <button
                                        type="button"
                                        class="la-btn la-btn--secondary la-btn--sm shrink-0"
                                        data-hs-overlay="{{ $act['target'] ?? '#' }}"
                                    >
                                        {{ $act['label'] ?? __('web.user.manage') }}
                                    </button>
                                @endif
                            </div>
                        @endforeach

                        {{-- 绑定信息 —— 在「账户安全」里占一行（不是独立卡片），版式与 center 的账户设置页一致；⚠️ 图标由插件经 SocialAccountRegistry 提供 → 零插件时整行不渲染。 --}}
                        @php
                            $socialBindings = app(\App\Web\Registries\SocialAccountRegistry::class)->bindings($user);
                        @endphp
                        @if (count($socialBindings))
                            <div class="flex items-center justify-between gap-4 px-6 py-5">
                                <div class="flex min-w-0 items-start gap-4">
                                    <span class="text-2xl"><i class="ti ti-link"></i></span>
                                    <div class="min-w-0">
                                        <div class="text-sm font-bold text-slate-900">{{ __('web.user.linked_accounts') }}</div>
                                        <div class="mt-0.5 text-xs text-slate-400">
                                            {{ __('web.user.linked_accounts_sign_faster_click_linked') }}
                                        </div>
                                    </div>
                                </div>
                                <x-auth.social-bindings :user="$user" />
                            </div>
                        @endif
                    </div>
                </div>

                {{-- 「最近登录记录」在「个人中心」（web::user.index）——账户设置页不重复一份。 --}}
            </div>
        </div>
    </div>

    {{-- ============ 修改密码弹窗 ============ --}}
    <div id="hs-modal-password" class="hs-overlay hidden fixed inset-0 z-50 overflow-y-auto">
        <div class="fixed inset-0 bg-slate-900/50"></div>
        <div class="flex min-h-full items-center justify-center p-4">
            <div class="relative w-full max-w-md rounded-card bg-white p-6 shadow-xl">
                <div class="flex items-start justify-between gap-4">
                    <div>
                        <h3 class="text-lg font-bold text-slate-900">
                            {{ ($hasPassword ?? true) ? __('web.user.change_login_password') : __('web.user.set_login_password') }}
                        </h3>
                        <p class="mt-1.5 text-sm text-slate-500">{{ __('web.user.last_changed_date_consider_changing_every', ['date' => $passwordChangedLabel]) }}</p>
                    </div>
                    <button
                        type="button"
                        data-hs-overlay="#hs-modal-password"
                        class="flex h-8 w-8 shrink-0 items-center justify-center rounded text-slate-400 transition hover:bg-slate-100 hover:text-slate-600"
                        aria-label="{{ __('common.administrator.close') }}"
                    >
                        <i class="ti ti-x"></i>
                    </button>
                </div>
                <form
                    method="POST"
                    action="{{ route('web.user.password.update') }}"
                    class="mt-5"
                    data-validate="parsley"
                >
                    @csrf
                    <div class="space-y-4">
                        {{-- ⚠️ 免密码账号（手机号注册）没有旧密码 → 不渲染该输入框，服务端也不校验 --}}
                        @if ($hasPassword ?? true)
                            <div class="la-field">
                                <label class="la-field__label" for="pwd-old">{{ __('common.user.current_password') }}<em>*</em></label>
                                <input
                                    id="pwd-old"
                                    name="current_password"
                                    type="password"
                                    required
                                    autocomplete="current-password"
                                    class="la-input"
                                    placeholder="{{ __('common.user.enter_current_password') }}"
                                >
                                    <div class="parsley-error-slot"></div>
                            </div>
                        @endif
                        <div class="la-field">
                            <label class="la-field__label" for="pwd-new">{{ __('common.auth.new_password') }}<em>*</em></label>
                            <input
                                id="pwd-new"
                                name="new_password"
                                type="password"
                                required
                                minlength="6"
                                maxlength="32"
                                {{-- ⚠️ 密码强度口径与其余「设密码」入口一致（字母 + 数字，6-32 位）——
                                     服务端同一条规则在 App\Web\Support\PasswordRules --}}
                                pattern="(?=.*[A-Za-z])(?=.*\d).{6,32}"
                                data-parsley-pattern-message="{{ __('web.auth.6_32_characters_include_letters_digits') }}"
                                autocomplete="new-password"
                                class="la-input"
                                placeholder="{{ __('web.auth.least_6_characters_mix_letters_digits') }}"
                            >
                            <div class="parsley-error-slot"></div>
                            <span
                                class="la-field__help">{{ __('web.auth.mix_upper_lower_case_letters_digits') }}</span>
                        </div>
                        <div class="la-field">
                            <label class="la-field__label" for="pwd-confirm">{{ __('common.auth.confirm_new_password') }}<em>*</em></label>
                            <input
                                id="pwd-confirm"
                                name="new_password_confirmation"
                                type="password"
                                required
                                minlength="6"
                                maxlength="32"
                                data-parsley-equalto="#pwd-new"
                                data-parsley-equalto-message="{{ __('common.user.two_passwords_match') }}"
                                autocomplete="new-password"
                                class="la-input"
                                placeholder="{{ __('web.auth.enter_new_password_again') }}"
                            >
                                <div class="parsley-error-slot"></div>
                        </div>
                    </div>
                    <div class="mt-6 flex justify-end gap-3">
                        <button type="button" class="la-btn la-btn--secondary" data-hs-overlay="#hs-modal-password">
                            {{ __('common.marketplace.cancel') }}
                        </button>
                        <button type="submit" class="la-btn la-btn--primary">
                            {{ __('web.user.confirm_password_change') }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    {{-- ============ 更换邮箱弹窗 ============ --}}
    {{-- ⚠️ 换绑**必须**校验发到新邮箱的验证码（框架端点强制）→ 弹窗里要有验证码输入框 + 发码按钮。 --}}
    <div id="hs-modal-email" class="hs-overlay hidden fixed inset-0 z-50 overflow-y-auto">
        <div class="fixed inset-0 bg-slate-900/50"></div>
        <div class="flex min-h-full items-center justify-center p-4">
            <div class="relative w-full max-w-md rounded-card bg-white p-6 shadow-xl">
                <div class="flex items-start justify-between gap-4">
                    <div>
                        <h3 class="text-lg font-bold text-slate-900">
                            {{ $user->email ? __('web.user.change_bound_email') : __('web.user.bind_email') }}
                        </h3>
                        <p class="mt-1.5 text-sm text-slate-500">{{ __('web.user.current_email_email', ['email' => $user->email ?: __('web.user.storage_not_bound')]) }}</p>
                    </div>
                    <button
                        type="button"
                        data-hs-overlay="#hs-modal-email"
                        class="flex h-8 w-8 shrink-0 items-center justify-center rounded text-slate-400 transition hover:bg-slate-100 hover:text-slate-600"
                        aria-label="{{ __('common.administrator.close') }}"
                    >
                        <i class="ti ti-x"></i>
                    </button>
                </div>
                <form method="POST" action="{{ route('web.user.email.update') }}" class="mt-5" data-validate="parsley">
                    @csrf
                    {{-- space-y-5：验证码字段与上一字段之间留出上边距（与手机弹窗同口径） --}}
                    <div class="space-y-5">
                        <div class="la-field">
                            <label
                                class="la-field__label"
                                for="email-new">{{ $user->email ? __('web.user.new_email_address') : __('web.user.email_address') }}<em>*</em></label>
                            <input
                                id="email-new"
                                name="email"
                                type="email"
                                required
                                maxlength="32"
                                class="la-input"
                                placeholder="your@email.com"
                            >
                                <div class="parsley-error-slot"></div>
                            <span
                                class="la-field__help">{{ __('web.user.sign_password_recovery_watch_verification') }}</span>
                        </div>
                        <div class="la-field">
                            <label class="la-field__label" for="email-code">{{ __('web.user.email_verification_code') }}<em>*</em></label>
                            <div class="flex gap-2">
                                <input
                                    id="email-code"
                                    name="code"
                                    type="text"
                                    required
                                    maxlength="6"
                                    inputmode="numeric"
                                    class="la-input"
                                    placeholder="{{ __('web.user.6_digit_code') }}"
                                >
                                <button
                                    type="button"
                                    class="la-btn la-btn--secondary whitespace-nowrap"
                                    data-sendcode="email"
                                    data-sendcode-scene="bind"
                                    data-sendcode-target="email-new"
                                >
                                    {{ __('web.user.send_code') }}
                                </button>
                            </div>
                            <div class="parsley-error-slot"></div>
                            <span
                                class="la-field__help">{{ __('web.user.code_sent_new_email_valid_minutes_minutes', ['minutes' => email_code_ttl_minutes()]) }}</span>
                        </div>
                    </div>
                    <div class="mt-6 flex justify-end gap-3">
                        <button type="button" class="la-btn la-btn--secondary" data-hs-overlay="#hs-modal-email">
                            {{ __('common.marketplace.cancel') }}
                        </button>
                        <button type="submit" class="la-btn la-btn--primary">
                            {{ $user->email ? __('web.user.confirm_email_change') : __('web.user.confirm_binding') }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    {{-- 换绑手机弹窗 —— ⚠️ 只在「有短信通道」时才渲染（与「绑定手机」行同口径，见 PhoneAuth）；⚠️ 换绑必须校验发到新手机号的验证码（框架端点强制）→ 验证码框无条件渲染。 --}}
    @if ($phoneSupported)
        <div id="hs-modal-mobile" class="hs-overlay hidden fixed inset-0 z-50 overflow-y-auto">
            <div class="fixed inset-0 bg-slate-900/50"></div>
            <div class="flex min-h-full items-center justify-center p-4">
                <div class="relative w-full max-w-md rounded-card bg-white p-6 shadow-xl">
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <h3 class="text-lg font-bold text-slate-900">
                                {{ $user->mobile ? __('web.user.change_bound_phone') : __('web.user.bind_phone_number') }}
                            </h3>
                            <p class="mt-1.5 text-sm text-slate-500">{{ __('web.user.current_phone_phone', ['phone' => $user->mobile ?: __('web.user.storage_not_bound')]) }}</p>
                        </div>
                        <button
                            type="button"
                            data-hs-overlay="#hs-modal-mobile"
                            class="flex h-8 w-8 shrink-0 items-center justify-center rounded text-slate-400 transition hover:bg-slate-100 hover:text-slate-600"
                            aria-label="{{ __('common.administrator.close') }}"
                        >
                            <i class="ti ti-x"></i>
                        </button>
                    </div>
                    <form
                        method="POST"
                        action="{{ route('web.user.mobile.update') }}"
                        class="mt-5"
                        data-validate="parsley"
                    >
                        @csrf
                        <div class="space-y-5">
                            <div class="la-field">
                                <label class="la-field__label" for="mobile-new">
                                    {{ $user->mobile ? __('web.user.new_phone_number') : __('common.user.phone_number') }}<em>*</em>
                                </label>
                                <input
                                    id="mobile-new"
                                    name="mobile"
                                    type="tel"
                                    required
                                    maxlength="32"
                                    class="la-input"
                                    placeholder="{{ $user->mobile ? __('web.user.enter_new_phone_number') : __('common.user.enter_phone_number') }}"
                                >
                                <div class="parsley-error-slot"></div>
                                <span
                                    class="la-field__help">{{ __('web.user.sign_password_recovery_watch_verification_2') }}</span>
                            </div>
                            <div class="la-field">
                                <label
                                    class="la-field__label"
                                    for="mobile-code">{{ __('web.user.sms_verification_code') }}<em>*</em></label>
                                <div class="flex gap-2">
                                    <input
                                        id="mobile-code"
                                        name="code"
                                        type="text"
                                        required
                                        maxlength="6"
                                        inputmode="numeric"
                                        class="la-input"
                                        placeholder="{{ __('web.user.6_digit_code') }}"
                                    >
                                    <button
                                        type="button"
                                        class="la-btn la-btn--secondary whitespace-nowrap"
                                        data-sendcode="sms"
                                        data-sendcode-scene="bind"
                                        data-sendcode-target="mobile-new"
                                    >
                                        {{ __('web.user.send_code') }}
                                    </button>
                                </div>
                                <div class="parsley-error-slot"></div>
                                <span
                                    class="la-field__help">{{ __('web.user.code_sent_new_phone_valid_minutes_minutes', ['minutes' => sms_code_ttl_minutes()]) }}</span>
                            </div>
                        </div>
                        <div class="mt-6 flex justify-end gap-3">
                            <button type="button" class="la-btn la-btn--secondary" data-hs-overlay="#hs-modal-mobile">
                                {{ __('common.marketplace.cancel') }}
                            </button>
                            <button type="submit" class="la-btn la-btn--primary">
                                {{ $user->mobile ? __('web.user.confirm_phone_change') : __('web.user.confirm_binding') }}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endif

    {{-- 插件追加的弹窗（UserSettingsRegistry） --}}
    @foreach ($extraModals as $extraModal)
        @include($extraModal)
    @endforeach
@endsection

{{-- 用户中心 mod JS（头像上传 / 换绑手机验证码） --}}
@webModule('user', 'settings')
