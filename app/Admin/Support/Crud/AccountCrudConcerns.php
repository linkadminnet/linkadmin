<?php

namespace App\Admin\Support\Crud;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * **账号 CRUD**（用户 / 管理员）的公共骨架 —— 关键词搜索、登录次数统计。
 * ⚠️ 两侧的 `renderForm()` / `mapListItems()` 的 map 主体 / `indexQuery()` 的可见范围与筛选差异是真实的（管理员侧含安全控制与批量判定）→ 不进这里。
 */
trait AccountCrudConcerns
{
    /**
     * 关键词搜索 —— 多列 OR `like`。
     *
     * @param  array<int, string>  $columns  至少一列
     */
    protected function applyKeywordSearch(Builder $q, array $data, array $columns): void
    {
        if (empty($data['search']) || $columns === []) {
            return;
        }

        $s = $data['search'];
        $q->where(function ($x) use ($s, $columns) {
            $head = array_shift($columns);
            $x->where($head, 'like', "%{$s}%");
            foreach ($columns as $column) {
                $x->orWhere($column, 'like', "%{$s}%");
            }
        });
    }

    /**
     * 表单页视图变量 —— 登录次数统计（管理员可改写 → 放行被频次限制挡住的账号）。
     *
     * @param  callable(int): array<string, int>  $counts  取统计值（用户 = `LoginStatService::counts`；管理员 = `::adminCounts`）
     */
    protected function withLoginStats(?Model $account, callable $counts): void
    {
        $this->view->with('loginStats', $counts($account ? (int) $account->getKey() : 0));
    }
}
