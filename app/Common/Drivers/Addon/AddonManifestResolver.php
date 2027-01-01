<?php

namespace App\Common\Drivers\Addon;

use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use LinkAdmin\AddonEngine\Engine\AddonContext;
use LinkAdmin\AddonEngine\Engine\AddonManager;
use LinkAdmin\AddonEngine\Engine\AddonManifest;

/**
 * 插件 manifest / 请求归属的**唯一解析入口**。
 * ⚠️ 两边口径必须一致：漏了 `system: true` 的插件，它的样式 / 图标段永远解析不到（静默失效，页面不报错只是没样式）。
 */
class AddonManifestResolver
{
    /** 当前请求所属的 addon 名（引擎的 `AddonContext` 中间件写进 request attribute）。 */
    public static function current(?Request $request = null): ?string
    {
        $request ??= request();

        $name = $request->attributes->get(AddonContext::ATTR_NAME);

        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * 从**视图名**解析所属 addon（`addons-demo::admin.article.form` → `demo`）。
     * ⚠️ **按视图命名空间**判归属，不按路由 —— 框架路由可以转发到插件 controller。
     */
    public static function fromViewName(?string $viewName): ?string
    {
        if (! is_string($viewName) || ! str_contains($viewName, '::')) {
            return null;
        }

        $namespace = strstr($viewName, '::', true);

        if (! str_starts_with($namespace, 'addons-')) {
            return null;
        }

        $addon = substr($namespace, strlen('addons-'));

        return $addon !== '' ? $addon : null;
    }

    /** 当前请求所属的 area（admin / web / api）。 */
    public static function currentArea(?Request $request = null): ?string
    {
        $request ??= request();

        $area = $request->attributes->get(AddonContext::ATTR_AREA);

        return is_string($area) && $area !== '' ? $area : null;
    }

    /**
     * 取某 addon 的 manifest（**已启用**的 + 标 `system: true` 的）。
     * ⚠️ 标 `"system": true` 的 addon（install 向导）**永远装载**，绕开 `sys_addon` 表。
     */
    public static function manifest(string $addon): ?AddonManifest
    {
        try {
            $manager = app(AddonManager::class);
        } catch (\Throwable $e) {
            return null;
        }

        /** @var Collection<int,AddonManifest> $all */
        $all = $manager->enabled();
        $all = $all->merge($manager->systemAddons());

        foreach ($all as $manifest) {
            if ($manifest->name === $addon) {
                return $manifest;
            }
        }

        return null;
    }

    /**
     * 某 addon 声明的**互斥组**（`addon.json` 的 `exclusive_groups` 段，可声明多个）。
     * ⚠️ 直接读磁盘上的 addon.json，不走 `manifest()` —— 插件已被禁用时不在启用名单里，从 `enabled()` 取会拿不到。
     *
     * @return array<int,string> 组名列表（没有声明 → 空数组）
     */
    public static function exclusiveGroups(string $addon): array
    {
        $manifestPath = base_path('addons/'.$addon.'/addon.json');

        if (! is_file($manifestPath)) {
            return [];
        }

        $manifest = json_decode((string) @file_get_contents($manifestPath), true);

        if (! is_array($manifest)) {
            return [];
        }

        $groups = $manifest['exclusive_groups'] ?? [];

        if (is_string($groups)) {
            $groups = [$groups];
        }

        if (! is_array($groups)) {
            return [];
        }

        return array_values(array_filter(array_map('strval', $groups), fn ($g) => $g !== ''));
    }
}
