<?php

namespace App\Common\Support\Asset;

use Illuminate\Support\Facades\Cache;

/**
 * Tabler 图标资源（子集版）的路径解析；⚠️ 代价：白名单外的图标渲染成空白 → 后台图标输入框必须配 `TablerIconRule` 校验，把「静默空白」变成「保存时报错」。
 */
class TablerIcons
{
    /** manifest 缓存（一次请求只读一次） */
    protected static ?array $manifest = null;

    /** 图标名集合缓存（`names()` 的结果）—— 按 manifest 派生，manifest 不变就不变。 */
    protected static ?array $names = null;

    /** 读 `resources/css/tabler-icons.json`。
     * @return array{version?:string,source?:string,css?:string,font?:string,icons?:array<string,int>}
     */
    public static function manifest(): array
    {
        if (self::$manifest !== null) {
            return self::$manifest;
        }

        $path = resource_path('css/tabler-icons.json');

        // ⚠️ 共享缓存 + mtime 做 key —— 每请求只做一次 `filemtime`，而重建图标子集 → mtime 变 → key 变 → 立刻取到新清单（不会拿着旧文件名去 404）。
        $mtime = is_file($path) ? (int) filemtime($path) : 0;
        $key = 'tabler-icons:manifest:v1:'.$mtime;

        try {
            $data = Cache::remember($key, (int) config('app.cache_ttl.rbac', 300), function () use ($path) {
                return (is_file($path))
                    ? (array) json_decode((string) file_get_contents($path), true)
                    : [];
            });
        } catch (\Throwable $e) {
            $data = (is_file($path))
                ? (array) json_decode((string) file_get_contents($path), true)
                : [];
        }

        return self::$manifest = is_array($data) ? $data : [];
    }

    /** 框架**固定图标集**里的图标名（小写）；⚠️ 插件的**菜单**图标必须在这个范围里 —— 菜单在后台壳页渲染，只加载框架这一份字体。
     *
     * @return array<string,bool>
     */
    public static function names(): array
    {
        // ⚠️ 记忆化 —— `has()` 每个菜单节点调一次，不缓存就是「每个节点重建一遍整张图标表」。
        if (self::$names !== null) {
            return self::$names;
        }

        $out = [];

        foreach ((array) (self::manifest()['icons'] ?? []) as $name => $_) {
            $out[strtolower((string) $name)] = true;
        }

        return self::$names = $out;
    }

    /** 这个图标名在框架固定图标集里吗？ */
    public static function has(string $name): bool
    {
        return isset(self::names()[strtolower(trim($name))]);
    }

    /** 子集 CSS 的 URL。manifest 缺失时**回落到完整版** —— 宁可大一点，也不能没有图标。 */
    public static function cssUrl(): string
    {
        $css = (string) (self::manifest()['css'] ?? '');

        if ($css === '') {
            return asset('static/ext/tabler/tabler-icons.min.css');
        }

        // ⚠️ CSS 文件名自带**内容哈希** → 内容变即 URL 变，浏览器 / CDN 自动失效，不需要再挂 `?v=`。
        return asset('static/icons/'.$css);
    }

    /** 子集字体的 URL；⚠️ 必须与 CSS 里 `@font-face` 的 `url()` 逐字一致 —— 不一致浏览器就用不上 preload，等于白预加载一次。
     */
    public static function fontUrl(): string
    {
        $font = (string) (self::manifest()['font'] ?? '');

        if ($font === '') {
            return asset('static/ext/tabler/fonts/tabler-icons.woff2?v3.49.0');
        }

        return asset('static/icons/'.$font);
    }
}
