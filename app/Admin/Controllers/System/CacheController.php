<?php

namespace App\Admin\Controllers\System;

use App\Admin\Services\CacheManager;
use App\Admin\Support\AdminController;
use App\Common\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 后台「清除缓存」端点（顶栏按钮下拉）：GET /admin/cache/types、POST /admin/cache/clear；⚠️ 两个端点共用同一条规则 `admin.cache.clear`（`types` 不单开规则）。 */
class CacheController extends AdminController
{
    public function __construct(private CacheManager $cache) {}

    /** 下拉项清单 —— 前端渲染用（后端是唯一事实来源）。 */
    public function types(): JsonResponse
    {
        return ApiResponse::success($this->cache->types(), __('admin.common.cache_types'));
    }

    /** 清一类缓存。Body: { type: "app" | "config" | "route" | "view" | "page" | "all" }；⚠️ 一类可能要跑多条命令（「全部」跑 7 条）—— 载荷是 { ok, type, commands, failed, message }。 */
    public function clear(Request $request): JsonResponse
    {
        $type = trim((string) $request->input('type', ''));

        if ($type === '') {
            return ApiResponse::error(__('admin.common.missing_cache_type_type'), 4001);
        }

        try {
            $result = $this->cache->clear($type);
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 4004);
        }

        if (! $result['ok']) {
            return ApiResponse::error($result['message'], 5001, $result);
        }

        return ApiResponse::success($result, $result['message']);
    }
}
