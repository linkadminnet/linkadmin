<?php

namespace App\Common\Services\Config;

/**
 * 邮件服务状态判定 —— 「当前**能不能真正把信投出去**」。
 * ⚠️ **投影不在这里** —— 「`sys_setting` 的 `mail_*` → `config('mail')`」由 {@see SettingsProjector} 按字段的 `related` 声明统一做；本类只回答一个问题：**这套配置够不够发一封真信**。
 */
class MailConfigService
{
    /** **不真正投递**的通道：只写日志 / 只收件箱 —— 一律视为「邮件服务未配置」。 */
    private const NON_DELIVERING_TRANSPORTS = ['log', 'array'];

    /**
     * 邮件发送服务是否**已配置**（能不能真正把信投出去）。
     * ⚠️ `log` / `array` 通道只写日志 —— **不算配好**（否则找回密码会「假装已发送」）。
     */
    public function isConfigured(): bool
    {
        return $this->unconfiguredReason() === null;
    }

    /**
     * 当前**生效**的发信通道名（`log` / `smtp` / …）。
     * ⚠️ 生效值 = 后台「邮件设置」的值优先，留空回落 `.env` 的 `MAIL_MAILER`（默认 `log`）。
     */
    public function transportName(): string
    {
        $name = (string) config('mail.default', 'log');

        return (string) config('mail.mailers.'.$name.'.transport', $name);
    }

    /** 该通道是否**真正投递**（`log` / `array` 只写日志、只进收件箱 → 不算）。 */
    public function isDeliveringTransport(): bool
    {
        return ! in_array($this->transportName(), self::NON_DELIVERING_TRANSPORTS, true);
    }

    /**
     * 未配置时的提示（已翻译）；已配置 → null。
     * ⚠️ **只有一句短文案** —— 提示别写长：用户要的是「没配」这个事实，细节归后台「系统设置 → 邮件设置」页说。
     */
    public function unconfiguredReason(): ?string
    {
        $transport = $this->transportName();

        if (! $this->isDeliveringTransport()) {
            return __('common.setting.mail_service_configured');
        }

        if ($transport === 'smtp' && ! $this->smtpReady()) {
            return __('common.setting.mail_service_configured');
        }

        return null;
    }

    /**
     * SMTP 通道的关键项是否齐了。
     * ⚠️ 账号与密码**要么都填要么都不填**（填一半 = 配错）；都不填 = 无认证的本地 relay，放行给投递失败兜底。
     */
    protected function smtpReady(): bool
    {
        $host = trim((string) config('mail.mailers.smtp.host', ''));
        $username = trim((string) config('mail.mailers.smtp.username', ''));
        $password = (string) config('mail.mailers.smtp.password', '');

        if ($host === '') {
            return false;
        }

        return ($username === '') === ($password === '');
    }
}
