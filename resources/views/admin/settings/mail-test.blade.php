{{-- 发送测试邮件（弹窗页）—— GET /admin/setting/mail-test，由「系统设置 → 邮件设置」页签里的按钮打开（全局 [data-modal] 委托 → iframe 模式）。 --}}
@extends('admin::layouts.embed', ['title' => $title])

@section('content')
    <div class="la-panel">
        <div class="la-panel-body">
            <form
                data-form
                {{-- ⚠️ novalidate = 客户端不校验，以服务端为准 —— 否则浏览器原生气泡抢在请求之前拦下提交，服务端的中文字段级红字永远走不到。 --}}
                novalidate
                data-form-url="{{ route('admin.setting.mail-test.send') }}"
                data-form-method="POST"
                data-success-close="true"
                data-success-notify="{{ $notify }}"
                class="space-y-4"
            >
                @if ($isLog)
                    <p class="rounded-md bg-amber-50 dark:bg-amber-500/10 px-3 py-2 text-xs leading-relaxed text-amber-700 dark:text-amber-300">
                        {!! __('admin.setting.current_sending_channel_channel_emails', ['channel' => '<strong>log</strong>']) !!}
                    </p>
                @endif

                <dl class="rounded-md border border-line bg-surface-2 px-3 py-2 text-xs">
                    @foreach ($summary as $row)
                        <div class="flex items-center gap-2 py-0.5">
                            <dt class="w-20 shrink-0 text-faint">{{ $row['label'] }}</dt>
                            <dd class="min-w-0 flex-1 break-all text-fg">
                                {{ $row['value'] !== '' ? $row['value'] : '—' }}
                            </dd>
                        </div>
                    @endforeach
                </dl>

                {{-- 单字段弹窗用竖排（label 在上）—— la-form-item 是 110px+1fr 的双列栅格，弹窗只有 24rem 宽 → 控件列被压成一条缝。 --}}
                <div>
                    <label class="la-label" for="mail-test-email">
                        <span class="la-req">*</span>{{ __('common.common.recipient_email') }}
                    </label>
                    <input
                        class="la-input"
                        id="mail-test-email"
                        name="email"
                        type="email"
                        required
                        placeholder="you@example.com"
                        autocomplete="off"
                    >
                    <p class="la-error" data-error-for="email"></p>
                </div>

                {{-- data-form-actions → modal.js mountFormFooter 会把按钮搬到弹窗 footer（行内居中、主操作在前，与 footer 一致） --}}
                <div
                    data-form-actions
                    class="mt-5 flex flex-wrap items-center justify-center gap-3 border-t border-line pt-4"
                >
                    <button type="submit" class="la-btn-primary px-5">
                        <span data-submit-label>{{ __('admin.common.send_test_email') }}</span>
                    </button>
                    <button type="button" class="la-btn-default px-5" data-cancel>{{ __('common.marketplace.cancel') }}</button>
                </div>
            </form>
        </div>
    </div>
@endsection

{{-- 显式声明本页无模块 —— 否则 Admin.boot() 按 URL 推导，会去 import 一个已不存在的 mod（404 + console error）。 --}}
@adminModule('')
