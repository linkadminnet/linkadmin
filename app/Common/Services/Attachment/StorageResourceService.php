<?php

namespace App\Common\Services\Attachment;

use App\Common\Contracts\CloudStorageProvider;
use App\Common\Drivers\Addon\EngineContract;
use App\Common\Support\Asset\CdnUrl;
use App\Common\Support\Storage\StorageDiskService;
use App\Common\Support\Storage\StoragePath;
use Illuminate\Support\Facades\Storage;

/**
 * 业务侧「文件引用 → 可用地址」的三个出口。⚠️ **判定权归业务方** —— 框架不猜、不反查 `sys_attachment`、不探测文件系统。
 * ⚠️ 每个方法先校验 path 的**类别段**（`uploads` / `private` / `internal`），对不上 → null（**fail-closed**）。
 */
class StorageResourceService
{
    /** 签名直链有效期（秒）—— 云端与本地同口径。 */
    public const DEFAULT_TTL = 300;

    /**
     * 公开资源 → 公网 URL。
     * ⚠️ **本地公开文件走 CDN**（配了 `CDN_URL` 且 `storage` 在 `cdn.paths` 里）；云端对象走云域名；私有 / 内部档没有公网地址。
     */
    public function resourceUrl(string $path): ?string
    {
        $path = $this->normalize($path);
        if ($path === null || ! $this->isCategory($path, 'public_dir')) {
            return null;
        }

        if ($this->isCloudObject($path)) {
            return $this->cloudUrl($path);
        }

        // ★ 本地公开文件 → CDN 域名（没配 CDN / 'storage' 不在 paths 里 → null → 回落站点地址）
        $cdn = CdnUrl::storageUrl(StoragePath::diskPath($path));
        if ($cdn !== null) {
            return $cdn;
        }

        $url = Storage::disk('public')->url(StoragePath::diskPath($path));

        return ($url === null || $url === '') ? null : $url;
    }

    /**
     * 公开资源 → **站点相对**的 web 路径（`/storage/uploads/…`）。
     * ⚠️ 给「同站点渲染」用 —— 绝对 URL 在换域名 / 用 IP 访问时会跨源 404；**本地公开文件也留在源站**（不上 CDN）→ 走 CDN 的只有「绝对地址」那一类出口（{@see resourceUrl()}）。
     *
     * @param  string  $path  附件 path（裸 path，如 `uploads/2026/12/x.png`）
     */
    public function webUrl(string $path): ?string
    {
        $path = $this->normalize($path);
        if ($path === null || ! $this->isCategory($path, 'public_dir')) {
            return null;
        }

        if ($this->isCloudObject($path)) {
            return $this->cloudUrl($path);
        }

        // 本地 → 站点相对路径（剥掉「强制留在本地」标记段 —— 物理目录里没有这一段）
        return '/storage/'.ltrim(StoragePath::diskPath($path), '/');
    }

    /**
     * 私有文件 → 可访问地址：云端走插件现签的授权直链，本地走框架的**签名直链**（`/media/file?…&sig=…`，不需要附件 id、不靠登录态）。
     * ⚠️ 两条路都是「**自包含**」的 → **有效期是唯一防线**（默认 300 秒）；要按人校验归属用 `Attachment::downloadUrl()`。
     *
     * @param  string  $path  附件 path（如 `private/2026/12/x.pem`）
     * @param  int  $ttl  有效期（秒）
     */
    public function privateUrl(string $path, int $ttl = self::DEFAULT_TTL): ?string
    {
        $path = $this->normalize($path);
        if ($path === null || ! $this->isCategory($path, 'private_dir')) {
            return null;
        }

        if ($this->isCloudObject($path)) {
            $provider = $this->cloudProvider();
            if (! $provider instanceof CloudStorageProvider) {
                return null;
            }

            try {
                return $provider->signedUrl($path, $ttl);
            } catch (\Throwable $e) {
                return null;
            }
        }

        return app(PrivateFileLinkService::class)->url($path, null, $ttl);
    }

    /**
     * 内部文件 → 程序可读的**绝对路径**。
     * ⚠️ internal = **只有程序能读** → 不给任何公网地址（它与 private 的唯一区别：private 至少还能上云换一条签名直链）。
     */
    public function internalPath(string $path): ?string
    {
        $path = $this->normalize($path);
        if ($path === null || ! $this->isCategory($path, 'internal_dir')) {
            return null;
        }

        return Storage::disk('local')->path(StoragePath::diskPath($path));
    }

    // ─────────────────────────── 内部 ───────────────────────────

    /**
     * path 的类别段是否等于某个配置项给的目录名（`upload.public_dir` 等）。
     * ⚠️ 走 `sanitizeDir()` —— 与落盘时写进 path 的名字同一套口径（env 写错时两边都回落默认值）。
     */
    private function isCategory(string $path, string $configKey): bool
    {
        $dir = StorageDiskService::sanitizeDir((string) config('upload.'.$configKey, ''), '');

        return $dir !== '' && StoragePath::category($path) === $dir;
    }

    /**
     * 这个 path 是不是**云端对象**（object key）—— 只认两件事：站点开了云存储 + path **没有** `local/`「强制本地」标记。
     * ⚠️ **不探测文件到底在哪**（本地路径与 object key 同形）→ 要留在本地的上传必须勾 `local`（path 才会带 `local/` 段）。
     */
    private function isCloudObject(string $path): bool
    {
        if (StoragePath::isForcedLocal($path)) {
            return false;
        }

        return StorageDiskService::activeStorageAddon() !== '';
    }

    /** 云端公有对象的公网地址（私有对象走签名，不走这里）。 */
    private function cloudUrl(string $path): ?string
    {
        $base = StorageDiskService::cloudBaseUrl(StorageDiskService::activeStorageAddon());

        return $base !== '' ? rtrim($base, '/').'/'.$path : null;
    }

    /** 当前存储插件的签名 provider（按插件名精确取，不取「胜出者」）。 */
    private function cloudProvider(): ?CloudStorageProvider
    {
        $addon = StorageDiskService::activeStorageAddon();
        if ($addon === '') {
            return null;
        }

        $provider = EngineContract::resolveFor(CloudStorageProvider::class, $addon);

        return $provider instanceof CloudStorageProvider ? $provider : null;
    }

    /**
     * path 规范化 —— 去首尾斜杠 / 拒绝路径穿越 / 控制字符。
     * ⚠️ path 会被拼到盘根下 → **`..` 必须拒**（否则能读到盘外）；只认裸 path（不带 `/storage/` 前缀）。
     */
    private function normalize(string $path): ?string
    {
        $path = trim($path);
        if ($path === '') {
            return null;
        }

        $path = trim(str_replace('\\', '/', $path), '/');
        if ($path === '' || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            return null;
        }

        foreach (explode('/', $path) as $seg) {
            if ($seg === '..' || $seg === '.') {
                return null;
            }
        }

        return $path;
    }
}
