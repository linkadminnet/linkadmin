<?php

namespace App\Web\Controllers;

use App\Common\Http\ApiResponse;
use App\Common\Models\Region;
use App\Web\Support\WebController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 地区选择器的公开读端点（web 端）—— 与后台 `/admin/region/tree` **同一份数据**（表 `sys_region`）。
 * ⚠️ **不挂登录闸** —— 行政区划是公开参考数据；与 admin 端只有「谁来读」的差别，数据口径完全一致。
 */
class RegionController extends WebController
{
    /**
     * `GET /region/tree?parent_id=<id>` → 子级列表；`?code=` / `?id=` → 到该节点的整条链。
     *
     * @return array<int,array{id:int,name:string,code:string,level:string}>
     */
    public function tree(Request $request): JsonResponse
    {
        return ApiResponse::success(Region::pickerPayload(
            (string) $request->query('code', ''),
            (int) $request->query('id', 0),
            (int) $request->query('parent_id', 0)
        ));
    }
}
