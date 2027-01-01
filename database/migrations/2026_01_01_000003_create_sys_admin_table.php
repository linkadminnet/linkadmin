<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `sys_admin` 表结构初始化（框架）；⚠️ 建表基线即终态 —— 直接改基线，不补增量迁移；结构从开发库 SHOW CREATE TABLE 反推（18 列）。
 * 【表注释】后台管理员
 */
return new class extends Migration
{
    public function up(): void
    {
        // ⚠️ 已有同名表就不重复建 —— 台账被清空（表还在）时 migrate 会重跑本文件，没有这个守卫就撞「表已存在」→ 整条迁移链断在这里。
        if (Schema::hasTable('sys_admin')) {
            return;
        }

        Schema::create('sys_admin', function (Blueprint $t) {
            $t->unsignedBigInteger('id', true)->primary()->comment('主键ID');
            $t->string('username', 64)->comment('登录名');
            $t->string('password', 255)->default('')->comment('密码');
            $t->string('nickname', 64)->default('')->comment('昵称');
            $t->string('email', 128)->nullable()->comment('邮箱');
            $t->string('mobile', 32)->nullable()->comment('手机号');
            $t->string('avatar_url', 255)->default('')->comment('头像地址');
            $t->unsignedBigInteger('user_id')->nullable()->comment('绑定用户 ID');
            $t->tinyInteger('status')->default(1)->comment('状态：1 正常 0 停用');
            $t->string('last_logged_ip', 64)->nullable()->comment('最后登录 IP');
            $t->dateTime('last_logged_at')->nullable()->comment('最后登录时间');
            $t->dateTime('password_changed_at')->nullable()->comment('密码修改时间');
            $t->string('locale', 16)->nullable()->comment('语言偏好');
            $t->string('remember_token', 100)->nullable()->comment('记住我令牌（remember-me）');
            $t->unsignedBigInteger('created_aid')->nullable()->comment('创建人ID');
            $t->dateTime('created_at')->nullable()->comment('创建时间');
            $t->unsignedBigInteger('updated_aid')->nullable()->comment('更新人ID');
            $t->dateTime('updated_at')->nullable()->comment('更新时间');
            $t->index('user_id', 'idx_user_id');
            $t->unique('username', 'uk_username');
            $t->charset('utf8mb4');
            $t->collation('utf8mb4_unicode_ci');
            $t->comment('后台管理员');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_admin');
    }
};
