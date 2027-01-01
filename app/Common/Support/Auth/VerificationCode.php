<?php

namespace App\Common\Support\Auth;

use App\Common\Exceptions\EmailVerifyException;
use App\Common\Exceptions\SmsRateLimitException;
use App\Common\Exceptions\SmsVerifyException;
use App\Common\Services\Verify\EmailCodeService;
use App\Common\Services\Verify\SmsCodeService;
use Illuminate\Validation\ValidationException;

/**
 * 验证码校验 → **字段级表单错误**的唯一映射口。
 * ⚠️ 失败一律抛 ValidationException → Laravel 把红字回填到**指定字段**（输入框下方）。
 */
final class VerificationCode
{
    /** 短信验证码校验。
     * @param  string  $scene  场景（'login' / 'register' / 'reset' / 'bind'）
     * @param  string  $field  失败时红字落在哪个字段
     *
     * @throws ValidationException 校验失败
     */
    public static function verifySms(
        SmsCodeService $sms,
        string $phone,
        string $code,
        string $scene,
        string $field = 'code',
    ): void {
        self::verifyThrough(
            fn () => $sms->verify($phone, $code, $scene),
            [
                SmsRateLimitException::class => __('common.common.many_requests_again'),
                SmsVerifyException::class => __('common.auth.verify_code_wrong'),
            ],
            $field
        );
    }

    /** 邮箱验证码校验。
     * @param  string  $scene  场景（EmailCodeService::SCENE_* ）
     * @param  string  $field  失败时红字落在哪个字段
     *
     * @throws ValidationException 校验失败
     */
    public static function verifyEmail(
        EmailCodeService $codes,
        string $email,
        string $code,
        string $scene,
        string $field = 'code',
    ): void {
        self::verifyThrough(
            fn () => $codes->verify($email, $code, $scene),
            [
                EmailVerifyException::class => __('common.auth.verify_code_wrong'),
            ],
            $field
        );
    }

    /** 执行校验动作，把领域异常映射成**字段级表单错误**。
     * @param  callable  $fn  真正的校验动作（失败时抛领域异常）
     * @param  array<class-string,string>  $catchMap  异常类 → 文案（按 instanceof 匹配，先命中先算）
     * @param  string  $field  失败时红字落在哪个字段
     */
    private static function verifyThrough(callable $fn, array $catchMap, string $field): void
    {
        try {
            $fn();
        } catch (ValidationException $e) {
            // 已经是「字段级错误」→ 原样抛（别再包一层）
            throw $e;
        } catch (\Throwable $e) {
            $message = null;

            foreach ($catchMap as $class => $text) {
                if ($e instanceof $class) {
                    $message = $text;
                    break;
                }
            }

            throw ValidationException::withMessages([
                $field => $message ?? __('common.auth.verification_failed_reason', ['reason' => $e->getMessage()]),
            ]);
        }
    }
}
