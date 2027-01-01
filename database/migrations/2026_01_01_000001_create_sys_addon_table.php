<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `sys_addon` 表结构初始化（框架）· 【表注释】插件清单。
 * ⚠️ 建表基线即终态 —— 直接改基线，不补增量迁移；结构从开发库 SHOW CREATE TABLE 的真实结构反推（7 列）。
 */
return new class extends Migration
{
    public function up(): void
    {
        // ⚠️ **已有同名表就不重复建** —— 台账被清空（而表还在）时 migrate 会重跑本文件，没有这个守卫就撞「表已存在」→ 整条迁移链断在这里。
        if (Schema::hasTable('sys_addon')) {
            return;
        }

        Schema::create('sys_addon', function (Blueprint $t) {
            $t->unsignedBigInteger('id', true)->primary()->comment('主键ID');
            $t->string('name', 64)->comment('插件名');
            $t->tinyInteger('status')->default(0)->comment('状态：0=停用 1=启用');
            $t->unsignedBigInteger('created_aid')->nullable()->comment('创建人ID');
            $t->dateTime('created_at')->nullable()->comment('创建时间');
            $t->unsignedBigInteger('updated_aid')->nullable()->comment('更新人ID');
            $t->dateTime('updated_at')->nullable()->comment('更新时间');
            $t->unique('name', 'uk_name');
            $t->charset('utf8mb4');
            $t->collation('utf8mb4_unicode_ci');
            $t->comment('插件清单');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_addon');
    }
};
