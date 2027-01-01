<?php

namespace App\Common\Support\Rbac;

/**
 * **授权单元集合** —— 一个授权单元 `rules` 列解析后的结果。
 * ⚠️ `rules` 只有两种形态：`*` = 本域全量 · 数字 = 规则 ID（逗号分隔）；交集 = 上级角色的权限上限；没有端级通配（`admin:*` 等已废除）。
 */
final class GrantSet
{
    /** `*` —— 本域全量。 */
    protected bool $universal = false;

    /** 规则 ID：`id => true`。 */
    protected array $ruleIds = [];

    public function __construct(bool $universal = false, array $ruleIds = [])
    {
        $this->universal = $universal;
        foreach ($ruleIds as $id) {
            $this->ruleIds[(int) $id] = true;
        }
    }

    /** 解析 `rules` 列（逗号串）。 */
    public static function parse(?string $raw): self
    {
        $raw = trim((string) $raw, ", \t\n\r\0\x0B");

        return $raw === '' ? new self : self::fromTokens(explode(',', $raw));
    }

    /**
     * 由 token 列表构造（`*` / 数字）。
     * ⚠️ 认不出来的 token 直接忽略 —— 一个脏值不该让整个角色的权限归零。
     */
    private static function fromTokens(iterable $tokens): self
    {
        $set = new self;

        foreach ($tokens as $token) {
            $token = trim((string) $token);
            if ($token === '') {
                continue;
            }

            if ($token === '*') {
                $set->universal = true;

                continue;
            }

            if (ctype_digit($token)) {
                $set->ruleIds[(int) $token] = true;
            }
        }

        return $set;
    }

    public function isEmpty(): bool
    {
        return ! $this->universal && $this->ruleIds === [];
    }

    /** 是否本域全量（`*`）。 */
    public function isUniversal(): bool
    {
        return $this->universal;
    }

    /** 规则 ID 列表（已排序）。 */
    public function ruleIds(): array
    {
        $out = array_keys($this->ruleIds);
        sort($out);

        return $out;
    }

    public function hasRuleId(int $id): bool
    {
        return isset($this->ruleIds[$id]);
    }

    /** 并集（多个角色的授权合并）。 */
    public function union(self $other): self
    {
        if ($this->universal || $other->universal) {
            return new self(true);
        }

        $out = new self;
        $out->ruleIds = $this->ruleIds + $other->ruleIds;

        return $out;
    }

    /**
     * 交集（上级角色限定权限）。
     * ⚠️ `*` 是最宽的 → 与它相交等于对方；两边都没有的规则 id → 收窄掉。
     */
    public function intersect(self $other): self
    {
        if ($this->universal) {
            return $other;
        }
        if ($other->universal) {
            return $this;
        }

        $out = new self;
        $out->ruleIds = array_intersect_key($this->ruleIds, $other->ruleIds);

        return $out;
    }

    /** 回写成 `rules` 列的字符串（顺序固定 → 同一份授权每次生成同一个串）。 */
    public function toString(): string
    {
        if ($this->universal) {
            return '*';
        }

        return implode(',', $this->ruleIds());
    }
}
