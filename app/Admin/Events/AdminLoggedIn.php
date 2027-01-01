<?php

namespace App\Admin\Events;

use App\Common\Models\Admin;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Http\Request;

/**
 * 后台管理员登录成功事件；⚠️ 与 `App\Web\Events\UserLoggedIn` 是两个事件（admin / web 两套账号体系，主体类型不同，不能合成一个事件再靠 payload 猜）。
 * ⚠️ 派发点：账密登录 + 一键登录；账密登录的 controller 可被插件整体替换（`admin.login.controller` 抢占位）→ 替换后该派发点被绕过，由替换它的插件自己派发。
 */
class AdminLoggedIn
{
    use Dispatchable;

    public function __construct(
        public readonly Admin $admin,
        public readonly Request $request,
    ) {}
}
