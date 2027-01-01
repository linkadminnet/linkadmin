<?php

namespace App\Common\Support\Asset;

use Illuminate\Support\Facades\Cache;

/**
 * 「目录里这些扩展名的文件，最大 mtime 是多少」—— cache-busting 版本号的**共同机制**；⚠️ 抽出来是因为框架里写了两遍：`AssetVersion`（全站 .js）与 `AddonAssetVersion`（按 addon）。
 */
class MtimeVersion
{
    /** 递归取若干目录里、指定扩展名文件的**最大 mtime**（目录不存在返 0）。
     * @param  array<int,string>  $dirs  绝对路径
     * @param  array<int,string>  $extensions  扩展名（小写，不带点）
     */
    public static function maxMtime(array $dirs, array $extensions): int
    {
        $max = 0;

        foreach ($dirs as $dir) {
            $max = max($max, self::scanDir($dir, $extensions));
        }

        return $max;
    }

    /** 同上，但带 **TTL 缓存**（cache 不可用时直接扫，不影响功能）。
     * @param  string  $cacheKey  缓存 key（**粒度由调用方定** —— 全站 / 按 addon …）
     * @param  int  $ttl  缓存秒数
     */
    public static function maxMtimeCached(string $cacheKey, int $ttl, array $dirs, array $extensions): int
    {
        try {
            return (int) Cache::remember(
                $cacheKey,
                $ttl,
                fn () => self::maxMtime($dirs, $extensions)
            );
        } catch (\Throwable $e) {
            // cache 不可用（fresh install / DB 断）→ 直接扫
            return self::maxMtime($dirs, $extensions);
        }
    }

    /** 递归扫一个目录，取指定扩展名文件的最大 mtime（目录不存在返 0）。 */
    protected static function scanDir(string $dir, array $extensions): int
    {
        if (! is_dir($dir)) {
            return 0;
        }

        $extensions = array_map('strtolower', $extensions);
        $max = 0;

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($it as $file) {
            if (! $file->isFile()) {
                continue;
            }
            if (! in_array(strtolower($file->getExtension()), $extensions, true)) {
                continue;
            }
            $mt = @filemtime($file->getPathname());
            if ($mt && $mt > $max) {
                $max = $mt;
            }
        }

        return $max;
    }
}
