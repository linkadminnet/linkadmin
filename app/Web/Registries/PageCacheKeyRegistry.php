<?php

namespace App\Web\Registries;

/** 整页缓存 key 的插件贡献点 —— 插件把自己「烘进渲染结果」的可变值登记进来；⚠️ resolver 必须在「求值时」读值（登记在 boot 期，求值在请求期算 cache key 时）。 */
class PageCacheKeyRegistry
{
    /** @var array<string, callable(): string> 贡献项 key → resolver */
    protected array $parts = [];

    /** 登记一个贡献项（同 key 二次登记 = 覆盖，upgrade-friendly）。 */
    public function part(string $key, callable $resolver): static
    {
        $this->parts[$key] = $resolver;

        return $this;
    }

    /**
     * 全部贡献项的当前值（key → 字符串）；⚠️ resolver 抛异常就让它抛 —— 吞掉会让这一项**静默**从 key 里消失。
     *
     * @return array<string, string>
     */
    public function parts(): array
    {
        $out = [];

        foreach ($this->parts as $key => $resolver) {
            $out[$key] = (string) $resolver();
        }

        return $out;
    }

    /** 贡献项拼成 cache key 的一段（按 key 排序 → 顺序稳定）；⚠️ 排序是必须的 —— 注册顺序随插件装载顺序变。 */
    public function fingerprint(): string
    {
        $parts = $this->parts();
        ksort($parts);

        $out = [];
        foreach ($parts as $key => $value) {
            $out[] = $key.'='.$value;
        }

        return implode(';', $out);
    }
}
