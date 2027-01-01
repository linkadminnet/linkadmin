<?php

namespace App\Web\Registries;

use App\Common\Models\User;

/** 账户设置页扩展点注册表 —— 框架「可扩展性」的载体；⚠️ 单行 resolver 抛异常 → 跳过该行（不让一个插件的 bug 搞挂整页）。 */
class UserSettingsRegistry
{
    /** @var array<string, callable(User): array> 行 key → resolver */
    protected array $rows = [];

    /** @var array<int, string> 追加的弹窗视图名 */
    protected array $modals = [];

    /** 追加一行。resolver 收到当前用户，返回行定义。 */
    public function row(string $key, callable $resolver): static
    {
        $this->rows[$key] = $resolver;

        return $this;
    }

    /** 追加一个弹窗视图（页面尾部渲染）。 */
    public function modal(string $view): static
    {
        if (! in_array($view, $this->modals, true)) {
            $this->modals[] = $view;
        }

        return $this;
    }

    /** 已注册的行 → 渲染用数组。 */
    public function rows(User $user): array
    {
        $out = [];

        foreach ($this->rows as $key => $resolver) {
            try {
                $row = $resolver($user);
            } catch (\Throwable $e) {
                continue;
            }

            if (! is_array($row)) {
                continue;
            }

            $row['key'] = $row['key'] ?? $key;
            $out[] = $row;
        }

        return $out;
    }

    /** 已注册的弹窗视图名列表。 */
    public function modals(): array
    {
        return $this->modals;
    }
}
