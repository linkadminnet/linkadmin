<?php

namespace App\Admin\Controllers\System;

use App\Admin\Services\AdminPermissionService;
use App\Admin\Support\AdminController;
use App\Common\Contracts\CloudStorageProvider;
use App\Common\Drivers\Addon\EngineContract;
use App\Common\Http\ApiResponse;
use App\Common\Models\Attachment;
use App\Common\Services\Attachment\AttachmentService;
use App\Common\Services\Attachment\MediaThumbnailService;
use App\Common\Services\Log\OperationLogService;
use App\Common\Support\Storage\StorageDiskService;
use App\Common\Support\Storage\StoragePath;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** 附件管理 `/admin/media/*`；`index` 一个 URL 四种响应（顺序即优先级）。 */
class MediaController extends AdminController
{
    public function __construct(private AttachmentService $media, private MediaThumbnailService $thumbs) {}

    public function index(Request $request)
    {
        // ⚠️ from / to = 时间范围筛选（视图里预置的日期控件，值直接读 DOM）
        $filters = $request->only(['q', 'mime', 'type', 'guard', 'from', 'to']);
        $perPage = (int) ($request->query('size') ?: 20);

        // ① ?ids=1,2,3 → 已选附件 DTO（上传组件回显）；⚠️ 不看请求头 —— loadByIds 只发 Accept、不发 X-Requested-With。
        if ($request->query('ids') !== null) {
            return ApiResponse::success($this->media->toDtoList($this->idsOf($request)));
        }

        // ②③ 同一个分页查询，只差序列化器与信封键：② Tabulator 远程分页列表（`?format=json`）③ 附件选择器（DTO，不带 per_page）；`format=json` 优先。
        $isTable = $request->query('format') === 'json';
        if ($isTable || ($request->ajax() && $request->acceptsJson())) {
            $items = $this->media->paginate($filters, $perPage);

            $payload = [
                'items' => array_map(
                    $isTable
                        ? fn (Attachment $a) => $this->row($a)
                        : fn (Attachment $a) => $this->media->toDto($a),
                    $items->items()
                ),
                'total' => $items->total(),
                'current_page' => $items->currentPage(),
                'last_page' => $items->lastPage(),
            ];

            if ($isTable) {
                $payload['per_page'] = $items->perPage();
            }

            return ApiResponse::success($payload);
        }

        // ④ HTML 列表页（数据由表格自己走 ?format=json 拉，这里不再查库）
        return $this->view->make('admin::media.index', [
            'title' => __('common.common.media_library'),
            'pageTitle' => __('common.common.media_library'),
            'admin' => [
                'name' => optional($request->user('admin'))?->nickname
                           ?? optional($request->user('admin'))?->username
                           ?? 'Admin',
                'email' => optional($request->user('admin'))?->email ?? '-',
            ],
            'active' => 'media',
            // ⚠️ **上传登录即用**（没有 `admin.upload` 规则了）→ 只要进了后台就能传
            'canUpload' => true,
            'canDelete' => $this->can($request, 'admin.media.destroy'),
        ]);
    }

    /** 表格一行数据（Tabulator 列渲染用）。 */
    private function row(Attachment $att): array
    {
        return [
            'id' => $att->id,
            'original_name' => $att->original_name ?: basename($att->path),
            'path' => $att->path,
            'disk' => $att->disk,
            'mime' => $att->mime,
            'size' => (int) $att->size,
            'size_human' => $att->sizeHuman(),
            'type' => AttachmentService::typeOf($att->mime),
            'is_image' => $att->isImage(),
            // ★ 私有文件没有公网 URL（url 为空串）→ 预览走**鉴权缩略图端点**
            'url' => $att->url(),
            'thumb_url' => $att->thumbUrl(),
            'is_private' => $att->isPrivate(),
            'owner_label' => $att->owner_type ? class_basename($att->owner_type).'#'.$att->owner_id : '',
            'guard' => $att->created_guard,
            'hash' => $att->hash,
            'original_path' => $att->original_path,
            'created_at' => $att->created_at?->format('Y-m-d H:i:s'),
            'download_url' => route('admin.media.download', ['id' => $att->id]),
        ];
    }

