<?php

namespace App\Admin\Support\Rbac;

use App\Common\Services\Rbac\RuleOwnerService;
use App\Common\Support\Rbac\GrantSet;
use App\Common\Support\Rbac\GuardOptions;
use App\Common\Support\Rbac\RbacDomain;
use App\Common\Support\Rbac\RbacEngine;
use App\Common\Support\Rbac\RuleTree;
use Illuminate\Database\Eloquent\Model;

/**
 * **权限勾选树**的公共算法 —— 后台角色（`sys_admin_role`）与前台用户组（`sys_user_group`）共用。
 * ⚠️ 两套体系的规则表不同（`sys_admin_rule` / `sys_user_rule`），但树的构建与勾选态算法完全一样 → 抽到这里，避免两份实现漂移。
 */
trait BuildsRuleTree
{
    /**
     * 表单页的权限树变量 —— 「按域取规则 → 按端分组 → 逐端构树 → 过滤空端 → withMany」。
     *
     * @param  RbacDomain  $domain  取哪个域的规则（后台角色 = admin；用户组 = user）
     * @param  array<int, int>|null  $permittedRuleIds  上级角色的权限上限（**null = 不限制**；`[]` = 一个都不许）
     * @param  array<int, array<string, mixed>>  $parentRoleOptions  上级下拉（用户组没有上级 → `[]`）
     */
    protected function withRuleTreeFormData(RbacDomain $domain, GrantSet $grants, ?array $permittedRuleIds, array $parentRoleOptions): void
    {
        // 规则按端分组（每端一棵独立的树）
        $rows = RuleTree::rows($domain);
        $byGuard = [];
        foreach ($rows as $row) {
            $byGuard[(string) $row->guard][] = $row;
        }

        // 端清单 = 本域的端 + 库里出现过的额外端；⚠️ 别把另一域的端列进来 —— 那些规则在另一张表里，只会渲染出一堆空块。
        $guards = $domain->guards;
        foreach (array_keys($byGuard) as $g) {
            if ($g !== '' && ! in_array($g, $guards, true)) {
                $guards[] = $g;
            }
        }

        $selectedIds = $grants->ruleIds();

        $trees = [];
        $visibleGuards = [];
        foreach ($guards as $guard) {
            $tree = RuleTree::build($byGuard[$guard] ?? []);
            $nodes = $this->ruleTreeNodes($tree, $selectedIds, $permittedRuleIds);

            // ⚠️ **空端不渲染**：这一端没有规则、或上级角色在这一端没有任何权限 → 整块不出现（换一个上级角色后由前端再算一次）
            if ($nodes === [] || ! $this->hasVisibleNode($nodes)) {
                continue;
            }

            $trees[$guard] = $nodes;
            $visibleGuards[] = $guard;
        }

        $this->view->withMany([
            'ruleTrees' => $trees,
            'guards' => $visibleGuards,
            'guardLabels' => GuardOptions::map(),
            'selectedRuleIds' => $selectedIds,
            'parentRoleOptions' => $parentRoleOptions,
            'permittedRuleIds' => $permittedRuleIds,
        ]);
    }

