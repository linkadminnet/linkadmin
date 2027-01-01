{{-- 重置密码链接邮件正文；⚠️ 邮件客户端不加载站点 CSS → 只能用内联样式（与 mail.test 一致）。 --}}
<p style="margin: 0 0 16px; font-size: 15px; line-height: 1.7; color: #0f172a">
    {{ __('common.common.received_request_reset_password') }}
    <strong>{{ $siteName ?: 'LinkAdmin' }}</strong> {{ __('common.common.link_below_set_new_password') }}
</p>

<p style="margin: 0 0 20px">
    <a
        href="{{ $link }}"
        style="
            display: inline-block;
            padding: 11px 22px;
            border-radius: 8px;
            background: #2563eb;
            color: #ffffff;
            text-decoration: none;
            font-size: 15px;
            font-weight: 600;
        ">{{ __('common.auth.reset_password') }}</a>
</p>

<p style="margin: 0 0 8px; font-size: 14px; line-height: 1.7; color: #334155">
    {{ __('common.common.link_valid') }} {{ $minutes }} {{ __('common.common.minutes_button_clicked_copy_address_below') }}
</p>

<p style="margin: 0 0 16px; font-size: 13px; line-height: 1.6; color: #2563eb; word-break: break-all">{{ $link }}</p>

<p style="margin: 0 0 8px; font-size: 14px; line-height: 1.7; color: #334155">
    {{ __('common.common.email_notice_password_unchanged') }}
</p>

<p style="margin: 16px 0 0; font-size: 12px; line-height: 1.6; color: #64748b">—— {{ $siteName ?: 'LinkAdmin' }}</p>
