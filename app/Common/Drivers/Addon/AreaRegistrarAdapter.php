<?php

namespace App\Common\Drivers\Addon;

use App\Common\Support\Area\AreaRegistry;
use LinkAdmin\AddonEngine\Contracts\AreaRegistrar;

/**
 * 插件引擎契约 → 框架**端注册表**的适配层：把插件在 `addon.json` 的 `areas` 段声明的端转写进 {@see AreaRegistry}。⚠️ **写进去之后框架各处都以它为准**：规则落哪张表、规则名首段（`guard`）、路径判端 / 语言分区 / 控制器命名空间、后台规则页的 guard 下拉。
 */
class AreaRegistrarAdapter implements AreaRegistrar
{
    public function registerArea(string $area, array $attrs): void
    {
        // ⚠️ 引擎字段与框架注册表同构（domain / guard / url_prefix / …），框架多两个（endpoints / login_route）→ 缺省值由注册表自己补
        AreaRegistry::register($area, $attrs);
    }
}
