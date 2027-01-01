<?php

namespace App\Common\Contracts;

/**
 * SMS Provider 契约。多 provider addon 并存时通过 SmsManager 注册并互斥 active。
 * active provider 真源：`sys_setting.sms.active`（框架在启用/停用 sms-* 插件时自动维护）。
 */
interface SmsProviderInterface
{
    /** 注册名（active 配置用），如 `aliyun` / `tencent` / `smsbao`。 */
    public function name(): string;

    /**
     * 发送短信。`SmsManager::send()` 转发，业务侧不直接调本方法。
     *
     * @param  string  $phone  E.164 国际格式或本地格式（provider 自行 normalize）
     * @param  string  $template  模板标识：provider-specific（template_code / template_id / 字符串模板）
     * @param  array  $vars  模板变量，如 `['code' => '123456', 'minutes' => '5']`
     * @return array{success: bool, message_id: string|null, error: string|null}
     */
    public function send(string $phone, string $template, array $vars = []): array;

    /** 配置自检。配置不全时 SmsManager 抛 SmsConfigException。 */
    public function isConfigured(): bool;
}
