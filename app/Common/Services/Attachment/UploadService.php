<?php

namespace App\Common\Services\Attachment;

use App\Common\Events\UploadCompleted;
use App\Common\Events\UploadStarting;
use App\Common\Exceptions\UploadException;
use App\Common\Models\Attachment;
use App\Common\Support\Storage\StorageDiskService;
use App\Common\Support\Storage\StoragePath;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Mime\MimeTypes;

/**
 * 文件上传核心服务（单例）。⚠️ **落盘位置由三个布尔标志决定**（`<x-form.upload local private internal>`）。
 * ⚠️ `local` = 一定落本地；`private` = 落 private 盘；`internal` = 只有程序能读（**优先于 private**，隐含 local）；`local=false` = 跟随站点云存储设置。
 */
class UploadService
{
    /**
     * 单文件上传入口。
     *
     * @param  array{
     *     allowed_extensions?: string[],
     *     allowed_mimes?:      string[],
     *     max_file_size?:      int,
     *     local?:              bool,   // true = 一定落本地（不上云）
     *     private?:            bool,   // true = 不可直接访问
     *     internal?:           bool,   // true = 只有程序能读（优先于 private；隐含 local）
     *     params?:             array,  // 前端缩放 / 压缩参数 → 落进 sys_attachment.params
     * }  $overrides  单次覆盖（**替换**语义：给了就接管该维度，见 validate()）
     *
     * @throws UploadException 校验 / 读盘 / 写盘失败
     */
    public function store(UploadedFile $file, string $guard = 'web', ?int $userId = null, array $overrides = []): Attachment
    {
        $policy = $this->resolvePolicy($overrides);

        // 原始体积 —— 大小上限按**它**判（见 validate() 的说明）
        $originalSize = (int) $file->getSize();

        // ★ 压缩前的原件 —— 「开了压缩 + 保留原图」时要把原图另存一份（original_path）。
        $originalFile = $file;

        // 框架基础压缩（限宽高 + 重编码）—— 放在插件钩子**之前**：插件拿到的应是缩放后的图，而不是原图。
        $file = $this->compressImage($file);
        $compressed = $file !== $originalFile;

        // 钩子 1：上传前 — 插件可改 $overrides（追加白名单）或替换 $file（如 image-compress）。
        $event = new UploadStarting($file, $guard, $userId, $overrides, $policy);
        event($event);
        $file = $event->file;
        $overrides = $event->overrides;
        // 插件可能改了 local / private → 重算（不重算会让「插件要求改落点」静默失效）
        $policy = $this->resolvePolicy($overrides);

        $this->validate($file, $overrides, $originalSize);

        // ★ 内容哈希 —— 算在**最终存下去的内容**上（压缩 + 插件换文件之后）；提前到落盘前算 —— 命中去重时一个字节都不用写。
        $hash = $this->hashOf($file);

        // ★ 同内容去重 —— 命中就**不写盘**，只新建一行指向那份现成的文件；⚠️ 命中时**不发** UploadCompleted。
        $reused = $this->findReusable($hash, $policy, $guard, $userId);
        if ($reused !== null) {
            return $this->reuseRow($reused, $file, $guard, $userId, $overrides);
        }

        $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
        $filename = Str::uuid()->toString().'.'.$ext;
        $monthDir = date('Y/m');

        // ⚠️ **落点由存储引擎算**（`StorageDiskService::objectKeyFor()`）：本地目录名归框架，云端 object key 前缀归当前存储插件。
        $relativePath = $monthDir.'/'.$filename;
        // ⚠️ **path 带「强制本地」标记段**（local/uploads/…）—— 存进 DB / 业务表的是它；**物理磁盘上没有这一段** → 落盘用 {@see StoragePath::diskPath()} 剥掉后的路径。
        $localPath = $policy['local_dir'].'/'.$relativePath;
        $diskPath = StoragePath::diskPath($localPath);
        $objectKey = $policy['cloud_disk'] !== null
            ? StorageDiskService::objectKeyFor($relativePath, (bool) $policy['private'])
            : null;

        $plan = $policy + [
            // ⚠️ 给插件的是**物理路径**（插件用它算本地文件的绝对位置）
            'local_path' => $diskPath,
            'object_key' => $objectKey,
            // ⚠️ 「保留原图」时才有 —— 原图的物理路径 / object key（存储插件可照着一起推上云）
            'origin_local_path' => null,
            'origin_object_key' => null,
        ];

        try {
            $stream = fopen($file->getRealPath(), 'rb');
            if ($stream === false) {
                throw new UploadException(__('common.attachment.uploaded_file_could_read'));
            }
            Storage::disk($plan['local_disk'])->put($diskPath, $stream, [
                'visibility' => $plan['visibility'],
                'mimetype' => $file->getClientMimeType() ?: $file->getMimeType(),
            ]);
            if (is_resource($stream)) {
                fclose($stream);
            }
        } catch (UploadException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new UploadException(__('common.attachment.file_write_failed', ['message' => $e->getMessage()]), previous: $e);
        }

        // ★ 「开了压缩 + 保留原图」→ 原图另存一份（同名加 `-original`），地址记进 original_path。
        $originPath = null;
        if ($compressed && $this->keepOriginal()) {
            $originPath = $this->storeOriginal($originalFile, $policy, $relativePath, $plan);
        }

        $att = null;

        try {
            $att = Attachment::create([
                'owner_type' => null,
                'owner_id' => null,
                'field' => null,
                'disk' => $plan['local_disk'],
                'path' => $localPath,
                'visibility' => $plan['visibility'],
                'original_name' => $this->sanitizeOriginalName($file->getClientOriginalName()),
                'size' => (int) $file->getSize(),
                'mime' => $file->getClientMimeType() ?: $file->getMimeType(),
                'hash' => $hash,
                // ⚠️ 前端缩放 / 压缩参数（JSON）—— 没有就留空
                'params' => self::normalizeParams($overrides['params'] ?? null),
                'original_path' => $originPath,
                'created_guard' => $guard,
                'created_by' => $userId,
            ]);

            // 钩子 2：上传后 — 监听器同步云存储 / 推 CDN / AI 审核 / 审计
            // ⚠️ 监听器抛异常 = **整个上传失败**（云存储同步失败等）→ 下面的 catch 回滚，接口给前端报错。
            event(new UploadCompleted($att, $plan));

            return $att;
        } catch (\Throwable $e) {
            // 回滚附件行 + 磁盘文件，避免孤儿（否则前端收到错误、本地却留着半截文件）
            if ($att !== null) {
                try {
                    $att->delete();
                } catch (\Throwable) {
                }
            }
            try {
                Storage::disk($plan['local_disk'])->delete($diskPath);
            } catch (\Throwable) {
            }
            // 原图（保留原图时另存的那份）也要一起清掉 —— 否则磁盘上留孤儿文件
            if (! empty($plan['origin_local_path'])) {
                try {
                    Storage::disk($plan['local_disk'])->delete($plan['origin_local_path']);
                } catch (\Throwable) {
                }
            }

            // 插件主动抛的 UploadException（带云存储接口的原始报错）原样透出，别套一层误导性的「保存记录失败」
            if ($e instanceof UploadException) {
                throw $e;
            }

            throw new UploadException(__('common.attachment.failed_save_attachment_record_message', ['message' => $e->getMessage()]), previous: $e);
        }
    }

