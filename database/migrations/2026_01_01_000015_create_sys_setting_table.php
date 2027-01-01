<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `sys_setting` 表结构初始化（框架）。⚠️ 由 migration-squash 生成器产出 —— 不要手改结构（会被下次重新生成覆盖）。
 * 【表注释】系统设置 KV（唯一键 = key；字段定义见 config/setting.php）
 */
return new class extends Migration
{
    public function up(): void
    {
        // ⚠️ 已有同名表就跳过 —— 台账被清空而表还在时 migrate 会重跑本文件，撞「表已存在」→ 整条迁移链断在这里。
        if (Schema::hasTable('sys_setting')) {
            return;
        }

        Schema::create('sys_setting', function (Blueprint $t) {
            $t->unsignedBigInteger('id', true)->primary()->comment('主键ID');
            $t->string('key', 100)->comment('配置键');
            $t->text('value')->nullable()->comment('配置值');
            $t->unsignedBigInteger('created_aid')->nullable()->comment('创建人ID');
            $t->dateTime('created_at')->nullable()->comment('创建时间');
            $t->unsignedBigInteger('updated_aid')->nullable()->comment('更新人ID');
            $t->dateTime('updated_at')->nullable()->comment('更新时间');
            $t->unique('key', 'uk_key');
            $t->charset('utf8mb4');
            $t->collation('utf8mb4_unicode_ci');
            $t->comment('系统设置 KV（唯一键 = key；字段定义见 config/setting.php）');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_setting');
    }
};
