<?php

namespace App\Common\Contracts;

/** Captcha Provider 契约 —— 多 captcha addon 并存时通过 `CaptchaManager` 注册并互斥 active；active 真源是 `sys_setting.captcha.active`。 */
interface CaptchaProviderInterface
{
    /** 注册名（`sys_setting.captcha.active` 用），如 `turnstile` / `hcaptcha` / `geetest`。 */
    public function name(): string;

    /**
     * 客户端 widget 拼装 + 提交回调 —— 输出 trigger 按钮（`.captcha-trigger` + `data-captcha-open`）与隐藏字段 `captcha_form_token`。
     *
     * @param  array  $attrs  widget 参数（size / theme / lang 等）
     */
    public function renderWidget(array $attrs = []): string;

    /**
     * 服务端验证。由 `CaptchaTokenRule::validate()` 调。
     *
     * @param  string  $token  客户端 POST 的 `captcha_token`
     * @param  string|null  $ip  客户端 IP
     * @param  array  $context  任意扩展上下文（secret 等）
     */
    public function verify(string $token, ?string $ip = null, array $context = []): bool;

    /**
     * （可选）刷新挑战。不实现 = widget 不带「换一题」，探测靠 `method_exists($provider, 'refresh')`。
     *
     * @param  string  $oldFormToken  客户端传来的旧 form_token
     * @return array{form_token: string, question: string}
     */
}
