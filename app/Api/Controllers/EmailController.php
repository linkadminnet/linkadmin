<?php

namespace App\Api\Controllers;

use App\Api\Support\ApiController;
use App\Common\Exceptions\EmailCodeException;
use App\Common\Exceptions\EmailRateLimitException;
use App\Common\Exceptions\EmailVerifyException;
use App\Common\Exceptions\MailException;
use App\Common\Services\Verify\EmailCodeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 框架层 Email 验证码端点：POST /api/email/send · POST /api/email/verify（短信版见 `SmsController`，结构对称：限流 → 落库 → 投递 → 失败回滚）。 */
class EmailController extends ApiController
{
    public function __construct(
        protected readonly EmailCodeService $codeService,
    ) {}

    /** POST /api/email/send —— 发邮箱验证码；⚠️ **`reset` 场景防枚举**：邮箱不存在或账号被禁用时**静默返回**（不发信、不报错）。 */
    public function send(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|string|email|max:128',
            'scene' => 'sometimes|string|max:32',
            'length' => 'sometimes|integer|min:4|max:8',
        ], [
            'email.required' => __('common.user.enter_email_address'),
            'email.email' => __('common.user.email_address_format_invalid'),
        ]);

        $email = trim((string) $data['email']);
        $scene = (string) ($data['scene'] ?? EmailCodeService::SCENE_DEFAULT);
        $length = (int) ($data['length'] ?? EmailCodeService::CODE_LENGTH);
        $ip = (string) $request->ip();

        // ⚠️ 邮件服务没配 → 当场报错（站点级状态；早于下面的防枚举判定，免得回一句假的「已发送」）
        try {
            $this->codeService->assertMailConfigured();
        } catch (MailException $e) {
            return $this->fail($e->getMessage(), $e->toApiCode());
        }

        // ⚠️ **限流先于防枚举判定** —— 反过来时 `userCanReset()` 先查库（email 无索引 = 全表扫描），且接收方维度的限流此刻还没生效。
        try {
            $this->codeService->checkRateLimit($email, $ip);
        } catch (EmailRateLimitException $e) {
            return $this->fail($e->getMessage(), $e->toApiCode());
        }

        if ($scene === EmailCodeService::SCENE_RESET && ! $this->codeService->userCanReset($email)) {
            return $this->success([
                'email' => $email,
                'scene' => $scene,
                'expires_in' => null,
                'debug_code' => null,
            ], __('common.auth.verification_code_sent'));
        }

        // ⚠️ **落库 + 投递 + 失败回滚都在 service 里**（与 web 端同一条链），本端点只拼响应。
        try {
            [$row, $code] = $this->codeService->sendSceneCode($email, $scene, $ip, length: $length);
        } catch (EmailCodeException $e) {
            // ⚠️ 邮件异常保留它自己的码与文案（未配置 6104 / 投递失败 6105），别被通用兜底盖成 6103。
            $mail = $e->getPrevious();

            if ($mail instanceof MailException) {
                return $this->fail($mail->getMessage(), $mail->toApiCode());
            }

            return $this->fail($e->getMessage(), $e->toApiCode());
        } catch (\Throwable $e) {
            return $this->fail(__('common.auth.failed_generate_verification_code_msg', ['msg' => $e->getMessage()]), 6100);
        }

        // ⚠️ **`expires_at` 是 datetime 列 → 取出来是 Carbon** —— 不能直接 `- time()`（PHP 不支持对象减法 → TypeError）
        $expiresAt = $row->expires_at?->getTimestamp() ?? time();

        return $this->success([
            'email' => $email,
            'scene' => $scene,
            'expires_in' => $expiresAt - time(),
            'debug_code' => debug_code_exposed() ? $code : null,
        ], __('common.auth.verification_code_sent'));
    }

    /** POST /api/email/verify —— 校验邮箱验证码（一次性消费）；⚠️ 校验通过即作废，换绑邮箱要带 code 调改绑端点，别先 verify 再改。 */
    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|string|email|max:128',
            'code' => 'required|string|min:4|max:8',
            'scene' => 'sometimes|string|max:32',
        ], [
            'email.required' => __('common.user.enter_email_address'),
            'email.email' => __('common.user.email_address_format_invalid'),
            'code.required' => __('common.common.enter_email_verification_code'),
        ]);

        $email = trim((string) $data['email']);
        $code = trim((string) $data['code']);
        $scene = (string) ($data['scene'] ?? EmailCodeService::SCENE_DEFAULT);

        try {
            $row = $this->codeService->verify($email, $code, $scene);
        } catch (EmailVerifyException $e) {
            return $this->fail($e->getMessage(), $e->toApiCode());
        } catch (EmailCodeException $e) {
            return $this->fail($e->getMessage(), $e->toApiCode());
        } catch (\Throwable $e) {
            return $this->fail(__('common.auth.verification_failed_reason', ['reason' => $e->getMessage()]), 6100);
        }

        return $this->success([
            'email' => $row->receiver,
            'scene' => $row->scene,
            'consumed_at' => $row->consumed_at,
        ], __('api.auth.verification_successful'));
    }
}
