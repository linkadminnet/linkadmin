<?php

namespace App\Web\Controllers;

use App\Common\Http\ApiResponse;
use App\Common\Support\Captcha\CaptchaManager;
use App\Web\Support\WebController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/** 用户端验证码端点：图片 + 「换一题」。⚠️ 与后台端同一套协议，只是路由前缀不同 —— 两端各自注册，一端被关时另一端不受影响。 */
class CaptchaController extends WebController
{
    /** GET /captcha/image —— 字符图形验证码图片（PNG）；⚠️ 只有「出图型」provider 才有这个能力，插件 provider（弹窗答题型）不带图 → 直接 404。 */
    public function image(Request $request, CaptchaManager $manager): Response
    {
        $provider = $manager->provider('web');
        $key = (string) $request->query('key', '');

        if (! $provider || ! method_exists($provider, 'image') || $key === '') {
            return new Response('', 404);
        }

        $binary = $provider->image($key);
        if ($binary === null) {
            return new Response('', 404);
        }

        return response($binary, 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }

    /** POST /captcha/refresh —— `form_token=<old_token>` → `{form_token, question}`。 */
    public function refresh(Request $request, CaptchaManager $manager): JsonResponse
    {
        $provider = $manager->provider('web');
        if (! $provider) {
            return ApiResponse::error(__('common.auth.no_captcha_provider_enabled'), 1);
        }
        if (! method_exists($provider, 'refresh')) {
            return ApiResponse::error(__('common.auth.captcha_refresh_unsupported'), 1);
        }

        $oldToken = (string) $request->input('form_token', '');
        try {
            $data = $provider->refresh($oldToken);

            return ApiResponse::success($data, __('common.auth.refreshed_successfully'));
        } catch (\Throwable $e) {
            Log::channel('stack')->warning('Captcha refresh failed: '.$e->getMessage());

            return ApiResponse::error(__('common.auth.refresh_failed_msg', ['msg' => $e->getMessage()]), 1);
        }
    }
}
