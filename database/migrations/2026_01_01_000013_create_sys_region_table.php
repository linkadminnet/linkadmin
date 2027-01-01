<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `sys_region` 表结构初始化（框架）；⚠️ 建表基线即终态 —— 直接改基线，不补增量迁移；结构从开发库 SHOW CREATE TABLE 反推（11 列）。
 * 【表注释】行政区划
 */
return new class extends Migration
{
    public function up(): void
    {
        // ⚠️ 已有同名表就不重复建 —— 台账被清空（表还在）时 migrate 会重跑本文件，没有这个守卫就撞「表已存在」→ 整条迁移链断在这里。
        if (Schema::hasTable('sys_region')) {
            return;
        }

        Schema::create('sys_region', function (Blueprint $t) {
            $t->unsignedBigInteger('id', true)->primary()->comment('主键ID');
            $t->unsignedBigInteger('parent_id')->default(0)->comment('父级 ID');
            $t->string('code', 12)->comment('区划代码');
            $t->string('name', 64)->comment('名称');
            $t->string('level', 16)->comment('层级');
            $t->unsignedInteger('weight')->default(0)->comment('权重');
            $t->boolean('status')->default(true)->comment('状态：1 启用 0 停用');
            $t->unsignedBigInteger('created_aid')->nullable()->comment('创建人ID');
            $t->dateTime('created_at')->nullable()->comment('创建时间');
            $t->unsignedBigInteger('updated_aid')->nullable()->comment('更新人ID');
            $t->dateTime('updated_at')->nullable()->comment('更新时间');
            $t->index('level', 'idx_level');
            $t->index('parent_id', 'idx_parent_id');
            $t->unique('code', 'uk_code');
            $t->charset('utf8mb4');
            $t->collation('utf8mb4_unicode_ci');
            $t->comment('行政区划');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_region');
    }
};
