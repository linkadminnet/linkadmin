{{-- 第三方账号绑定图标行 —— 渲染 SocialAccountRegistry 里各账号的绑定状态；⚠️ 图标色是插件给的品牌色（动态值）→ 只能走 inline style。 --}}
@php
    $socialUser = $user ?? (auth('web')->user() ?? auth('admin')->user());
    $socialBindings = $socialUser
        ? app(\App\Web\Registries\SocialAccountRegistry::class)->bindings($socialUser)
        : [];
@endphp

@if (count($socialBindings))
    <div class="flex items-center gap-3 text-2xl leading-none">
        @foreach ($socialBindings as $socialKey => $socialItem)
            @php
                $socialBound = $socialItem['bound'] !== null;
                $socialProvider = $socialItem['account'];
            @endphp
            @if ($socialBound)
                <button
                    type="button"
                    class="transition hover:opacity-70"
                    style="color: {{ $socialProvider->color() }}"
                    title="{{ $socialProvider->label() }} · {{ __('common.auth.bound_account_click_unbind', ['account' => $socialItem['bound']]) }}"
                    data-social-unbind="{{ $socialKey }}"
                >
                    <i class="{{ $socialProvider->icon() }}"></i>
                </button>
            @else
                <button
                    type="button"
                    class="cursor-pointer text-slate-300 transition hover:text-faint"
                    title="{{ $socialProvider->label() }} · {{ __('common.auth.bound_click_bind') }}"
                    data-social-bind="{{ $socialKey }}"
                >
                    <i class="{{ $socialProvider->icon() }}"></i>
                </button>
            @endif
        @endforeach
    </div>
@endif
