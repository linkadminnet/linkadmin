{{-- 登录频次告警邮件正文；⚠️ 邮件客户端不加载站点 CSS → 只能用内联样式（与 mail.test 一致）。 --}}
<p style="margin: 0 0 16px; font-size: 15px; line-height: 1.7; color: #0f172a">{{ $lead }}</p>

<table cellpadding="8" cellspacing="0" border="0" style="border-collapse: collapse; font-size: 14px; color: #0f172a">
    @if (!empty($endLabel))
        {{-- ⚠️ **来源入口要区分 admin 端 / user 端** —— 管理后台与前台用户端共用一套告警邮件模板。 --}}
        <tr>
            <td style="border: 1px solid #e2e8f0; background: #f8fafc; width: 120px">{{ __('common.common.sign_entry_point') }}</td>
            <td style="border: 1px solid #e2e8f0">{{ $endLabel }}</td>
        </tr>
    @endif
    <tr>
        <td style="border: 1px solid #e2e8f0; background: #f8fafc; width: 120px">{{ $targetLabel }}</td>
        <td style="border: 1px solid #e2e8f0">
            {{ $targetValue }}
            @if (!empty($nickname)) （{{ $nickname }}）@endif
        </td>
    </tr>
    @if ($dailyCount !== null)
        <tr>
            <td style="border: 1px solid #e2e8f0; background: #f8fafc">{{ __('common.administrator.failed_sign_ins_today') }}</td>
            <td style="border: 1px solid #e2e8f0">{{ $dailyCount }} {{ __('common.common.times') }}</td>
        </tr>
    @endif
    @if ($hourlyCount !== null)
        <tr>
            <td style="border: 1px solid #e2e8f0; background: #f8fafc">{{ __('common.common.login_attempts_hour') }}</td>
            <td style="border: 1px solid #e2e8f0">{{ $hourlyCount }} {{ __('common.common.times') }}</td>
        </tr>
    @endif
    @if ($totalCount !== null)
        <tr>
            <td style="border: 1px solid #e2e8f0; background: #f8fafc">{{ __('common.administrator.total_failed_sign_ins') }}</td>
            <td style="border: 1px solid #e2e8f0">{{ $totalCount }} {{ __('common.common.times') }}</td>
        </tr>
    @endif
    <tr>
        <td style="border: 1px solid #e2e8f0; background: #f8fafc">{{ __('common.common.sign_ip_address') }}</td>
        <td style="border: 1px solid #e2e8f0">{{ $ip ?: '—' }}</td>
    </tr>
    <tr>
        <td style="border: 1px solid #e2e8f0; background: #f8fafc">{{ __('common.common.time') }}</td>
        <td style="border: 1px solid #e2e8f0">{{ $loggedAt }}</td>
    </tr>
</table>

{{-- 提示行按收件人分（LoginLimitService 传进来）；⚠️ 阈值 / 上限数字一律不出现。 --}}
<p style="margin: 16px 0 0; font-size: 13px; line-height: 1.7; color: #334155">{{ $hint }}</p>

<p style="margin: 16px 0 0; font-size: 12px; line-height: 1.6; color: #64748b">—— {{ $siteName ?: 'LinkAdmin' }}</p>
