<?php

namespace App\Common\Support\Rbac;

/**
 * 规则写入器 —— 框架规则树（`config/rbac.php`）与插件规则（`addons/<n>/rbac.php`）**共用**；⚠️ 本类只管「写」：父节点行 id 由调用方解析好传进来 —— 框架侧用进程内 `name → id` 映射（省查询），插件侧按名字查库（规则可能还没落库）；两种语义不同，不强行合并。
 */
class RuleWriter
{
    /**
     * 把一条规则 upsert 进规则表。
     *
     * @param  class-string  $model  规则模型（`AdminRule` / `UserRule`）
     * @param  array<string, mixed>  $payload  要写的列（`name` / `guard` 必填）
     * @param  int  $parentId  父节点行 id（0 = 顶级）
     * @param  bool  $compare  true = 内容一致就跳过（不写库、不动 `updated_at`）
     * @return array{status: string, id: int} status = `written` / `unchanged`
     */
    public function upsert(string $model, array $payload, int $parentId = 0, bool $compare = false): array
    {
        $name = (string) ($payload['name'] ?? '');
        $guard = (string) ($payload['guard'] ?? '');

        $payload['parent_id'] = $parentId;
        $payload['updated_at'] = now();

        // ⚠️ `Builder::update()` / `insert()` 都不经过 Eloquent 的 setAttribute → 模型的 array cast 不生效 → `title_i18n` 是数组时直接塞进 SQL 会抛 "Array to string conversion" → 这里统一编码成 JSON 字符串。
        if (is_array($payload['title_i18n'] ?? null)) {
            $payload['title_i18n'] = json_encode($payload['title_i18n'], JSON_UNESCAPED_UNICODE);
        }

        $existing = $model::query()
            ->where('name', $name)
            ->where('guard', $guard)
            ->first();

        if ($existing) {
            if ($compare && $this->isSameContent($existing, $payload)) {
                return ['status' => 'unchanged', 'id' => (int) $existing->id];
            }

            $model::query()->where('id', $existing->id)->update($payload);

            return ['status' => 'written', 'id' => (int) $existing->id];
        }

        $payload['created_at'] = now();

        // ⚠️ `insertGetId` 拿自增 id —— 子节点的 parent_id 要用它（父先子后）。
        $id = (int) $model::query()->insertGetId($payload);

        // ⚠️ 新建时把 `sort` 定成自己的 id —— 排序值 = 建行顺序；之后只在「拖动排序」时改这一列 → sync 不碰它，手工排的顺序不会被冲掉；声明了 `sort` 的插件例外 —— 位置由插件说了算（载荷里带了 sort 就用它）。
        $model::query()->where('id', $id)->update(['sort' => (int) ($payload['sort'] ?? $id)]);

        return ['status' => 'written', 'id' => $id];
    }

    /**
     * 库里已有的行与要写的 payload 内容是否一致（忽略 `updated_at` / `created_at`）；⚠️ 布尔值必须统一归一 —— DB 里 `is_menu` / `status` 是 tinyint、模型 cast 成 bool，直接 `(string)` 比较会把 `false` 转成 `''`（与 `0` 不等）。
     */
    public function isSameContent(object $existing, array $payload): bool
    {
        foreach ($payload as $col => $want) {
            if ($col === 'updated_at' || $col === 'created_at') {
                continue;
            }

            $have = $existing->{$col} ?? null;

            // `title_i18n` 是 JSON → 解码成数组比（忽略键序）
            if ($col === 'title_i18n') {
                if ($this->decodeJson($have) != $this->decodeJson($want)) {
                    return false;
                }

                continue;
            }

            if ($this->cmpVal($have) !== $this->cmpVal($want)) {
                return false;
            }
        }

        return true;
    }

    /** 归一化成可比较的字符串（bool → '1'/'0'，null → ''）。 */
    protected function cmpVal(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if ($value === null) {
            return '';
        }

        return (string) $value;
    }

    /** JSON 字符串 / 数组 → 数组（解不开就当空数组）。 */
    protected function decodeJson(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }
}
