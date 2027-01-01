<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ⚠️ 迁移压平后唯一保留的数据迁移 —— `sys_addon` 是 addon engine 判权的唯一来源（`AddonEnableCommand` 写 status，`AddonServiceProvider::boot()` 按 status 决定是否装载）。
 */
return new class extends Migration
{
    public function up(): void
    {
        $addonsDir = base_path('addons');
        if (! is_dir($addonsDir)) {
            return;
        }

        $count = 0;

        foreach (scandir($addonsDir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if ($entry === 'install') {
                // install 是安装向导，不是真 addon（addon.json 里 system:true）
                continue;
            }

            $addonJson = $addonsDir.DIRECTORY_SEPARATOR.$entry.DIRECTORY_SEPARATOR.'addon.json';
            if (! is_file($addonJson)) {
                continue;
            }

            $manifest = json_decode(file_get_contents($addonJson), true);
            if (! is_array($manifest) || empty($manifest['name'])) {
                continue;
            }

            $name = (string) $manifest['name'];

            if (DB::table('sys_addon')->where('name', $name)->exists()) {
                continue;
            }

            DB::table('sys_addon')->insert([
                'name' => $name,
                'status' => 0,  // 默认「已装未启用」——安全默认值
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $count++;
        }

        if ($count > 0) {
            echo "[sys_addon init] synced {$count} addon(s) from addon.json\n";
        }
    }

    public function down(): void
    {
        // down() 不主动删行（sys_addon 是 framework 的状态表，保留历史）
    }
};
