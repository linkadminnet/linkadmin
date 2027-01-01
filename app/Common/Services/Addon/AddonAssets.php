<?php

namespace App\Common\Services\Addon;

use LinkAdmin\AddonEngine\Engine\AddonManager;
use LinkAdmin\AddonEngine\Engine\AddonManifest;

/**
 * 插件**通用前端资源**的解析与注入。
 * ⚠️ **编辑器插件不走这里** —— 由 `EditorRegistry` 出清单、前端 `resources/js/shared/widgets/editor.js` 按需加载（`js_files` 必须等 `js_libs` 就绪）。
 */
class AddonAssets
{
    /**
     * 已知 manifest 对象的资源清单；⚠️ 循环里**直接用 manifest 对象**走本方法 —— 按名字再解析一次是重复 IO。
     *
     * @return array{css_files: array<int,string>, js_libs: array<int,string>, js_files: array<int,string>}
     */
    public static function ofManifest(?AddonManifest $manifest): array
    {
        return self::normalize($manifest?->assets);
    }

    /** 全部**非编辑器**插件的资源标签（HTML）。 */
    public static function renderAll(): string
    {
        $html = '';
        $seen = [];

        foreach (self::enabledManifests() as $manifest) {
            if ($manifest->isEditor()) {
                continue;
            }

            foreach (self::ofManifest($manifest) as $key => $urls) {
                foreach ($urls as $url) {
                    $url = (string) $url;
                    if ($url === '' || isset($seen[$key][$url])) {
                        continue;
                    }
                    $seen[$key][$url] = true;

                    $html .= $key === 'css_files'
                        ? self::linkTag($url)
                        : self::scriptTag($url);
                }
            }
        }

        return $html;
    }

    /**
     * 已启用的插件 manifest（+ 标 `system: true` 的）。
     *
     * @return AddonManifest[]
     */
    protected static function enabledManifests(): array
    {
        try {
            $manager = app(AddonManager::class);
        } catch (\Throwable $e) {
            return [];
        }

        return $manager->enabled()->concat($manager->systemAddons())->values()->all();
    }

    /**
     * `assets` 段 → 三个恒定存在的列表。
     *
     * @param  array<string,mixed>|null  $assets
     * @return array{css_files: array<int,string>, js_libs: array<int,string>, js_files: array<int,string>}
     */
    protected static function normalize(?array $assets): array
    {
        $assets = $assets ?? [];

        return [
            'css_files' => array_values((array) ($assets['css_files'] ?? [])),
            'js_libs' => array_values((array) ($assets['js_libs'] ?? [])),
            'js_files' => array_values((array) ($assets['js_files'] ?? [])),
        ];
    }

    protected static function linkTag(string $url): string
    {
        return '<link rel="stylesheet" href="'.e(asset($url)).'" data-addon-asset="css">';
    }

    protected static function scriptTag(string $url): string
    {
        return '<script src="'.e(asset($url)).'" defer data-addon-asset="js"></script>';
    }
}
