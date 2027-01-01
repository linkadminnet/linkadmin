<?php

namespace App\Api\Controllers;

use App\Api\Support\ApiController;
use App\Common\Exceptions\SmsVerifyException;
use App\Common\Services\Sms\SmsCodeSender;
use App\Common\Services\Sms\SmsSendResponder;
use App\Common\Services\Verify\SmsCodeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 框架层 SMS 验证码端点：POST /api/sms/send · POST /api/sms/verify。错误码：6001 频率限制 · 6002 验证码错/过期 · 6003 未配 provider · 6004 网关失败 · 6005 手机号格式错
 * ⚠️ **发码逻辑与 web 端共用**（{@see SmsCodeSender}）—— web 端**不能**强依赖 api 端（api 端可被 `API_ENABLED=0` 关掉）。
 */
class SmsController extends ApiController
{
    public function __construct(
        protected readonly SmsCodeSender $sender,
        protected readonly SmsCodeService $codeService,
    ) {}

    public function send(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => 'required|string|max:32',
            'template' => 'sometimes|string|max:32',
            'length' => 'sometimes|integer|min:4|max:8',
        ]);

        $phone = preg_replace('/\s+/', '', $data['phone']);
        $template = (string) ($data['template'] ?? 'default');
        $length = (int) ($data['length'] ?? SmsCodeService::CODE_LENGTH);
        $ip = (string) $request->ip();

        // ⚠️ 格式校验 + 发码 + 异常折码与 web 端共用 {@see SmsSendResponder} —— 本端点只拼信封。
        [$code, $message, $payload] = SmsSendResponder::send($this->sender, $phone, $template, $ip, $length);

        return $code === 0 ? $this->success($payload, $message) : $this->fail($message, $code);
    }

    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => 'required|string|max:32',
            'code' => 'required|string|min:4|max:8',
            'template' => 'sometimes|string|max:32',
        ]);

        $phone = preg_replace('/\s+/', '', $data['phone']);
        $code = trim($data['code']);
        $template = (string) ($data['template'] ?? 'default');

        try {
            $row = $this->codeService->verify($phone, $code, $template);
        } catch (SmsVerifyException $e) {
            return $this->fail($e->getMessage(), $e->toApiCode());
        } catch (\Throwable $e) {
            return $this->fail(__('common.auth.verification_failed_reason', ['reason' => $e->getMessage()]), 6000);
        }

        return $this->success([
            'phone' => $row->phone,
            'template' => $row->template,
            'consumed_at' => $row->consumed_at,
        ], __('api.auth.verification_successful'));
    }
}
