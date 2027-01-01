<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `sys_login_log` 表结构初始化（框架）；⚠️ 建表基线即终态 —— 直接改基线，不补增量迁移，结构从开发库 SHOW CREATE TABLE 的真实结构反推（10 列）。
 * 【表注释】登录日志
 */
return new class extends Migration
{
    public function up(): void
    {
        // ⚠️ **已有同名表就不重复建** —— 台账被清空（而表还在）时 migrate 会重跑本文件，没有这个守卫就撞「表已存在」→ 整条迁移链断在这里。
        if (Schema::hasTable('sys_login_log')) {
            return;
        }

        Schema::create('sys_login_log', function (Blueprint $t) {
            $t->unsignedBigInteger('id', true)->primary()->comment('主键ID');
            $t->unsignedBigInteger('account_id')->nullable()->comment('账号 ID');
            $t->string('account_type', 16)->default('user')->comment('主体类型');
            $t->string('account_name', 100)->comment('账号名称');
            $t->string('channel', 20)->default('password')->comment('登录方式');
            $t->boolean('status')->comment('结果：1 成功 0 失败');
            $t->string('reason', 50)->nullable()->comment('失败原因');
            $t->string('ip', 64)->nullable()->comment('客户端 IP');
            $t->text('user_agent')->nullable()->comment('客户端 UA');
            $t->dateTime('created_at')->nullable()->comment('创建时间');
            $t->index('account_id', 'idx_account_id');
            $t->index(['account_id', 'status', 'created_at'], 'idx_account_id_status_created_at');
            $t->index(['account_type', 'account_id'], 'idx_account_type_account_id');
            $t->index('reason', 'idx_reason');
            $t->index(['status', 'created_at'], 'idx_status_created_at');
            $t->charset('utf8mb4');
            $t->collation('utf8mb4_unicode_ci');
            $t->comment('登录日志');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_login_log');
    }
};
