<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `sys_attachment` 表结构初始化（框架）；⚠️ 建表基线即终态 —— 直接改基线，不补增量迁移；结构从开发库 SHOW CREATE TABLE 反推（17 列）。
 * 【表注释】附件
 */
return new class extends Migration
{
    public function up(): void
    {
        // ⚠️ 已有同名表就不重复建 —— 台账被清空（表还在）时 migrate 会重跑本文件，没有这个守卫就撞「表已存在」→ 整条迁移链断在这里。
        if (Schema::hasTable('sys_attachment')) {
            return;
        }

        Schema::create('sys_attachment', function (Blueprint $t) {
            $t->unsignedBigInteger('id', true)->primary()->comment('主键ID');
            $t->string('owner_type', 100)->nullable()->comment('归属类型');
            $t->unsignedBigInteger('owner_id')->nullable()->comment('归属记录 ID');
            $t->string('field', 50)->nullable()->comment('归属字段');
            $t->string('disk', 50)->comment('存储盘');
            $t->string('visibility', 16)->default('public')->comment('可见性');
            $t->string('path', 500)->comment('文件路径');
            $t->string('hash', 64)->nullable()->comment('文件 sha256');
            $t->unsignedInteger('size')->default(0)->comment('文件大小');
            $t->string('mime', 191)->nullable()->comment('MIME 类型');
            $t->text('params')->nullable()->comment('处理参数');
            $t->string('original_path', 500)->nullable()->comment('原图路径');
            $t->string('original_name', 255)->nullable()->comment('原始文件名');
            $t->string('created_guard', 20)->nullable()->comment('创建者身份域');
            $t->unsignedBigInteger('created_by')->nullable()->comment('创建人ID');
            $t->dateTime('created_at')->nullable()->comment('创建时间');
            $t->boolean('is_internal')->default(false)->comment('内部档（path 第一段 = internal/）—— 列表 / 选择器按它排除');
            $t->index('created_at', 'idx_created_at');
            $t->index(['created_guard', 'created_by'], 'idx_created_guard_created_by');
            $t->index('hash', 'idx_hash');
            $t->index('is_internal', 'idx_is_internal');
            $t->index('mime', 'idx_mime');
            $t->index('original_name', 'idx_original_name');
            $t->index(['owner_type', 'owner_id'], 'idx_owner_type_owner_id');
            $t->index('path', 'idx_path');
            $t->charset('utf8mb4');
            $t->collation('utf8mb4_unicode_ci');
            $t->comment('附件');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_attachment');
    }
};
