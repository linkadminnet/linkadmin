<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `sys_user_group` 表结构初始化（框架）；⚠️ 建表基线即终态 —— 直接改基线，不补增量迁移，结构从开发库 SHOW CREATE TABLE 的真实结构反推（12 列）。
 * 【表注释】前台用户组
 */
return new class extends Migration
{
    public function up(): void
    {
        // ⚠️ **已有同名表就不重复建** —— 台账被清空（而表还在）时 migrate 会重跑本文件，没有这个守卫就撞「表已存在」→ 整条迁移链断在这里。
        if (Schema::hasTable('sys_user_group')) {
            return;
        }

        Schema::create('sys_user_group', function (Blueprint $t) {
            $t->unsignedBigInteger('id', true)->primary()->comment('主键ID');
            $t->string('alias', 64)->comment('别名');
            $t->string('name', 64)->default('')->comment('名称');
            $t->text('rules')->comment('授权规则');
            $t->string('note', 200)->nullable()->comment('备注');
            $t->string('owner', 64)->default('custom')->comment('归属');
            $t->integer('sort')->default(0)->comment('排序');
            $t->tinyInteger('status')->default(1)->comment('状态：1 启用 0 停用');
            $t->unsignedBigInteger('created_aid')->nullable()->comment('创建人ID');
            $t->dateTime('created_at')->nullable()->comment('创建时间');
            $t->unsignedBigInteger('updated_aid')->nullable()->comment('更新人ID');
            $t->dateTime('updated_at')->nullable()->comment('更新时间');
            $t->unique('alias', 'uk_alias');
            $t->charset('utf8mb4');
            $t->collation('utf8mb4_unicode_ci');
            $t->comment('前台用户组');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_user_group');
    }
};
