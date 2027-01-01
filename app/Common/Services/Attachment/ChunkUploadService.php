<?php

namespace App\Common\Services\Attachment;

use App\Common\Exceptions\UploadException;
use App\Common\Models\Attachment;
use App\Common\Services\Locale\LocaleService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * 分片上传（**服务端中转**这条路径）—— 大文件拆成「一片一请求」，绕开 PHP 单请求的上传上限。
 * 四步：① `init` 校验元数据 + 开会话 → ② `part` 逐片上传 → ③ `complete` 合并 + 落库 → ④ `abort` 丢弃；⚠️ **合并后走的是同一个 `UploadService::store()`**（绕不过任何校验）；临时分片落在 **local 盘** → 公网取不到。
 */
class ChunkUploadService
{
    /** 临时分片目录（local 盘内）。 */
    private const DIR = 'upload-chunks';

    /** 会话元数据文件名（一个会话目录 = 元数据 + 各片）。 */
    private const META = 'meta.json';

    /** 合并后的临时文件名（会话目录内）。 */
    private const ASSEMBLED = 'assembled.bin';

    /** 分片功能是否开启（`config/upload.php` 的 `chunk.enabled`）。 */
    public function enabled(): bool
    {
        return (bool) config('upload.chunk.enabled', false);
    }

    /** 分片大小（字节）—— 至少 1 字节。 */
    public function chunkSize(): int
    {
        return max(1, (int) config('upload.chunk.chunk_size', 2 * 1024 * 1024));
    }

    /** 单个文件最多多少片。 */
    public function maxChunks(): int
    {
        return max(1, (int) config('upload.chunk.max_chunks', 2000));
    }

    /** 临时分片的存活时间（秒）。 */
    public function ttl(): int
    {
        return max(60, (int) config('upload.chunk.ttl', 3600));
    }

    /**
     * 上传组件用：分片端点 + 分片大小（没开 → null，组件照常走一次性上传）。
     *
     * @return array{init: string, part: string, complete: string, abort: string, chunk_size: int}|null
     */
    public function clientConfig(): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        $area = app(LocaleService::class)->areaFor(request());
        $prefix = match ($area) {
            LocaleService::AREA_ADMIN => 'admin.upload.chunk.',
            LocaleService::AREA_WEB => 'web.upload.chunk.',
            default => '',
        };

        if ($prefix === '' || ! Route::has($prefix.'init')) {
            return null;
        }

