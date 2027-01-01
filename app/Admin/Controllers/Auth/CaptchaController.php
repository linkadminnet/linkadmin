<?php

namespace App\Admin\Controllers\Auth;

use App\Admin\Support\AdminController;
use App\Common\Http\ApiResponse;
use App\Common\Support\Captcha\CaptchaManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/** Captcha 端点：图片 + 「换一题」；走 `CaptchaProviderInterface`（未实现 refresh 的 provider 返「不支持刷新」）。 */
class CaptchaController extends AdminController
{
    /** GET /admin/captcha/image —— 图形验证码图片；⚠️ 只有「出图型」provider 有此能力，插件 provider 不带图 → 404。 */
    public function image(Request $request, CaptchaManager $manager): Response
    {
        $provider = $manager->provider('admin');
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

    /** POST /admin/captcha/refresh —— `form_token=<old_token>` → `{form_token, question}`。 */
    public function refresh(Request $request, CaptchaManager $manager): JsonResponse
    {
        $provider = $manager->provider('admin');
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
