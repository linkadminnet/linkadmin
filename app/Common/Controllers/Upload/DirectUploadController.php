<?php

namespace App\Common\Controllers\Upload;

use App\Common\Exceptions\DirectUploadException;
use App\Common\Http\ApiResponse;
use App\Common\Services\Attachment\AttachmentService;
use App\Common\Services\Attachment\DirectUploadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * 浏览器直传的三个端点（`params` 签名 / `complete` 落库 / `abort` 清理）—— admin 与 web 各继承一份。
 * ⚠️ 鉴权由两端自己的路由组负责（`admin.auth` / `web.auth`）；这里只管「这次上传是谁的」。
 */
abstract class DirectUploadController extends Controller
{
    public function __construct(
        private readonly DirectUploadService $direct,
        private readonly AttachmentService $media,
    ) {}

    /** 身份域（admin / web）—— 写进票据，`complete` 时核对。 */
    abstract protected function guard(): string;

    abstract protected function userId(Request $request): ?int;

    /** POST {base}/upload/direct/params */
    public function params(Request $request): JsonResponse
    {
        $input = $request->validate([
            'ticket' => ['nullable', 'string', 'max:8192'],
            'scope' => ['nullable', 'string', 'max:64'],
            'policy' => ['nullable', 'string', 'max:8192'],
            'accept' => ['nullable', 'string', 'max:512'],
            'max_kb' => ['nullable', 'integer', 'min:1'],
            'filename' => ['required_without:ticket', 'string', 'max:255'],
            'size' => ['required_without:ticket', 'integer', 'min:1'],
            'mime' => ['nullable', 'string', 'max:100'],
        ]);

        return $this->respond(fn () => $this->direct->params($input, $this->guard(), $this->userId($request)));
    }

    /** POST {base}/upload/direct/complete —— 响应与中转端点同一个 DTO。 */
    public function complete(Request $request): JsonResponse
    {
        $input = $request->validate([
            'ticket' => ['required', 'string', 'max:8192'],
            'parts' => ['nullable', 'array', 'max:10000'],
            'parts.*.number' => ['required_with:parts', 'integer', 'min:1', 'max:10000'],
            'parts.*.etag' => ['required_with:parts', 'string', 'max:80'],
            // ⚠️ 前端缩放 / 压缩参数（数组或 JSON 字符串都认 → 由 UploadService 归一）
            'params' => ['nullable'],
        ]);

        return $this->respond(function () use ($input, $request) {
            $att = $this->direct->complete($input, $this->guard(), $this->userId($request));

            return $this->media->toDto($att);
        });
    }

    /** POST {base}/upload/direct/abort */
    public function abort(Request $request): JsonResponse
    {
        $input = $request->validate([
            'ticket' => ['required', 'string', 'max:8192'],
        ]);

        return $this->respond(function () use ($input, $request) {
            $this->direct->abort($input, $this->guard(), $this->userId($request));

            return ['aborted' => true];
        });
    }

    /** 业务异常 → 信封（码见 `DirectUploadService::CODE_*`）；其它异常照常冒泡成 500。 */
    private function respond(callable $fn): JsonResponse
    {
        try {
            return ApiResponse::success($fn());
        } catch (DirectUploadException $e) {
            return ApiResponse::error($e->getMessage(), $e->errorCode());
        }
    }
}