    /**
     * 内容哈希（sha256）—— 落盘内容的指纹（去重用）。
     * ⚠️ 算不出就留空（**别拿假的值占位** —— 一列假哈希比没有哈希更坏）。
     */
    protected function hashOf(UploadedFile $file): ?string
    {
        $path = $file->getRealPath();
        if (! is_string($path) || ! is_file($path)) {
            return null;
        }

        $hash = @hash_file('sha256', $path);

        return is_string($hash) && $hash !== '' ? $hash : null;
    }

    /**
     * 同内容复用 —— 找一份「**同一个位置**、同样内容」的现成附件。
     * ⚠️ **位置必须完全对得上**（档位 / 盘 / 类别段 / 强制本地标记）—— 跨档位一律不复用：`internal` 只有程序能读，拿 `public` 的文件顶替它 = 越权。
     */
    protected function findReusable(?string $hash, array $policy, string $guard, ?int $userId): ?Attachment
    {
        if (! $this->dedupeEnabled($policy) || $hash === null || $hash === '') {
            return null;
        }

        $rows = Attachment::query()->where('hash', $hash)->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return null;
        }

        foreach ($rows as $row) {
            if (! $this->reusableBy($row, $guard, $userId, $policy)) {
                continue;
            }
            if (! $this->sameLocation($row, $policy)) {
                continue;
            }
            // ⚠️ **物理文件还在吗** —— 行在、文件没了（被手工删 / 被插件的清理逻辑删了）→ 复用它等于给前端一个死链，**而且这个内容以后再也传不上去**。
            if (! $this->physicalFileExists($row)) {
                continue;
            }

            return $row;
        }

