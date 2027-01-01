<?php

namespace App\Common\Support;

/**
 * Blade 模块指令（`@adminModule` / `@webModule`）的模块名解析 —— 两端共用，只有「端段」不同；⚠️ 相对名按「调用方是谁」分流；绝对路径 / 完整 URL 原样透传。
 */
final class ModuleNameResolver
{
    /**
     * @param  string  $name  模块名（相对名或绝对路径）
     * @param  string|null  $addon  调用方所属插件名；null / 空串 = 框架视图
     * @param  string  $segment  端段（`admin` / `web`）—— 插件侧的相对名落在插件 `public/<段>/mods/` 下
     */
    public static function resolve(string $name, ?string $addon, string $segment): string
    {
        $name = trim($name);

        if ($name === '') {
            return $name;
        }

        if (str_starts_with($name, '/') || preg_match('#^https?://#i', $name)) {
            return $name;
        }

        if ($addon !== null && $addon !== '') {
            return '/addons/'.$addon.'/'.$segment.'/mods/'.ltrim($name, '/');
        }

        return $name;
    }
}
