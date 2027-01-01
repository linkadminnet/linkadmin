<?php

namespace App\Common\Support\Rbac;

use App\Common\Services\Menu\AdminMenuTreeService;
use App\Common\Services\Rbac\RuleOwnerService;
use App\Common\Support\TreeLabels;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * 规则树构建器 —— 「权限规则列表」与「角色权限勾选树」共用。
 * ⚠️ 规则表按身份域拆成两张 → 取行时按域路由：后台角色 → `sys_admin_rule`；前台用户组 → `sys_user_rule`。
 */
final class RuleTree
{
    /**
     * 取规则行（按 parent_id / sort / id 排序）—— 构树的输入。
     * ⚠️ 排序键与侧栏菜单树完全一致 —— 否则「权限规则」页的树顺序与实际侧栏顺序对不上；取哪些列按表路由（前台规则表没有菜单字段）；刻意不做共享缓存 —— 规则行序列化后几百行 ≈ 1.5 MB 且旧条目成孤儿文件 → 缓存目录只涨不落。
     *
     * @param  RbacDomain|null  $domain  取哪个域的规则（缺省 = 后台域）
     * @param  bool  $onlyEnabled  只取启用的规则
     */
    public static function rows(?RbacDomain $domain = null, bool $onlyEnabled = false): Collection
    {
        $domain ??= RbacDomain::admin();
        $model = $domain->ruleModel;

        $q = $model::query()
            ->orderBy('parent_id')
            ->orderBy('sort')
            ->orderBy('id');

        if ($onlyEnabled) {
            $q->where('status', 1);
        }

        return $q->get($model::treeColumns());
    }

    /**
     * 平铺行 → 嵌套树（children 挂 `_children`）。
     * 节点字段是**前端契约**（rule.js / role.js 按这些 key 取值）：id / parent_id / name / title / type / guard / is_menu / status / is_expand / sort / menu_icon / _addon / owner / owner_label / parent_title / _children
     *
     * @param  iterable<int, Model>  $rows
     * @param  array<int, true>  $hitIds  **命中关键词**的行 id → 节点上打 `_match` 标记（前端据此只展开命中的那条路径）
     * @return array<int, array<string, mixed>>
     */
    public static function build($rows, array $hitIds = []): array
    {
        $byParentId = [];
        $byId = [];
        foreach ($rows as $row) {
            $byParentId[(int) $row->parent_id][] = $row;
            $byId[(int) $row->id] = $row;
        }

        /* ⚠️ 两个容器解析 + 整张本地插件表都提到闭包外面（原来每节点各来一次 → 几百次 `localAddons()` 重建）。 */
        $menu = app(AdminMenuTreeService::class);
        $addonTitles = app(RuleOwnerService::class)->localAddons();
        $systemLabel = __('common.rbac.system');

        $build = function (int $parentId) use (&$build, $byParentId, $byId, $hitIds, $menu, $addonTitles, $systemLabel) {
            $out = [];
            foreach ($byParentId[$parentId] ?? [] as $row) {
                $parent = $byId[(int) $row->parent_id] ?? null;
                $addon = RuleNaming::addonOf((string) $row->name);
                $node = [
                    'id' => (int) $row->id,
                    'parent_id' => (int) $row->parent_id,
                    'name' => (string) $row->name,
                    // ⚠️ 标题走多语言解析：核心菜单取定义文件里的英文原文 → `__()`；其余取 DB 标题 → `__()`。
                    //    与侧栏同一口径，否则「权限规则」列表 / 角色权限树会跟侧栏显示成两种语言。
                    'title' => $menu->titleFor((string) $row->name, (string) $row->title),
                    'guard' => (string) $row->guard,
                    // 前台规则表**没有菜单字段** → 一律 false / null
                    'is_menu' => (bool) ($row->is_menu ?? false),
                    'status' => (bool) $row->status,
                    // 顶级菜单「展开」标记 —— 其二级菜单在侧栏按一级平铺
                    'is_expand' => (bool) ($row->is_expand ?? false),
                    'sort' => (int) $row->sort,
                    'menu_icon' => $row->menu_icon ?? null,
                    // 归属：插件名（`addon.<x>.…` → `<x>`）或 null（框架规则）
                    '_addon' => $addon,
                    // 归属的**可筛选值** —— 框架规则统一用 'system'。
                    // ⚠️ 不能用 null：下拉筛选是「字符串等值比较」，null 会变成字面量 'null'。
                    'owner' => $addon ?: 'system',
                    // 归属的**展示名** —— 插件标识解析成插件名（存标识、展示名称）；插件已不在磁盘上 → 回落标识本身。
                    'owner_label' => self::ownerLabel($addon, $addonTitles, $systemLabel),
                    // 父菜单显示名 —— 挂不到父的（parent_id=0）返回 null，列表里显示「—」
                    'parent_title' => $parent ? (string) $parent->title : null,
                ];

                // ★ 命中关键词的行 → 打标记（前端只展开「命中行所在的路径」，不展开整棵树）
                if (isset($hitIds[(int) $row->id])) {
                    $node['_match'] = true;
                }

                $children = $build((int) $row->id);
                if ($children !== []) {
                    $node['_children'] = $children;
                }

                $out[] = $node;
            }

            return $out;
        };

        return $build(0);
    }

    /**
     * 归属展示名 —— 查**已取好**的本地插件表（`RuleOwnerService::localAddons()`）。
     *
     * ⚠️ 语义：空 / `system` → 系统；表里没有（插件已不在磁盘上）→ 标识本身。
     *
     * @param  array<string,string>  $addonTitles  标识 => 标题
     */
    private static function ownerLabel(?string $addon, array $addonTitles, string $systemLabel): string
    {
        $addon = trim((string) $addon);

        if ($addon === '' || $addon === RuleOwnerService::SYSTEM) {
            return $systemLabel;
        }

        return $addonTitles[$addon] ?? $addon;
    }

