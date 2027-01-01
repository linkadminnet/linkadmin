{{-- 测试邮件正文（后台「系统设置 → 邮件设置 → 发送测试邮件」）；⚠️ 邮件客户端不加载站点 CSS → 只能用内联样式（与 addons/center 的留言邮件一致）。 --}}
<p style="margin: 0 0 16px; font-size: 15px; line-height: 1.7; color: #0f172a">
    {{ __('common.common.this_is_from') }} <strong>{{ $siteName ?: 'LinkAdmin' }}</strong> {{ __('common.common.test_email') }}
</p>

<table cellpadding="8" cellspacing="0" border="0" style="border-collapse: collapse; font-size: 14px; color: #0f172a">
    <tr>
        <td style="border: 1px solid #e2e8f0; background: #f8fafc; width: 120px">{{ __('common.common.recipient_email') }}</td>
        <td style="border: 1px solid #e2e8f0">{{ $email }}</td>
    </tr>
    <tr>
        <td style="border: 1px solid #e2e8f0; background: #f8fafc">{{ __('common.common.mail_channel') }}</td>
        <td style="border: 1px solid #e2e8f0">{{ $mailer }}</td>
    </tr>
    <tr>
        <td style="border: 1px solid #e2e8f0; background: #f8fafc">{{ __('common.common.smtp_host') }}</td>
        <td style="border: 1px solid #e2e8f0">{{ $host ?: '—' }}</td>
    </tr>
    <tr>
        <td style="border: 1px solid #e2e8f0; background: #f8fafc">{{ __('common.common.sender_address') }}</td>
        <td style="border: 1px solid #e2e8f0">{{ $from ?: '—' }}</td>
    </tr>
    <tr>
        <td style="border: 1px solid #e2e8f0; background: #f8fafc">{{ __('common.common.sent') }}</td>
        <td style="border: 1px solid #e2e8f0">{{ $sentAt }}</td>
    </tr>
</table>

<p style="margin: 16px 0 0; font-size: 12px; line-height: 1.6; color: #64748b">
    {{ __('common.common.mail_test_success_notice') }} —— {{ $siteName ?: 'LinkAdmin' }}
</p>
