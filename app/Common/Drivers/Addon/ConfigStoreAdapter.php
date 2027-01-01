<?php

namespace App\Common\Drivers\Addon;

use App\Common\Services\Addon\AddonConfigService;
use LinkAdmin\AddonEngine\Contracts\AddonConfigStore;

/** 插件引擎契约 → 框架插件配置存储（`sys_addon_config`）的适配层；投影器取到的「当前视图」与 `addon_config()` 同一条链。 */
class ConfigStoreAdapter implements AddonConfigStore
{
    public function mergedValues(string $addon): array
    {
        return AddonConfigService::mergedValues($addon);
    }

    public function getTypes(string $addon): array
    {
        return AddonConfigService::getTypes($addon);
    }

    public function seed(string $addon, array $fields, bool $force = false): int
    {
        return AddonConfigService::seed($addon, $fields, $force);
    }

    public function purge(string $addon): int
    {
        return AddonConfigService::purge($addon);
    }
}
