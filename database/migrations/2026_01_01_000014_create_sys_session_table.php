<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `sys_session` 表结构初始化（框架）· 【表注释】会话存储。
 * ⚠️ 建表基线即终态 —— 直接改基线，不补增量迁移；结构从开发库 SHOW CREATE TABLE 的真实结构反推（6 列）。
 */
return new class extends Migration
{
    public function up(): void
    {
        // ⚠️ **已有同名表就不重复建** —— 台账被清空（而表还在）时 migrate 会重跑本文件，没有这个守卫就撞「表已存在」→ 整条迁移链断在这里。
        if (Schema::hasTable('sys_session')) {
            return;
        }

        Schema::create('sys_session', function (Blueprint $t) {
            $t->string('id', 128)->comment('会话 ID');
            $t->unsignedBigInteger('user_id')->nullable()->comment('登录用户 ID');
            $t->string('ip_address', 45)->nullable()->comment('客户端 IP');
            $t->string('user_agent', 255)->nullable()->comment('客户端 UA');
            $t->longText('payload')->comment('会话数据');
            $t->unsignedInteger('last_activity')->default(0)->comment('最后活动时间');
            $t->primary('id');
            $t->index('last_activity', 'idx_last_activity');
            $t->index('user_id', 'idx_user_id');
            $t->charset('utf8mb4');
            $t->collation('utf8mb4_unicode_ci');
            $t->comment('会话存储');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_session');
    }
};
