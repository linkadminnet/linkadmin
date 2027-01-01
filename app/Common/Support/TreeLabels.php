<?php

namespace App\Common\Support;

/**
 * **树形下拉的候选生成器** —— 把「带 parent_id 的行」按树序走一遍，给每行算一个**带树线**的显示名。
 * ⚠️ 角色树与地区树都是「父节点下拉」，树线必须长得一模一样 → 走同一份实现；缩进用不换行空格（U+00A0）—— 普通空格会被 HTML 折叠掉 → 树线会散架。
 */
final class TreeLabels
{
    /**
     * 一行的树线 —— **显示名** + **子级的续行前缀**（`walk()` 与 `RuleTree::toOptions()` 共用，树线必须长得一模一样）。
     *
     * @return array{0:string, 1:string} [带树线的显示名, 子级的 $prefix]
     */
    public static function line(string $title, string $prefix, bool $isLast, int $level): array
    {
        $nbsp = "\u{00A0}";

        return [
            // 根级不加树线；缩进用不换行空格（普通空格会被 HTML 折叠）
            $level === 0 ? $title : $prefix.($isLast ? '└─' : '├─').$nbsp.$title,
            // 树线「续行」只对非根节点成立：根的孩子就是第一层；更深一层才叠加 │ / 空格
            $level === 0 ? '' : $prefix.($isLast ? $nbsp.$nbsp.$nbsp : '│'.$nbsp.$nbsp),
        ];
    }

    /**
     * 树序遍历 —— 父在前、子在后，每行带一个带树线的显示名。
     *
     * @param  iterable  $rows     含 `id` / `parent_id` 的行（Eloquent 模型 / stdClass 都行）
     * @param  callable $titleOf  取显示名：fn ($row): string
     * @return array<int,array{id:int,parent_id:int,label:string,level:int}>
     */
    public static function walk(iterable $rows, callable $titleOf): array
    {
        $list = [];
        $ids = [];
        $childrenOf = [];

        foreach ($rows as $row) {
            $list[] = $row;
            $ids[(int) $row->id] = true;
            $childrenOf[(int) ($row->parent_id ?? 0)][] = $row;
        }

        // 根级 = parent_id=0 或父不在集合里（父不存在 / 被排除 → 提到根级，不丢行）
        $roots = [];
        foreach ($list as $r) {
            $parentId = (int) ($r->parent_id ?? 0);
            if ($parentId === 0 || ! isset($ids[$parentId])) {
                $roots[] = $r;
            }
        }

        $out = [];

        $walk = function (array $nodes, string $prefix, int $level) use (&$walk, &$out, $childrenOf, $titleOf) {
            $total = count($nodes);
            $i = 0;
            foreach ($nodes as $r) {
                $i++;
                $isLast = ($i === $total);
                $title = (string) $titleOf($r);
                [$label, $childPrefix] = self::line($title, $prefix, $isLast, $level);

                $out[] = [
                    'id' => (int) $r->id,
                    'parent_id' => (int) ($r->parent_id ?? 0),
                    'label' => $label,
                    'level' => $level,
                ];

                $kids = $childrenOf[(int) $r->id] ?? [];
                if ($kids !== []) {
                    $walk($kids, $childPrefix, $level + 1);
                }
            }
        };

        $walk($roots, '', 0);

        return $out;
    }
}
