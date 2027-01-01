<?php

namespace App\Api\Support;

use App\Common\Models\User;
use App\Common\Traits\RespondsWithApi;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;

/** API controller 基类。子类自动获得 `success()` / `fail()`。错误码约定：1xxx = workorder / 2xxx = forum / 3xxx = affiliate / 4xxx = order / 5xxx = pay。 */
abstract class ApiController extends Controller
{
    use RespondsWithApi;

    /** 当前登录用户 —— **只认 api 身份域**（token）；⚠️ **不兜底浏览器 session**，要浏览器登录态的端点挂 `web` 组、controller 内手判。 */
    protected function user(Request $request)
    {
        return $request->user('api') ?? Auth::guard('api')->user();
    }

    /** 当前登录用户（收敛成 `User` 模型；未登录 → null）；⚠️ 走 token 的端点里中间件已把用户塞进 request resolver → 这里必然有值。 */
    protected function userModel(Request $request): ?User
    {
        $user = $this->user($request);

        return $user instanceof User ? $user : null;
    }
}
