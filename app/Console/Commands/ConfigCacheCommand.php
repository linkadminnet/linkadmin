<?php

namespace App\Console\Commands;

use App\Common\Services\Config\ConfigBaking;
use Illuminate\Foundation\Console\ConfigCacheCommand as BaseConfigCacheCommand;

/**
 * 覆写 Laravel 的 `config:cache` —— **烘焙期间禁止 DB 投影**。⚠️ **为什么**：Laravel 的 `config:cache` 会 boot 一个全新应用，那次 boot 里 DB 投影已跑过 → **DB 的值被冻进「文件默认值」**，运行期 DB 清空时旧值原地留存。
 * ⚠️ **不要声明 `#[AsCommand]`** —— 核心命令已在命令表里 → 带属性会塞进懒加载映射 → 覆盖不生效。
 */
class ConfigCacheCommand extends BaseConfigCacheCommand
{
    /**
     * 取一份「刚 boot 完」的配置 —— 烘焙期间禁掉 DB 投影。
     *
     * @return array
     */
    protected function getFreshConfiguration()
    {
        ConfigBaking::begin();

        try {
            return parent::getFreshConfiguration();
        } finally {
            ConfigBaking::end();
        }
    }
}
