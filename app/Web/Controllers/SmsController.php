<?php

namespace App\Web\Controllers;

use App\Common\Http\ApiResponse;
use App\Common\Services\Sms\SmsCodeSender;
use App\Common\Services\Sms\SmsSendResponder;
use App\Common\Services\Verify\SmsCodeService;
use App\Web\Support\WebController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 框架 web 端的**短信验证码发码**端点：POST /sms/send；⚠️ **web 端不再打 api 域的 `/api/sms/send`** —— api 端可被 `API_ENABLED=0` 整个关掉，web 端不能强依赖 api 端。
 * ⚠️ 路由挂在 **guest / auth 两个身份组之外** —— 登录 / 注册 / 找回密码（未登录）与账户设置「换绑手机」（已登录）都要用它。
 */
class SmsController extends WebController
{
    public function __construct(
        protected readonly SmsCodeSender $sender,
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

        // ⚠️ 格式校验 + 发码 + 异常折码与 api 端共用 {@see SmsSendResponder} —— 本端点只拼信封。
        [$code, $message, $payload] = SmsSendResponder::send($this->sender, $phone, $template, $ip, $length);

        return $code === 0
            ? ApiResponse::success($payload, $message)
            : ApiResponse::error($message, $code);
    }
}
