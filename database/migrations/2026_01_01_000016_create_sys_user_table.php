<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `sys_user` 表结构初始化（框架）；⚠️ 建表基线即终态 —— 直接改基线，不补增量迁移；结构从开发库 SHOW CREATE TABLE 的真实结构反推（17 列）。
 * 【表注释】用户
 */
return new class extends Migration
{
    public function up(): void
    {
        // ⚠️ **已有同名表就不重复建** —— 台账被清空（而表还在）时 migrate 会重跑本文件，没有这个守卫就撞「表已存在」→ 整条迁移链断在这里。
        if (Schema::hasTable('sys_user')) {
            return;
        }

        Schema::create('sys_user', function (Blueprint $t) {
            $t->unsignedBigInteger('id', true)->primary()->comment('主键ID');
            $t->string('username', 64)->nullable()->comment('用户名');
            $t->string('password', 255)->nullable()->comment('密码');
            $t->string('mobile', 32)->nullable()->default('')->comment('手机号');
            $t->string('email', 64)->nullable()->comment('邮箱');
            $t->string('locale', 16)->nullable()->comment('语言偏好');
            $t->string('nickname', 128)->nullable()->default('')->comment('昵称');
            $t->string('avatar_url', 256)->nullable()->default('')->comment('头像地址');
            $t->boolean('gender')->nullable()->default(false)->comment('性别');
            $t->unsignedBigInteger('group_id')->nullable()->comment('用户组 ID');
            $t->boolean('status')->nullable()->default(false)->comment('状态：1 正常 2 屏蔽');
            $t->string('last_logged_ip', 64)->nullable()->comment('最后登录 IP');
            $t->dateTime('last_logged_at')->nullable()->comment('最后登录时间');
            $t->dateTime('password_changed_at')->nullable()->comment('密码修改时间');
            $t->string('remember_token', 100)->nullable()->comment('记住我令牌（remember-me）');
            $t->dateTime('created_at')->nullable()->comment('创建时间');
            $t->dateTime('updated_at')->nullable()->comment('更新时间');
            $t->index('created_at', 'idx_created_at');
            $t->index('email', 'idx_email');
            $t->index('gender', 'idx_gender');
            $t->index('group_id', 'idx_group_id');
            $t->index('mobile', 'idx_mobile');
            $t->unique('username', 'uk_username');
            $t->charset('utf8mb4');
            $t->collation('utf8mb4_unicode_ci');
            $t->comment('用户');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_user');
    }
};
