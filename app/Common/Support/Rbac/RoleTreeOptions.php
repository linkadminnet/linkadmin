<?php

namespace App\Common\Support\Rbac;

use App\Common\Support\TreeLabels;

/**
 * **角色树**选项生成器 —— 把角色按 `parent_id` 组成树，输出带树线缩进的选项列表。
 * ⚠️ 角色没有 guard 列 → 只有一棵树（不再按端分组）。
 */
class RoleTreeOptions
{
    /**
     * 角色行 → 树序选项列表（Eloquent 模型或 stdClass 都行）。
     * ⚠️ `title` 带树线（树序 + 层级一眼看得出）—— 下拉里直接展示。
     *
     * @param  iterable  $rows  含 `id` / `parent_id` / `name` / `title` 的行（`description` 可选）
     * @return array<int, array{
     *     id:int, parent_id:int, name:string, title:string, level:int, description:string
     * }>
     */
    public static function tree(iterable $rows): array
    {
        $rows = is_array($rows) ? $rows : iterator_to_array($rows);

        $walked = TreeLabels::walk($rows, fn ($r) => (string) ($r->name ?: $r->alias));

        // 行 → id 索引（walk 只回 id / 层级，别的字段从这里取）
        $byId = [];
        foreach ($rows as $r) {
            $byId[(int) $r->id] = $r;
        }

        $out = [];
        foreach ($walked as $node) {
            $row = $byId[$node['id']] ?? null;
            if ($row === null) {
                continue;
            }

            $out[] = [
                'id' => $node['id'],
                'parent_id' => $node['parent_id'],
                'name' => (string) ($row->alias ?? ''),
                'title' => $node['label'],
                'level' => $node['level'],
                // 备注 —— 用户表单选角色时显示（替代原先的「N 条规则」摘要）
                'description' => (string) ($row->note ?? ''),
            ];
        }

        return $out;
    }
}
