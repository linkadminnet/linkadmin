<?php

namespace App\Common\Services\Sms;

use App\Common\Exceptions\SmsException;
use App\Common\Services\Verify\SmsCodeService;

/**
 * **短信发码端点的共用结果** —— api 端与 web 端只差响应封装，「手机号格式 → 发码 → 异常折码」这一段只留这一份。
 */
final class SmsSendResponder
{
    /**
     * @return array{0: int, 1: string, 2: mixed} [code（0 = 成功）, message, data]
     */
    public static function send(SmsCodeSender $sender, string $phone, string $template, string $ip, int $length): array
    {
        if (! SmsCodeService::isValidPhone($phone)) {
            return [6005, __('common.auth.phone_number_format_invalid'), null];
        }

        try {
            $result = $sender->send($phone, $template, $ip, length: $length);
        } catch (SmsException $e) {
            return [$e->toApiCode(), $e->getMessage(), null];
        } catch (\Throwable $e) {
            return [6000, __('common.auth.failed_generate_verification_code_msg', ['msg' => $e->getMessage()]), null];
        }

        return [0, __('common.auth.verification_code_sent'), $result];
    }
}
