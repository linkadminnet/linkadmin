<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `sys_admin_rule` 表结构初始化（框架）· 【表注释】权限规则。
 * ⚠️ 建表基线即终态 —— 直接改基线，不补增量迁移；结构从开发库 SHOW CREATE TABLE 的真实结构反推（19 列）。
 */
return new class extends Migration
{
    public function up(): void
    {
        // ⚠️ **已有同名表就不重复建** —— 台账被清空（而表还在）时 migrate 会重跑本文件，没有这个守卫就撞「表已存在」→ 整条迁移链断在这里。
        if (Schema::hasTable('sys_admin_rule')) {
            return;
        }

        Schema::create('sys_admin_rule', function (Blueprint $t) {
            $t->unsignedBigInteger('id', true)->primary()->comment('主键ID');
            $t->unsignedBigInteger('parent_id')->default(0)->comment('父级 ID');
            $t->string('name', 128)->comment('规则名');
            $t->string('title', 100)->default('')->comment('显示名');
            $t->json('title_i18n')->nullable()->comment('标题多语言');
            $t->string('guard', 32)->default('admin')->comment('身份域');
            $t->string('condition', 255)->default('')->comment('条件');
            $t->string('note', 200)->nullable()->comment('权限说明');
            $t->boolean('is_menu')->default(false)->comment('是否菜单');
            $t->boolean('status')->default(true)->comment('状态：1 启用 0 停用');
            $t->boolean('is_expand')->default(false)->comment('一级菜单平铺');
            $t->string('menu_icon', 32)->nullable()->comment('菜单图标');
            $t->string('menu_route', 128)->nullable()->comment('菜单路由');
            $t->string('menu_url', 255)->nullable()->comment('菜单链接');
            $t->integer('sort')->default(0)->comment('排序');
            $t->unsignedBigInteger('created_aid')->nullable()->comment('创建人ID');
            $t->dateTime('created_at')->nullable()->comment('创建时间');
            $t->unsignedBigInteger('updated_aid')->nullable()->comment('更新人ID');
            $t->dateTime('updated_at')->nullable()->comment('更新时间');
            $t->index('parent_id', 'idx_parent_id');
            $t->index('status', 'idx_status');
            $t->unique(['name', 'guard'], 'uk_name_guard');
            $t->charset('utf8mb4');
            $t->collation('utf8mb4_unicode_ci');
            $t->comment('权限规则');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_admin_rule');
    }
};
