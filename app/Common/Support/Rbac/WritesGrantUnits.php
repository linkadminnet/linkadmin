<?php

namespace App\Common\Support\Rbac;

use App\Common\Models\AdminRole;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * **授权单元**（后台角色 / 前台用户组）upsert 的公共骨架 —— 插件内置（`RuleRegistrar`）与框架内置（`BuiltinRuleService`）共用。
 * ⚠️ 归属语义两侧不同：插件路径 owner = 插件名（且要做「别覆盖别的归属」检查），框架路径 owner = `framework`（不检查）—— 值由调用方传进来，绝不能混。
 */
trait WritesGrantUnits
{
    /**
     * upsert 一个授权单元：`firstOrNew(alias)` → 归属占用检查（可选）→ `rules` 列 NOT NULL 兜底
     * → 公共列（name / note / status / owner）→ 域相关列（回调）→ 解析 rules（回调）→ save → 统计。
     *
     * @param  class-string<Model>  $modelClass  角色 / 用户组模型
     * @param  array<string, mixed>  $cfg  声明（`alias` / `name` / `note` / `rules` / `parent_id`）
     * @param  string  $alias  机器键（唯一）
     * @param  string  $owner  归属值（插件名 / `framework`）
     * @param  bool  $guardOwner  是否做「别覆盖别的归属」检查（**只有插件路径做** —— 防插件互相踩角色）
     * @param  string  $label  日志里的单元名（`内置角色` / `内置用户组`）
     * @param  (callable(Model): void)|null  $fill  写域相关的列（角色侧写 `parent_id`；用户组没有上级 → null）
     * @param  callable(Model): void  $resolveRules  解析声明的 rules 并写进模型（解析不到 → 不写，保持原值）
     * @param  array<int, string>  $snapshotFields  「有没有变」的快照字段列表
     * @param  array<string, int>  $stats  写入统计（就地累加）
     * @return bool  false = 被归属占用检查跳过（`skipped` 已记）
     */
    protected function upsertGrantUnit(
        string $modelClass,
        array $cfg,
        string $alias,
        string $owner,
        bool $guardOwner,
        string $label,
        ?callable $fill,
        callable $resolveRules,
        array $snapshotFields,
        array &$stats,
    ): bool {
        $row = $modelClass::query()->firstOrNew(['alias' => $alias]);

        // ⚠️ 别覆盖别的归属的单元 —— 框架内置（owner='framework'）或别的插件声明的同名单元 → 跳过；owner='custom'（用户自建 / 存量未归属）→ 允许接管。
        if ($guardOwner && $row->exists) {
            $existing = (string) $row->owner;
            if ($existing !== $owner && $existing !== 'custom') {
                Log::warning("[admin-menu] {$owner}: {$label} '{$alias}' 已被其它归属（{$existing}）占用 → 跳过");
                $stats['skipped']++;

                return false;
            }
        }

        $before = $this->grantUnitSnapshot($row, $snapshotFields);

        // ⚠️ `rules` 列是 NOT NULL —— 新建的行一次都不写会 500（MySQL strict：「Field 'rules' doesn't have a default value」）。
        if (! array_key_exists('rules', $row->getAttributes())) {
            $row->rules = '';
        }

        // ⚠️ 声明键跟表的列名一致：`alias` = 机器键（唯一）· `name` = 显示名 · `note` = 备注
        $row->name = (string) ($cfg['name'] ?? '');
        $row->note = (string) ($cfg['note'] ?? '');
        $row->status = true;
        // ⚠️ 不写 `sort` —— 排序值 = 建行 id（见 `HasSortById`）→ 声明顺序即列表顺序。
        $row->owner = $owner;

        if ($fill !== null) {
            $fill($row);
        }

        $resolveRules($row);

        $row->save();

        $stats[$before === $this->grantUnitSnapshot($row, $snapshotFields) ? 'unchanged' : 'written']++;

        return true;
    }

    /**
     * 授权单元行的**同步相关字段**快照 —— 用来判断「真的改了」还是「没变」。
     * ⚠️ 走 `getAttributes()`（原始列）—— 不能读 `$row->rules`：那是关系方法，新建的行还没这一列时读属性会触发 `getRelationValue()` → 报 "Undefined property"。
     *
     * @param  array<int, string>  $fields
     * @return array<string, string>
     */
    protected function grantUnitSnapshot(Model $row, array $fields): array
    {
        $attrs = $row->getAttributes();

        $out = [];
        foreach ($fields as $field) {
            $value = $attrs[$field] ?? '';
            // bool（`status = true`）与库里的 0/1 归一到同一个标量，否则「没变」会被误判成「变了」
            $out[$field] = (string) (is_bool($value) ? (int) $value : $value);
        }

        return $out;
    }

    /** 角色名 → 角色 id（声明里的 `parent_id` 写的是**角色名**）；⚠️ 找不到 → 0（根级）。 */
    protected function resolveRoleId(string $name): int
    {
        $name = trim($name);
        if ($name === '' || ctype_digit($name)) {
            return (int) $name;
        }

        return (int) AdminRole::query()->where('alias', $name)->value('id');
    }
}
