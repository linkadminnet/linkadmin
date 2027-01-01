<?php

namespace App\Web\Registries;

use Illuminate\Http\Request;

/** 整页缓存「跳过」的插件贡献点 —— 插件声明「本请求不缓存」；⚠️ 与 {@see PageCacheKeyRegistry} 的区别：那边是**换一批 key**，这里是**完全不缓存**。 */
class PageCacheBypassRegistry
{
    /** @var array<string, callable(Request): bool> 判定项 key → 判定器 */
    protected array $predicates = [];

    /** 登记一个判定器（同 key 二次登记 = 覆盖，upgrade-friendly）。 */
    public function when(string $key, callable $predicate): static
    {
        $this->predicates[$key] = $predicate;

        return $this;
    }

    /** 本请求是否跳过整页缓存；⚠️ 判定器抛异常就让它抛 —— 吞掉会让本该跳过的请求**静默**进缓存。 */
    public function bypasses(Request $request): bool
    {
        foreach ($this->predicates as $predicate) {
            if ($predicate($request)) {
                return true;
            }
        }

        return false;
    }
}
