<?php

namespace App\Common\Support\Asset;

/**
 * Cache-busting 版本号统一生成器；用法 `<script src="{{ asset('...') }}?v=@assetVersion"></script>`。
 * 一律用**文件 mtime 指纹**（扫描结果带 300s TTL 缓存）→ 改文件后下次请求立即破缓存。
 */
class AssetVersion
{
    private static ?string $cached = null;

    /**
     * 生产环境扫描的 JS 根目录 —— **必须与真实 JS 落位保持一致**。
     * ⚠️ 目录不存在 → max 恒为 0 → 退化成 md5(time()) → 每个请求都换 → CDN 永远 miss。
     */
    private const SCAN_DIRS = [
        'static/admin/mods',   // admin 业务 mod
        'static/web/mods',     // web 业务 mod
        'static/web/lib',      // web 端共用 JS 库（认证页交互 auth-ui.js）
        'static/ext',          // 第三方 vendored（preline / jquery / tabulator / tabler …）
    ];

    /** 扫描结果的缓存 key。 */
    private const SCAN_CACHE_KEY = 'asset_version:scan:v1';

    /**
     * 扫描结果缓存 TTL（秒）—— `self::$cached` 是进程级 static（php-fpm 每请求一个新进程），生产环境每请求都要重走目录树。
     * 改了 JS 最多 5 分钟后版本号才变；发版跑一次 `php artisan optimize:clear` 立即生效。
     */
    private const SCAN_CACHE_TTL = 300;

    /** 8 位 hex cache-busting 参数。 */
    public static function get(): string
    {
        if (self::$cached !== null) {
            return self::$cached;
        }

        // ⚠️ 不分环境，一律用 mtime 指纹 —— 原来非生产走 `md5(microtime())` → 每次页面加载资源 URL 都变 → 浏览器把全部 JS / CSS 重下一遍。
        $max = self::maxJsMtimeCached();

        return self::$cached = $max > 0
            ? substr(md5((string) $max), 0, 8)
            : substr(md5((string) time()), 0, 8);
    }

    /** 带 TTL 缓存的最大 mtime —— 扫描机制在 `App\Common\Support\Asset\MtimeVersion`。 */
    protected static function maxJsMtimeCached(): int
    {
        return MtimeVersion::maxMtimeCached(
            self::SCAN_CACHE_KEY,
            self::SCAN_CACHE_TTL,
            self::scanDirs(),
            ['js']
        );
    }

    /** 扫描目录列表（绝对路径）。 */
    protected static function scanDirs(): array
    {
        return array_map(fn ($rel) => public_path($rel), self::SCAN_DIRS);
    }

    /**
     * Vite 产物的内容哈希 —— manifest.json 的 `__buildHash`（进程内缓存）。
     * 用途：① 固定名模式下入口产物的 `?v=`；② web 整页缓存 key（产物一重编，缓存里的旧 HTML 还指着旧文件名）。
     */
    public static function viteBuildHash(): string
    {
        static $hash = null;

        if ($hash !== null) {
            return $hash;
        }

        $path = public_path('static/build/manifest.json');

        if (! is_file($path)) {
            return $hash = '';
        }

        $manifest = json_decode((string) file_get_contents($path), true);

        return $hash = is_array($manifest) ? (string) ($manifest['__buildHash'] ?? '') : '';
    }
}
