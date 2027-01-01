<?php

namespace App\Admin\Forms\User;

use App\Admin\Support\Crud\FormAction;
use App\Admin\Support\Crud\HandlesScenario;
use App\Admin\Support\Crud\HasFieldConstraints;
use App\Admin\Support\Rbac\ComposesGrantRules;
use App\Common\Models\UserGroup;
use App\Common\Support\Rbac\RbacDomain;
use App\Common\Support\Rbac\RbacEngine;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

/** 用户组请求 —— 单一 FormRequest，4 场景分支；用户组是前台侧的授权单元（表 `sys_user_group`）；⚠️ 没有上级（用户挂一个组）；授权 = `rule_ids[]`（`sys_user_rule` 的规则 ID），服务端合成 `rules` 列。 */
class GroupForm extends FormRequest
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
                // 列表按状态筛选（?status=1|0）—— 参数名 = 列字段名 `status`（前端 searchList 按 col.field 发）
                'status' => 'nullable|integer|in:0,1',
                'page' => 'sometimes|integer|min:1',
            ];
        }

        if ($this->scenario() === FormAction::Delete->value) {
            return ['id' => 'required|integer|min:1'];
        }

        return $this->grantFieldRules(UserGroup::class);
    }

    /** 输入归一化（基类 validateScenario 在跑校验前调用，先于 rules()）—— `rule_ids[]` → rules 串。 */
    public function normalizeInput(array $input, mixed $currentId = null): array
    {
        // 组别名**可以留空** —— 留空则按名称自动生成（编辑时留空 = 保持原别名）
        return $this->normalizeGrantInput(
            $input,
            $currentId,
            UserGroup::class,
            fn () => $this->generateAlias(trim((string) ($input['name'] ?? ''))),
        );
    }

    /** 生成一个不与现有组冲突的标识；⚠️ 名称是中文时 `Str::slug()` 会得到空串 → 回落成 `group`。 */
    protected function generateAlias(string $name): string
    {
        $base = Str::slug($name);
        if ($base === '') {
            $base = 'group';
        }
        $base = substr($base, 0, 48);

        $alias = $base;
        $suffix = 1;
        while (UserGroup::query()->where('alias', $alias)->exists()) {
            $suffix++;
            $alias = $base.'_'.$suffix;
        }

        return $alias;
    }

    /** 合成 `rules` 串：规则 ID 逗号分隔；⚠️ 规则 id 只认前台侧（`sys_user_rule`）—— 后台侧规则的 id 与它不通用（两张表各自自增，会重号）。 */
    protected function composeRules(array $input): string
    {
        $engine = app(RbacEngine::class);
        $domain = RbacDomain::user();

        $ids = [];
        foreach ($this->collectRawRuleIds($input) as $id) {
            $ids[$id] = true;
        }

        if ($ids !== []) {
            $ids = $this->dropForeignRuleIds($ids, $engine->ruleGuards(array_keys($ids), $domain));
        }

        return $this->ruleIdsToString($ids);
    }

    public function messages(): array
    {
        return [
            'alias.max' => __('admin.user.group_alias_most_64_characters'),
            'alias.unique' => __('admin.user.group_alias_exists'),
            'name.required' => __('admin.user.fill_name'),
            'rule_ids.array' => __('admin.rbac.permission_rules_format_invalid'),
            'rule_ids.*.integer' => __('admin.rbac.permission_rule_id_integer'),
        ];
    }

    public function attributes(): array
    {
        return UserGroup::labels();
    }
}
