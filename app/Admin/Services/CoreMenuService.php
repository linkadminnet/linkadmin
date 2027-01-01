<?php

namespace App\Admin\Services;

use App\Common\Models\AdminRule;
use App\Common\Services\Menu\AdminMenuTreeService;
use App\Common\Support\Rbac\BuiltinRuleService;
use App\Common\Support\Rbac\FrameworkRuleTree;
use App\Common\Support\Rbac\RuleNaming;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/**
 * 核心后台菜单同步器 —— 框架规则树 → `sys_admin_rule`。⚠️ **框架菜单与动作权限已合为一棵树** —— 本类不再单独遍历菜单配置，也不需要「先写规则、事后回填 parent_id」两段式。
 */
class CoreMenuService
{
    /**
     * 同步框架规则树到 `sys_admin_rule`，并做菜单侧收尾。返回 {written,unchanged,skipped,failed,parented} 统计。
     */
    public function sync(): array
    {
        // ⚠️ 规则与菜单同树 ⇒ 只需一次调用（分两次写、再事后补 parent_id 的话，中间断一次就散架）。
        $stats = app(BuiltinRuleService::class)->syncRules();

        if ($stats['written'] === 0 && $stats['unchanged'] === 0 && $stats['failed'] === 0) {
            // 规则树为空（表未迁移 / 配置缺失）→ 不做任何清理，避免误伤。
            return $stats + ['parented' => 0];
        }

        // 「挂在父下的条数」—— 树里**有父节点**的节点数（= 写到 parent_id 的条数）。
        $stats['parented'] = $this->parentedCount();

        $now = now();

        $this->cleanupOrphans($now, $stats);

        // 同步完必须让菜单树缓存失效（否则用户最长 60 秒看不到新菜单）。
        try {
            app(AdminMenuTreeService::class)->flushCache();
        } catch (\Throwable $e) {
        }

        return $stats;
    }

    /** 规则树里「挂在父下」的节点数（= 写进了 parent_id 的条数）。 */
    protected function parentedCount(): int
    {
        $count = 0;

        foreach (app(FrameworkRuleTree::class)->nodes() as $node) {
            $parent = $node['parent'] ?? null;
            if (is_string($parent) && $parent !== '') {
                $count++;
            }
        }

        return $count;
    }

    /**
     * 清理「配置里已删、DB 里还在」的孤儿核心菜单（停用，不物理删）。⚠️ 别再改回 `like 'admin.menu.%'` —— 新命名下那条 LIKE **一条都匹配不到** → 孤儿清理静默失效。
     */
    protected function cleanupOrphans(mixed $now, array &$stats): void
    {
        // ⚠️ 白名单 = **规则树里的菜单节点名**（菜单与权限同树 ⇒ 一份就够）。
        $validNames = app(FrameworkRuleTree::class)->menuNames();

        if ($validNames === []) {
            return;   // 配置为空时不做任何清理，避免误伤
        }

        try {
            AdminRule::query()
                // ⚠️ 排除**插件规则**（`<端>.addon.<插件>.<路径>`）—— `addon.%` 匹配不到 → 会把插件菜单当框架孤儿**批量停用**（侧栏整片消失，零报错）；⚠️ **必须是 NOT(...)**，写成 `where(OR ...)` 语义就反了。
                ->whereNot(function ($q) {
                    foreach (RuleNaming::addonNamePatterns() as $pattern) {
                        $q->orWhere('name', 'like', $pattern);
                    }
                })
                ->where('is_menu', 1)
                ->whereNotIn('name', $validNames)
                ->update(['status' => 0, 'updated_at' => $now]);
        } catch (\Throwable $e) {
            Log::warning('[core-menu] orphan cleanup failed: '.$e->getMessage());
        }
    }

    /**
     * 清理「指向不存在路由 / URL、且没有任何子菜单」的菜单行（**停用，不物理删**）。⚠️ **只停用不删** —— 路由可能是被某个暂时停用的插件带进来的，删掉就再也回不来了。
     *
     * @return array{disabled:int,kept:int}
     */
    public function cleanupInvalidMenus(): array
    {
        $stats = ['disabled' => 0, 'kept' => 0];

        try {
            $rows = AdminRule::query()->where('is_menu', 1)->get(['id', 'menu_route', 'menu_url']);
        } catch (\Throwable $e) {
            Log::warning('[core-menu] invalid menu scan failed: '.$e->getMessage());

            return $stats;
        }

        $now = now();

        foreach ($rows as $row) {
            $route = trim((string) ($row->menu_route ?? ''));
            $url = trim((string) ($row->menu_url ?? ''));

            if (($route !== '' && Route::has($route)) || $url !== '') {
                $stats['kept']++;

                continue;
            }

            $hasChild = AdminRule::query()
                ->where('parent_id', $row->id)
                ->where('is_menu', 1)
                ->where('status', 1)
                ->exists();

            if ($hasChild) {
                $stats['kept']++;

                continue;
            }

            AdminRule::query()->where('id', $row->id)->update(['status' => 0, 'updated_at' => $now]);
            $stats['disabled']++;
        }

        return $stats;
    }
}
