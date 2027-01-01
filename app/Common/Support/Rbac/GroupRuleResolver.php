<?php

namespace App\Common\Support\Rbac;

use Illuminate\Support\Facades\Log;

/**
 * 授权单元 `rules` 字段解析器 —— 「**规则名集合**」→ 「**规则 ID 串**」；⚠️ 换算必须在规则落库之后（名字要先有行才知道 id）；两张规则表 id 空间独立 → 必须指定域，否则同名会解析到错误的 id。
 */
class GroupRuleResolver
{
    /**
     * 规则名集合 → 逗号分隔的规则 ID 串。
     *
     * @param  array<int, string>  $ruleNames  规则名集合（顺序 = 声明顺序 → ID 串顺序稳定）
     * @param  string|null  $namePrefix  只接受该前缀的规则名（插件场景：`admin.addon.<x>.`）；null = 不限
     * @param  string|null  $guard  只接受该 guard 的规则（null = 不限）
     * @param  RbacDomain|null  $domain  在哪个域解析（缺省 = 后台域）
     * @return string 逗号串；一个都没解析到 → 空串（= 该授权单元暂无权限）
     */
    public function resolve(array $ruleNames, ?string $namePrefix = null, ?string $guard = null, ?RbacDomain $domain = null): string
    {
        $domain ??= RbacDomain::admin();
        $model = $domain->ruleModel;

        $names = array_values(array_unique(array_filter(
            array_map(fn ($n): string => trim((string) $n), $ruleNames),
            fn (string $n): bool => $n !== ''
        )));

        if ($names === []) {
            return '';
        }

        $query = $model::query()->whereIn('name', $names);

        if ($namePrefix !== null && $namePrefix !== '') {
            $query->where('name', 'like', $namePrefix.'%');
        }

        if ($guard !== null && $guard !== '') {
            $query->where('guard', $guard);
        }

        $rows = $query->get(['id', 'name']);

        $idByName = [];
        foreach ($rows as $row) {
            $idByName[(string) $row->name] = (int) $row->id;
        }

        $missing = array_values(array_diff($names, array_keys($idByName)));
        if ($missing !== []) {
            Log::warning('[rbac-group] 规则名未找到（权限绑定里跳过）：'.implode('、', $missing));
        }

        // ⚠️ 按声明顺序拼 ID → 同一份声明每次生成的串都一样（幂等，不产生无谓的 UPDATE）
        $ids = [];
        foreach ($names as $name) {
            if (isset($idByName[$name])) {
                $ids[] = $idByName[$name];
            }
        }

        return implode(',', $ids);
    }
}
