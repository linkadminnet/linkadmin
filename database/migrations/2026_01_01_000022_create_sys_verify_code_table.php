<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `sys_verify_code` 表结构初始化（框架）；⚠️ 建表基线即终态 —— 直接改基线，不补增量迁移；结构从开发库 SHOW CREATE TABLE 的真实结构反推（12 列）。
 * 【表注释】验证码
 */
return new class extends Migration
{
    public function up(): void
    {
        // ⚠️ **已有同名表就不重复建** —— 台账被清空（而表还在）时 migrate 会重跑本文件，没有这个守卫就撞「表已存在」→ 整条迁移链断在这里。
        if (Schema::hasTable('sys_verify_code')) {
            return;
        }

        Schema::create('sys_verify_code', function (Blueprint $t) {
            $t->unsignedBigInteger('id', true)->primary()->comment('主键ID');
            $t->string('channel', 20)->comment('渠道');
            $t->string('receiver', 200)->comment('接收方');
            $t->string('scene', 32)->comment('场景');
            $t->string('code_hash', 64)->comment('验证码哈希');
            $t->unsignedInteger('attempts')->default(0)->comment('验证尝试次数');
            $t->dateTime('expires_at')->nullable()->comment('过期时间');
            $t->dateTime('consumed_at')->nullable()->comment('消费时间');
            $t->string('ip', 45)->nullable()->comment('请求 IP');
            $t->string('provider_name', 64)->nullable()->comment('渠道实现');
            $t->dateTime('created_at')->nullable()->comment('创建时间');
            $t->dateTime('updated_at')->nullable()->comment('更新时间');
            $t->index(['ip', 'created_at'], 'idx_ip_created_at');
            $t->index(['receiver', 'channel', 'scene', 'consumed_at'], 'idx_receiver_channel_scene_consumed_at');
            $t->charset('utf8mb4');
            $t->collation('utf8mb4_unicode_ci');
            $t->comment('验证码');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_verify_code');
    }
};