        return [
            'init' => route($prefix.'init'),
            'part' => route($prefix.'part'),
            'complete' => route($prefix.'complete'),
            'abort' => route($prefix.'abort'),
            'chunk_size' => $this->chunkSize(),
        ];
    }

    /**
     * ① 校验元数据 + 开一个上传会话（**先判大小 / 类型，再收字节**）。
     *
     * @param  array{scope?: string, policy?: string|null, accept?: string, max_kb?: int|string|null, filename: string, size: int|string}  $input
     * @return array{upload_id: string, chunk_size: int, total: int, expires_at: int}
     *
     * @throws UploadException
     */
    public function init(array $input, string $guard, ?int $userId): array
    {
        if (! $this->enabled()) {
            throw new UploadException(__('common.attachment.chunked_upload_enabled'));
        }

        $scope = trim((string) ($input['scope'] ?? 'default')) ?: 'default';
        $policy = UploadService::policy($scope);
        if ($policy === null) {
            throw new UploadException(__('common.attachment.unknown_upload_scope_scope', ['scope' => $scope]));
        }

        // ⚠️ 白名单只**收紧**（accept ∩ scope），落盘标志来自按钮的加密令牌
        $narrow = UploadService::narrowByAccept((string) ($input['accept'] ?? ''), $policy);
        $flags = UploadService::policyFlags($input['policy'] ?? null);

        $overrides = array_merge($policy, $narrow, $flags);
        $maxSize = $this->maxSize($overrides, $input['max_kb'] ?? null);
        $overrides['max_file_size'] = $maxSize;

        $name = $this->sanitizeName((string) ($input['filename'] ?? ''));
        $size = (int) ($input['size'] ?? 0);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        // ⚠️ **服务端按后缀定 MIME**（客户端申报的不可信）—— 白名单按它判
        $mime = UploadService::mimeForExtension($ext);

        app(UploadService::class)->validateMetadata($ext, $mime, $size, $overrides);

        $chunkSize = $this->chunkSize();
        $total = (int) ceil($size / $chunkSize);
        if ($total > $this->maxChunks()) {
            throw new UploadException(__('common.attachment.file_large_chunked_upload'));
        }

        $uploadId = (string) Str::uuid();
        $meta = [
            'guard' => $guard,
            'uid' => $userId,
            'scope' => $scope,
            'flags' => $flags,
            // ⚠️ accept 收窄出来的白名单也要存下来 —— 合并时**按同一套规则**再判一遍
            'narrow' => $narrow,
            // ⚠️ 前端缩放 / 压缩参数（init 时存进元数据 → 合并时落进 sys_attachment.params）
            'params' => UploadService::normalizeParams($input['params'] ?? null),
            'name' => $name,
            'ext' => $ext,
            'mime' => $mime,
            'size' => $size,
            'max_size' => $maxSize,
            'chunk_size' => $chunkSize,
            'total' => $total,
            'created_at' => $this->now(),
            'expires_at' => $this->now() + $this->ttl(),
        ];

        $this->writeMeta($uploadId, $meta);

        return [
            'upload_id' => $uploadId,
            'chunk_size' => $chunkSize,
            'total' => $total,
            'expires_at' => $meta['expires_at'],
        ];
    }

    /**
     * ② 上传一片（**同号重传 = 覆盖**，可安全重试）。
     *
     * @return array{received: int, total: int}
     *
     * @throws UploadException
     */
    public function part(string $uploadId, int $index, UploadedFile $file, string $guard, ?int $userId): array
    {
        $meta = $this->open($uploadId, $guard, $userId);
        $total = (int) $meta['total'];

        if ($index < 1 || $index > $total) {
            throw new UploadException(__('common.attachment.invalid_chunk_index'));
        }

        // 每片的上限 = 分片大小（最后一片可以更小）
        if ($file->getSize() > (int) $meta['chunk_size']) {
            throw new UploadException(__('common.attachment.chunk_large'));
        }

        $stream = fopen($file->getRealPath(), 'rb');
        if ($stream === false) {
            throw new UploadException(__('common.attachment.uploaded_file_could_read'));
        }

        $written = Storage::disk($this->disk())->put($this->partPath($uploadId, $index), $stream);
        fclose($stream);

        // ⚠️ local 盘配了 `throw => false` → 写失败**不抛异常**，只返回 false → 必须自己判
        if ($written === false) {
            throw new UploadException(__('common.attachment.failed_write_chunk'));
        }

        return [
            'received' => $this->receivedCount($uploadId, $total),
            'total' => $total,
        ];
    }

    /**
     * ③ 合并分片 → 走标准 `UploadService::store()` 落库。
     *
     * @throws UploadException
     */
    public function complete(string $uploadId, string $guard, ?int $userId): Attachment
    {
        $meta = $this->open($uploadId, $guard, $userId);
        $total = (int) $meta['total'];

        $disk = Storage::disk($this->disk());

        // 每一片都要在，且总字节数要与申报的一致（少一片 / 多传都拒）
        $bytes = 0;
        for ($i = 1; $i <= $total; $i++) {
            $path = $this->partPath($uploadId, $i);
            if (! $disk->exists($path)) {
                throw new UploadException(__('common.attachment.uploaded_chunks_incomplete'));
            }
            $bytes += (int) $disk->size($path);
        }

        if ($bytes !== (int) $meta['size']) {
            throw new UploadException(__('common.attachment.upload_chunks_size_mismatch'));
        }

        $assembled = $this->assemble($uploadId, $total);

        try {
            // ⚠️ MIME 由服务端定（按后缀推的）—— 不采信客户端申报的值
            $file = new UploadedFile($assembled, (string) $meta['name'], (string) $meta['mime'], UPLOAD_ERR_OK, true);

            // ⚠️ scope 的白名单**在合并时再取一次**（配置可能在这期间改过）；accept 收窄的那份用开会话时存下的。
            $policy = UploadService::policy((string) $meta['scope']) ?: [];
            $overrides = array_merge($policy, (array) ($meta['narrow'] ?? []), (array) $meta['flags'], [
                'params' => $meta['params'] ?? null,
                'max_file_size' => (int) $meta['max_size'],
            ]);

            return app(UploadService::class)->store($file, $guard, $userId, $overrides);
        } finally {
            // 成功 / 失败都不留分片（失败的也清掉 → 重传要重新 init）
            $this->forget($uploadId);
        }
    }

    /**
     * ④ 放弃上传（清掉临时分片）。
     *
     * @throws UploadException
     */
    public function abort(string $uploadId, string $guard, ?int $userId): void
    {
        $this->open($uploadId, $guard, $userId, allowExpired: true);

        $this->forget($uploadId);
    }

    /**
     * 清掉超时的上传会话 —— 返回清掉的会话数。
     * ⚠️ 只清**认得出来的**会话目录（名字必须是 uuid）—— 别去动同盘上的其它东西。
     */
    public function purgeExpired(): int
    {
        $disk = Storage::disk($this->disk());
        $purged = 0;

        foreach ($disk->directories(self::DIR) as $dir) {
            // ⚠️ `directories()` 给的是**相对盘根的路径**（`upload-chunks/<uuid>`）→ 取末段才是会话 id
            $name = basename($dir);
            if (! $this->validId($name)) {
                continue;
            }

            $meta = $this->readMeta($name);
            // 没有元数据 = 半个会话（init 写完就没了）→ 当残留清掉
            $expired = $meta === null || (int) ($meta['expires_at'] ?? 0) < $this->now();
            if (! $expired) {
                continue;
            }

            $disk->deleteDirectory(self::DIR.'/'.$name);
            $purged++;
        }

        return $purged;
    }

    // ─────────────────────────── 内部 ───────────────────────────

    /** 当前时间（unix 秒）—— 走 Carbon，测试里能 `travel()`。 */
    protected function now(): int
    {
        return (int) Carbon::now()->getTimestamp();
    }

    /** 临时分片所在的盘（local 盘 = 私有，不在 public 盘下）。 */
    protected function disk(): string
    {
        return 'local';
    }

    /** 会话 id 合法（uuid）—— **必须先判**（id 会拼进路径 → 挡掉路径穿越）。 */
    protected function validId(string $uploadId): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $uploadId) === 1;
    }

    /** 会话目录（盘内相对路径）。 */
    protected function dirPath(string $uploadId): string
    {
        return self::DIR.'/'.$uploadId;
    }

    /** 元数据文件路径。 */
    protected function metaPath(string $uploadId): string
    {
        return $this->dirPath($uploadId).'/'.self::META;
    }

    /** 某一片的路径。 */
    protected function partPath(string $uploadId, int $index): string
    {
        return $this->dirPath($uploadId).'/part-'.$index;
    }

    /** 合并后的临时文件路径。 */
    protected function assembledPath(string $uploadId): string
    {
        return $this->dirPath($uploadId).'/'.self::ASSEMBLED;
    }

    /** 写会话元数据。 */
    protected function writeMeta(string $uploadId, array $meta): void
    {
        $ok = Storage::disk($this->disk())->put(
            $this->metaPath($uploadId),
            (string) json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );

        if ($ok === false) {
            throw new UploadException(__('common.attachment.failed_create_upload_session'));
        }
    }

    /** 读会话元数据（没有 / 坏了 → null）。 */
    protected function readMeta(string $uploadId): ?array
    {
        $raw = Storage::disk($this->disk())->get($this->metaPath($uploadId));
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $data = json_decode($raw, true);

        return is_array($data) ? $data : null;
    }

    /**
     * 打开会话 —— 校验归属（guard / 用户）与有效期。
     *
     * @throws UploadException
     */
    protected function open(string $uploadId, string $guard, ?int $userId, bool $allowExpired = false): array
    {
        if (! $this->validId($uploadId)) {
            throw new UploadException(__('common.attachment.upload_session_exist'));
        }

        $meta = $this->readMeta($uploadId);
        if ($meta === null) {
            throw new UploadException(__('common.attachment.upload_session_exist'));
        }

        if (($meta['guard'] ?? null) !== $guard || ($meta['uid'] ?? null) !== $userId) {
            throw new UploadException(__('common.attachment.upload_session_other_account'));
        }

        if (! $allowExpired && (int) ($meta['expires_at'] ?? 0) < $this->now()) {
            $this->forget($uploadId);

            throw new UploadException(__('common.attachment.upload_session_expired'));
        }

        return $meta;
    }

    /** 删掉整个会话目录。 */
    protected function forget(string $uploadId): void
    {
        Storage::disk($this->disk())->deleteDirectory($this->dirPath($uploadId));
    }

    /** 已经收到几片。 */
    protected function receivedCount(string $uploadId, int $total): int
    {
        $disk = Storage::disk($this->disk());
        $received = 0;

        for ($i = 1; $i <= $total; $i++) {
            if ($disk->exists($this->partPath($uploadId, $i))) {
                $received++;
            }
        }

        return $received;
    }

    /**
     * 按序合并分片 → 返回**临时文件的绝对路径**（合并完就能当普通文件用）。
     *
     * @throws UploadException
     */
    protected function assemble(string $uploadId, int $total): string
    {
        $disk = Storage::disk($this->disk());
        $target = $disk->path($this->assembledPath($uploadId));

        $out = @fopen($target, 'wb');
        if ($out === false) {
            throw new UploadException(__('common.attachment.failed_write_file'));
        }

        try {
            for ($i = 1; $i <= $total; $i++) {
                $in = $disk->readStream($this->partPath($uploadId, $i));
                if ($in === false) {
                    throw new UploadException(__('common.attachment.uploaded_chunks_incomplete'));
                }
                stream_copy_to_stream($in, $out);
                fclose($in);
            }
        } finally {
            fclose($out);
        }

        return $target;
    }

    /** 本次上传的体积上限：scope / 全局配置优先，`max_kb`（客户端给的）只能收紧。 */
    protected function maxSize(array $overrides, mixed $maxKb): int
    {
        $max = isset($overrides['max_file_size'])
            ? (int) $overrides['max_file_size']
            : (int) config('upload.max_file_size', 10 * 1024 * 1024);

        if ($maxKb !== null && (int) $maxKb > 0) {
            $max = min($max, (int) $maxKb * 1024);
        }

        return $max;
    }

    /** 清理客户端文件名（只留 basename + 去掉控制字符 + 截断 200 字符）。 */
    protected function sanitizeName(string $name): string
    {
        $base = basename(str_replace('\\', '/', trim($name)));
        $base = preg_replace('/[\x00-\x1F\x7F]/u', '', $base) ?? '';

        return mb_substr($base, 0, 200);
    }
}
