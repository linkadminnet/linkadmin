<?php

namespace App\Admin\Forms\Rbac;

use App\Admin\Support\Crud\FormAction;
use App\Admin\Support\Crud\HandlesScenario;
use App\Admin\Support\Crud\HasFieldConstraints;
use App\Admin\Support\Rbac\ComposesGrantRules;
use App\Admin\Support\Rbac\RoleScope;
use App\Common\Models\AdminRole;
use App\Common\Support\Rbac\GrantSet;
use App\Common\Support\Rbac\RbacEngine;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

/**
 * 角色请求 —— 单一 FormRequest，4 场景分支。
 * ⚠️ 跨字段校验只能写在 rules() 里（after()/withValidator() 不会被调用）；角色没有 guard —— 授权 = `rule_ids[]`，服务端合成 `rules` 列。
 */
class RoleForm extends FormRequest
{
    use ComposesGrantRules;
    use HandlesScenario;
    use HasFieldConstraints;

    public function rules(): array
    {
        if ($this->scenario() === FormAction::Index->value) {
            return [
                'search' => 'nullable|string|max:100',
                'owner' => 'nullable|string|max:64',
                'page' => 'sometimes|integer|min:1',
            ];
        }

        if ($this->scenario() === FormAction::Delete->value) {
            return ['id' => 'required|integer|min:1'];
        }

        $rules = $this->grantFieldRules(AdminRole::class);

        // 上级角色：**新增时必填**（下拉里没有「无」选项 —— 每个角色都要挂一个上级，默认挂超级管理员 → 权限树展示全部规则）；编辑时允许 0（存量顶级角色仍可保留）。
        $rules['parent_id'] = $this->isCreate()
            ? ['required', 'integer', 'min:1']
            : ['nullable', 'integer', 'min:0'];

        return $rules;
    }

    /** 输入归一化（基类 validateScenario 在跑校验前调用，先于 rules()）—— `rule_ids[]` → rules 串（按上级上限过滤）、parent_id 归一化。 */
    public function normalizeInput(array $input, mixed $currentId = null): array
    {
        // 角色别名**可以留空** —— 新增时随机生成 6 位小写字母（编辑时留空 = 保持原别名）
        return $this->normalizeGrantInput($input, $currentId, AdminRole::class, fn () => $this->generateAlias());
    }

    /** 归一化钩子 —— 角色有上级：parent_id 必须在 composeRules() 之前归一化（它是权限上限的来源）。 */
    protected function normalizeGrantExtra(array $input, mixed $currentId): array
    {
        $input['parent_id'] = $this->normalizeParentId($input, $currentId);

        return $input;
    }

    /** 随机生成一个不与现有角色冲突的标识：**6 位小写字母**（与显示名无关）。 */
    protected function generateAlias(): string
    {
        do {
            $alias = '';
            for ($i = 0; $i < 6; $i++) {
                $alias .= chr(random_int(97, 122));
            }
        } while (AdminRole::query()->where('alias', $alias)->exists());

        return $alias;
    }

    /**
     * 合成 `rules` 串：规则 ID 逗号分隔。三道过滤：① 上级角色的权限上限（服务端兜底，防伪造 POST）；② 规则 ID 去重排序；③ **编辑者自身的权限上限**（防自助提权）。
     * ⚠️ 不接受任何「超管」入参：`*` 只能由内置的超管角色携带，否则任何能改角色的人都能 POST 出超级管理员。
     */
    protected function composeRules(array $input): string
    {
        $engine = app(RbacEngine::class);

        // ① 上级角色的上限
        $parentId = isset($input['parent_id']) ? (int) $input['parent_id'] : 0;
        $parentGrants = null;   // null = 不限制
        if ($parentId > 0) {
            $parent = AdminRole::query()->find($parentId);
            if ($parent) {
                $grants = $engine->effectiveRoleGrants($parent);
                $parentGrants = $grants->isUniversal() ? null : $grants;
            } else {
                $parentGrants = new GrantSet;   // 上级不存在 → 什么都不给
            }
        }

        // 规则 ID
        $ids = [];
        foreach ($this->collectRawRuleIds($input) as $id) {
            $ids[$id] = true;
        }

        if ($ids !== []) {
            // ⚠️ 不传域 → 走「非后台域即剔」的隐式口径（用户组那份显式传前台域）。
            $ids = $this->dropForeignRuleIds($ids, $engine->ruleGuards(array_keys($ids)));

            foreach (array_keys($ids) as $id) {
                if ($parentGrants !== null && ! $parentGrants->hasRuleId($id)) {
                    unset($ids[$id]);
                }
            }

            // ⚠️ 上级是内置超管（`*`）时 ① 的上限 = 不限 ⇒ 只授编辑者自己已持有的规则（防自助提权）。
            $ownGrants = RoleScope::current()->ownGrants();
            if ($ownGrants !== null && ! $ownGrants->isUniversal()) {
                foreach (array_keys($ids) as $id) {
                    if (! $ownGrants->hasRuleId($id)) {
                        unset($ids[$id]);
                    }
                }
            }
        }

        return $this->ruleIdsToString($ids);
    }

    /**
     * parent_id 归一化：不能指向自己 → 0；父角色不存在 → 0（⚠️ 否则这个角色在树里整条消失 —— 构树是「按 parent_id 找父」）。
     * ⚠️ 父角色必须在可见范围内 —— 上级角色是权限上限，POST 可以伪造 → 这里再兜一道。
     */
    protected function normalizeParentId(array $input, mixed $currentId): int
    {
        $parentId = isset($input['parent_id']) && $input['parent_id'] !== '' ? (int) $input['parent_id'] : 0;
        if ($parentId <= 0) {
            return 0;
        }

        if ($currentId !== null && $parentId === (int) $currentId) {
            return 0;
        }

        $parent = AdminRole::query()->find($parentId);
        if (! $parent) {
            return 0;
        }

        // ⚠️ **可见范围外的父角色 → 拒绝**（改成「看不见的上级」= 悄悄抬高自己的权限上限）；当前上级（回填用）允许 —— 它已经在链上，不是新挂上来的。
        $scope = RoleScope::current();
        if (! $scope->isVisible($parentId)) {
            $currentParentId = $currentId !== null
                ? (int) (AdminRole::query()->find($currentId)?->parent_id ?? 0)
                : 0;

            if ($currentParentId !== $parentId) {
                throw ValidationException::withMessages([
                    'parent_id' => __('admin.rbac.select_parent_role'),
                ]);
            }
        }

        return $parentId;
    }

    public function messages(): array
    {
        return [
            'alias.max' => __('admin.rbac.role_alias_most_64_characters'),
            'alias.unique' => __('admin.rbac.role_alias_exists'),
            'title.required' => __('admin.rbac.fill_display_name'),
            'parent_id.required' => __('admin.rbac.select_parent_role'),
            'parent_id.min' => __('admin.rbac.select_parent_role'),
            'rule_ids.array' => __('admin.rbac.permission_rules_format_invalid'),
            'rule_ids.*.integer' => __('admin.rbac.permission_rule_id_integer'),
        ];
    }

    public function attributes(): array
    {
        return AdminRole::labels();
    }
}
