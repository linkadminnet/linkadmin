<?php

namespace App\Common\Services\Verify;

use App\Common\Exceptions\SmsRateLimitException;
use App\Common\Exceptions\SmsVerifyException;
use App\Common\Models\VerifyCode;

/** **短信验证码**的渠道壳 —— 生成 / 限流 / 落库 / 校验的通用逻辑在 {@see VerifyCodeService}。 */
class SmsCodeService
{
    /** 验证码默认 TTL(秒) */
    public const DEFAULT_TTL = 300; // 5 分钟

    /** 验证码长度（默认 6 位数字）。 */
    public const CODE_LENGTH = VerifyCodeService::CODE_LENGTH;

    /** 找回密码场景 —— ⚠️ 该场景**防枚举**：手机号没注册就不真实发短信（见 {@see \App\Common\Services\Sms\SmsCodeSender}）。 */
    public const SCENE_RESET = 'reset';

    public function __construct(
        protected readonly VerifyCodeService $codes = new VerifyCodeService,
    ) {}

    /** 速率限制检查 —— 任意规则触发即抛 SmsRateLimitException。
     * @throws SmsRateLimitException
     */
    public function checkRateLimit(string $phone, string $ip): void
    {
        $this->codes->checkRateLimit(VerifyCode::CHANNEL_SMS, $phone, $ip);
    }

    /** 创建一条验证码记录 + 返 code 明文（给调用方发短信用）。
     * @return array{0: VerifyCode, 1: string} [VerifyCode 行, code 明文]
     */
    public function createCode(
        string $phone,
        string $template,
        string $ip,
        ?string $providerName = null,
        int $ttl = self::DEFAULT_TTL,
        int $length = self::CODE_LENGTH,
    ): array {
        return $this->codes->createCode(
            VerifyCode::CHANNEL_SMS,
            $phone,
            $template,
            $ip,
            $ttl,
            $length,
            $providerName,
        );
    }

    /** 校验验证码 —— 找 phone+template 下 pending 且未过期的 code，hash 比对 → mark consumed。
     * 失败 → incrementAttempts 并抛 `SmsVerifyException`（尝试次数达上限时该码也作废）。
     *
     * @throws SmsVerifyException
     */
    public function verify(string $phone, string $code, string $template): VerifyCode
    {
        return $this->codes->verify(VerifyCode::CHANNEL_SMS, $phone, $code, $template);
    }

    /** 验证手机号格式(E.164 国际或中国大陆本地格式) */
    public static function isValidPhone(string $phone): bool
    {
        $phone = preg_replace('/\s+/', '', $phone);
        if ($phone === null || $phone === '') {
            return false;
        }
        // E.164 国际格式
        if (str_starts_with($phone, '+')) {
            return (bool) preg_match('/^\+\d{8,15}$/', $phone);
        }
        // 中国大陆手机号
        if (preg_match('/^1\d{10}$/', $phone)) {
            return true;
        }

        return (bool) preg_match('/^\d{8,15}$/', $phone);
    }
}
