<?php

namespace App\Common\Support\Rbac;

use App\Common\Support\Area\AreaRegistry;
use Illuminate\Routing\Route as RoutingRoute;

/**
 * 路由 → 用户规则的解析器（**web / api 端**）。
 * ⚠️ 口径与后台端一致：**规则名 = 路由名**；规则没配 ⇒ 放行（不受规则约束）；登录闸按路由配置（本类不管登录），规则闸按路由名推导（不需要在路由上写 `web.auth:<规则>`）。
 */
final class RouteRuleResolver
{
    /**
     * 路由 → 规则名。
     * ⚠️ 规则名 = 路由名（逐字相同）—— 与后台端同一不变式；路由没名字（闭包路由）→ null（不受规则约束）。
     */
    public function ruleName(RoutingRoute|string|null $route): ?string
    {
        $name = $route instanceof RoutingRoute ? $route->getName() : $route;

        if (! is_string($name) || $name === '') {
            return null;
        }

        return $name;
    }

    /**
     * 路由落在哪个端 —— **首段就是端名**（见 {@see AreaRegistry::areaByRouteName()}）。
     * 认不出（框架内部路由 / 无名路由）→ null。
     */
    public function endOf(RoutingRoute|string|null $route): ?string
    {
        return AreaRegistry::areaByRouteName($this->ruleName($route));
    }

    /**
     * 这条路由**受不受规则管** —— 规则表里存在能匹配它名字的规则才算。
     * ⚠️ 匹配口径与授权侧同一把尺子（{@see RbacEngine::matchRule()}）—— 配置侧与授权侧的「覆盖范围」永远一致。
     *
     * @param  string  $end  端（`web` / `api`）—— 只看该端的规则
     */
    public function isControlled(RoutingRoute|string|null $route, RbacEngine $engine, string $end): bool
    {
        $name = $this->ruleName($route);
        if ($name === null || $this->endOf($route) !== $end) {
            return false;
        }

        $domain = RbacDomain::forEnd($end);

        // ⚠️ 逐字相同 → 哈希表 O(1) 命中（原来这里遍历整端规则名，每请求几百条）。
        if (isset($engine->existingRules($domain, $end)[$name])) {
            return true;
        }

        // ⚠️ 真正要遍历的只有通配 pattern（`*` / `xxx.*`）—— 通常个位数。
        foreach ($engine->wildcardRuleNames($domain, $end) as $rule) {
            if ($this->covers((string) $rule, $name, $engine)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 配置侧的规则 `pattern` 能不能盖住路由名 `target`。
     * ⚠️ 与 {@see RbacEngine::matchRule()} 同一套语义，只是把「逐字相同」也收进来（两边拆开写容易漂）。
     */
    public function covers(string $pattern, string $target, RbacEngine $engine): bool
    {
        if ($pattern === $target) {
            return true;
        }

        return $engine->matchRule($pattern, $target);
    }
}
