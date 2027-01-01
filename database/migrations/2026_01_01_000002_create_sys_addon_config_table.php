<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `sys_addon_config` 表结构初始化（框架）；⚠️ 建表基线即终态 —— 直接改基线，不补增量迁移；结构从开发库 SHOW CREATE TABLE 的真实结构反推（8 列）。
 * 【表注释】插件配置（addon + key 唯一；字段定义见各插件的 config.php）
 */
return new class extends Migration
{
    public function up(): void
    {
        // ⚠️ **已有同名表就不重复建** —— 台账被清空（而表还在）时 migrate 会重跑本文件，没有这个守卫就撞「表已存在」→ 整条迁移链断在这里。
        if (Schema::hasTable('sys_addon_config')) {
            return;
        }

        Schema::create('sys_addon_config', function (Blueprint $t) {
            $t->unsignedBigInteger('id', true)->primary()->comment('主键ID');
            $t->string('addon', 64)->default('')->comment('插件名');
            $t->string('key', 64)->default('')->comment('配置键');
            $t->text('value')->comment('配置值');
            $t->unsignedBigInteger('created_aid')->nullable()->comment('创建人ID');
            $t->dateTime('created_at')->nullable()->comment('创建时间');
            $t->unsignedBigInteger('updated_aid')->nullable()->comment('更新人ID');
            $t->dateTime('updated_at')->nullable()->comment('更新时间');
            $t->unique(['addon', 'key'], 'uk_addon_key');
            $t->charset('utf8mb4');
            $t->collation('utf8mb4_unicode_ci');
            $t->comment('插件配置（addon + key 唯一；字段定义见各插件的 config.php）');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_addon_config');
    }
};