        return null;
    }

    /**
     * 候选行的**物理文件**还在不在。
     * ⚠️ **只对本地盘判** —— 云端对象不在 Laravel 磁盘上（`Storage::disk('cos-storage')` 会抛）→ 云端只能信这一行；判不出来 → **当作还在**。
     */
    protected function physicalFileExists(Attachment $att): bool
    {
        $disk = (string) $att->disk;

        if (! StorageDiskService::isLocalDisk($disk)) {
            return true;
        }

        try {
            return Storage::disk($disk)->exists(StoragePath::diskPath((string) $att->path));
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * 复用现成那份文件 —— **新建一行**指向同一份物理文件（**一个字节都不写盘**）。
     * ⚠️ **新建行而不是直接返回老行**（方案 B）：各自建一行 ⇒ 删掉其中一行只删这一行；直接返回老行的话 A 删了老行 → B 当场死链。文件的属性取老行，这次上传的属性用自己的。
     */
    protected function reuseRow(Attachment $source, UploadedFile $file, string $guard, ?int $userId, array $overrides): Attachment
    {
        return Attachment::create([
            'owner_type' => null,
            'owner_id' => null,
            'field' => null,
            // ★ 指向**同一份物理文件**
            'disk' => $source->disk,
            'path' => $source->path,
            'visibility' => $source->visibility,
            'hash' => $source->hash,
            'size' => (int) $source->size,
            'mime' => $source->mime,
            // ⚠️ 处理参数取老行 —— 它描述的是**这份文件**是怎么来的
            'params' => $source->params,
            // 「保留原图」的原图也指向同一份
            'original_path' => $source->original_path,
            // 这次上传的记录 → 原名用自己的
            'original_name' => $this->sanitizeOriginalName($file->getClientOriginalName()),
            'created_guard' => $guard,
            'created_by' => $userId,
        ]);
    }

    /**
     * 候选附件行与本次上传的「归属」对不对得上。
     * ⚠️ **不按人隔离，也不按身份域隔离** —— 谁传过同一份、同一存储场景，就直接复用；**唯一的例外是调用方点名收紧**（`dedupe_same_user`）。
     */
    protected function reusableBy(Attachment $att, string $guard, ?int $userId, array $policy): bool
    {
        // ① 调用方点名「只复用自己的」
        if (! empty($policy['dedupe_same_user'])) {
            return (string) $att->created_guard === $guard && (int) $att->created_by === (int) $userId;
        }

        // ② 身份域边界（默认关闭 —— 全站共享）
        if ($this->dedupeScope() === 'guard' && (string) $att->created_guard !== $guard) {
            return false;
        }

        // ③ 其余情况一律放行 —— 不按人、不按身份域隔离
        return true;
    }

    /**
     * 候选附件行与本次上传的「位置」是否完全对得上 —— **四条全中才算可复用**。
     * ⚠️ 任何一条对不上就宁可多存一份：错复用的代价（越权）远大于冗余（多占一份磁盘）。
     */
    protected function sameLocation(Attachment $att, array $policy): bool
    {
        // ① 档位（public / private / internal）
        if ($this->tierOf($att) !== $this->expectedTier($policy)) {
            return false;
        }

        // ② 盘（上云 = 存储插件名；不上云 = public / local）—— ⚠️ 顺带挡住「站点换了存储插件」（旧行的 disk 还是老插件名 → 不复用）。
        if ((string) $att->disk !== $this->expectedDisk($policy)) {
            return false;
        }

        // ③④ 只对**本地盘**查 path —— 云端的 path 是插件自定义的 object key，首段认不出类别
        if (! StorageDiskService::isLocalDisk((string) $att->disk)) {
            return true;
        }

        if (StoragePath::category((string) $att->path) !== $this->expectedCategory($policy)) {
            return false;
        }
        if (StoragePath::isForcedLocal((string) $att->path) !== $this->expectedForcedLocal($policy)) {
            return false;
        }

        return true;
    }

    /**
     * 附件行的档位 —— `visibility` 权威判 public / private；`internal` 靠「本地盘 + path 首段」补判。
     * ⚠️ `private` 与 `internal` 的 visibility 都是 private → 只能靠 path 首段区分；`internal` **永不上云** → disk 必是 local → 判据可靠。
     */
    protected function tierOf(Attachment $att): string
    {
        if ((string) $att->visibility === 'public') {
            return 'public';
        }

        $internalDir = StorageDiskService::sanitizeDir((string) config('upload.internal_dir', 'internal'), 'internal');
        if ((string) $att->disk === 'local' && StoragePath::category((string) $att->path) === $internalDir) {
            return 'internal';
        }

        return 'private';
    }

    protected function expectedTier(array $policy): string
    {
        if (! empty($policy['internal'])) {
            return 'internal';
        }
        if (! empty($policy['private'])) {
            return 'private';
        }

        return 'public';
    }

    /** 本次上传期望的最终盘（上云 = 存储插件名；不上云 = public / local）。 */
    protected function expectedDisk(array $policy): string
    {
        if (! empty($policy['cloud_disk'])) {
            return (string) $policy['cloud_disk'];
        }

        return (string) $policy['local_disk'];
    }

    /**
     * 本次上传期望的类别段（uploads / private / internal）与「是否强制留在本地」。
     * ⚠️ 从 `policy['local_dir']` 拆 —— 它已经是「标记段 + 类别段」（见 resolvePolicy）。
     */
    protected function expectedPathParts(array $policy): array
    {
        $dir = trim((string) ($policy['local_dir'] ?? ''), '/');
        $marker = trim((string) ($policy['local_prefix'] ?? ''), '/');

        if ($marker !== '' && str_starts_with($dir, $marker.'/')) {
            return [true, substr($dir, strlen($marker) + 1)];
        }

        return [false, $dir];
    }

    protected function expectedCategory(array $policy): string
    {
        return $this->expectedPathParts($policy)[1];
    }

    /** 本次上传期望的「强制留在本地」标记（path 带不带 `local/` 段）。 */
    protected function expectedForcedLocal(array $policy): bool
    {
        return $this->expectedPathParts($policy)[0];
    }

    /**
     * 同内容去重开关 —— 全局开关（`config/upload.php` 的 `dedupe.enabled`）**与**调用方的逐次开关（`$policy['dedupe']`）。
     * ⚠️ 调用方可以点名关掉 —— 插件包 / 版本包这类「每次上传都要独立一行」的场景复用老行会把流程搅乱。
     */
    protected function dedupeEnabled(array $policy): bool
    {
        if (! array_key_exists('dedupe', $policy)) {
            return (bool) config('upload.dedupe.enabled', true);
        }

        return (bool) $policy['dedupe'];
    }

    /** 复用范围（`config/upload.php` 的 `dedupe.scope`）：`site`（全站，默认）/ `guard`（同一身份域内）。 */
    protected function dedupeScope(): string
    {
        return (string) config('upload.dedupe.scope', 'site');
    }

    /** 「保留原图」开关 —— `config/upload.php` 的 `compress.keep_original`。 */
    protected function keepOriginal(): bool
    {
        return (bool) config('upload.compress.keep_original', false);
    }

    /**
     * 原图另存一份 —— 与压缩图**同一个目录**，文件名加 `-original` 后缀（如 `uploads/2026/12/<uuid>-original.png`）。
     * ⚠️ 存**本地盘**（与压缩图同一块盘）；走云存储时把原图的 object key 也放进 plan（存储插件可照着一起推上云）。
     */
    protected function storeOriginal(UploadedFile $original, array $policy, string $relativePath, array &$plan): ?string
    {
        $dir = dirname($relativePath);
        $base = pathinfo($relativePath, PATHINFO_FILENAME);
        $ext = pathinfo($relativePath, PATHINFO_EXTENSION);

        $originRelative = $dir.'/'.$base.'-original'.($ext !== '' ? '.'.$ext : '');
        $originLocal = $policy['local_dir'].'/'.$originRelative;
        $originDiskPath = StoragePath::diskPath($originLocal);

        try {
            $stream = fopen($original->getRealPath(), 'rb');
            if ($stream === false) {
                return null;
            }
            Storage::disk($policy['local_disk'])->put($originDiskPath, $stream, [
                'visibility' => $policy['visibility'],
                'mimetype' => $original->getClientMimeType() ?: $original->getMimeType(),
            ]);
            if (is_resource($stream)) {
                fclose($stream);
            }
        } catch (\Throwable $e) {
            Log::warning('[upload] 原图保留失败', ['error' => $e->getMessage()]);

            return null;
        }

        $plan['origin_local_path'] = $originDiskPath;
        $plan['origin_object_key'] = $policy['cloud_disk'] !== null
            ? StorageDiskService::objectKeyFor($originRelative, (bool) $policy['private'])
            : null;

        return $originLocal;
    }

    /**
     * 前端缩放 / 压缩参数 → 存进 `params` 列的数组。
     * ⚠️ 允许两种形态：数组（表单字段 `params[...]` / JSON 请求体）或 JSON 字符串（前端 fetch 里手拼的）。
     */
    public static function normalizeParams(mixed $params): ?array
    {
        if (is_string($params)) {
            $decoded = json_decode($params, true);
            $params = is_array($decoded) ? $decoded : null;
        }

        if (! is_array($params) || $params === []) {
            return null;
        }

        return $params;
    }

    /**
     * 框架基础压缩 —— 限宽高 + 按质量重编码（GD，无外部依赖）。
     * ⚠️ 失败**一律保留原图**（降级而不是阻断上传）—— 压缩是锦上添花，不该让传图失败。
     */
    protected function compressImage(UploadedFile $file): UploadedFile
    {
        $options = (array) config('upload.compress', []);
        if (! ($options['enabled'] ?? false)) {
            return $file;
        }

        try {
            return app(ImageCompressor::class)->compress($file, $options) ?? $file;
        } catch (\Throwable $e) {
            Log::warning('[upload] 图片压缩失败，保留原图', [
                'error' => $e->getMessage(),
            ]);

            return $file;
        }
    }

    /** 本次上传的体积上限（overrides 优先，其次全局配置）。 */
    protected function sizeLimit(array $overrides): int
    {
        return isset($overrides['max_file_size'])
            ? (int) $overrides['max_file_size']
            : (int) config('upload.max_file_size', 10 * 1024 * 1024);
    }

    /**
     * 解析「落盘策略」—— 两个布尔标志 → 盘 / 可见性 / 目录名。
     *
     * @return array{
     *     local:        bool,
     *     private:      bool,
     *     internal:     bool,
     *     visibility:   string,    // public | private（internal 也按 private 对外）
     *     local_disk:   string,    // public（公开）| local（私有 / 内部，同盘）
     *     local_dir:    string,    // 盘内目录名（= path 的第一段）
     *     public_dir:   string,
     *     private_dir:  string,
     *     internal_dir: string,
     *     cloud_disk:   ?string,   // 云盘标识（= 存储插件名）；无云存储 / 强制本地 / internal → null
     *     dedupe:       bool,      // 本次是否参与同内容去重（调用方可点名关掉）
     *     dedupe_same_user: bool,   // 本次是否只复用「自己传过的」那份（调用方可点名收紧）
     * }
     */
    protected function resolvePolicy(array $overrides): array
    {
        $local = (bool) ($overrides['local'] ?? false);
        $private = (bool) ($overrides['private'] ?? false);
        $internal = (bool) ($overrides['internal'] ?? false);

        // ⚠️ **scope 级的「强制私有」**（`config('upload.scopes.<x>.force_private')`）—— 凭据类文件（证书 / 私钥）**没有令牌也必须落私有盘**。
        //    ⚠️ 为什么不用 scope 里的 `private` 键：调用方把 scope 与令牌**合并**时用 `array_merge`（后者覆盖前者）→ 令牌缺失时 `private=false` 会把 scope 的值盖掉 → fail-open 到公开盘。
        if (! empty($overrides['force_private'])) {
            $private = true;
        }

        $publicDir = StorageDiskService::sanitizeDir((string) config('upload.public_dir', 'uploads'), 'uploads');
        $privateDir = StorageDiskService::sanitizeDir((string) config('upload.private_dir', 'private'), 'private');
        $internalDir = StorageDiskService::sanitizeDir((string) config('upload.internal_dir', 'internal'), 'internal');
        $localPrefix = StorageDiskService::sanitizeDir((string) config('upload.local_prefix', 'local'), 'local');

        // ⚠️ **三个目录名必须互斥** —— 公开 / 私有 / 内部只靠 path 第一段区分，而 `public/storage` 指向 `storage/app/public` ⇒ 私钥落进去就能匿名下载 ⇒ 撞名就回落默认值。
        if ($privateDir === $publicDir || $internalDir === $publicDir || $privateDir === $internalDir) {
            Log::error("[upload] 目录名互撞，已回落默认值：{$publicDir} / {$privateDir} / {$internalDir}");

            $privateDir = 'private';
            $internalDir = 'internal';
        }

        // ⚠️ **internal 优先于 private**（按钮规则：配了 internal，private 就无效）；internal = 只有程序能读 → **永不上云**。
        $noCloud = $local || $internal;
        if ($internal) {
            $private = false;
        }

        // ⚠️ **按钮勾了 local 的文件，path 第一段加 `local/` 标记**（local/uploads/… / local/private/…）—— 解析时看第一段就知道在本地还是云端；公开文件**不加**（加了已发出的 URL 全失效）。
        $marker = $local ? $localPrefix.'/' : '';

        // ⚠️ **云盘标识 = 存储插件名** —— 与 `sys_attachment.disk` 同一个值。
        $cloudDisk = $noCloud ? '' : StorageDiskService::activeStorageAddon();
        if ($cloudDisk === '') {
            $cloudDisk = null;
        }

        return [
            // ⚠️ `local` = **有效不上云**（按钮勾了 local，或 internal 档）—— 存储插件靠它决定要不要接管
            'local' => $noCloud,
            'private' => $private,
            'internal' => $internal,
            'visibility' => ($private || $internal) ? 'private' : 'public',
            // ⚠️ private / internal **同盘**（local）—— 类别靠 **path 第一段**区分
            'local_disk' => ($private || $internal) ? 'local' : 'public',
            'local_dir' => $marker.($internal ? $internalDir : ($private ? $privateDir : $publicDir)),
            'public_dir' => $publicDir,
            'private_dir' => $privateDir,
            'internal_dir' => $internalDir,
            'local_prefix' => $localPrefix,
            'cloud_disk' => $cloudDisk,
            // ⚠️ **调用方可点名关掉去重** —— 插件包 / 版本包这类「每次上传都要独立一行」的场景复用老行会把流程搅乱；没点名时取**全局开关**（别在这里烘成 true，否则全局开关就被绕过去了）。
            'dedupe' => array_key_exists('dedupe', $overrides)
                ? (bool) $overrides['dedupe']
                : (bool) config('upload.dedupe.enabled', true),
            // ⚠️ **调用方可点名收紧到「只复用自己传过的」** —— 附件归属会被校验的场景必须只认自己那份。
            'dedupe_same_user' => (bool) ($overrides['dedupe_same_user'] ?? false),
        ];
    }

    /**
     * 落盘标志令牌（policy token）→ 本次上传的 `local` / `private`。
     * ⚠️ **为什么要有令牌**：按钮上写了 `local` / `private`（编译期决定），但请求是浏览器发的 → 客户端能改成 `private=0` 把证书传到公开目录。
     *
     * @param  string|null  $token  请求里的 policy 令牌（空 = 用默认：跟随云存储 + 公开）
     * @return array{local: bool, private: bool, internal: bool} ⚠️ 三个键**恒在**（空令牌也返回 internal=false）
     *
     * @throws UploadException 令牌非法 / 解密失败
     */
    public static function policyFlags(?string $token): array
    {
        $token = trim((string) $token);
        if ($token === '') {
            return ['local' => false, 'private' => false, 'internal' => false];
        }

        try {
            $plain = Crypt::decryptString($token);
        } catch (\Throwable $e) {
            throw new UploadException(__('common.attachment.upload_policy_token_invalid'));
        }

        $data = json_decode($plain, true);
        if (! is_array($data)) {
            throw new UploadException(__('common.attachment.upload_policy_token_invalid'));
        }

        return [
            'local' => ! empty($data['local']),
            'private' => ! empty($data['private']),
            'internal' => ! empty($data['internal']),
        ];
    }

    /**
     * 上传范围（scope）→ 本次上传的 overrides。
     * ⚠️ scope 只管**类型限制**（后缀 / MIME / 大小）；落盘位置由 `policyFlags()` 的两个标志决定。
     *
     * @return array|null overrides；**null = 未知 scope**（调用方必须 422，不能回落默认）
     */
    public static function policy(?string $scope): ?array
    {
        $scope = trim((string) $scope);
        if ($scope === '') {
            $scope = 'default';
        }

        $scopes = (array) config('upload.scopes', []);
        if (! array_key_exists($scope, $scopes)) {
            return null;
        }

        $policy = $scopes[$scope];

        return is_array($policy) ? $policy : [];
    }

    /**
     * accept 属性 → 与「生效白名单」求交集（**只收紧，不放宽**）。
     * ⚠️ **accept 是客户端给的** → 绝不能当白名单用：`?accept=application/x-msdownload,.exe` 只能与生效白名单求交集，交集为空即抛 UploadException。
     *
     * @param  string  $accept  accept 属性（逗号分隔：`.pdf` / `image/*` / `image/png`）
     * @param  array  $scopeOverrides  scope 的 overrides（`policy()` 的返回值）
     * @return array overrides（`allowed_extensions` / `allowed_mimes`；无约束时返回 []）
     *
     * @throws UploadException 请求的类型完全不在白名单内
     */
    public static function narrowByAccept(string $accept, array $scopeOverrides = []): array
    {
        $accept = trim($accept);
        if ($accept === '') {
            return [];
        }

        $reqExt = [];
        $reqMime = [];

        foreach (array_filter(array_map('trim', explode(',', $accept))) as $item) {
            $item = strtolower($item);
            if (str_contains($item, '/')) {
                $reqMime[] = $item;      // image/* / image/png —— **通配原样保留**
            } else {
                $reqExt[] = ltrim($item, '.');
            }
        }

        if ($reqExt === [] && $reqMime === []) {
            return [];
        }

        $baseExt = array_map(
            fn ($e) => strtolower(ltrim((string) $e, '.')),
            array_key_exists('allowed_extensions', $scopeOverrides)
                ? (array) $scopeOverrides['allowed_extensions']
                : (array) config('upload.allowed_extensions', [])
        );

        $baseMime = array_map(
            fn ($m) => strtolower(trim((string) $m)),
            array_key_exists('allowed_mimes', $scopeOverrides)
                ? (array) $scopeOverrides['allowed_mimes']
                : (array) config('upload.allowed_mimes', [])
        );

        $overrides = [];

        if ($reqExt !== []) {
            // 基线为空 = 该维度不限制 → accept 直接成为白名单（仍是收紧）
            $allowed = $baseExt === [] ? $reqExt : array_values(array_intersect($reqExt, $baseExt));
            if ($allowed === []) {
                throw new UploadException(__('common.attachment.file_type_allowed_site'));
            }
            $overrides['allowed_extensions'] = $allowed;
        }

        if ($reqMime !== []) {
            $allowed = $baseMime === [] ? $reqMime : self::intersectMimes($baseMime, $reqMime);
            if ($allowed === []) {
                throw new UploadException(__('common.attachment.file_type_allowed_site'));
            }
            $overrides['allowed_mimes'] = $allowed;
        }

        return $overrides;
    }

    /** MIME 列表求交集 —— **通配感知**：`image/*` 与 `image/png` 相遇时取**更具体**的那一个（交集语义，不是并集）。 */
    protected static function intersectMimes(array $base, array $req): array
    {
        $out = [];

        foreach ($req as $r) {
            foreach ($base as $b) {
                if ($b === $r) {
                    $out[] = $b;

                    continue 2;
                }
                // base 是通配、req 更具体 → 取 req
                if (str_ends_with($b, '/*') && str_starts_with($r, substr($b, 0, -1))) {
                    $out[] = $r;

                    continue 2;
                }
                // req 是通配、base 更具体 → 取 base
                if (str_ends_with($r, '/*') && str_starts_with($b, substr($r, 0, -1))) {
                    $out[] = $b;

                    continue 2;
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * 校验 mime / 后缀 / 大小，失败抛 UploadException。
     * ⚠️ 大小上限必须按它判 —— 压缩发生在校验之前，按压缩后的体积判等于「10MB 上限先压到 200KB 再判」→ 上限形同虚设。
     *
     * @param  int  $originalSize  原始上传体积（**压缩前**）。
     */
    protected function validate(UploadedFile $file, array $overrides = [], int $originalSize = 0): void
    {
        if (! $file->isValid()) {
            throw new UploadException(__('common.attachment.uploaded_file_invalid'));
        }

        $this->validateMetadata(
            strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: ''),
            strtolower((string) ($file->getClientMimeType() ?: $file->getMimeType())),
            $originalSize > 0 ? $originalSize : (int) $file->getSize(),
            $overrides,
        );
    }

    /**
     * 校验「后缀 / MIME / 大小」三元组 —— 中转（`validate()`）与直传（只有元数据）**共用同一套规则**。
     * ⚠️ 大小上限必须按**原始体积**判 —— 压缩发生在校验之前，按压缩后的体积判等于「10MB 上限先压到 200KB 再判」→ 上限形同虚设。
     *
     * @throws UploadException
     */
    public function validateMetadata(string $ext, string $mime, int $size, array $overrides = []): void
    {
        if ($size <= 0) {
            throw new UploadException(__('common.attachment.file_size_abnormal'));
        }
        $maxSize = $this->sizeLimit($overrides);
        if ($size > $maxSize) {
            throw new UploadException(__('common.attachment.file_exceeds_size_limit', ['size' => $this->humanSize($maxSize)]));
        }

        // SVG 黑名单
        if ((bool) config('upload.block_svg', true) && ($mime === 'image/svg+xml' || $ext === 'svg')) {
            throw new UploadException(__('common.attachment.svg_files_supported_xss_risk'));
        }

        // 后缀白名单（overrides 优先）
        $allowedExt = isset($overrides['allowed_extensions'])
            ? (array) $overrides['allowed_extensions']
            : (array) config('upload.allowed_extensions', []);
        $allowedExt = array_map(fn ($e) => strtolower(ltrim((string) $e, '.')), $allowedExt);
        if ($allowedExt !== [] && ! in_array($ext, $allowedExt, true)) {
            throw new UploadException(__('common.attachment.file_type_allowed_ext', ['ext' => $ext ? '.'.$ext : __('common.attachment.no_extension')]));
        }

        // MIME 白名单（overrides 优先）。⚠️ 支持**通配**：`image/*` / `video/*` → 前缀匹配。
        //    为什么需要：同一后缀在不同来源的 MIME 不一致 —— 浏览器声明 `video/mp4`，Symfony 按扩展名猜的是 `application/mp4` → 只列具体值会**误拒**。
        $allowedMime = isset($overrides['allowed_mimes'])
            ? (array) $overrides['allowed_mimes']
            : (array) config('upload.allowed_mimes', []);
        $allowedMime = array_map(fn ($m) => strtolower(trim((string) $m)), $allowedMime);
        if ($allowedMime !== [] && ! $this->mimeAllowed($mime, $allowedMime)) {
            throw new UploadException(__('common.attachment.mime_type_allowed_mime', ['mime' => $mime]));
        }
    }

    /**
     * MIME 是否在白名单里（精确匹配 或 `image/*` 这类前缀通配）。
     *
     * @param  string[]  $allowed
     */
    protected function mimeAllowed(string $mime, array $allowed): bool
    {
        foreach ($allowed as $rule) {
            if ($rule === '') {
                continue;
            }
            if (str_ends_with($rule, '/*')) {
                if (str_starts_with($mime, substr($rule, 0, -1))) {
                    return true;
                }

                continue;
            }
            if ($rule === $mime) {
                return true;
            }
        }

        return false;
    }

    /**
     * 按后缀推 MIME（**不采信客户端申报的值**）。
     * ⚠️ 推不出来就是二进制流（不回落客户端的值）—— 否则「无后缀文件名 + 谎报 text/html」就能把文件存成 HTML。
     */
    public static function mimeForExtension(string $ext): string
    {
        if ($ext !== '') {
            $guess = MimeTypes::getDefault()->getMimeTypes($ext);
            if ($guess !== []) {
                return strtolower((string) $guess[0]);
            }
        }

        return 'application/octet-stream';
    }

    /** 清理客户端文件名（只留 basename + 截断 200 字符）。 */
    protected function sanitizeOriginalName(?string $name): ?string
    {
        if ($name === null || $name === '') {
            return null;
        }
        $base = basename(str_replace('\\', '/', $name));
        $base = preg_replace('/[\x00-\x1F\x7F]/u', '', $base) ?? '';
        if ($base === '') {
            return null;
        }

        return mb_substr($base, 0, 200);
    }

    protected function humanSize(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.'B';
        }
        if ($bytes < 1048576) {
            return round($bytes / 1024, 1).'KB';
        }
        if ($bytes < 1073741824) {
            return round($bytes / 1048576, 1).'MB';
        }

        return round($bytes / 1073741824, 1).'GB';
    }
}
