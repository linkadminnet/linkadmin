<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `sys_admin_login_stat` 表结构初始化（框架）；⚠️ 建表基线即终态 —— 直接改基线，不补增量迁移，结构从开发库 SHOW CREATE TABLE 的真实结构反推（9 列）。
 * 【表注释】管理员登录次数统计
 */
return new class extends Migration
{
    public function up(): void
    {
        // ⚠️ **已有同名表就不重复建** —— 台账被清空（而表还在）时 migrate 会重跑本文件，没有这个守卫就撞「表已存在」→ 整条迁移链断在这里。
        if (Schema::hasTable('sys_admin_login_stat')) {
            return;
        }

        Schema::create('sys_admin_login_stat', function (Blueprint $t) {
            $t->unsignedBigInteger('id', true)->primary()->comment('主键ID');
            $t->unsignedBigInteger('admin_id')->comment('管理员 ID');
            $t->unsignedInteger('total_count')->default(0)->comment('累计尝试次数');
            $t->unsignedInteger('daily_count')->default(0)->comment('今日尝试次数');
            $t->unsignedInteger('daily_bucket')->default(0)->comment('今日计数桶');
            $t->unsignedInteger('hourly_count')->default(0)->comment('本小时尝试次数');
            $t->unsignedInteger('hourly_bucket')->default(0)->comment('小时计数桶');
            $t->dateTime('created_at')->nullable()->comment('创建时间');
            $t->dateTime('updated_at')->nullable()->comment('更新时间');
            $t->unique('admin_id', 'uk_admin_id');
            $t->charset('utf8mb4');
            $t->collation('utf8mb4_unicode_ci');
            $t->comment('管理员登录次数统计');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_admin_login_stat');
    }
};
