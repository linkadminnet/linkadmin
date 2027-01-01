<?php

namespace App\Common\Support\Rbac;

use Illuminate\Support\Facades\Log;
use LinkAdmin\AddonEngine\Engine\RuleTreeFlattener;

/**
 * 框架规则树读取器 —— `config/rbac.php` 的三棵树（admin / web / api）→ 统一节点列表。
 * ⚠️ guard 由分区决定 —— 节点里显式写的 `guard` 会被强制改回本分区的 guard
 */
class FrameworkRuleTree
{
    /**
     * guard 分区（= `config/rbac.php` 的顶层键）。
     * ⚠️ 顺序即写入顺序 —— 每个分区内部是「父在前」的，拍平后跨分区按本数组顺序拼接。
     */
    public const SECTIONS = ['admin', 'web', 'api'];

    /**
     * 拍平后的节点列表（进程内缓存）—— config 在一个请求内不变 ⇒ 缓存安全。
     *
     * @var array<int,array<string,mixed>>|null
     */
    protected static ?array $nodes = null;

    /**
     * 三棵树拍平后的节点列表（**父在前、子随后**）。
     *
     * @return array<int,array<string,mixed>>
     */
    public function nodes(): array
    {
        if (self::$nodes !== null) {
            return self::$nodes;
        }

        $out = [];

        foreach (self::SECTIONS as $guard) {
            $items = (array) config('rbac.'.$guard, []);

            if ($items === []) {
                continue;
            }

            $nodes = RuleTreeFlattener::flatten($items, [
                'default_guard' => $guard,
                // ⚠️ 规则名必须落在本 guard 的命名空间里 —— 防框架的树误领插件规则。
                'name_filter' => fn (string $name): bool => str_starts_with($name, $guard.'.'),
                'on_skip' => function (string $name, string $reason, array $context) use ($guard): void {
                    match ($reason) {
                        'depth' => Log::warning("[framework-rule] {$guard} 分区：规则嵌套超过 ".RuleTreeFlattener::MAX_DEPTH.' 层，跳过', ['parent' => $name]),
                        'missing_name' => Log::warning("[framework-rule] {$guard} 分区：规则缺少 name，跳过", ['item' => $context['item'] ?? null]),
                        default => Log::warning("[framework-rule] {$guard} 分区：规则 '{$name}' 不属于本分区命名空间 '{$guard}.'，跳过"),
                    };
                },
                'on_conflict' => function (string $name, string $declared, string $nested) use ($guard): void {
                    Log::warning("[framework-rule] {$guard} 分区：规则 '{$name}' 的 parent '{$declared}' 与嵌套父级 '{$nested}' 冲突，以嵌套为准");
                },
            ]);

            foreach ($nodes as $node) {
                if (($node['guard'] ?? '') !== $guard) {
                    Log::warning("[framework-rule] {$guard} 分区：规则 '{$node['name']}' 声明的 guard '{$node['guard']}' 与分区不符，已改回 '{$guard}'");
                    $node['guard'] = $guard;
                }

                $out[] = $node;
            }
        }

        return self::$nodes = $out;
    }

    /**
     * 全部节点名（菜单 + 动作权限）。
     * 用途：判断「这条规则是不是框架内置的」（`RuleForm::isBuiltinRuleName()`）。
     *
     * @return array<int,string>
     */
    public function names(): array
    {
        return array_map(
            fn (array $node): string => (string) $node['name'],
            $this->nodes()
        );
    }

    /**
     * **菜单**节点名（`is_menu => true`）。
     * 用途：孤儿菜单清理的白名单（`CoreMenuService::cleanupOrphans()`）。
     *
     * @return array<int,string>
     */
    public function menuNames(): array
    {
        $out = [];

        foreach ($this->nodes() as $node) {
            if (! empty($node['is_menu'])) {
                $out[] = (string) $node['name'];
            }
        }

        return $out;
    }

    /**
     * 规则名 → **英文原文**（多语言 key）。
     * ⚠️ 以文件为准而不是 DB：DB 那份是 `system:rbac-sync` 的快照 —— 没跑同步的存量库还是旧的中文，跑了同步的库也可能被后台改过。
     *
     * @return array<string,string>
     */
    public function titles(): array
    {
        $map = [];

        foreach ($this->nodes() as $node) {
            $title = (string) ($node['title'] ?? '');
            if ($title !== '') {
                $map[(string) $node['name']] = $title;
            }
        }

        return $map;
    }
}
