<?php

namespace App\Common\Controllers\Upload;

use App\Common\Exceptions\UploadException;
use App\Common\Http\ApiResponse;
use App\Common\Services\Attachment\AttachmentService;
use App\Common\Services\Attachment\ChunkUploadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * 分片上传的四个端点（`init` 开会话 / `part` 收一片 / `complete` 合并落库 / `abort` 丢弃）—— admin 与 web 各继承一份。
 * ⚠️ 鉴权由两端自己的路由组负责（`admin.auth` / `web.auth`）；这里只管「这次上传是谁的」。开关在 `config/upload.php` 的 `chunk.enabled`（没开时端点照样注册，但服务端一律拒）。
 */
abstract class ChunkUploadController extends Controller
{
    public function __construct(
        private readonly ChunkUploadService $chunks,
        private readonly AttachmentService $media,
    ) {}

    /** 身份域（admin / web）—— 写进会话元数据，`part` / `complete` 时核对。 */
    abstract protected function guard(): string;

    abstract protected function userId(Request $request): ?int;

    /** POST {base}/upload/chunk/init —— 校验元数据 + 开会话（先判大小 / 类型，再收字节）。 */
    public function init(Request $request): JsonResponse
    {
        $input = $request->validate([
            'scope' => ['nullable', 'string', 'max:64'],
            'policy' => ['nullable', 'string', 'max:8192'],
            'accept' => ['nullable', 'string', 'max:512'],
            'max_kb' => ['nullable', 'integer', 'min:1'],
            'filename' => ['required', 'string', 'max:255'],
            'size' => ['required', 'integer', 'min:1'],
            // ⚠️ 前端缩放 / 压缩参数（数组或 JSON 字符串都认 → 由 UploadService 归一）
            'params' => ['nullable'],
        ]);

        return $this->respond(fn () => $this->chunks->init($input, $this->guard(), $this->userId($request)));
    }

    /** POST {base}/upload/chunk/part —— 收一片（`multipart/form-data`；同号重传 = 覆盖）。 */
    public function part(Request $request): JsonResponse
    {
        $input = $request->validate([
            'upload_id' => ['required', 'string', 'max:64'],
            'index' => ['required', 'integer', 'min:1', 'max:100000'],
            'file' => ['required', 'file'],
        ], [
            'file.required' => __('common.attachment.no_file_received'),
            'file.file' => __('common.attachment.uploaded_field_valid_file'),
        ]);

        return $this->respond(fn () => $this->chunks->part(
            (string) $input['upload_id'],
            (int) $input['index'],
            $request->file('file'),
            $this->guard(),
            $this->userId($request),
        ));
    }

    /** POST {base}/upload/chunk/complete —— 合并分片 + 走标准上传流程落库（响应与中转端点同一个 DTO）。 */
    public function complete(Request $request): JsonResponse
    {
        $input = $request->validate([
            'upload_id' => ['required', 'string', 'max:64'],
        ]);

        return $this->respond(function () use ($input, $request) {
            $att = $this->chunks->complete((string) $input['upload_id'], $this->guard(), $this->userId($request));

            return $this->media->toDto($att);
        });
    }

    /** POST {base}/upload/chunk/abort —— 丢掉临时分片。 */
    public function abort(Request $request): JsonResponse
    {
        $input = $request->validate([
            'upload_id' => ['required', 'string', 'max:64'],
        ]);

        return $this->respond(function () use ($input, $request) {
            $this->chunks->abort((string) $input['upload_id'], $this->guard(), $this->userId($request));

            return ['aborted' => true];
        });
    }

    /** 业务异常 → 信封（码与中转端点一致：4001 = 校验不通过）；其它异常照常冒泡成 500。 */
    private function respond(callable $fn): JsonResponse
    {
        try {
            return ApiResponse::success($fn());
        } catch (UploadException $e) {
            return ApiResponse::error($e->getMessage(), 4001);
        }
    }
}
