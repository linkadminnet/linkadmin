<?php

namespace App\Common\Services\Storage;

use App\Common\Support\Storage\StorageDiskService;
use LinkAdmin\AddonEngine\Engine\AddonManager;

/**
 * 存储插件的**磁盘注册表** —— 「磁盘标识 ↔ 存储插件」的唯一真相源。
 * ⚠️ **磁盘标识 = 存储插件名**（如 `xxx-storage`）—— 框架不发明短代号；插件身份由自己的 `addon.json` 声明。
 *
 * @see StorageDiskService
 */
final class StorageDiskRegistry
{
    /** 互斥组名 —— 声明了这个组的插件就是「存储提供方」。 */
    public const GROUP = 'storage';

    /** @var array<string, array{base_keys: array<int,string>, template: string|null}>|null */
    private ?array $specs = null;

    /**
     * 存储类插件名 → 磁盘声明（`addon.json` 的 `storage_disk` 段）。
     * ⚠️ **含已停用 / 已卸载的插件** —— 引擎 `addon:uninstall` 不删目录 → 历史附件仍能解析。
     */
    public function specs(): array
    {
        if ($this->specs !== null) {
            return $this->specs;
        }

        $out = [];
        foreach ($this->manifests() as $manifest) {
            if (! in_array(self::GROUP, (array) $manifest->exclusiveGroups, true)) {
                continue;
            }

            // ⚠️ `?? null` —— 引擎仓的 `storageDisk` 字段还没合进来时**不能报错**（跨仓锁步：框架 PR 可能先于引擎 PR 合并）
            $spec = $manifest->storageDisk ?? null;
            $out[$manifest->name] = [
                'base_keys' => (array) ($spec['base_keys'] ?? []),
                'template' => $spec['template'] ?? null,
            ];
        }

        return $this->specs = $out;
    }

    /** 这个名字是不是一个存储插件（= 一个云盘标识）。 */
    public function isStorageAddon(string $name): bool
    {
        return $name !== '' && array_key_exists($name, $this->specs());
    }

    /** 存储插件的磁盘声明（公有基址规则）—— 不是存储插件 → null。 */
    public function spec(string $name): ?array
    {
        return $this->specs()[$name] ?? null;
    }

    /** 注入固定的存储插件声明（**测试用**，不扫盘）。
     * ⚠️ 生产代码**不许**调 —— 声明的真源是插件自己的 `addon.json`。
     *
     * @param  array<string, array{base_keys?: array<int,string>, template?: string|null}>  $specs
     */
    public function fake(array $specs): void
    {
        $this->specs = $specs;
    }

    /** 磁盘上所有 addon 的 manifest（含已停用 / 已卸载）。 */
    private function manifests(): array
    {
        try {
            return app(AddonManager::class)->all()->all();
        } catch (\Throwable $e) {
            return [];   // 引擎不可用（安装期）→ 当作「没有存储插件」
        }
    }
}
