<?php

namespace App\Common\Drivers\Addon;

use App\Common\Services\Editor\EditorConfig;
use App\Common\Services\Editor\EditorRegistry;
use LinkAdmin\AddonEngine\Contracts\AddonEditorRegistrar;

/**
 * 插件引擎契约 → 框架编辑器注册表的适配层。⚠️ 编辑器的初始化参数**不在** addon.json 里 —— 它在插件自己的 `config.php`（`options` 字段，类型 `json`），管理员可在后台「插件配置」里改。
 */
class EditorRegistrarAdapter implements AddonEditorRegistrar
{
    public function __construct(
        protected readonly EditorRegistry $registry,
    ) {}

    public function register(string $addonName, array $assets): void
    {
        $this->registry->register(EditorConfig::make(
            $addonName,
            $assets,
            $this->optionsOf($addonName),
        ));
    }

    /**
     * 编辑器的初始化参数 —— 来自插件的 `config.php` 的 `options` 字段。⚠️ 值可能还是 JSON 字符串（表里的原始值没被 overlay 成数组时）→ 这里兜底解一次，解不出就当空配置。
     */
    private function optionsOf(string $addonName): array
    {
        $raw = addon_config($addonName, 'options', []);

        if (is_array($raw)) {
            return $raw;
        }

        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : [];
    }
}
