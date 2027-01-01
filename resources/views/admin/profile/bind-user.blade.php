{{-- 绑定用户账号（弹窗页）—— GET /admin/profile/bind-user，由个人资料页底部操作行的按钮打开（全局 [data-modal] 委托 → iframe 模式）；表单走 data-form 协议：成功后关弹窗 + 刷父页。
⚠️ 刷的是页面上的绑定状态（不是表格）→ 走 reload 维度（整页刷新父窗口）；refresh 维度是「重拉父表格」—— 两者别混，否则表格端点会被请求两次。 --}}
@extends('admin::layouts.embed', ['title' => $title])

@section('content')
    <div class="la-panel">
        <div class="la-panel-body">
            <form
                data-form
                {{-- ⚠️ novalidate = 客户端不校验，以服务端为准 —— 否则浏览器原生气泡抢在请求之前拦下提交，服务端的中文字段级红字永远走不到。 --}}
                novalidate
                data-form-url="{{ route('admin.profile.bind-user') }}"
                data-form-method="POST"
                data-success-close="true"
                data-success-reload="true"
                data-success-notify="{{ __('admin.auth.user_account_linked') }}"
                class="space-y-4"
            >
                <div>
                    <label class="la-label" for="bind-account">
                        <span class="la-req">*</span>{{ __('admin.user.user_account') }}
                    </label>
                    <input
                        class="la-input"
                        id="bind-account"
                        name="account"
                        type="text"
                        required
                        autocomplete="off"
                        placeholder="{{ __('admin.user.username_email_mobile_number') }}"
                    >
                    <p class="mt-1 text-xs text-faint">
                        {{ __('admin.user.own_account') }}
                    </p>
                    <p class="la-error" data-error-for="account"></p>
                </div>

                <div>
                    <label class="la-label" for="bind-password">
                        <span class="la-req">*</span>{{ __('admin.user.user_password') }}
                    </label>
                    <input
                        class="la-input"
                        id="bind-password"
                        name="password"
                        type="password"
                        required
                        autocomplete="current-password"
                    >
                    <p class="la-error" data-error-for="password"></p>
                </div>

                {{-- data-form-actions → modal.js 的 mountFormFooter 会把按钮搬到弹窗 footer（行内居中、主操作在前，与 footer 一致） --}}
                <div
                    data-form-actions
                    class="mt-5 flex flex-wrap items-center justify-center gap-3 border-t border-line pt-4"
                >
                    <button type="submit" class="la-btn-primary px-5">
                        <span data-submit-label>{{ __('admin.user.link_account') }}</span>
                    </button>
                    <button type="button" class="la-btn-default px-5" data-cancel>{{ __('common.marketplace.cancel') }}</button>
                </div>
            </form>
        </div>
    </div>
@endsection
