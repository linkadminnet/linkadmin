<?php

namespace App\Common\Support\Auth;

use App\Web\Contracts\AuthMethod;
use LinkAdmin\AddonEngine\Engine\AddonManager;

/** 「本系统当前是否支持手机号登录/注册」判定 —— 判**手机号能力插件有没有启用**。
 *
 * ⚠️ 判据 = phone-auth 插件已启用（`sys_addon.status = 1`）—— 不是「有没有配好短信通道」；插件没启用 → 系统就没有手机号能力。
 *
 * @see AuthMethod 认证方式扩展点（渲染层：页面上多一个页签）
 */
final class PhoneAuth
{
    /** 提供手机号能力的插件名（`addons/phone-auth`）。 */
    public const PROVIDER_ADDON = 'phone-auth';

    /** 本系统当前是否支持手机号登录/注册。 */
    public static function supported(): bool
    {
        try {
            return app(AddonManager::class)->isEnabled(self::PROVIDER_ADDON);
        } catch (\Throwable $e) {
            // 插件引擎不可用（迁移没跑 / DB 断）→ 视为不支持
            return false;
        }
    }

    /** 登录框 placeholder —— 支持手机号时带出手机号，否则只留账号密码。 */
    public static function loginPlaceholder(string $withPhone, string $withoutPhone): string
    {
        return self::supported() ? $withPhone : $withoutPhone;
    }
}
