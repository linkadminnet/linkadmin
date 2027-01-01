<?php

namespace App\Common\Services\Sms;

use App\Common\Exceptions\SmsException;
use App\Common\Exceptions\SmsProviderException;
use App\Common\Exceptions\SmsRateLimitException;
use App\Common\Models\User;
use App\Common\Services\Verify\SmsCodeService;

/**
 * **短信验证码的「生成 + 投递」编排** —— api 端与 web 端**共用这一份**。
 * ⚠️ 只管「发码」；「验码」在 {@see SmsCodeService::verify()}；两端**必须共用**（漂移过一次就会变成「一边限流一边不限流」）；**找回密码场景防枚举** —— 手机号没注册就不真实发短信。
 */
class SmsCodeSender
{
    /** ⚠️ 两个依赖都由容器注入 —— `SmsManager` 是**单例**（插件把 provider 注册在它上面），不能自己 new。 */
    public function __construct(
        protected readonly SmsCodeService $codeService,
        protected readonly SmsManager $manager,
    ) {}

    /**
     * 生成一条验证码并投递给用户。
     *
     * @param  string  $phone    手机号（调用方先做格式校验）
     * @param  string  $template 场景名 —— 由 provider 内部解析为 provider_template_id
     * @param  string  $ip       请求方 IP（频控分键用）
     * @return array{phone: string, template: string, expires_in: int, provider: ?string, message_id: ?string, debug_code: ?string}
     *
     * @throws SmsRateLimitException 触发频控（6001）
     * @throws SmsException          未配 provider（6003）/ 网关失败（6004）
     */
    public function send(string $phone, string $template, string $ip, ?int $ttl = null, ?int $length = null): array
    {
        $ttl ??= (int) config('sms.ttl_seconds', 300);
        $length ??= SmsCodeService::CODE_LENGTH;

        // ⚠️ **防枚举**：找回密码场景下，手机号没注册（或账号被禁用）时**不真实发短信** —— 照旧回「验证码已发送」，否则攻击者拿接口试手机号就能分辨「这个号有没有账号」。
        if ($template === SmsCodeService::SCENE_RESET && ! $this->phoneCanReset($phone)) {
            return [
                'phone' => $phone,
                'template' => $template,
                'expires_in' => $ttl,
                'provider' => $this->manager->activeName(),
                'message_id' => null,
                'debug_code' => null,
            ];
        }

        $this->codeService->checkRateLimit($phone, $ip);

        [$row, $code] = $this->codeService->createCode(
            phone: $phone,
            template: $template,
            ip: $ip,
            providerName: $this->manager->activeName(),
            ttl: $ttl,
            length: $length,
        );

        // template（scene 名）由 provider 内部解析为 provider_template_id —— controller 不读 config()，避免空串模板 id 误发。
        try {
            $result = $this->manager->send(
                phone: $phone,
                template: $template,
                vars: ['code' => $code, 'minutes' => (string) (int) ($ttl / 60)],
            );
        } catch (\Throwable $e) {
            $row->delete();

            throw $e;
        }

        if (! ($result['success'] ?? false)) {
            $row->delete();

            // ⚠️ **第 2 位是 `?array $rawResponse`（网关原始响应），不是错误码** —— 传 6004 会抛 TypeError。
            throw new SmsProviderException($result['error'] ?? __('common.auth.failed_send_sms'));
        }

        return [
            'phone' => $phone,
            'template' => $template,
            // ⚠️ **`expires_at` 是 datetime 列 → 取出来是 Carbon** —— 不能直接 `- time()`（PHP 不支持对象减法 → TypeError）
            'expires_in' => ($row->expires_at?->getTimestamp() ?? time()) - time(),
            'provider' => $this->manager->activeName(),
            'message_id' => $result['message_id'] ?? null,
            // ⚠️ 验证码明文回显要**显式开关**（APP_DEBUG_CODE_EXPOSE，默认关）—— 只看 app.debug 不够：预发站常开 debug 且外网可达 ⇒ 匿名可读任意手机号的验证码。
            'debug_code' => debug_code_exposed() ? $code : null,
        ];
    }

    /** 该手机号能否走「找回密码」—— 账号存在且状态正常（与邮件侧 userCanReset() 同一口径）。 */
    private function phoneCanReset(string $phone): bool
    {
        return User::query()
            ->where('mobile', $phone)
            ->where('status', User::STATUS_PASS)
            ->exists();
    }
}
