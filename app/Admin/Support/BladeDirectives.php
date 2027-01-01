<?php

namespace App\Admin\Support;

use App\Common\Support\ModuleNameResolver;
use App\Common\Support\PageConfig;

/**
 * admin 端 Blade 指令 helper —— emit 模块 JS 启动片段；⚠️ 每个内容页都要显式写这条指令，如 `@adminModule('system/operation-log', 'index')`。
 */
class BladeDirectives
{
    /**
     * @param  string  $name  模块名（相对名或绝对路径）
     * @param  string  $action  action 名（默认 `index`）
     * @param  string|null  $addon  调用方所属插件名 —— 由视图命名空间解析（`addons-demo::…` → `demo`）；null = 框架视图
     */
    public static function adminModule(string $name, string $action = 'index', ?string $addon = null): string
    {
        $name = self::resolveModuleName($name, $addon);

        // ⚠️ 统一写进 PageConfig（页面级配置的单点装配器）；setDefault =「先写的赢」，本指令在子视图里执行 → 赶得上 layout head 的那次输出。
        PageConfig::instance()->setDefault('adminModule', [
            'name' => $name,
            'action' => $action,
        ]);

        return '';
    }

    /**
     * 模块名解析 —— 委派给 {@see ModuleNameResolver}；⚠️ 插件侧的相对名 = 插件 `public/admin/mods/` 下的相对路径。
     */
    protected static function resolveModuleName(string $name, ?string $addon): string
    {
        return ModuleNameResolver::resolve($name, $addon, 'admin');
    }
}
