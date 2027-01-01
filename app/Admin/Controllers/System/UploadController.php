<?php

namespace App\Admin\Controllers\System;

use App\Common\Exceptions\UploadException;
use App\Common\Http\ApiResponse;
use App\Common\Services\Attachment\AttachmentService;
use App\Common\Services\Attachment\UploadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * POST /admin/upload —— 后台上传入口（admin.auth 守卫），单文件 `multipart/form-data; name=file`。⚠️ scope = 服务端策略（`config('upload.scopes')`）：客户端只能选名字不能自定义白名单，未知 scope 一律 422。
 */
class UploadController extends Controller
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

        $scope = (string) $request->input('scope', 'default');
        $policy = UploadService::policy($scope);

        if ($policy === null) {
            return ApiResponse::error(__('common.attachment.unknown_upload_scope_scope', ['scope' => $scope]), 4002);
        }

        try {
            // 落盘标志（local / private）—— 令牌解不开一律 422（绝不回落默认）
            $flags = UploadService::policyFlags($request->input('policy'));

            $att = $this->upload->store(
                $request->file('file'),
                'admin',
                admin_user_id(),
                // ⚠️ 前端缩放 / 压缩参数 → 落进 sys_attachment.params（数组或 JSON 字符串都认）
                $policy + $flags + ['params' => $request->input('params')]
            );
        } catch (UploadException $e) {
            return ApiResponse::error($e->getMessage(), 4001);
        }

        return ApiResponse::success($this->media->toDto($att) + ['scope' => $scope], 'ok');
    }

    /**
     * GET /admin/upload/list —— 「从附件管理选择」的选择器列表（分页 + 关键词 + 格式过滤）；⚠️ 登录即用（`RouteAccess::FREE_ACCESS_ROUTES`）；⚠️ 只列该 scope 白名单内的**公开**文件 —— 私有文件不该被业务表单选中，内部档由 `paginate()` 无条件排除。
     */
    public function list(Request $request): JsonResponse
    {
        $perPage = (int) ($request->query('size') ?: 24);
        $items = $this->media->paginate(
            [
                'q' => (string) $request->query('q', ''),
                'mime' => (string) $request->query('mime', ''),
                'ext' => (string) $request->query('ext', ''),
                'scope' => (string) $request->query('scope', ''),
                'public_only' => true,
            ],
            $perPage
        );

        return ApiResponse::success([
            'items' => array_map(fn ($a) => $this->media->toDto($a), $items->items()),
            'current_page' => $items->currentPage(),
            'last_page' => $items->lastPage(),
            'total' => $items->total(),
            'per_page' => $items->perPage(),
        ], 'ok');
    }

    /** POST /admin/upload/cert —— 证书 / 密钥上传，只读内容、不落盘；⚠️ 不能复用 `/admin/upload` —— 那个默认存 `public` 盘 → 公网可直接下载 → 凭据泄露。 */
    public function cert(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'max:'.self::CERT_MAX_KB],
        ], [
            'file.required' => __('common.attachment.no_file_received'),
            'file.file' => __('common.attachment.uploaded_field_valid_file'),
            'file.max' => __('admin.common.file_exceeds_max_kb_limit', ['max' => self::CERT_MAX_KB]),
        ]);

        $file = $request->file('file');

        $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension());

        if (! in_array($ext, self::CERT_EXTENSIONS, true)) {
            return ApiResponse::error(__('admin.common.only_extensions_accepted_exts', ['exts' => implode(' / ', self::CERT_EXTENSIONS)]), 4002);
        }

        $content = @file_get_contents($file->getRealPath());

        if ($content === false || $content === '') {
            return ApiResponse::error(__('admin.common.failed_read_file_content'), 4003);
        }

        $kind = $this->certKind($content);

        // ⚠️ 私钥必须是 PKCS#8 —— yansongda 的 get_private_cert() 只认 '-----BEGIN PRIVATE KEY-----'，PKCS#1 会被 wordwrap 重组坏掉。
        if ($kind === 'private' && ! str_starts_with(ltrim($content), '-----BEGIN PRIVATE KEY-----')) {
            return ApiResponse::error(__('admin.common.private_key_format_supported_pkcs_8'), 4004);
        }

        return ApiResponse::success([
            'name' => $file->getClientOriginalName(),
            'content' => $content,
            'size' => strlen($content),
            'kind' => $kind,
        ], 'ok');
    }

    /** 证书 / 密钥允许的扩展名。 */
    private const CERT_EXTENSIONS = ['pem', 'crt', 'key', 'cer', 'p12'];

    /** 单个证书 / 密钥的大小上限（KB）—— PEM 私钥通常 2KB，证书 3KB。 */
    private const CERT_MAX_KB = 256;

    /** 判定文件类型（粗判，只为给前端提示用）：private → 含 `-----BEGIN … PRIVATE KEY-----`。 */
    private function certKind(string $content): string
    {
        if (str_contains($content, 'PRIVATE KEY-----')) {
            return 'private';
        }

        if (str_contains($content, 'BEGIN CERTIFICATE-----')) {
            return 'certificate';
        }

        return 'unknown';
    }
}
