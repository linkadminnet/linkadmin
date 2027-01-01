<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `sys_password_reset` 表结构初始化（框架）；⚠️ 建表基线即终态 —— 直接改基线，不补增量迁移；结构从开发库 SHOW CREATE TABLE 的真实结构反推（6 列）。
 * 【表注释】密码重置令牌
 */
return new class extends Migration
{
    public function up(): void
    {
        // ⚠️ **已有同名表就不重复建** —— 台账被清空(而表还在)时, migrate 会重跑本文件,没有这个守卫就撞「表已存在」→ 整条迁移链断在这里。
        if (Schema::hasTable('sys_password_reset')) {
            return;
        }

        Schema::create('sys_password_reset', function (Blueprint $t) {
            $t->unsignedBigInteger('id', true)->primary()->comment('主键ID');
            $t->string('email', 200)->comment('账号邮箱');
            $t->string('guard', 16)->default('web')->comment('身份域');
            $t->string('token', 200)->comment('重置令牌');
            $t->dateTime('created_at')->nullable()->comment('创建时间');
            $t->dateTime('updated_at')->nullable()->comment('更新时间');
            $t->unique(['guard', 'email', 'token'], 'uk_guard_email_token');
            $t->charset('utf8mb4');
            $t->collation('utf8mb4_unicode_ci');
            $t->comment('密码重置令牌');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_password_reset');
    }
};
