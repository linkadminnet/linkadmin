<?php

namespace App\Common\Support\Storage;

use App\Common\Contracts\CloudStorageLayout;
use App\Common\Drivers\Addon\EngineContract;
use App\Common\Services\Addon\AddonConfigService;
use App\Common\Services\Storage\StorageDiskRegistry;
use App\Common\Support\Asset\CdnUrl;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * 附件磁盘解析 —— 把 `sys_attachment.disk` 解析成「Laravel 磁盘」或「云盘」。
 * ⚠️ 云盘磁盘标识 = 存储插件名（如 `xxx-storage`）→ 插件不注册 Laravel 磁盘时 `Storage::disk()` 必然抛；框架不硬编码插件名。
 *
 * @see StorageDiskRegistry
 */
class StorageDiskService
{
    /** 磁盘是不是真实的 Laravel 磁盘（`config/filesystems.disks` 里有）。 */
    public static function isLocalDisk(string $disk): bool
    {
        return $disk !== '' && config('filesystems.disks.'.$disk) !== null;
    }

    /** 磁盘是不是云盘（文件在对象存储里，由存储插件管）。 */
    public static function isCloudDisk(string $disk): bool
    {
        return self::registry()->isStorageAddon($disk);
    }

    /** 磁盘上文件的公网 URL —— 解析不出来返回 null（**不抛异常**）。 */
    public static function url(string $disk, string $path): ?string
    {
        if (self::isLocalDisk($disk)) {
            try {
                // ★ 本地**公开盘**上的文件 → CDN 域名（配了 CDN 且 'storage' 在 cdn.paths 里）
                $cdn = self::publicStorageCdnUrl($disk, $path);
                if ($cdn !== null) {
                    return $cdn;
                }

                // ⚠️ 本地盘的 path 可能带「强制本地」标记段（local/uploads/…）→ **物理上没有** → 剥掉
                return Storage::disk($disk)->url(StoragePath::diskPath($path));
            } catch (\Throwable $e) {
                // 磁盘配了却取不到 url（root 不存在等）→ 继续按云盘解析
            }
        }

        $base = self::cloudBaseUrl($disk);
        if ($base !== '') {
            return rtrim($base, '/').'/'.ltrim($path, '/');
        }

        return null;
    }

    /**
     * 本地公开盘上的文件 → CDN 绝对地址；不适用 → null（调用方回落站点地址）。
     * ⚠️ 两个条件都要满足：盘是公开盘（`visibility=public`）+ path 的类别段是公开类别（`uploads`）—— 私有 / 内部档不在 `public/storage` 下 → 永远不给 CDN 地址。
     */
    private static function publicStorageCdnUrl(string $disk, string $path): ?string
    {
        if ((string) config('filesystems.disks.'.$disk.'.visibility') !== 'public') {
            return null;
        }

        $publicDir = self::sanitizeDir((string) config('upload.public_dir', 'uploads'), 'uploads');
        if (StoragePath::category($path) !== $publicDir) {
            return null;
        }

        return CdnUrl::storageUrl(StoragePath::diskPath($path));
    }

    /**
     * 云盘的公网基址（不含尾部斜杠）—— 解析不出来返回空串；公网基址是厂商私有知识（{@see CloudStorageLayout::baseUrl()}）；插件停用（类不加载）→ 用它 `addon.json` 声明的规则降级。
     */
    public static function cloudBaseUrl(string $disk): string
    {
        $layout = self::layoutFor($disk);
        if ($layout !== null) {
            try {
                $base = trim((string) $layout->baseUrl(), '/');
                // ⚠️ 插件给的基址也要过校验 —— 插件自己的 `baseUrl()` 在「配置没填全」时可能吐出半截地址；半截 URL 比「没有地址」更糟（拼出来的每个图片地址都是坏链）。
                if ($base !== '' && self::isUsableBaseUrl($base)) {
                    return $base;
                }
            } catch (\Throwable $e) {
                // 取不到 → 走声明驱动的降级
            }
        }

        $spec = self::registry()->spec($disk);
        if ($spec === null) {
            return '';
        }

        $cfg = self::addonConfig($disk);

        foreach ((array) ($spec['base_keys'] ?? []) as $key) {
            $value = trim((string) ($cfg[$key] ?? ''));
            if ($value !== '' && self::isUsableBaseUrl($value)) {
                return rtrim($value, '/');
            }
        }

        $template = (string) ($spec['template'] ?? '');
        if ($template !== '') {
            // 模板占位符必须都填上**非空**值 —— 填出 `https://.qiniucs.com` 这种半截 URL 反而是错
            $missing = false;
            $filled = preg_replace_callback(
                '/\{([a-z0-9_]+)\}/i',
                function (array $m) use ($cfg, &$missing): string {
                    $value = trim((string) ($cfg[$m[1]] ?? ''));
                    if ($value === '') {
                        $missing = true;

                        return '';
                    }

                    return $value;
                },
                $template
            );

            if (! $missing && is_string($filled) && ! str_contains($filled, '{') && self::isUsableBaseUrl($filled)) {
                return rtrim($filled, '/');
            }
        }

        return '';
    }

