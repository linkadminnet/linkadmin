<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/** 框架层 seeder 编排 —— 只放**框架横切数据**，业务演示数据一律不在这里。⚠️ center 的 13 个业务演示 seeder 已迁到 `addons/center/database/seeders/`。 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // v2.19 RBAC：LinkAdmin 自研风格 —— 建 builtin rules + groups。**必需**。
        // 缺了后台菜单会空、权限会全拒，故用 require() 硬失败。
        $this->require(RuleSeeder::class);

        // v2.19: 菜单从 sys_staff_rule 迁移到 sys_auth_rule 由 migration 处理，
        //        核心菜单由 AdminServiceProvider::syncCoreMenus() 在 boot 时同步。
        $this->maybe(SettingSeeder::class);   // 系统设置 KV
        $this->maybe(RegionSeeder::class);    // 行政区划（需自备 CSV）
    }

    /** 调一个 seeder；类不存在时静默 skip（可选 seeder）。 */
    private function maybe(string $class): void
    {
        if (class_exists($class)) {
            $this->call($class);
        }
    }

    /** 必需 seeder：文件不存在抛 RuntimeException，阻止 db:seed 走完半吊子状态。 */
    private function require(string $class): void
    {
        if (! class_exists($class)) {
            throw new \RuntimeException("Required seeder not found: {$class}");
        }
        $this->call($class);
    }
}
