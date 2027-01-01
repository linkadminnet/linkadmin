<?php

/* ⚠️ 框架自己的 api 端点**默认只挂 `api.auth`**（不声明规则）。 */

use App\Api\Controllers\AuthController;
use App\Api\Controllers\EmailController;
use App\Api\Controllers\SmsController;
use App\Api\Controllers\UserController;
use App\Common\Http\ApiResponse;
use Illuminate\Support\Facades\Route;

Route::get('/_ping', function () {
    return ApiResponse::success([
        'module' => 'api',
        'version' => system_version(),
        'time' => now()->toIso8601String(),
    ]);
});

// 【公开端点】登录前就能调 —— 不带任何鉴权中间件。
// ⚠️ 登录端点挂 **throttle:login**：api 端**没有验证码**（`config/captcha.php` 的 `areas` 里没有 api 段）⇒ 账号 / IP 维度的计数是**小时级**的，高频喷洒照样打得动。
Route::post('/auth/login', [AuthController::class, 'login'])
    ->middleware('throttle:login')
    ->name('api.auth.login');
Route::post('/sms/send', [SmsController::class, 'send'])
    ->middleware('throttle:sms-send')
    ->name('api.sms.send');
Route::post('/sms/verify', [SmsController::class, 'verify'])
    ->middleware('throttle:sms-verify')
    ->name('api.sms.verify');
Route::post('/email/send', [EmailController::class, 'send'])
    ->middleware('throttle:email-send')
    ->name('api.email.send');
Route::post('/email/verify', [EmailController::class, 'verify'])
    ->middleware('throttle:email-verify')
    ->name('api.email.verify');

// 【/api/me —— token 身份端点】**只认 token**（api 组：无 session / 无 CSRF）。它**不授予任何权限**，只报告身份；未登录返 401 + {loggedIn:false}（不拒绝进入）。
// ⚠️ **不再挂 `web` 组**：web 组带 StartSession + CSRF ⇒ 机器客户端恒 419、无 cookie 客户端每调一次多一行 `sys_session`；浏览器 session 兜底拆到 `/api/me/session`。api 端**只用 POST**（唯一例外 = `GET /_ping`）。
Route::post('/me', [UserController::class, 'show'])->name('api.me.show');

// 【/api/me/session —— 浏览器 session 身份端点】同源 SPA 用（`fetch('/api/me/session')`）。⚠️ 挂 `web` 组 —— 要 StartSession 才认得了 admin / web 两个 session guard。
Route::post('/me/session', [UserController::class, 'showSession'])->middleware('web')->name('api.me.session');

// 【/api/user/* —— 当前用户的资料 / 密码 / 换绑】挂 `api.auth`（**只认 token 身份域**）。⚠️ 不要改成「有 session 也放行」；读 / 写都落在 `/api/user` 会撞 → 写端点用 `/api/user/update`。
Route::middleware('api.auth')->group(function () {
    Route::post('/user', [UserController::class, 'profile'])->name('api.user.show');
    Route::post('/user/update', [UserController::class, 'updateProfile'])->name('api.user.update');
    Route::post('/user/password/update', [UserController::class, 'updatePassword'])->name('api.user.password.update');
    Route::post('/user/email/update', [UserController::class, 'updateEmail'])->name('api.user.email.update');
    Route::post('/user/mobile/update', [UserController::class, 'updateMobile'])->name('api.user.mobile.update');
});

// 【/api/auth/* —— token 生命周期端点】挂 `api.auth`：这些端点要操作**某一个具体 token**，所以不能有 session 兜底路径。
// ⚠️ **不提供「列出我的 token」/「吊销指定 token」** —— 用户管自己的 token 走后台 CLI，不占开放 API 契约。
Route::middleware('api.auth')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout'])->name('api.auth.logout');
    Route::post('/auth/refresh', [AuthController::class, 'refresh'])->name('api.auth.refresh');
});
