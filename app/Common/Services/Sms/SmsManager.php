<?php

namespace App\Common\Services\Sms;

use App\Common\Contracts\SmsProviderInterface;
use App\Common\Exceptions\SmsConfigException;
use App\Common\Exceptions\SmsException;
use App\Common\Exceptions\SmsProviderException;
use App\Common\Services\Config\SettingsService;

/** SMS Provider 中央注册表 —— 多个 SMS addon 可并存，但 active 单选（由 `sys_setting.sms.active` 决定）。 */
final class SmsManager
{
    /** @var array<string, SmsProviderInterface> name => provider */
    private array $providers = [];

    /** 注册一个 provider。同 name 二次注册直接覆盖(upgrade-friendly)。 */
    public function register(SmsProviderInterface $provider): void
    {
        $this->providers[$provider->name()] = $provider;
    }

    /**
     * 当前 active provider（由 `sys_setting.sms.active` 决定）；没装 / 配置写错 / 没启用 → null；⚠️ 真源只有这一个：启用/停用 sms-* 插件时框架自动维护。
     */
    public function provider(): ?SmsProviderInterface
    {
        // sys_setting(运维/后台切换即时生效,SettingsService::set 触发 cache forget)
        $active = '';
        try {
            $active = (string) setting('sms.active', '');
        } catch (\Throwable $e) {
            // settings 表不可用(迁移未跑 / DB 断)→ 无 active provider
        }

        if ($active === '' || ! isset($this->providers[$active])) {
            return null;
        }

        return $this->providers[$active];
    }

    /** 是否有 active provider(给 SmsCodeService 决定是否抛 SmsConfigException) */
    public function hasProvider(): bool
    {
        return $this->provider() !== null;
    }

    /**
     * 当前短信通道的**配置错误**（没配 active provider / provider 凭据没填）—— **null = 可用**；⚠️ 给「**先验码、后用通道**」的入口用（如短信登录）：它们该报「短信服务没配」，而不是「验证码错误或已过期」；文案与 {@see send()} 抛的那两条**同一份**。
     */
    public function configError(): ?string
    {
        $provider = $this->provider();

        if ($provider === null) {
            return __('common.auth.sms_no_active_provider');
        }

        if (! $provider->isConfigured()) {
            return __('common.auth.sms_provider_credentials_missing', ['provider' => $provider->name()]);
        }

        return null;
    }

    /** 当前 active provider 名字(null = 未配 active)。给前端日志/调试用。 */
    public function activeName(): ?string
    {
        $name = '';
        try {
            $name = (string) setting('sms.active', '');
        } catch (\Throwable $e) {
        }

        return $name !== '' ? $name : null;
    }

    /** 直接调 active provider 发短信（给 SmsCodeService 用）。
     * @throws SmsConfigException 没有 active provider / provider 未配置
     * @throws SmsProviderException 网关调用失败
     */
    public function send(string $phone, string $template, array $vars = []): array
    {
        $provider = $this->provider();

        // ⚠️ 判定与文案都收在 configError() —— 发码端点与「先验码」的入口共用同一份口径
        if (($error = $this->configError()) !== null) {
            throw new SmsConfigException($error, 6003);
        }

        try {
            // ⚠️ configError() 为 null ⇒ provider 必非空且已配置
            return $provider->send($phone, $template, $vars);
        } catch (SmsException $e) {
            // 已经是 SmsException 子类 → 直接抛(透传 error code)
            throw $e;
        } catch (\Throwable $e) {
            // 非预期异常(网络/超时/JSON 解析等)→ 包成 SmsProviderException
            throw new SmsProviderException(
                __('common.auth.sms_provider_provider_call_failed_message', [
                    'provider' => $provider->name(),
                    'message' => $e->getMessage(),
                ]),
                null,
                $e,
            );
        }
    }
}
