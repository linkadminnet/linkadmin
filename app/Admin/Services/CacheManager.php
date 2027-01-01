<?php

namespace App\Admin\Services;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;
use LinkAdmin\AddonEngine\Events\CacheCleared;

/**
 * 后台「清除缓存」能力（顶栏按钮下拉用）；⚠️ 命令可能不存在 → 不报错，返回一条人话提示（先看已注册命令表）；⚠️ **逐条命令跑、逐条判退出码** —— `optimize:clear` 的退出码恒 0（内部 `callSilently` 吞掉子命令失败）→ 直接用它会「界面说清干净了、实际没清」。
 */
class CacheManager
{
    /** 可清除的缓存类型：key = 前端标识，label = 显示名，desc = 副标题，commands = artisan 命令，danger = 是否标红；⚠️ **label / desc / message 存英文原文**（const 里不能调 `__()`）—— 展示时统一过 `__()`。 */
    protected const TYPES = [
        'app' => [
            'label' => 'admin.setting.application_data_cache',
            'desc' => 'admin.setting.cache_business_scope_hint',
            'commands' => ['cache:clear'],
        ],
        'config' => [
            'label' => 'admin.setting.configuration_cache',
            'desc' => 'admin.setting.clear_one_editing_env',
            'commands' => ['config:clear'],
        ],
        'route' => [
            'label' => 'admin.setting.route_cache',
            'desc' => 'admin.setting.clear_adding_changing_routes',
            'commands' => ['route:clear'],
        ],
        'view' => [
            'label' => 'admin.setting.view_cache',
            'desc' => 'admin.setting.clear_editing_blade_templates',
            'commands' => ['view:clear'],
        ],
        'page' => [
            'label' => 'admin.setting.full_page_cache',
            'desc' => 'admin.setting.web_full_page_cache_only_applies_guests',
            'commands' => ['system:pagecache-flush'],
        ],
        'all' => [
            'label' => 'admin.setting.clear_all',
            'desc' => 'admin.setting.clear_all_caches',
            // ⚠️ 不用 `optimize:clear` —— 它的退出码恒 0（子命令失败被吞）→ 清没清干净看不出来。
            'commands' => [
                'config:clear', 'cache:clear', 'clear-compiled', 'event:clear',
                'route:clear', 'view:clear', 'system:pagecache-flush',
            ],
            'include_optimize_clear' => true,
            'message' => 'admin.setting.all_caches_cleared',
            'danger' => true,
        ],
    ];

    /** 下拉用的类型清单（label / desc / commands / danger）。 */
    public function types(): array
    {
        $out = [];
        foreach (self::TYPES as $key => $def) {
            $out[$key] = [
                'label' => __($def['label']),
                'desc' => __($def['desc']),
                'commands' => $this->commandsFor($def),
                'danger' => (bool) ($def['danger'] ?? false),
            ];
        }

        return $out;
    }

    /** 清某一类缓存。类型不在白名单里（前端传了脏数据）抛 \InvalidArgumentException。 */
    public function clear(string $type): array
    {
        if (! isset(self::TYPES[$type])) {
            throw new \InvalidArgumentException(__('admin.setting.unknown_cache_type_type', ['type' => $type]));
        }

        $def = self::TYPES[$type];
        $commands = $this->commandsFor($def);
        $label = __($def['label']);

        $registered = $this->registeredCommands();
        $failed = [];

        foreach ($commands as $command) {
            // 命令不存在（对应插件被 disable / 卸载）→ 不 500，记一条人话原因
            if (! isset($registered[$command])) {
                $failed[] = __('admin.setting.command_command_exist_plugin_enabled', [
                    'command' => $command,
                ]);

                continue;
            }

            $exit = Artisan::call($command);

            if ($exit !== 0) {
                $failed[] = __('admin.setting.command_command_exited_code_code', [
                    'command' => $command,
                    'code' => $exit,
                ]);
            }
        }

        if ($failed !== []) {
            return [
                'ok' => false,
                'type' => $type,
                'commands' => $commands,
                'failed' => $failed,
                'message' => __('admin.setting.failed_clear_label_reasons', [
                    'label' => $label,
                    'reasons' => implode('; ', $failed),
                ]),
            ];
        }

        // 缓存已清 → 派发事件（插件据此重建自己的缓存）；⚠️ **失败分支不派发** —— 缓存没清干净时让插件重建 = 重建出一份基于旧缓存的新缓存；⚠️ 派发点在**命令都跑完之后**；监听器抛异常不该让「清缓存」变成失败 → 整段 try/catch。
        try {
            event(new CacheCleared('admin', null, $commands));
        } catch (\Throwable $e) {
            // 静默：监听方挂了不该让「清缓存」变成失败
        }

        return [
            'ok' => true,
            'type' => $type,
            'commands' => $commands,
            'failed' => [],
            'message' => __($def['message'] ?? 'admin.setting.cleared_label', ['label' => $label]),
        ];
    }

    /**
     * 这一类型要跑的命令清单。⚠️ 「全部」额外带上插件用 `ServiceProvider::optimizeClear()` 注册的命令 —— 与 `optimize:clear` 同口径。
     */
    protected function commandsFor(array $def): array
    {
        $commands = $def['commands'] ?? [];

        if (! empty($def['include_optimize_clear'])) {
            $commands = array_merge($commands, array_values(ServiceProvider::$optimizeClearCommands));
        }

        return array_values(array_unique($commands));
    }

    /**
     * 已注册的命令名 → true（**一次取** —— `$kernel->all()` 会触发插件命令的目录扫描，别在循环里反复调）。⚠️ 不能用 `Artisan::call()` 的返回值判断命令是否存在 —— 命令不存在时它抛 `CommandNotFoundException`。
     */
    protected function registeredCommands(): array
    {
        $kernel = app(Kernel::class);

        return array_fill_keys(array_keys($kernel->all()), true);
    }
}
