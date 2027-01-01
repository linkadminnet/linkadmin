<?php

namespace App\Common\Models;

use App\Common\Support\Area\AreaRegistry;
use App\Common\Support\Storage\StorageDiskService;
use App\Common\Support\Storage\StoragePath;
use App\Common\Traits\SerializesDateTimes;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

/**
 * Attachment — 文件上传共享池的元信息行（`sys_attachment`）；`(owner_type, owner_id, field)` 经 morphTo 引用。
 *
 * @property int $id
 * @property string|null $owner_type
 * @property int|null $owner_id
 * @property string|null $field
 * @property string $disk
 * @property string $path
 * @property string $visibility 'public' | 'private'（权威可见性 —— 别从 disk 反推）
 * @property string|null $original_name
 * @property int $size
 * @property string|null $mime
 * @property array|null $params 前端缩放 / 压缩参数（JSON）
 * @property string|null $original_path 压缩前的原图路径（开了压缩 + 保留原图才有）
 * @property string|null $created_guard
 * @property int|null $created_by
 */
class Attachment extends BaseModel
{
    use SerializesDateTimes;

    protected $table = 'sys_attachment';

    protected $fillable = [
        'owner_type', 'owner_id', 'field',
        'disk', 'path', 'hash', 'visibility', 'original_name',
        'size', 'mime', 'params', 'original_path',
        'created_guard', 'created_by',
    ];

    protected $casts = [
        'size' => 'integer',
        'owner_id' => 'integer',
        'created_by' => 'integer',
        'created_at' => 'datetime',
        'hash' => 'string',
        'params' => 'array',
        'is_internal' => 'boolean',
    ];

    /**
     * ⚠️ `is_internal` 列由 path 第一段决定 → 写时维护（create / path 变更都过 `saving`）。附件列表 / 选择器按这一列排除内部档；漏一处写路径 = 内部档泄露到选择器（安全级静默失败）—— 别改成查询时再算。
     */
    protected static function booted(): void
    {
        static::saving(function (self $att): void {
            $att->is_internal = $att->isInternal() ? 1 : 0;
        });
    }

    /**
     * `sys_attachment` 没有 updated_at 列 → 必须把 UPDATED_AT 置 null，否则 Eloquent 每次 save 都会去写不存在的列。
     */
    public $timestamps = true;

    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = null;

    /** polymorphic owner — 任意 Model。 */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * 公开 URL —— 解析不出来返回空串（不抛异常）。⚠️ 云盘（磁盘标识 = 存储插件名）不在 `config/filesystems.disks` 里 → `Storage::disk()` 必然抛「Disk not configured」。
     *
     * @see StorageDiskService
     */
    public function url(): string
    {
        // ⚠️ 私有文件没有公网 URL：Laravel 对「没配 url 的本地盘」会硬拼 `/storage/{path}`，而私有盘的 serve 已关 → 那是死链；这里返空串让调用方改走 downloadUrl()。
        if ($this->isPrivate()) {
            return '';
        }

        return StorageDiskService::url((string) $this->disk, (string) $this->path) ?? '';
    }

    public function isImage(): bool
    {
        return is_string($this->mime) && str_starts_with($this->mime, 'image/');
    }

    /**
     * 这个附件是不是私有文件（不可直接访问）。⚠️ 权威源 = `visibility` 列，不从 disk 反推 —— 云盘也能存私有对象，按 disk 反推会把它们全判成公开 → 私钥泄露。
     */
    public function isPrivate(): bool
    {
        return (string) $this->visibility === 'private';
    }

    /**
     * 这个附件是不是内部档文件（只有程序能读）。⚠️ 判定看 path 第一段（`internal/`），不能看 `visibility` 列 —— private 与 internal 都是 `private`，区别只在类别段。
     */
    public function isInternal(): bool
    {
        $dir = StorageDiskService::sanitizeDir((string) config('upload.internal_dir', 'internal'), 'internal');

        return StoragePath::category((string) $this->path) === $dir;
    }

    /**
     * 鉴权下载 URL（`GET /admin/media/download?id=`）—— 私有文件的唯一取件途径。⚠️ 先 `Route::has()` 探测 —— admin 端被三端开关关掉时路由不存在，`route()` 会抛异常。
     */
    public function downloadUrl(): string
    {
        if (Route::has('admin.media.download')) {
            return route('admin.media.download', ['id' => $this->id]);
        }

        return url('/'.trim(AreaRegistry::PREFIX_ADMIN, '/').'/media/download?id='.$this->id);
    }

    /**
     * 预览 URL —— 公开文件走公网地址，私有文件走鉴权下载端点（私有图片在后台要能看见缩略图就靠这个）。
     */
    public function previewUrl(): string
    {
        return $this->url() ?: $this->downloadUrl();
    }

    /**
     * 缩略图 URL（`GET /admin/media/thumb?id=&w=`）—— 展示用的小图。
     */
    public function thumbUrl(int $width = 320): string
    {
        if (! Route::has('admin.media.thumb')) {
            return '';
        }

        return route('admin.media.thumb', ['id' => $this->id, 'w' => $width]);
    }

    /**
     * 展示用路径 = `sys_attachment.path` 逐字一致（本地盘 = 相对盘根的路径；云盘 = object key）—— 存进业务字段的也是它。⚠️ 一律不带 `/storage/` 前缀（那是 web 路径的写法，换域名 / 走 CDN 就失效）；`local/` 标记段必须留着 —— 它是「强制走本地」的信号。
     */
    public function displayPath(): string
    {
        return (string) $this->path;
    }

    /** 人类可读大小（1024 进制）。 */
    public function sizeHuman(): string
    {
        $b = (int) $this->size;
        if ($b < 1024) {
            return $b.' B';
        }
        if ($b < 1048576) {
            return round($b / 1024, 1).' KB';
        }
        if ($b < 1073741824) {
            return round($b / 1048576, 1).' MB';
        }

        return round($b / 1073741824, 1).' GB';
    }
}
