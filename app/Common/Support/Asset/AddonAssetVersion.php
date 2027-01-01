<?php

namespace App\Common\Support\Asset;

/**
 * 插件静态资源的版本号 —— **按 addon 分桶**，只扫那个 addon 的产物目录。
 * ⚠️ 不用 `AssetVersion`（全站一个值，插件资源不在它的扫描列表里）→ 改了插件的 CSS / JS，`?v=` 纹丝不动 → 浏览器继续用旧文件（静默失效）。
 */
class AddonAssetVersion
{
    /** 单次请求内的缓存：addon 名 → 版本号 */
    protected static array $cache = [];

    /** 扫描结果的缓存 TTL（秒）—— 与 AssetVersion 一致 */
    protected const SCAN_TTL = 300;

    /** 缓存 key 前缀 */
    protected const CACHE_PREFIX = 'addon_asset_version:v1:';

    /** 取某个 addon 的资源版本号（8 位 hex）。 */
    public static function get(string $addon): string
    {
        if (isset(self::$cache[$addon])) {
            return self::$cache[$addon];
        }

        $max = self::maxMtimeCached($addon);

        return self::$cache[$addon] = $max > 0
            ? substr(md5((string) $max), 0, 8)
            : substr(md5($addon), 0, 8);
    }

    /** 带 TTL 缓存的最大 mtime。 */
    protected static function maxMtimeCached(string $addon): int
    {
        return MtimeVersion::maxMtimeCached(
            self::CACHE_PREFIX.$addon,
            self::SCAN_TTL,
            self::scanDirs($addon),
            ['css', 'js']
        );
    }

    /** 某 addon 的产物目录（绝对路径）；prod 还没 publish → 退回源目录（dev 形态）。 */
    protected static function scanDirs(string $addon): array
    {
        $published = public_path('addons/'.$addon);

        if (is_dir($published)) {
            return [$published];
        }

        return [base_path('addons/'.$addon.'/public')];
    }

    /** 清掉单请求缓存（长驻进程 / 测试用）。 */
    public static function flushCache(): void
    {
        self::$cache = [];
    }
}
