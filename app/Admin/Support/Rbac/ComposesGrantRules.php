<?php

namespace App\Admin\Support\Rbac;

use App\Admin\Support\Crud\FormAction;
use App\Common\Services\Rbac\RuleOwnerService;
use Illuminate\Validation\Rule;

/**
 * **授权单元表单**（后台角色 / 前台用户组）的公共骨架 —— 字段规则、归属候选、别名兜底、输入归一化与 `rules` 串合成是同一套算法，只有模型类 / 别名生成方式 / 上级上限不同；⚠️ 这是**授权写入**入口：两侧各自的安全控制（角色侧的上级上限、编辑者自身上限）留在各自的 `composeRules()` 里。
 */
trait ComposesGrantRules
{
    /** update 场景当前行 id —— unique 检查要放过它。由 normalizeInput() 记录。 */
    protected ?int $ignoreId = null;

    /**
     * 「归属」的可选值 —— 自定义 / 系统 / **已启用的**本地插件；⚠️ **当前这一行的归属一定要在列** —— 归属的插件被停用后既不在「已启用」名单里，也不在列 → 表单选了它也被判「无效」→ **改个标题都存不进去**（控制器那边也把当前归属补回了下拉）。
     *
     * @param  class-string  $modelClass  授权单元模型（AdminRole / UserGroup）
     * @return array<string,string>
     */
    protected function ownerOptions(string $modelClass): array
    {
        $options = app(RuleOwnerService::class)->roleOptions(true);

        if ($this->ignoreId !== null) {
            $current = (string) ($modelClass::query()->find($this->ignoreId)?->owner ?? '');
            if ($current !== '' && ! isset($options[$current])) {
                $options[$current] = app(RuleOwnerService::class)->optionLabel($current);
            }
        }

        return $options;
    }

    /**
     * 与域无关的字段规则拼装（别名 / 名称 / 备注 / 归属 / 状态 / 权限勾选集 / 派生 rules 列）。
     *
     * @param  class-string  $modelClass  授权单元模型（unique 走它的表名）
     * @return array<string, mixed>
     */
    protected function grantFieldRules(string $modelClass): array
    {
        $required = $this->isCreate() ? 'required' : 'sometimes';

        $unique = Rule::unique($modelClass::tableName(), 'alias');
        if ($this->ignoreId !== null) {
            $unique = $unique->ignore($this->ignoreId);
        }

        return [
            // ⚠️ **别名（业务标识）可以留空** —— 留空时自动生成（normalizeInput 里补齐）。
            'alias' => [$this->isCreate() ? 'nullable' : 'sometimes', 'nullable', 'string', 'max:64', $unique],
            'name' => [$required, 'string', 'max:64'],
            'note' => ['nullable', 'string', 'max:200'],
            // 归属：自定义 / 系统 / 已启用的本地插件（存标识、展示名称）。
            'owner' => ['nullable', 'string', 'max:64', Rule::in(array_keys($this->ownerOptions($modelClass)))],
            // 状态：1 启用 / 0 停用（停用后持有者失去该授权单元的权限 —— 引擎按 status=1 过滤）
            'status' => ['nullable', 'boolean'],
            // 权限树勾选集（rule ID 数组）
            'rule_ids' => ['nullable', 'array'],
            'rule_ids.*' => ['integer', 'min:1'],
            // `rules` 是 normalizeInput() 派生的 → rules 列 NOT NULL 无默认值，必须出现在 create() 的 attrs 里 → 规则也要声明它，否则 validated() 会剔掉。
            'rules' => ['nullable', 'string', 'max:65535'],
        ];
    }

