<?php

namespace App\Admin\Controllers\System;

use App\Common\Controllers\Upload\DirectUploadController as BaseDirectUploadController;
use Illuminate\Http\Request;

/**
 * 后台直传端点（admin.auth 守卫）—— 登录即用，与 `admin.upload` 同口径。
 */
class DirectUploadController extends BaseDirectUploadController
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
