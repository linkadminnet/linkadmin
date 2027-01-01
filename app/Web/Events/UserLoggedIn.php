<?php

namespace App\Web\Events;

use App\Common\Models\User;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Http\Request;

/** 用户登录事件（LoginFlow 登录成功后 dispatch）—— 业务 addon 用 Event::listen() 处理副作用（邀请码绑定 / 登录返佣 / 踢下线通知 等）。 */
class UserLoggedIn
{
    use Dispatchable;

    public function __construct(
        public readonly User $user,
        public readonly Request $request,
    ) {}
}