    /**
     * 输入归一化的公共骨架（基类 validateScenario 在跑校验前调用，先于 rules()）。
     *
     * @param  class-string  $modelClass  授权单元模型
     * @param  callable(): string  $generateAlias  别名留空且库里没有原值时的生成器（角色 = 随机；用户组 = 按名称 slug）
     */
    protected function normalizeGrantInput(array $input, mixed $currentId, string $modelClass, callable $generateAlias): array
    {
        if (in_array($this->scenario(), [FormAction::Index->value, FormAction::Delete->value], true)) {
            return $input;
        }

        $this->ignoreId = $currentId !== null ? (int) $currentId : null;

        if (array_key_exists('status', $input)) {
            $input['status'] = (int) filter_var($input['status'], FILTER_VALIDATE_BOOLEAN);
        } elseif ($currentId === null) {
            $input['status'] = 1;   // 新建默认启用
        }

        // 归属：新建默认「自定义」；编辑时没传 = 保持原样（表里已有值优先）。
        if (! array_key_exists('owner', $input) || trim((string) $input['owner']) === '') {
            $input['owner'] = $currentId !== null
                ? (string) ($modelClass::query()->find($currentId)?->owner ?: RuleOwnerService::ROLE_OWNER_CUSTOM)
                : RuleOwnerService::ROLE_OWNER_CUSTOM;
        }

        if (isset($input['alias'])) {
            $input['alias'] = trim((string) $input['alias']);
        }

        $input['alias'] = $this->resolveAlias($input, $currentId, $modelClass, $generateAlias);

        // 钩子：角色侧在这里插 parent_id 归一化（用户组没有上级）
        $input = $this->normalizeGrantExtra($input, $currentId);

        // 派生 rules = 授权串（rule_ids）—— 必须在 normalizeInput 里算好，否则 NOT NULL 无默认值的 INSERT 会失败。
        $input['rules'] = $this->composeRules($input);

        return $input;
    }

    /** 归一化钩子 —— 默认什么都不做；角色侧覆写它插 `normalizeParentId()`。 */
    protected function normalizeGrantExtra(array $input, mixed $currentId): array
    {
        return $input;
    }

    /**
     * 别名（业务标识）—— 允许留空：新增时生成不冲突的标识，编辑时保持原别名（不能把已有标识抹掉）。
     *
     * @param  class-string  $modelClass  授权单元模型
     * @param  callable(): string  $generateAlias  生成器
     */
    protected function resolveAlias(array $input, mixed $currentId, string $modelClass, callable $generateAlias): string
    {
        $alias = trim((string) ($input['alias'] ?? ''));

        if ($alias !== '') {
            return $alias;
        }

        if ($currentId !== null) {
            $current = $modelClass::query()->find($currentId);
            if ($current && (string) $current->alias !== '') {
                return (string) $current->alias;
            }
        }

        return $generateAlias();
    }

    /**
     * 收集提交的规则 ID（`rule_ids[]` 数组）。
     *
     * @return array<int, int>
     */
    protected function collectRawRuleIds(array $input): array
    {
        $ids = [];

        $raw = $input['rule_ids'] ?? [];
        if (is_string($raw)) {
            $raw = $raw === '' ? [] : preg_split('/[,\s]+/', $raw);
        }
        if (is_array($raw)) {
            foreach ($raw as $v) {
                $id = (int) $v;
                if ($id > 0) {
                    $ids[$id] = true;
                }
            }
        }

        return array_keys($ids);
    }

    /**
     * 按端归属剔掉不属于本域的规则 id —— 两张规则表各自自增 → id 会重号，不剔的话另一域的 id 会被当成这一域的规则 → 静默拿到不相干的权限。
     *
     * @param  array<int, true>  $ids  id 集合（键 = id）
     * @param  array<int, string>  $ruleGuards  `RbacEngine::ruleGuards()` 的返回（id → 端；查不到 = 空串）
     * @return array<int, true>
     */
    protected function dropForeignRuleIds(array $ids, array $ruleGuards): array
    {
        foreach (array_keys($ids) as $id) {
            if (($ruleGuards[$id] ?? '') === '') {
                unset($ids[$id]);
            }
        }

        return $ids;
    }

    /**
     * 规则 id 集合 → `rules` 列的逗号串（去重 → 排序 → implode）。
     *
     * @param  array<int, true>  $ids
     */
    protected function ruleIdsToString(array $ids): string
    {
        $ids = array_keys($ids);
        sort($ids);

        return implode(',', $ids);
    }
}
