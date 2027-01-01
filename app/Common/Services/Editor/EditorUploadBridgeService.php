<?php

namespace App\Common\Services\Editor;

use App\Common\Models\Attachment;
use App\Common\Services\Attachment\AttachmentService;
use App\Common\Services\Attachment\UploadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;

/**
 * 富文本编辑器**插图上传**的服务端 bridge —— 框架统一收口，落盘走 `UploadService`，字段名与响应形状由各 addon 注册。
 * ⚠️ 归属是**双 guard**（admin 与 web 两套账号、id 空间不同 → 附件表用 created_guard + created_by 两列区分）。
 */
final class EditorUploadBridgeService
{
    /** 按候选字段名探测请求里的文件。 */
    public static function pickFile(Request $request, array $fields = ['file']): ?UploadedFile
    {
        foreach ($fields as $field) {
            if ($request->hasFile($field)) {
                return $request->file($field);
            }
        }

        return null;
    }

    /**
     * 落盘（归属 = guard + id，两列一起写 → admin 与 web 的 id 空间不串）。
     *
     * @param  array<string, mixed>  $overrides  类型限制（`UploadService::policy($scope)` 的返回值）
     */
    public static function store(UploadedFile $file, ?int $userId = null, string $guard = 'web', array $overrides = []): Attachment
    {
        try {
            return app(UploadService::class)->store($file, $guard, $userId, $overrides);
        } catch (\Throwable $e) {
            Log::warning('[editor-bridge] store failed', [
                'error' => $e->getMessage(),
                'guard' => $guard,
                'user_id' => $userId,
            ]);

            throw $e;
        }
    }

    /** 成功响应（形状由 addon 注册）—— 没注册成功闭包就回落框架 DTO（不返空体）。 */
    public static function success(Attachment $att, array $spec): JsonResponse
    {
        $fn = $spec['success'] ?? null;
        if (! is_callable($fn)) {
            $fn = fn (Attachment $a) => app(AttachmentService::class)->toDto($a);
        }

        return response()->json($fn($att));
    }

    /** 失败响应（形状由 addon 注册）—— 编辑器只认自己的形状，失败也必须是它的形状。 */
    public static function fail(string $message, array $spec): JsonResponse
    {
        $fn = $spec['fail'] ?? null;
        if (! is_callable($fn)) {
            $fn = fn (string $m) => ['code' => 4001, 'message' => $m, 'data' => null];
        }

        return response()->json($fn($message));
    }
}
