<?php

namespace App\Web\Controllers;

use App\Common\Controllers\Upload\DirectUploadController as BaseDirectUploadController;
use Illuminate\Http\Request;

/**
 * web 端直传端点（web.auth 守卫）。
 */
class DirectUploadController extends BaseDirectUploadController
{
    protected function guard(): string
    {
        return 'web';
    }

    protected function userId(Request $request): ?int
    {
        return $request->user('web')?->getKey();
    }
}
