<?php

namespace App\Admin\Controllers\System;

use App\Common\Controllers\Upload\ChunkUploadController as BaseChunkUploadController;
use Illuminate\Http\Request;

/**
 * 后台分片上传端点（admin.auth 守卫）—— 登录即用，与 `admin.upload` 同口径。
 */
class ChunkUploadController extends BaseChunkUploadController
{
    protected function guard(): string
    {
        return 'admin';
    }

    protected function userId(Request $request): ?int
    {
        return admin_user_id();
    }
}
