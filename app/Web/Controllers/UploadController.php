<?php

namespace App\Web\Controllers;

use App\Common\Exceptions\UploadException;
use App\Common\Http\ApiResponse;
use App\Common\Services\Attachment\AttachmentService;
use App\Common\Services\Attachment\UploadService;
use App\Web\Support\WebController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** POST /upload —— web 端文件上传入口（web.auth 守卫）；⚠️ 返回体必须与后台端一致（同一个 AttachmentService::toDto() DTO）—— `<x-form.upload>` 的 responseField 默认取 display_path。 */
class UploadController extends WebController
{
    public function __construct(
        private UploadService $upload,
        private AttachmentService $media,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file'],
        ], [
            'file.required' => __('common.attachment.no_file_received'),
            'file.file' => __('common.attachment.uploaded_field_valid_file'),
        ]);

        $user = $request->user('web');

        try {
            // ① scope —— **服务端**策略（类型 + 大小）。客户端只能选名字、不能自定义白名单。
            $scope = (string) $request->input('scope', 'default');
            $policy = UploadService::policy($scope);
            if ($policy === null) {
                throw new UploadException(__('common.attachment.unknown_upload_scope_scope', ['scope' => $scope]));
            }

            // ② accept —— 客户端给的类型提示 → 与**生效白名单**求交集（只收紧）。
            $narrow = UploadService::narrowByAccept(
                (string) ($request->input('accept') ?? $request->query('accept') ?? ''),
                $policy
            );

            // ③ 落盘标志（local / private）来自**按钮的加密令牌** → 客户端改不了（解不开 = 422）。
            $flags = UploadService::policyFlags($request->input('policy'));

            // ⚠️ 合并顺序 = 严者优先：scope 定基线 → accept 收窄 → 落盘标志（scope 不含这两项）。
            $overrides = array_merge($policy, $narrow, $flags);

            // ⚠️ `max_kb` 是**客户端**给的 → 只能收紧、不能放宽（否则传 max_kb=102400 就能传 100MB，
            //    绕开站点的全局上限 / scope 自己的上限）。
            $maxKb = $request->input('max_kb', $request->query('max_kb'));
            if ($maxKb !== null && (int) $maxKb > 0) {
                $effectiveMax = isset($overrides['max_file_size'])
                    ? (int) $overrides['max_file_size']
                    : (int) config('upload.max_file_size', 10 * 1024 * 1024);
                $overrides['max_file_size'] = min($effectiveMax, (int) $maxKb * 1024);
            }

            $att = $this->upload->store(
                $request->file('file'),
                'web',
                $user?->getKey(),
                $overrides
            );
        } catch (UploadException $e) {
            return ApiResponse::error($e->getMessage(), 4001);
        }

        // ⚠️ 与后台端**同一个 DTO**（含 display_path / preview_url / download_url …）
        return ApiResponse::success($this->media->toDto($att) + ['scope' => $scope], 'ok');
    }
}
