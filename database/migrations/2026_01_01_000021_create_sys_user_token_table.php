<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `sys_user_token` 表结构初始化（框架）· 【表注释】开放 API token。
 * ⚠️ 建表基线即终态 —— 直接改基线，不补增量迁移；结构从开发库 SHOW CREATE TABLE 的真实结构反推（13 列）。
 */
return new class extends Migration
{
    public function up(): void
    {
        // ⚠️ **已有同名表就不重复建** —— 台账被清空（而表还在）时 migrate 会重跑本文件，没有这个守卫就撞「表已存在」→ 整条迁移链断在这里。
        if (Schema::hasTable('sys_user_token')) {
            return;
        }

        Schema::create('sys_user_token', function (Blueprint $t) {
            $t->unsignedBigInteger('id', true)->primary()->comment('主键ID');
            $t->unsignedBigInteger('user_id')->comment('归属用户 ID');
            $t->string('client_type', 16)->default('user')->comment('签发类型');
            $t->string('guard', 16)->default('api')->comment('身份域');
            $t->string('token_prefix', 16)->default('')->comment('token 前缀');
            $t->string('token_hash', 64)->comment('token 哈希');
            $t->dateTime('expires_at')->nullable()->comment('过期时间');
            $t->dateTime('revoked_at')->nullable()->comment('吊销时间');
            $t->dateTime('last_used_at')->nullable()->comment('最后使用时间');
            $t->string('ip', 45)->default('')->comment('签发 IP');
            $t->string('user_agent', 255)->default('')->comment('签发 UA');
            $t->dateTime('created_at')->nullable()->comment('创建时间');
            $t->dateTime('updated_at')->nullable()->comment('更新时间');
            $t->index('token_hash', 'idx_token_hash');
            $t->index('user_id', 'idx_user_id');
            $t->index(['user_id', 'revoked_at'], 'idx_user_id_revoked_at');
            $t->charset('utf8mb4');
            $t->collation('utf8mb4_unicode_ci');
            $t->comment('开放 API token');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_user_token');
    }
};
