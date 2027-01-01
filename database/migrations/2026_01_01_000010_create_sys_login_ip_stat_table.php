<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `sys_login_ip_stat` 表结构初始化（框架）。⚠️ 由 migration-squash 生成器产出 —— 不要手改结构（会被下次重新生成覆盖）。
 * 【表注释】来源 IP 登录统计
 */
return new class extends Migration
{
    public function up(): void
    {
        // ⚠️ 已有同名表就跳过 —— 台账被清空而表还在时 migrate 会重跑本文件，撞「表已存在」→ 整条迁移链断在这里。
        if (Schema::hasTable('sys_login_ip_stat')) {
            return;
        }

        Schema::create('sys_login_ip_stat', function (Blueprint $t) {
            $t->unsignedBigInteger('id', true)->primary()->comment('主键ID');
            $t->string('ip', 64)->comment('来源 IP');
            $t->unsignedInteger('hourly_count')->default(0)->comment('本小时尝试次数');
            $t->unsignedInteger('hourly_bucket')->default(0)->comment('小时计数桶');
            $t->dateTime('created_at')->nullable()->comment('创建时间');
            $t->dateTime('updated_at')->nullable()->comment('更新时间');
            $t->unique('ip', 'uk_ip');
            $t->charset('utf8mb4');
            $t->collation('utf8mb4_unicode_ci');
            $t->comment('来源 IP 登录统计');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_login_ip_stat');
    }
};
