<?php

namespace App\Console\Commands;

use App\Admin\Services\CoreMenuService;
use App\Common\Support\Rbac\BuiltinRuleService;
use App\Common\Support\Rbac\FrameworkRuleTree;
use App\Common\Support\Rbac\RuleRegistrar;
use Illuminate\Console\Command;

/** 框架自己的规则 / 角色 / 用户组同步命令（`system:rbac-sync`）—— 只管 `config/rbac.php`；⚠️ 不能只留在 Seeder 里：安装向导的 RuleSeeder 只在首次安装跑一次 → 发版后新加的规则在存量库里永远不出现。 */
class RbacSyncCommand extends Command
{
    protected $signature = 'system:rbac-sync
        {--roles : 同时同步框架内置角色与内置用户组（默认不同步）}
        {--prune : 清理残留（指向不存在路由 / URL 的菜单行）}
        {--dry-run : 只报告，不写库}';

    protected $description = '同步框架规则树（config rbac.admin/web/api）与内置角色 / 内置用户组';

    public function handle(
        CoreMenuService $core,
        BuiltinRuleService $builtin,
    ): int {
        if ($this->option('dry-run')) {
            $this->line(sprintf(
                'dry-run：框架规则树 %d 条（admin / web / api 三个分区）· 不写库',
                count(app(FrameworkRuleTree::class)->nodes())
            ));

            if ($this->option('roles')) {
                $this->line(sprintf(
                    'dry-run：内置角色 %d 个 · 内置用户组 %d 个 · 不写库',
                    count((array) config('rbac.builtin_roles', [])),
                    count((array) config('rbac.builtin_groups', []))
                ));
            }

            return self::SUCCESS;
        }

        // ── 规则树（菜单 + 动作权限，一次写完；含孤儿菜单停用与缓存失效）─────
        $stats = $core->sync();
        $this->info(sprintf(
            '框架规则树同步完成：写入 %d 条，未变 %d 条，跳过 %d 条，失败 %d 条',
            $stats['written'],
            $stats['unchanged'],
            $stats['skipped'],
            $stats['failed']
        ));

        if (! empty($stats['parented'])) {
            $this->info(sprintf('  · 挂在父规则下：%d 条', $stats['parented']));
        }

        // ── 内置角色 / 内置用户组（可选）—— ⚠️ 放最后：先落规则再绑角色（内置角色的授权可能引用规则 id）
        // ⚠️ 内置角色的授权会被 config 覆盖 → 默认不跑（要跑显式加 `--roles`）
        if ($this->option('roles')) {
            $roleStats = $builtin->syncRoles();
            $this->info(sprintf(
                '内置角色同步完成：写入 %d 条，未变 %d 条，跳过 %d 条，失败 %d 条',
                $roleStats['written'],
                $roleStats['unchanged'],
                $roleStats['skipped'],
                $roleStats['failed']
            ));

            $groupStats = $builtin->syncGroups();
            $this->info(sprintf(
                '内置用户组同步完成：写入 %d 条，未变 %d 条，跳过 %d 条，失败 %d 条',
                $groupStats['written'],
                $groupStats['unchanged'],
                $groupStats['skipped'],
                $groupStats['failed']
            ));
        }

        // ── 残留菜单清理（可选）──────────────────────────────────────────────
        if ($this->option('prune')) {
            $pruned = $core->cleanupInvalidMenus();
            $this->info(sprintf(
                '残留菜单清理完成：停用 %d 条，保留 %d 条',
                $pruned['disabled'],
                $pruned['kept']
            ));
        }

        // ── 缓存失效 ── ⚠️ 三个 sync 写的是 Common 模型（无 booted 钩子）→ 授权 / 启用规则名集合缓存不会自己失效
        app(RuleRegistrar::class)->forgetCache();

        if ($stats['failed'] > 0) {
            $this->warn('有失败项 —— 看 storage/logs/ 目录下的日志里的 [core-menu] / [builtin-rule] 警告。');
        }

        return self::SUCCESS;
    }
}
