<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `sys_audit_log` 表结构初始化（框架）；⚠️ 建表基线即终态 —— 直接改基线，不补增量迁移；结构从开发库 SHOW CREATE TABLE 的真实结构反推（21 列）。
 * 【表注释】后台操作日志
 */
return new class extends Migration
{
    public function up(): void
    {
        // ⚠️ **已有同名表就不重复建** —— 台账被清空（而表还在）时 migrate 会重跑本文件，没有这个守卫就撞「表已存在」→ 整条迁移链断在这里。
        if (Schema::hasTable('sys_audit_log')) {
            return;
        }

        Schema::create('sys_audit_log', function (Blueprint $t) {
            $t->unsignedBigInteger('id', true)->primary()->comment('主键ID');
            $t->unsignedBigInteger('account_id')->nullable()->comment('操作人 ID');
            $t->string('account_type', 16)->default('user')->comment('主体类型');
            $t->string('account_name', 100)->nullable()->comment('操作人名称');
            $t->string('account_email', 200)->nullable()->comment('操作人邮箱');
            $t->json('role_keys')->nullable()->comment('角色标识');
            $t->json('permission_keys')->nullable()->comment('权限标识');
            $t->string('action', 50)->nullable()->comment('动作');
            $t->string('resource', 100)->nullable()->comment('资源');
            $t->string('target_type', 100)->nullable()->comment('目标类型');
            $t->unsignedBigInteger('target_id')->nullable()->comment('目标记录 ID');
            $t->string('target_label', 200)->nullable()->comment('目标名称');
            $t->string('method', 10)->nullable()->comment('请求方法');
            $t->string('path', 500)->nullable()->comment('请求路径');
            $t->string('route_name', 100)->nullable()->comment('路由名');
            $t->string('ip', 64)->nullable()->comment('客户端 IP');
            $t->text('user_agent')->nullable()->comment('客户端 UA');
            $t->json('method_extra')->nullable()->comment('附加上下文');
            $t->boolean('status')->default(true)->comment('结果：1 成功 0 失败');
            $t->text('error_message')->nullable()->comment('错误信息');
            $t->dateTime('created_at')->nullable()->comment('创建时间');
            $t->index('account_id', 'idx_account_id');
            $t->index(['account_type', 'account_id'], 'idx_account_type_account_id');
            $t->index('action', 'idx_action');
            $t->index('created_at', 'idx_created_at');
            $t->index('ip', 'idx_ip');
            $t->index('path', 'idx_path');
            $t->charset('utf8mb4');
            $t->collation('utf8mb4_unicode_ci');
            $t->comment('后台操作日志');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_audit_log');
    }
};
