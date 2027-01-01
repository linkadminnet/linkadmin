<?php

namespace App\Common\Models\Traits;

/**
 * 账号自身的两个状态读法 —— `Admin`（后台）与 `User`（前台）逐字相同，抽出来只留一份。
 * ⚠️ 认证相关的 4 个方法（`getAuthPassword` / `getAuthPasswordName` / `getRememberToken` / `setRememberToken`）一律用 `Authenticatable` 的默认实现 —— 别在模型里再抄一遍。
 */
trait HasAccountState
{
    /**
     * 语言偏好（NULL = 跟随站点设置 `config('app.locale')`）。
     * ⚠️ 故意不放进 `$fillable` —— 否则 `fill($request->all())` 能把任意未启用的 locale 写进库；只有 `LocaleController` 走专门入口写它。
     */
    public function preferredLocale(): ?string
    {
        $locale = $this->attributes['locale'] ?? null;

        return is_string($locale) && $locale !== '' ? $locale : null;
    }

    /** 强制密码重置：password 为空 → 必须先走「忘记密码」。 */
    public function mustResetPassword(): bool
    {
        return $this->password === null || $this->password === '';
    }
}
