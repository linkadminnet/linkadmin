<?php

namespace App\Common\Services\Addon;

use App\Common\Drivers\Addon\AddonManifestResolver;
use App\Common\Support\Asset\AddonAssetVersion;
use Illuminate\Http\Request;

/**
 * 插件**自有图标集**的解析与注入。⚠️ 框架图标字体是**全局子集** → 插件新增的 `ti ti-xxx` 不在子集里就**静默渲染成空白**；解法：插件放自己的 `public/icons/` 并在 `addon.json` 声明 `icons`。
 */
class AddonIcons
{
    /** 单次请求内的解析缓存（addon 名 → url|null） */
    protected static array $urlCache = [];

    /** 已注入过的 addon（避免同一个图标集被 push 多次） */
    protected static array $injected = [];

    /** 当前请求所属的 addon 名。 */
    public static function current(?Request $request = null): ?string
    {
        return AddonManifestResolver::current($request);
    }

    /** 某 addon 的图标集 CSS URL（没声明 icons / 没产物 → null）。 */
    public static function url(string $addon): ?string
    {
        if (array_key_exists($addon, self::$urlCache)) {
            return self::$urlCache[$addon];
        }

        $manifest = AddonManifestResolver::manifest($addon);

        // 声明了 icons 但没编出产物 → null（不引一个 404 的 link）
        if ($manifest === null || empty($manifest->icons['css'])) {
            return self::$urlCache[$addon] = null;
        }

        // 产物落位：public/addons/<name>/<icons.css>（相对 addon 的 public/）
        $relative = 'addons/'.$addon.'/'.$manifest->icons['css'];

        if (! is_file(public_path($relative))) {
            return self::$urlCache[$addon] = null;
        }

        return self::$urlCache[$addon] = asset($relative);
    }

    /**
     * 渲染某 addon 的 `<link>`（没有图标集 / 已注入过则空串）。⚠️ 内容**必须非空串** —— `startPush($stack, '')` 会 `ob_start()` 且没人 `stopPush()` → 泄漏一级输出缓冲 → 整页 DOM 顺序乱。
     */
    public static function renderFor(string $addon): string
    {
        if (isset(self::$injected[$addon])) {
            return '';
        }
        self::$injected[$addon] = true;

        $url = self::url($addon);

        if ($url === null) {
            return '';
        }

        return '<link rel="stylesheet" href="'.e($url).'?v='.e(AddonAssetVersion::get($addon)).'">';
    }
}
