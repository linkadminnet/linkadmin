<?php

namespace App\Web\Support;

use App\Common\Support\ModuleNameResolver;
use App\Common\Support\PageConfig;
use Illuminate\View\Factory;

/** Blade 指令辅助类 —— emit web 模块 JS 启动片段（覆盖 core.js 的 URL 自动推导）；⚠️ core.js 的 `_detectModuleFromUrl()` 只认框架 mod 目录，业务 mod 在插件目录下 → 推导不出来，业务页必须显式写 @webModule。 */
class BladeDirectives
{
    /**
     * 写进 PageConfig（与 admin 端 @adminModule 一致）；⚠️ `@webModule('')`（空串）= **显式声明本页无模块** → core.js 的 boot() 不再按 URL 推导（错误页用）。
     *
     * @param  string  $name  模块名（相对名或绝对路径，见 resolveModuleName()）
     * @param  string  $action  action 名（默认 'index'）
     * @param  string|null  $addon  调用方所属插件名 —— 由视图命名空间解析（`addons-center::…` → `center`）
     */
    public static function webModule(Factory $factory, string $name, string $action = 'index', ?string $addon = null): void
    {
        $name = self::resolveModuleName($name, $addon);

        // ⚠️ 统一写进 PageConfig（页面级配置的单点装配器）—— setDefault =「先写的赢」；⚠️ 时序：本指令在子视图里执行 → 一定赶得上 layout head 里那一次输出
        PageConfig::instance()->setDefault('webModule', [
            'name' => $name,
            'action' => $action,
        ]);
    }

    /** 模块名解析 —— 委派给共用的 {@see ModuleNameResolver}（两端只有「端段」不同）；⚠️ 插件侧的相对名 = 插件 `public/web/mods/` 下的相对路径。 */
    protected static function resolveModuleName(string $name, ?string $addon): string
    {
        return ModuleNameResolver::resolve($name, $addon, 'web');
    }
}
