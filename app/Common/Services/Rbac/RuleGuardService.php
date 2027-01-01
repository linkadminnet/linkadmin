<?php

namespace App\Common\Services\Rbac;

use App\Common\Support\Area\AreaRegistry;
use App\Common\Support\Rbac\GuardOptions;
use App\Common\Support\Rbac\RbacEngine;
use App\Common\Support\Rbac\RbacDomain;
use Illuminate\Support\Facades\Cache;

/**
 * 规则表可用的 **guard（端）候选** —— **本域默认端在前 + 本域规则表里出现过的端在后**。
 * ⚠️ **列表页的筛选下拉与表单的 guard 下拉必须同源**（本类是唯一真源）—— 两边口径不一致就会出现「列表里能筛到、表单里选不到」→ 编辑那一行时 select 里没有 option 带 selected → 服务端判成「改了 guard」→ **整行存不进去**；**默认端只算「框架三端」**（{@see AreaRegistry::FRAMEWORK_AREAS}），插件声明的自定义端**不进默认候选**；**表里出现过的端要补进来**（插件卸载后残留的行 guard 已不在注册表里，不补就选不回来）。
 */
class RuleGuardService
{
    /**
     * guard → 显示名（**默认端在前**，表里的端在后）。
     *
     * @return array<string,string>
     */
    public function options(RbacDomain $domain): array
    {
        $labels = GuardOptions::map();
        $out = [];

        foreach ($this->guards($domain) as $guard) {
            $out[$guard] = $labels[$guard] ?? $guard;
        }

        return $out;
    }

    /**
     * guard 的合法取值（校验用）—— 与 {@see options()} 的键**逐字一致**
     * ⇒ 界面上能选的一定存得进去（不会出现「下拉里有、提交就 422」）。
     *
     * @return array<int,string>
     */
    public function values(RbacDomain $domain): array
    {
        return array_keys($this->options($domain));
    }

    /**
     * 本域的 guard 合集 —— **默认端在前**，再补规则表里 distinct 出现过的端（按字典序）。
     * ⚠️ **默认端 = 框架三端 ∩ 本域** —— 插件的自定义端**不算**默认端（下拉里出现一个「一条规则都没有」的端只是噪音）。
     *
     * @return array<int,string>
     */
    public function guards(RbacDomain $domain): array
    {
        $guards = array_values(array_intersect(AreaRegistry::FRAMEWORK_AREAS, $domain->guards));

        // 兜底：本域一个框架端都没有（理论不会 —— 框架三端恒注册）→ 回落成本域已注册的端
        if ($guards === []) {
            $guards = $domain->guards;
        }

        $model = $domain->ruleModel;

        // ⚠️ **共享缓存** —— 原来每次都 `select distinct guard` **整表扫**规则表；端集合只随插件装卸变 → 缓存（key 带 RBAC 版本号 → 规则一变立刻失效）。
        $key = 'rbac:rule-guards:v'.app(RbacEngine::class)->cacheVersion().':'.$domain->key;

        try {
            $stored = Cache::remember($key, (int) config('app.cache_ttl.rbac', 300), fn () => $model::query()->distinct()->orderBy('guard')->pluck('guard'));
        } catch (\Throwable $e) {
            return $guards;   // 表还没建（全新安装早期）→ 只给默认端
        }

        foreach ($stored as $guard) {
            $guard = (string) $guard;

            if ($guard !== '' && ! in_array($guard, $guards, true)) {
                $guards[] = $guard;
            }
        }

        return $guards;
    }
}
