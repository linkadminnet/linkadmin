{{-- 第三方账号登录图标行 —— 渲染 SocialAccountRegistry 里注册且当前可用的账号；⚠️ 只渲染图标，不含「其他登录方式」分隔线（分隔线由页面自己决定放不放）。 --}}
@php
    $socialAccounts = app(\App\Web\Registries\SocialAccountRegistry::class)->available();
@endphp

@if (count($socialAccounts))
    <div class="flex items-center justify-center gap-3">
        @foreach ($socialAccounts as $socialKey => $socialAccount)
            <button
                type="button"
                title="{{ $socialAccount->label() }} {{ __('common.ui.log') }}"
                aria-label="{{ $socialAccount->label() }} {{ __('common.ui.log') }}"
                data-social-login="{{ $socialKey }}"
                style="color: {{ $socialAccount->color() }}"
                class="flex h-10 w-10 items-center justify-center rounded-full border border-line text-lg transition hover:border-line hover:bg-surface-2"
            >
                <i class="{{ $socialAccount->icon() }}"></i>
            </button>
        @endforeach
    </div>

    {{-- 各 provider 的授权弹窗（扫码 / 授权）—— 内容由插件提供 --}}
    @foreach ($socialAccounts as $socialKey => $socialAccount)
        @include($socialAccount->view())
    @endforeach
@endif