    /** `?ids=1,2,3` → [1,2,3]（去空、去重）。 */
    private function idsOf(Request $request): array
    {
        return array_values(array_unique(array_filter(
            array_map('intval', explode(',', (string) $request->query('ids')))
        )));
    }

    /** 当前 admin 是否持有某权限 —— 口径统一到 `AdminPermissionService`（与按钮显隐、路由校验同一份）；规则在库里不存在 → 放行（fail-open，与 `AdminAuth` 一致）。 */
    private function can(Request $request, string $permission): bool
    {
        $user = $this->adminUser($request);
        if (! $user) {
            return false;
        }

        return app(AdminPermissionService::class)->can($user, $permission);
    }

    /** 单附件详情 JSON；`?ids=1,2,3` 时返回一组 DTO（上传组件回显）。 */
    public function show(Request $request, int $id): JsonResponse
    {
        if ($request->boolean('ids')) {
            return ApiResponse::success($this->media->toDtoList($this->idsOf($request)));
        }

        $att = Attachment::find($id);
        if (! $att) {
            return ApiResponse::error(__('admin.common.attachment'), 4004);
        }

        // ★ 内部档只有程序能读 → 后台一律不给看
        if ($att->isInternal()) {
            return ApiResponse::error(__('admin.common.attachment'), 4004);
        }

        return ApiResponse::success([
            'id' => $att->id,
            'url' => $att->url(),
            'name' => $att->original_name,
            'size' => (int) $att->size,
            'mime' => $att->mime,
            'is_image' => $att->isImage(),
            'owner_type' => $att->owner_type,
            'owner_id' => $att->owner_id,
            'field' => $att->field,
            'created_at' => $att->created_at?->toDateTimeString(),
            'size_human' => $att->sizeHuman(),
        ]);
    }

    /** 硬删除：attachment 行 + 磁盘文件。 */
    public function destroy(Request $request, ?int $id = null): RedirectResponse|JsonResponse
    {
        /* ★ 批量删除：载荷 `{ ids: [...] }`（同一条权限规则 `admin.media.destroy`）；单条失败不阻断其余（只记日志），最后回实际删掉的条数。 */
        $ids = $request->input('ids');
        if (is_array($ids) && $ids !== []) {
            $ok = 0;
            // 一次查回这批行（keyBy id），按提交顺序遍历 —— 与 `CrudController::bulk()` 同款，省掉逐条 `find()`。
            $rows = Attachment::query()
                ->whereIn('id', array_map('intval', $ids))
                ->get()
                ->keyBy(fn (Attachment $a): int => (int) $a->getKey());

            foreach ($ids as $one) {
                $att = $rows->get((int) $one);
                if (! $att) {
                    continue;
                }
                // ⚠️ **内部档（`internal/`）不给删** —— 只有程序能读；`download()` / `thumb()` 都拒了它，这里漏了会让后台端点删掉本该只有程序能碰的文件。
                if ($att->isInternal()) {
                    continue;
                }
                try {
                    $this->media->delete($att);
                    OperationLogService::record('destroy', 'media', null, [
                        'id' => $att->id,
                        'name' => $att->original_name,
                    ]);
                    $ok++;
                } catch (\Throwable $e) {
                    OperationLogService::record('destroy', 'media', null, ['id' => (int) $one], false, $e->getMessage());
                }

                // ⚠️ 行已硬删（成功，或删到一半才抛）→ 同一 id 再出现时按「查不到」处理，与逐条 `find()` 一致。
                if (! $att->exists) {
                    $rows->forget((int) $one);
                }
            }

            $msg = __('admin.ui.bulk_deleted_count_records', ['count' => $ok]);
            if ($request->ajax()) {
                return ApiResponse::success(['affected' => $ok], $msg);
            }

            return back()->with('success', $msg);
        }

        if ($id === null) {
            abort(404, __('admin.common.attachment'));
        }

        $att = Attachment::find($id);
        if (! $att) {
            return back()->withErrors(['id' => __('admin.common.attachment')]);
        }

        // ⚠️ 同批量分支：内部档（只有程序能读）不给后台端点删。
        if ($att->isInternal()) {
            abort(404, __('admin.common.internal_files_downloaded'));
        }

        try {
            $this->media->delete($att);
            OperationLogService::record('destroy', 'media', null, [
                'id' => $att->id,
                'name' => $att->original_name,
            ]);

            return back()->with('status', __('admin.common.deleted'));
        } catch (\Throwable $e) {
            OperationLogService::record('destroy', 'media', null, ['id' => $id], false, $e->getMessage());

            return back()->withErrors(['id' => __('admin.common.delete_failed_msg', ['msg' => $e->getMessage()])]);
        }
    }

