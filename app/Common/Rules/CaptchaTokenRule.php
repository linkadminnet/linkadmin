<?php

namespace App\Common\Rules;

use App\Common\Support\Captcha\CaptchaManager;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * 校验客户端 `captcha_token` 一次性 token。
 * ⚠️ 两种提交格式（都要支持）：① 已打包 `key:字符`（插件 provider 的 JS 格式）；② 裸字符 + `captcha_form_token` 隐藏字段（框架内置验证码，没有 JS 也能提交）。
 */
class CaptchaTokenRule implements ValidationRule
{
    /**
     * @param  string  $area  'admin' | 'web' —— 决定读哪一端的 provider / 开关
     */
    public function __construct(protected readonly string $area = 'admin') {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $manager = app(CaptchaManager::class);

        // 无生效 provider 时直接放过，避免误判失败仍强制校验。
        if (! $manager->hasProvider($this->area)) {
            return;
        }

        $token = $this->normalizeToken(trim((string) $value));

        if ($token === '') {
            $fail(__('common.auth.complete_human_verification'));

            return;
        }

        $provider = $manager->provider($this->area);
        if (! $provider) {
            return; // hasProvider 已通过，理论上 provider 不为 null，兜底用。
        }

        if (! $provider->verify($token, request()->ip())) {
            $fail(__('common.common.human_verification_failed_again'));
        }
    }

    /** 归一化 token —— 裸答案时用隐藏字段 `captcha_form_token` 补出 key。 */
    protected function normalizeToken(string $token): string
    {
        if ($token === '' || str_contains($token, ':')) {
            return $token;   // 空值 / 已打包（插件格式）
        }

        $formToken = trim((string) request()->input('captcha_form_token', ''));

        return $formToken === '' ? $token : $formToken.':'.$token;
    }
}
