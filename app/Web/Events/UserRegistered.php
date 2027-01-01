<?php

namespace App\Web\Events;

use App\Common\Models\User;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Http\Request;

/** 用户注册事件（RegisterController 建好 user + Auth::login 后 dispatch）—— 业务 addon 用 Event::listen() 处理副作用，框架层不感知业务逻辑。 */
class UserRegistered
{
    use Dispatchable;

    public function __construct(
        public readonly User $user,
        public readonly Request $request,
    ) {}
}