    /** 缩略图（`GET /admin/media/thumb?id=&w=`）；⚠️ 私有文件也走这里（缩略图路由要鉴权，公网拿不到原件）。 */
    public function thumb(Request $request)
    {
        $att = Attachment::find((int) $request->query('id'));
        if (! $att || ! $att->isImage()) {
            abort(404);
        }

        // ★ 内部档只有程序能读 → 不给缩略图
        if ($att->isInternal()) {
            abort(404);
        }

        $path = $this->thumbs->make($att, (int) $request->query('w', 320));
        if ($path === null) {
            // 缩略图生成不了（GD 不可用 / 超 memory_limit / 原文件读不到）→ 公开文件回落原图；⚠️ 私有文件不回落（原件归 `admin.media.download` 那道闸管，借道放行等于放宽权限）。
            if ($att->isPrivate()) {
                abort(404);
            }

            return $this->download($request, (int) $att->id);
        }

        return response()->file($path, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'public, max-age=604800',
        ]);
    }

    /**
     * 本地私有盘 → `Storage::download()` 直接吐文件；云端公开对象 → redirect 到公网 URL；⚠️ 内部档（`internal/`）不给下载。
     */
    public function download(Request $request, int $id)
    {
        $att = Attachment::find($id);
        if (! $att) {
            abort(404);
        }

        if ($att->isInternal()) {
            abort(404, __('admin.common.internal_files_downloaded'));
        }

        if (StorageDiskService::isCloudDisk((string) $att->disk)) {
            if ($att->isPrivate()) {
                // ⚠️ **按磁盘（= 插件名）精确取 provider** —— 取「胜出者」会拿到别家厂商的签名规则 → 403。
                $provider = $this->cloudProvider((string) $att->disk);
                if (! $provider instanceof CloudStorageProvider) {
                    abort(404, __('admin.common.storage_plugin_provide_signed_downloads'));
                }

                try {
                    return redirect($provider->signedUrl((string) $att->path, 300));
                } catch (\Throwable $e) {
                    abort(404, __('admin.common.file_signing_failed_msg', ['msg' => $e->getMessage()]));
                }
            }

            $url = $att->url();
            if ($url === '') {
                abort(404, __('admin.common.file_url_unavailable_storage_plugin_no'));
            }

            return redirect($url);
        }

        if (! StorageDiskService::isLocalDisk((string) $att->disk)) {
            abort(404, __('admin.common.disk_holding_file_unavailable'));
        }

        try {
            return Storage::disk($att->disk)->download(StoragePath::diskPath((string) $att->path), $att->original_name ?? basename($att->path));
        } catch (\Throwable $e) {
            // 磁盘上文件已不在（换库 / 换 checkout / 手工删过）→ 404，别抛 500
            abort(404, __('admin.common.file_missing'));
        }
    }

    /**
     * 某个存储插件的签名下载实现（插件 provide 的）—— 没有则 null；⚠️ 走引擎的 AddonService 注册表，框架不反向依赖插件类，插件没 provide → null → 调用方 404 而不是 500。
     */
    private function cloudProvider(string $disk): ?CloudStorageProvider
    {
        // 解析逻辑抽到 `App\Common\Drivers\Addon\EngineContract`（这段曾与 `AttachmentUrlService::cloudProvider()` 逐字节相同）
        return EngineContract::resolveFor(CloudStorageProvider::class, $disk);
    }
}
