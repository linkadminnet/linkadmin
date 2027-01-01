<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `sys_admin_role` 表结构初始化（框架）。⚠️ 由 migration-squash 生成器产出 —— 不要手改结构（会被下次重新生成覆盖）。
 * 【表注释】角色
 */
return new class extends Migration
{
    public function up(): void
    {
        // ⚠️ 已有同名表就跳过 —— 台账被清空而表还在时 migrate 会重跑本文件，撞「表已存在」→ 整条迁移链断在这里。
        if (Schema::hasTable('sys_admin_role')) {
            return;
        }

        Schema::create('sys_admin_role', function (Blueprint $t) {
            $t->unsignedBigInteger('id', true)->primary()->comment('主键ID');
            $t->unsignedBigInteger('parent_id')->default(0)->comment('父级 ID');
            $t->string('alias', 64)->comment('别名');
            $t->string('name', 64)->default('')->comment('名称');
            $t->text('rules')->comment('授权规则');
            $t->string('note', 200)->nullable()->comment('备注');
            $t->string('owner', 64)->default('custom')->comment('归属');
            $t->integer('sort')->default(0)->comment('排序');
            $t->boolean('status')->default(true)->comment('状态：1 启用 0 停用');
            $t->unsignedBigInteger('created_aid')->nullable()->comment('创建人ID');
            $t->dateTime('created_at')->nullable()->comment('创建时间');
            $t->unsignedBigInteger('updated_aid')->nullable()->comment('更新人ID');
            $t->dateTime('updated_at')->nullable()->comment('更新时间');
            $t->index('parent_id', 'idx_parent_id');
            $t->unique('alias', 'uk_alias');
            $t->charset('utf8mb4');
            $t->collation('utf8mb4_unicode_ci');
            $t->comment('角色');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_admin_role');
    }
};
