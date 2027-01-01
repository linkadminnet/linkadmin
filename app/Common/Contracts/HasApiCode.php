<?php

namespace App\Common\Contracts;

use App\Common\Http\JsonErrorRenderer;

/**
 * 业务异常契约 —— 异常自带 API 错误码。⚠️ 信封的 `code` 由抛出方决定，而不是靠「路径 / 场景 → 码」的映射表反查（映射表必然漂移）。
 *
 * @see JsonErrorRenderer  渲染处（api / JSON 请求 → 信封 code = 本码）
 */
interface HasApiCode
{
    /** 本异常对应的 API 错误码（信封的 `code`）。 */
    public function toApiCode(): int;
}
