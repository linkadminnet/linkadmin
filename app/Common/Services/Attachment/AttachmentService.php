<?php

namespace App\Common\Services\Attachment;

use App\Common\Events\AttachmentDeleted;
use App\Common\Models\Attachment;
use App\Common\Support\Storage\StorageDiskService;
use App\Common\Support\Storage\StoragePath;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * 附件管理查询 / 删除（单例）。`delete()` 是硬删除（行 + 磁盘文件）—— 本服务不挂到 `BaseCrudController::beforeDelete`（按用户「不联动删除」决策）。
 */
class AttachmentService
{
    /** 「文档」分类的 MIME 白名单 —— 筛选与「类型」列判定共用同一份口径。 */
    public const DOC_MIME = [
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'text/plain',
        'text/csv',
    ];

    /** MIME → 附件管理分类（image / doc / archive / file）。 */
    public static function typeOf(?string $mime): string
    {
        $mime = (string) $mime;

        if (str_starts_with($mime, 'image/')) {
            return 'image';
        }
        if (in_array($mime, self::DOC_MIME, true)) {
            return 'doc';
        }
        if ($mime === 'application/zip') {
            return 'archive';
        }

        return 'file';
    }

    /**
     * 附件管理分页 + 搜索 + 筛选；⚠️ **内部档永远不出现在结果里**（只有程序能读）—— 不看筛选条件，无条件排除。
     *
     * @param  array{
     *     q?:           string,
     *     mime?:        string  逗号分隔；`image/` 结尾 = 前缀匹配，其余 = 精确匹配
     *     ext?:         string  逗号分隔的**扩展名白名单**（不含点，如 `pdf,zip`）
     *     scope?:       string  上传范围名（`config('upload.scopes')`）→ 按该 scope 的生效白名单过滤（附件选择器用）
     *     type?:        string image|file|doc|archive,
     *     guard?:       string admin|web,
     *     from?:        string  时间范围起（`Y-m-d`）—— 非法值忽略
     *     to?:          string  时间范围止（`Y-m-d`）—— 非法值忽略
     *     public_only?: bool    true = 只给**公开**文件（附件选择器用）
     *     per_page?:    int,
     * }  $filters
     */
    public function paginate(array $filters = [], int $perPage = 24): LengthAwarePaginator
    {
        $q = Attachment::query()->orderByDesc('id');

        $this->excludeInternal($q);

        // 附件选择器：私有文件（证书 / 私密附件）不该被业务表单选中
        if (! empty($filters['public_only'])) {
            $q->where('visibility', 'public');
        }

        if (! empty($filters['q'])) {
            $kw = trim((string) $filters['q']);
            if ($kw !== '') {
                $q->where(function ($x) use ($kw) {
                    $x->where('original_name', 'like', "%{$kw}%")
                        ->orWhere('path', 'like', "%{$kw}%");
                });
            }
        }

        if (! empty($filters['mime'])) {
            $this->whereMimeIn($q, explode(',', (string) $filters['mime']));
        }

        // ★ 扩展名白名单 —— 上传控件的 `accept=".pdf,.zip"` 要能直接落到查询上（选择器按当前上传的限制过滤）。
        if (! empty($filters['ext'])) {
            $this->whereExtIn($q, explode(',', (string) $filters['ext']));
        }

        // ★ scope 白名单 —— 选择器只列「这个上传控件真能传的类型」：与上传校验同一口径（scope 覆盖全局）。
        if (! empty($filters['scope'])) {
            $policy = UploadService::policy((string) $filters['scope']);
            if (is_array($policy)) {
                $this->whereExtIn($q, array_key_exists('allowed_extensions', $policy)
                    ? (array) $policy['allowed_extensions']
                    : (array) config('upload.allowed_extensions', []));
                $this->whereMimeIn($q, array_key_exists('allowed_mimes', $policy)
                    ? (array) $policy['allowed_mimes']
                    : (array) config('upload.allowed_mimes', []));
            }
        }

        if (! empty($filters['type'])) {
            $type = (string) $filters['type'];
            $q->where(function ($x) use ($type) {
                match ($type) {
                    'image' => $x->where('mime', 'like', 'image/%'),
                    'doc' => $x->whereIn('mime', self::DOC_MIME),
                    'archive' => $x->whereIn('mime', ['application/zip']),
                    default => null,
                };
            });
        }

        if (! empty($filters['guard'])) {
            $q->where('created_guard', (string) $filters['guard']);
        }

        /* ⚠️ 时间范围筛选（闭区间）—— `created_at` 是 **datetime 列**，拿 unix 秒去比会被 MySQL 转成数字 → 恒不命中且零报错；这里用 datetime 字符串比，非法值直接忽略。 */
        $from = $this->dateBound($filters['from'] ?? null);
        if ($from !== null) {
            $q->where('created_at', '>=', $from.' 00:00:00');
        }
        $to = $this->dateBound($filters['to'] ?? null);
        if ($to !== null) {
            $q->where('created_at', '<=', $to.' 23:59:59');
        }

        return $q->paginate(min(100, max(1, $perPage)))->withQueryString();
    }

    /** 归一「时间范围筛选」的边界值 → `Y-m-d`；非法值忽略（返回 null，不 500）。 */
    private function dateBound(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim(substr($value, 0, 10));
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        return $value;
    }

