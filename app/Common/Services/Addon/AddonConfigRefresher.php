<?php

namespace App\Common\Services\Addon;

use App\Common\Services\Config\SettingsProjector;
use App\Common\Services\Config\SettingsService;
use Illuminate\Support\Facades\Log;

/**
 * 「刷新插件 / 站点配置」—— 给 **CLI 维护命令**在开跑前用。⚠️ **为什么需要**：系统设置是 boot 期投影进 `config()` 的 → CLI 进程读到的是旧值。
 */
class AddonConfigRefresher
{
    /** 刷新插件配置 + 系统设置（幂等；任何一步失败都不抛 —— 刷新失败只是「可能读到旧值」）。 */
    public function refresh(): void
    {
        // ① 插件配置快照（数据源）—— 投影器现取时读它
        AddonConfigService::refreshSnapshot();

        // ② 系统设置（sys_setting → config()）—— 同样 1800s TTL
        try {
            SettingsService::flush();

            // ⚠️ **清完快照要重新投影** —— 只 flush 不重投影 → CLI 进程里读到的还是旧值。
            app(SettingsProjector::class)->apply();
        } catch (\Throwable $e) {
            Log::warning('[addon-config] 刷新系统设置缓存失败：'.$e->getMessage());
        }
    }
}