    /**
     * 规则树 → **父节点下拉的候选项**（平铺，带树线缩进 + 端标识）。
     * ⚠️ 缩进用真实的不换行空格（U+00A0）—— preline 的 HSSelect 用 `textContent` 渲染 option，普通空格会被 HTML 折叠掉。
     *
     * @param  array<int,array<string,mixed>>  $tree  {@see build()} 的结果
     * @return array<int,array{id:int,label:string,guard:string,level:int}>
     */
    public static function toOptions(array $tree): array
    {
        $out = [];

        $walk = function (array $nodes, string $prefix, int $level) use (&$walk, &$out) {
            $total = count($nodes);
            $i = 0;
            foreach ($nodes as $node) {
                $i++;
                $isLast = ($i === $total);
                $title = (string) ($node['title'] ?? '');
                if ($title === '') {
                    $title = (string) ($node['name'] ?? '');
                }
                [$label, $childPrefix] = TreeLabels::line($title, $prefix, $isLast, $level);

                $out[] = [
                    'id' => (int) $node['id'],
                    'label' => $label,
                    // 端标识 —— 前端按它做「切 Guard → 过滤候选」的联动。
                    'guard' => (string) ($node['guard'] ?? ''),
                    'level' => $level,
                ];

                $children = (array) ($node['_children'] ?? []);
                if ($children !== []) {
                    $walk($children, $childPrefix, $level + 1);
                }
            }
        };

        $walk($tree, '', 0);

        return $out;
    }

    /**
     * 某节点的全部后代 id（含自身）—— 用来在父节点下拉里剔除自己，防止 parent_id 成环。
     * 角色树与规则树共用（两边只读 `id` / `parent_id`）。
     *
     * @param  iterable<int, Model>  $rows
     * @return array<int, int>
     */
    public static function descendantIds($rows, int $rootId): array
    {
        $childrenOf = [];
        foreach ($rows as $row) {
            $childrenOf[(int) $row->parent_id][] = (int) $row->id;
        }

        $out = [$rootId];
        $stack = [$rootId];

        while ($stack !== []) {
            $current = array_pop($stack);
            foreach ($childrenOf[$current] ?? [] as $child) {
                if (in_array($child, $out, true)) {
                    continue;
                }
                $out[] = $child;
                $stack[] = $child;
            }
        }

        return $out;
    }

    /**
     * 按条件过滤规则行（**多条件 AND**）—— 保留「自身命中」或「任一后代命中」的节点，祖先链自动保留 → 树形路径不断。
     * ⚠️ 归属（owner）不是表里的列 —— 它由规则名派生，所以只能在这里按名字算，不能交给 DB 的 where。
     *
     * @param  iterable<int, Model>  $rows
     * @param  array<string,string>  $conds  条件键：`q`（关键词）/ `status` / `owner` / `guard`；空串 = 该条件不参与
     * @return array{0: Collection<int, Model>, 1: array<int, true>} [保留的行, **命中关键词**的行 id]
     */
    public static function filterByConditions($rows, array $conds): array
    {
        $byParentId = [];
        foreach ($rows as $row) {
            $byParentId[(int) $row->parent_id][] = $row;
        }

        $keyword = trim((string) ($conds['q'] ?? ''));
        $lower = $keyword === '' ? null : mb_strtolower($keyword);

        // 状态：下拉给的是 '1' / '0'，行上 status 是布尔 → 归一化后再比
        $status = ($conds['status'] ?? '') === '' ? null : ($conds['status'] === '1');
        $owner = trim((string) ($conds['owner'] ?? ''));
        $guard = trim((string) ($conds['guard'] ?? ''));

        $match = function ($row) use ($lower, $status, $owner, $guard): bool {
            if ($lower !== null) {
                $name = (string) $row->name;
                /* ⚠️ 标题要取「解析后」的那一份 —— 核心菜单的 DB title 存的是英文原文（中文显示名来自规则定义文件经 `__()` 解析）→ 直接拿 DB title 去搜，中文关键词永远搜不到。 */
                $resolved = app(AdminMenuTreeService::class)->titleFor($name, (string) $row->title);
                $hit = false;
                foreach ([$name, $resolved, (string) $row->title] as $text) {
                    if ($text !== '' && str_contains(mb_strtolower($text), $lower)) {
                        $hit = true;
                        break;
                    }
                }
                if (! $hit) {
                    return false;
                }
            }
            if ($status !== null && (bool) $row->status !== $status) {
                return false;
            }
            if ($owner !== '' && (RuleNaming::addonOf((string) $row->name) ?: 'system') !== $owner) {
                return false;
            }
            if ($guard !== '' && (string) $row->guard !== $guard) {
                return false;
            }

            return true;
        };

        $keep = [];
        $hitIds = [];

        // 自底向上：先判子树是否命中，再决定保留本节点
        $walk = function (int $parentId) use (&$walk, $byParentId, $match, $lower, &$keep, &$hitIds) {
            $hit = false;
            foreach ($byParentId[$parentId] ?? [] as $row) {
                $selfHit = $match($row);
                // ★ 只标记「命中关键词」的行 —— 下拉条件常常命中一大片，拿它展开会把整棵树摊开。
                if ($selfHit && $lower !== null) {
                    $hitIds[(int) $row->id] = true;
                }

                $childHit = $walk((int) $row->id);

                if ($selfHit || $childHit) {
                    $keep[(int) $row->id] = $row;
                    $hit = true;
                }
            }

            return $hit;
        };

        $walk(0);

        return [collect($keep)->values(), $hitIds];
    }
}
