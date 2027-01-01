{{-- 找回密码验证码邮件正文；⚠️ 邮件客户端不加载站点 CSS → 只能用内联样式（与 mail.test 一致）。 --}}
<p style="margin: 0 0 16px; font-size: 15px; line-height: 1.7; color: #0f172a">
    {{ __('common.common.received_request_reset_password') }}
    <strong>{{ $siteName ?: 'LinkAdmin' }}</strong>
    {{ __('common.common.verification_code_below_complete') }}
</p>

<table cellpadding="0" cellspacing="0" border="0" style="border-collapse: collapse; margin: 0 0 20px">
    <tr>
        <td
            style="
                border: 1px solid #e2e8f0;
                background: #f8fafc;
                padding: 14px 24px;
                font-size: 28px;
                letter-spacing: 6px;
                color: #0f172a;
                font-weight: 700;
            "
        >
            {{ $code }}
        </td>
    </tr>
</table>

<p style="margin: 0 0 8px; font-size: 14px; line-height: 1.7; color: #334155">
    {{ __('common.common.captcha') }}
    <strong>{{ $minutes }}</strong> {{ __('common.common.minutes_valid_return_password_reset_page') }}
</p>
<p style="margin: 0 0 8px; font-size: 14px; line-height: 1.7; color: #334155">
    {{ __('common.common.email_notice_password_unchanged') }}
</p>

<p style="margin: 16px 0 0; font-size: 12px; line-height: 1.6; color: #64748b">—— {{ $siteName ?: 'LinkAdmin' }}</p>
