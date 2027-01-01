<?php

namespace Database\Seeders;

use App\Common\Models\Setting;
use App\Common\Services\Config\SettingSchemaService;
use Illuminate\Database\Seeder;

/**
 * 预置系统设置项 —— **字段定义在 `config/setting.php`**，本种子只负责把**出厂默认值**落成行；⚠️ 幂等：重复跑安全，**绝不覆盖管理员改过的值**（行已存在就跳过）。
 * ⚠️ 「行不存在」时 `setting()` 会回落到文件里的出厂值 → 本种子不是必需的，跑它只是为了让表里有一份显式的初始值。
 */
class SettingSeeder extends Seeder
{
    public function run(): void
    {
        $schema = app(SettingSchemaService::class);

        // ⚠️ 一次 `pluck('key')` 建集合 + 缺失的批量 `insert()` —— 逐键 `exists()` + `create()` 是 2×N 条 SQL。
        $existing = Setting::query()->pluck('key')->flip();
        $now = now();

        $rows = [];
        foreach ($schema->fieldMap() as $key => $field) {
            if ($existing->has($key)) {
                continue;   // 已有行 → 保留管理员配出来的值
            }

            // ⚠️ 时间戳照 `create()` 的口径自己填（批量 `insert()` 不走模型的时间戳自动填充）。
            $rows[] = [
                'key' => $key,
                'value' => (string) ($field['default'] ?? ''),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows !== []) {
            Setting::query()->insert($rows);
        }
    }
}
