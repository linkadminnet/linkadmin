<?php

use App\Common\Models\Admin;
use App\Common\Models\User;

return [

    'defaults' => [
        'guard' => 'web',
        'passwords' => 'users',
    ],

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],

        // 后台 guard（provider 指向 sys_admin）—— 与 web 端（sys_user）是两套账号，登录态互相独立
        'admin' => [
            'driver' => 'session',
            'provider' => 'admins',
        ],

        // 开放 API guard：token 专用，完全不碰 session（与 web 共用 users provider，不共享登录态）
        // driver 由 ApiServiceProvider::register() 通过 Auth::extend('user-token') 注册
        'api' => [
            'driver' => 'user-token',
            'provider' => 'users',
        ],
    ],

    'providers' => [
        // ⚠️ driver = `guard`（不是 `eloquent`）—— 在 eloquent provider 上加一道「账号是否启用」的闸：
        //    停用账号取不到人 = 立即失效（session 与「记住我」的 recaller cookie 一起失效）。
        //    ⚠️ 登录路（`retrieveByCredentials`）不过滤 → 停用账号登录仍报「账号已被禁用」而不是「账号或密码错误」。
        //    driver 由 CommonServiceProvider::register() 通过 Auth::provider('guard') 注册。
        //    ⚠️ 这里的 `guard` 与上面 `guards` 段**不是一回事**：guards = 认证策略（session/token），
        //    providers 的 driver = 「账号从哪来 + 要不要过状态闸」（本 provider）。
        'users' => [
            'driver' => 'guard',
            'model' => User::class,
        ],

        // 后台管理员 provider（sys_admin）—— 只支持用户名登录
        'admins' => [
            'driver' => 'guard',
            'model' => Admin::class,
        ],
    ],

    // ⚠️ 只留 `users.expire` —— 重置令牌全走框架自己的 `PasswordResetService`（`sys_password_reset`），
    //    没人用 Laravel 的 Password broker（`provider` / `table` / `throttle` / `admins` 都没有读点）。
    'passwords' => [
        'users' => [
            'expire' => 60,
        ],
    ],

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

];
