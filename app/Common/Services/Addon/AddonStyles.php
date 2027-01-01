<?php

namespace App\Common\Services\Addon;

use App\Common\Drivers\Addon\AddonManifestResolver;
use App\Common\Support\Asset\AddonAssetVersion;
use Illuminate\Http\Request;

/**
 * 插件样式的解析与注入（资源分层）。
 * 框架 CSS 用「`source(none)` + 显式白名单」→ 插件视图不进框架产物，由插件自己编。
 */
class AddonStyles
{
    /** 单次请求内的解析缓存（addon 名 → url|null） */
    protected static array $urlCache = [];

    /** 单次请求内的产物文件名缓存（addon|area → 文件名|null） */
    protected static array $fileCache = [];

    /** 当前请求所属的 addon 名。 */
    public static function current(?Request $request = null): ?string
    {
        return AddonManifestResolver::current($request);
    }

    /** 当前请求所属的 area（admin / web / api）。 */
    public static function currentArea(?Request $request = null): ?string
    {
        return AddonManifestResolver::currentArea($request);
    }

    /** 某 addon 在某 area 的 CSS URL（没有产物 / 没声明 styles → null）。 */
    public static function url(string $addon, string $area): ?string
    {
        $key = $addon.'|'.$area;
        if (array_key_exists($key, self::$urlCache)) {
            return self::$urlCache[$key];
        }

        $manifest = AddonManifestResolver::manifest($addon);

        // 声明了 styles 但没编出产物 → 返回 null（不引一个 404 的 link）
        if ($manifest === null || ! isset($manifest->styles[$area])) {
            return self::$urlCache[$key] = null;
        }

        $file = self::artifactFile($addon, $area);

        if ($file === null) {
            return self::$urlCache[$key] = null;
        }

        return self::$urlCache[$key] = asset("addons/{$addon}/{$area}/css/{$file}");
    }

    /**
     * 解析某 addon 某 area 的**真实产物文件名**。
     * ⚠️ 产物文件名带 content hash（构建期才定）→ 只能运行时解析：manifest.json → 固定 `app.css` → glob 取最新。
     */
    protected static function artifactFile(string $addon, string $area): ?string
    {
        $key = $addon.'|'.$area;

        if (array_key_exists($key, self::$fileCache)) {
            return self::$fileCache[$key];
        }

        $dir = public_path("addons/{$addon}/{$area}/css");

        if (! is_dir($dir)) {
            return self::$fileCache[$key] = null;
        }

        $manifestPath = $dir.'/manifest.json';

        if (is_file($manifestPath)) {
            $data = json_decode((string) @file_get_contents($manifestPath), true);

            if (is_array($data) && isset($data['app.css']) && is_string($data['app.css'])) {
                $file = $data['app.css'];

                return self::$fileCache[$key] = (is_file($dir.'/'.$file) ? $file : null);
            }
        }

        if (is_file($dir.'/app.css')) {
            return self::$fileCache[$key] = 'app.css';
        }

        // ③ glob 兜底（带 hash 但清单缺失）
        $hits = glob($dir.'/app-*.css') ?: [];

        if (! $hits) {
            return self::$fileCache[$key] = null;
        }

        // 多个 → 取最新的那个
        usort($hits, fn ($a, $b) => filemtime($b) <=> filemtime($a));

        return self::$fileCache[$key] = basename($hits[0]);
    }

    /** 已注入过的 addon（避免同一个插件的 CSS 被 push 多次 —— 一个页面会渲染多个插件视图）。 */
    protected static array $injected = [];

    /**
     * 渲染某 addon 某 area 的 `<link>`（没有产物 / 已注入过则空串）。
     * ⚠️ **不依赖路由归属** —— 按传入的 addon/area 解析（框架路由转发到插件 controller 的场景）。
     */
    public static function renderFor(string $addon, string $area): string
    {
        $key = $addon.'|'.$area;
        if (isset(self::$injected[$key])) {
            return '';
        }
        self::$injected[$key] = true;

        $url = self::url($addon, $area);

        if ($url === null) {
            return '';
        }

        return '<link rel="stylesheet" href="'.e($url).'?v='.e(AddonAssetVersion::get($addon)).'">';
    }
}