    /**
     * 节点树里有没有可见节点（自身或子树中至少一个不被上级上限挡住）。
     *
     * @param  array<int, array<string, mixed>>  $nodes
     */
    protected function hasVisibleNode(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (empty($node['hidden'])) {
                return true;
            }

            $children = (array) ($node['children'] ?? []);
            if ($children !== [] && $this->hasVisibleNode($children)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 表单页的「归属下拉 + status / owner 回显」—— 角色与用户组同算法，只有 `statusList()` 的模型类不同。
     *
     * @param  array<string, mixed>  $statusOptions  模型的 `statusList()`
     */
    protected function withOwnerStatusFormData(?Model $model, array $statusOptions): void
    {
        $owners = app(RuleOwnerService::class);

        $options = $owners->roleOptions(true);

        // ⚠️ **当前归属不在选项里**（归属的插件已停用）→ 补回原值 —— 否则下拉会静默改成「自定义」。
        $current = (string) ($model?->owner ?? '');
        if ($current !== '' && ! isset($options[$current])) {
            $options[$current] = $owners->optionLabel($current);
        }

        $this->view->withMany([
            'statusOptions' => $statusOptions,
            'ownerOptions' => $options,
            // status 模型存 bool → 下拉要 int（0/1）才选得中。
            'statusValue' => (int) $model?->status,
            // 归属：新建默认「自定义」；编辑时回填原值（空 = 自定义）。
            'ownerValue' => (string) ($model?->owner ?: RuleOwnerService::ROLE_OWNER_CUSTOM),
        ]);
    }

    /**
     * 权限规则树 → **[x-form.tree] 的节点数组**（与 demo 的树组件同款结构）。
     * ⚠️ 可见性口径与「上级角色的权限上限」一致：可见 = 自身可选 **或** 子树里有可选的（后者只作路径显示，勾选框禁用）。
     *
     * @param  array<int, int>|null  $permittedRuleIds  上级授权的规则 id（null = 不限制）
     */
    protected function ruleTreeNodes(array $tree, array $selected, ?array $permittedRuleIds): array
    {
        $states = $this->ruleCheckStates($tree, $selected);

        $build = function (array $nodes) use (&$build, $states, $permittedRuleIds): array {
            $out = [];
            foreach ($nodes as $node) {
                $id = (int) $node['id'];
                $children = $node['_children'] ?? [];
                $state = $states[$id] ?? ['checked' => false, 'indeterminate' => false];

                $childNodes = $children ? $build($children) : [];

                // 自身是否在上级角色的权限集里（null = 不限制）
                $selfOk = $permittedRuleIds === null || in_array($id, $permittedRuleIds, true);
                // 子树里有没有可选的（子节点的 `hidden` 已含「自身与子树都不可选」的判定）
                $childOk = false;
                foreach ($childNodes as $child) {
                    if (! ($child['hidden'] ?? true)) {
                        $childOk = true;
                        break;
                    }
                }

                $label = $node['title'] !== '' ? $node['title'] : $node['name'];

                $out[] = [
                    'label' => $label,
                    'value' => (string) $id,
                    'note' => (string) $node['name'],
                    'disabled' => ! $selfOk,
                    'indeterminate' => (bool) $state['indeterminate'],
                    'hidden' => ! ($selfOk || $childOk),
                    'attrs' => [
                        'data-guard' => (string) $node['guard'],
                        'data-label' => $label.' '.$node['name'],
                    ],
                    'children' => $childNodes,
                ];
            }

            return $out;
        };

        return $build($tree);
    }

    /**
     * 计算每个规则节点的勾选态：`checked` = 自身在角色的 rules 里；`indeterminate` = 子树里**部分**命中（半选）。
     * ⚠️ 语义按**全部后代**算（对齐 preline HSTreeView 的 `toggleParent()`），否则初次渲染与用户点击后的父节点状态会打架。
     */
    protected function ruleCheckStates(array $tree, array $selected): array
    {
        $states = [];

        $walk = function (array $nodes) use (&$walk, &$states, $selected) {
            foreach ($nodes as $node) {
                $id = (int) $node['id'];
                $children = $node['_children'] ?? [];

                $subSelected = [];
                $totalDesc = 0;
                $scan = function (array $ns) use (&$scan, &$subSelected, &$totalDesc, $selected) {
                    foreach ($ns as $n) {
                        $totalDesc++;
                        if (in_array((int) $n['id'], $selected, true)) {
                            $subSelected[] = (int) $n['id'];
                        }
                        if (! empty($n['_children'])) {
                            $scan($n['_children']);
                        }
                    }
                };
                $scan($children);

                $checked = in_array($id, $selected, true);

                $states[$id] = [
                    'checked' => $checked,
                    'indeterminate' => ! $checked
                        && $subSelected !== []
                        && count($subSelected) < $totalDesc,
                ];

                $walk($children);
            }
        };

        $walk($tree);

        return $states;
    }

    /**
     * 一份授权覆盖到的端清单（规则 ID 所属的端）。
     *
     * @return array<int, string>
     */
    protected function grantedGuards(GrantSet $grants): array
    {
        $guards = [];

        foreach (app(RbacEngine::class)->ruleGuards($grants->ruleIds()) as $guard) {
            $guards[] = (string) $guard;
        }

        $guards = array_values(array_unique(array_filter($guards, fn ($g) => $g !== '')));
        sort($guards);

        return $guards;
    }
}
