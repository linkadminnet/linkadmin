<?php

namespace App\Web\Controllers;

use App\Common\Controllers\Upload\ChunkUploadController as BaseChunkUploadController;
use Illuminate\Http\Request;

/**
 * web 端分片上传端点（web.auth 守卫）。
 */
class ChunkUploadController extends BaseChunkUploadController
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