    /** MIME 白名单条件（多个之间 OR；空 = 不限制）。`image/` 或 `image/*` = 前缀匹配，其余精确匹配。 */
    private function whereMimeIn($q, array $mimes): void
    {
        $rules = [];
        foreach ($mimes as $m) {
            $m = strtolower(trim((string) $m));
            if ($m !== '') {
                $rules[] = str_ends_with($m, '/*') ? substr($m, 0, -1) : $m;   // `image/*` → `image/`（前缀匹配）
            }
        }
        if ($rules === []) {
            return;
        }

        $q->where(function ($x) use ($rules) {
            foreach ($rules as $m) {
                $x->orWhere(
                    'mime',
                    str_ends_with($m, '/') ? 'like' : '=',
                    str_ends_with($m, '/') ? $m.'%' : $m
                );
            }
        });
    }

    /**
     * 扩展名白名单条件（不含点；空 = 不限制）。扩展名可能落在原文件名，也可能只落在存储路径上（uuid.ext）→ 两边都看。
     */
    private function whereExtIn($q, array $exts): void
    {
        $exts = array_values(array_filter(array_map(
            fn ($e) => ltrim(strtolower(trim((string) $e)), '.'),
            $exts
        )));
        if ($exts === []) {
            return;
        }

        $q->where(function ($x) use ($exts) {
            $x->orWhereIn(DB::raw("LOWER(SUBSTRING_INDEX(original_name, '.', -1))"), $exts)
                ->orWhereIn(DB::raw("LOWER(SUBSTRING_INDEX(path, '.', -1))"), $exts);
        });
    }

    /**
     * 排除内部档附件 —— 走 `is_internal` 列（写时由 `Attachment` 的 `saving` 钩子按 path 第一段维护）；⚠️ 原来的 `SUBSTR(path, 1, ?) <> ?` 函数包裹 ⇒ 索引失效，count 必然全表扫。
     */
    private function excludeInternal($query): void
    {
        $query->where('is_internal', 0);
    }

    /**
     * 删一个 attachment（行 + 磁盘文件）；⚠️ 常规磁盘走 `Storage::disk()->delete()`（云盘跳过：不在 `filesystems.disks` 里）；**同内容去重后一份物理文件可能有多行** ⇒ 只有没有别的行指向它时才真的删文件。
     */
    public function delete(Attachment $att): void
    {
        $disk = $att->disk;
        $path = $att->path;
        // ⚠️ 「保留原图」的原图也是这个附件的一部分 → 一起删（否则磁盘上留孤儿文件）
        $originPath = (string) ($att->original_path ?? '');

        // ★ **还有别的行指向同一份物理文件吗** —— 有就只删行，不动文件。
        $shared = $this->isSharedPhysicalFile($att);

        if (! $shared) {
            event(new AttachmentDeleted($att, [
                'disk' => $att->disk,
                'path' => $att->path,
                'original_path' => $originPath !== '' ? $originPath : null,
                'original_name' => $att->original_name,
                'mime' => $att->mime,
                'size' => (int) $att->size,
            ]));
        }

        $att->delete();

        if (! $shared && ! StorageDiskService::isCloudDisk((string) $disk)) {
            try {
                Storage::disk($disk)->delete(StoragePath::diskPath($path));
            } catch (\Throwable) {
                // 磁盘文件可能已手动删 — 忽略
            }
            if ($originPath !== '') {
                try {
                    Storage::disk($disk)->delete(StoragePath::diskPath($originPath));
                } catch (\Throwable) {
                }
            }
        }

        // 缩略图缓存跟着删（否则原图重传后命中的是旧缩略图）；⚠️ **只在没有别的行指向同一份物理文件时删** —— 缩略图缓存按物理文件共用，别的行还要用它。
        if (! $shared) {
            try {
                app(MediaThumbnailService::class)->forget($att);
            } catch (\Throwable) {
                // 缓存清理失败不影响删除主流程
            }
        }
    }

    /**
     * 这份物理文件是不是**还有别的附件行**指着 —— 同内容去重后同一份文件会有多行；⚠️ 判据是 **disk + path**（物理位置）—— 行的 id 不同不算「别人」。
     */
    protected function isSharedPhysicalFile(Attachment $att): bool
    {
        return Attachment::query()
            ->where('disk', (string) $att->disk)
            ->where('path', (string) $att->path)
            ->where('id', '!=', (int) $att->id)
            ->exists();
    }

    /** 单个附件 → 上传组件 / 选择器用的 DTO。 */
    public function toDto(Attachment $a): array
    {
        return [
            'id' => $a->id,
            'url' => $a->url(),
            'name' => $a->original_name,
            'size' => (int) $a->size,
            'mime' => $a->mime,
            'is_image' => $a->isImage(),
            // ↓ 私有文件（non-public 盘）没有公网 URL，只能经鉴权下载端点取
            'path' => $a->path,
            'disk' => $a->disk,
            'is_private' => $a->isPrivate(),
            'download_url' => $a->downloadUrl(),
            'preview_url' => $a->previewUrl(),
            // ★ 展示用缩略图（本地盘才有；云盘 / GD 不可用时为空串 → 前端回落 preview_url）
            'thumb_url' => $a->thumbUrl(),
            // ★ 展示用路径（上传控件文本框里显示的就是它；**存进业务字段的也是它**）= `sys_attachment.path` 逐字（裸 path，不带 /storage/ 前缀）
            'display_path' => $a->displayPath(),
        ];
    }

    /** 给定一组 id 取 attachment DTO（保持入参顺序，前端组件回显「已有文件」）。
     *
     * @return array<int, array<string, mixed>>
     */
    public function toDtoList(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $byId = Attachment::whereIn('id', $ids)->get()->keyBy('id');

        $out = [];
        foreach ($ids as $id) {
            $a = $byId->get((int) $id);
            if (! $a) {
                continue;
            }
            // ★ 内部档不回显（只有程序能读）
            if ($a->isInternal()) {
                continue;
            }
            $out[] = $this->toDto($a);
        }

        return $out;
    }
}
