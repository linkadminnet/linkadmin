<?php

namespace App\Common\Services\Config;

/**
 * 系统设置读取器 —— **请求级**的整表快照 holder。
 * ⚠️ **为什么单独一个类**：`SettingsService` 是**静态门面**（`setting()` 走它），静态属性会**跨请求存活** ⇒ 不能拿它存值；本类是**容器单例** ⇒ 实例属性天然是**请求级**的（**请求级 ≠ 进程级**）；快照机制本身在 {@see TableSnapshot} —— 与插件配置共用一份。
 *
 * @see SettingsService::snapshot() 取值链的落点
 */
class SettingsReader
{
    /** 快照机制（持有请求级 memo）—— 与插件配置共用 {@see TableSnapshot}。 */
    private ?TableSnapshot $table = null;

    /**
     * 整表快照 —— **一次请求内只读一次共享缓存**。
     *
     * @return array<string, string|null> key => 表里的原始值（null = 该行的 value 是 NULL）
     */
    public function snapshot(): array
    {
        return $this->table()->memo();
    }

    /**
     * 作废请求内的 memo —— **写侧调**（`SettingsService::set()` / `flush()` 之后）。
     * ⚠️ 必须调：写完库若还留着旧副本 → 同请求内 `setting('k')` 读到旧值（静默失效）。
     */
    public function forget(): void
    {
        $this->table()->forgetMemo();
    }

    private function table(): TableSnapshot
    {
        return $this->table ??= SettingsService::tableSnapshot();
    }
}