    /**
     * 公网基址**能不能用** —— 协议必须是 http/https、主机名非空、且不能有空标签。
     * ⚠️ 空标签（`https://.cos.ap-chengdu.myqcloud.com`）= 配置没填全 → 拼出来的每个资源链接都是坏链且不报错 ⇒ 宁可判成「没有地址」。
     */
    private static function isUsableBaseUrl(string $url): bool
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return false;
        }

        $host = strtolower(trim((string) ($parts['host'] ?? '')));
        if ($host === '') {
            return false;
        }

        foreach (explode('.', $host) as $label) {
            if ($label === '') {
                return false;   // 空标签 = 半截主机名
            }
        }

        return true;
    }

    // ─────────────────────────── 站点当前用的存储插件 ───────────────────────────

    /**
     * 当前启用的存储插件名（`sys_setting.storage.active`）—— 没有则空串。
     * ⚠️ 读的是运行期设置（插件启停时由引擎写入），不是插件自己的 config 开关 —— 三个存储插件互斥，只能有一个是 active。
     */
    public static function activeStorageAddon(): string
    {
        // ⚠️ 必须兜住异常：`sys_setting` 表没迁移（全新安装 / 迁移未跑）时查询会抛 QueryException —— 上传是核心链路，不能因为一张设置表就 500。
        try {
            return trim((string) setting('storage.active', ''));
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * **云端 object key**（插件自己的布局规则）。
     * ⚠️ 入参是去掉本地目录名的相对路径（如 `2026/12/uuid.png`）：本地目录名归框架（`upload.*_dir`），云端前缀归插件。
     */
    public static function objectKeyFor(string $relativePath, bool $private): string
    {
        $layout = self::layoutFor(self::activeStorageAddon());
        if ($layout instanceof CloudStorageLayout) {
            try {
                return $layout->objectKey($relativePath, $private);
            } catch (\Throwable $e) {
                Log::warning('[storage-disk] 插件的 objectKey 规则失败，回落默认布局', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $relativePath;
    }

    /**
     * 某个存储插件的**布局实现**（{@see CloudStorageLayout}）—— 没有 → null。
     * ⚠️ 按插件名精确取（不取「胜出者」）：当前生效的是 OSS、附件却在 COS 上时，取胜出者会拿到 OSS 的厂商规则 → URL 指向错的域名。
     */
    public static function layoutFor(string $addon): ?CloudStorageLayout
    {
        if ($addon === '') {
            return null;
        }

        $layout = EngineContract::resolveFor(CloudStorageLayout::class, $addon);

        return $layout instanceof CloudStorageLayout ? $layout : null;
    }

    /**
     * 目录名清洗 —— 只放行「字母数字 / 下划线 / 连字符」与 `/` 分段。
     * ⚠️ 禁掉 `.` → `..`（路径穿越）与 `.hidden` 一起被拒。
     */
    public static function sanitizeDir(string $dir, string $fallback): string
    {
        $dir = trim(str_replace('\\', '/', $dir), '/');

        if ($dir === '') {
            return $fallback;
        }

        if (! preg_match('#^[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*$#', $dir)) {
            return $fallback;
        }

        return $dir;
    }

    /** 存储插件注册表（单例）。 */
    private static function registry(): StorageDiskRegistry
    {
        return app(StorageDiskRegistry::class);
    }

    /**
     * 存储插件的配置值 —— 运行时 config（插件启用时）优先，`sys_addon_config` 兜底（插件已停用）。
     * ⚠️ 停用插件拿不到运行时 config，但历史附件仍在云上 → 要从表里兜底读，否则附件管理里的老附件全变成「打不开」。
     */
    private static function addonConfig(string $addon): array
    {
        if ($addon === '') {
            return [];
        }

        $cfg = (array) addon_configs($addon);

        try {
            $raw = AddonConfigService::getAllRaw($addon);
        } catch (\Throwable $e) {
            $raw = [];   // 表还没迁移 / DB 不可用
        }

        foreach ($raw as $key => $value) {
            if (! isset($cfg[$key]) || $cfg[$key] === '' || $cfg[$key] === null) {
                $cfg[$key] = $value;
            }
        }

        return $cfg;
    }
}
