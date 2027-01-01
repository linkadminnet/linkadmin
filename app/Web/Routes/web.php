<?php

use App\Common\Controllers\Editor\EditorUploadController;
use App\Common\Controllers\LangController;
use App\Common\Controllers\LocaleController;
use App\Common\Controllers\Media\PrivateFileController;
use App\Common\Middleware\JsonSuccessRedirect;
use App\Common\Support\EntryGate;
use App\Web\Controllers\AccountController;
use App\Web\Controllers\CaptchaController;
use App\Web\Controllers\ChunkUploadController;
use App\Web\Controllers\DirectUploadController;
use App\Web\Controllers\ForgotPasswordController;
use App\Web\Controllers\LoginController;
use App\Web\Controllers\RegisterController;
use App\Web\Controllers\RegionController;
use App\Web\Controllers\SessionController;
use App\Web\Controllers\SmsController;
use App\Web\Controllers\UploadController;
use App\Web\Controllers\UserController;
use App\Web\Controllers\WelcomeController;
use Illuminate\Support\Facades\Route;

/* 主项目 Web 路由（仅框架横切关注点） */

/*
 * 本地私有文件的签名直链（不在 /admin 前缀下）—— ⚠️ 不进 `web` 中间件组（外部机器客户端取文件）：不启 session / 不发 cookie，鉴权靠 URL 上的 HMAC 签名 + 有效期
 * ⚠️ web 端入口被关 → 本文件整体不加载 → 签链服务返回 null（不给死链）
 */
Route::get('/media/file', [PrivateFileController::class, '__invoke'])->name('web.media.file');

// ⚠️ name group 必须有 'web.' 前缀 —— 与 addon.json routes.web.name_prefix='web.' 对齐，否则 route name 会变 `login` / `upload`，全站 `route('web.login')` 引用全断
Route::middleware(['web', JsonSuccessRedirect::class])->name('web.')->group(function () {

    // framework home（/）：addon 启用 → WelcomeController forward 到 Addons\Center\Web\Controllers\HomeController；未启用 → 渲染 welcome 兜底页
    Route::get('/', [WelcomeController::class, 'index'])->name('home');

    // ★ 前端语言包（ajax 拉取）—— 框架横切；在 guest 组外（未登录也要能取字典）；与 admin 端 `/admin/ajax/lang` 是**两个端点**（locale 开关按端独立）
    Route::get('/ajax/lang', [LangController::class, '__invoke'])->name('ajax.lang');

    // 验证码（人机验证）—— 图片 + 换一题。
    // ⚠️ **在 guest 组外** —— guest:web 会把已登录用户弹去首页，图片端点不能被弹。
    Route::get('/captcha/image', [CaptchaController::class, 'image'])->name('captcha.image');
    Route::post('/captcha/refresh', [CaptchaController::class, 'refresh'])->name('captcha.refresh');

    // 语言切换（框架横切；在 guest 组外 —— 未登录也能切）；★ 同时允许 GET：语言切换器改成链接后不再需要 form 包裹（LocaleController 用 $request->input() 读参 → query / body 都兼容）
    Route::match(['get', 'post'], '/locale', [LocaleController::class, 'switch'])->name('locale.switch');

    // 富文本编辑器插图上传（统一 bridge）—— **web.auth 外**：鉴权在 controller 里做（web / admin 任一登录即可）；未登录返回该编辑器形状的失败体而不是 302
    // ⚠️ 挂在 web 组内 → 站点关掉 web 端时这两条整体不注册；GET = 编辑器拉服务端配置（UEditor `action=config`）
    Route::post('/editor/upload', [EditorUploadController::class, '__invoke'])->name('editor.upload');
    Route::get('/editor/upload', [EditorUploadController::class, 'config'])->middleware('throttle:60,1')->name('editor.config');

    // 地区**选择器**（<x-form.region>）的数据源：GET /region/tree?parent_id=（子级）· ?code= / ?id=（整条链）
    // ⚠️ **在 guest / auth 两个身份组之外** —— 行政区划是公开参考数据，游客态也要能选地区；与 admin 端 `/admin/region/tree` 同一份数据（表 sys_region）
    Route::get('/region/tree', [RegionController::class, 'tree'])->name('region.tree');

    // 【/sms/send —— 短信验证码发码】⚠️ **在 guest / auth 两个身份组之外** —— 登录 / 注册 / 找回密码（未登录）与账户设置「换绑手机」（已登录）都要用它
    // ⚠️ **web 端不再打 api 域的 /api/sms/send** —— api 端可被 API_ENABLED=0 整个关掉，web 端不能强依赖 api 端
    Route::post('/sms/send', [SmsController::class, 'send'])
        ->middleware('throttle:sms-send')
        ->name('sms.send');

    Route::middleware('guest:web')->group(function () {
        Route::get('/login', [LoginController::class, 'showLogin'])->name('login');
        // ⚠️ 登录端点挂 **throttle:login**（2026-12-26 安全审计 P1-1）—— 脚本可以反复换验证码 ⇒ 靠请求级限流兜底
        Route::post('/login', [LoginController::class, 'login'])
            ->middleware('throttle:login')
            ->name('login.attempt');
        // SMS 验证码登录（调 SmsCodeService 校验）
        Route::post('/login/sms', [LoginController::class, 'smsLogin'])->name('login.sms');
        Route::get('/register', [RegisterController::class, 'showRegister'])->name('register');
        Route::post('/register', [RegisterController::class, 'register'])->name('register.attempt');
        // 注册邮箱验证码发码（注册页「获取验证码」按钮）
        Route::post('/register/email-code/send', [RegisterController::class, 'sendRegisterEmailCode'])->name('register.email-code');

        Route::prefix('password')->name('password.')->group(function () {
            // ⚠️ **整组挂 throttle** —— 这批路由在 guest 组内（**未登录可调**），且每个写请求都按 email / mobile 查一次用户 → 没索引时是全表扫描
            Route::middleware('throttle:password-reset')->group(function () {
                Route::get('/forgot', [ForgotPasswordController::class, 'showForgot'])->name('forgot');
                Route::post('/forgot', [ForgotPasswordController::class, 'sendLink'])->name('forgot.send');
                Route::get('reset', [ForgotPasswordController::class, 'showReset'])->name('reset');
                Route::post('/reset', [ForgotPasswordController::class, 'reset'])->name('reset.store');
                // 手机验证码链路：一页完成重置
                Route::post('/reset/sms', [ForgotPasswordController::class, 'resetBySms'])->name('reset.sms');
                // 邮箱验证码链路（框架最简找回密码页使用）：发码 + 一页重置
                Route::post('/code/send', [ForgotPasswordController::class, 'sendCode'])->name('code.send');
                Route::post('/reset/email', [ForgotPasswordController::class, 'resetByEmail'])->name('reset.email');
            });
        });

        // 一键登录 web（不在 web.auth 内：web 未登录才能进）；⚠️ admin 端关闭或 CROSS_LOGIN_ENABLED=false 时不注册（视图侧须同步隐藏）；★ 同时允许 GET —— banner 的「一键登录」改成链接后不再需要 form
        if (EntryGate::crossLoginAvailable('admin')) {
            Route::match(['get', 'post'], '/login/switch-from-admin', [SessionController::class, 'switchFromAdmin'])->name('login.switch-from-admin');
        }
    });

    Route::middleware('web.auth')->group(function () {
        // ⚠️ GET 登出天然可被第三方站点用 <img src> 触发（logout CSRF）—— 危害仅限「强制登出」。
        Route::get('/logout', [SessionController::class, 'logout'])->name('logout');

        // 个人中心（framework 最简版）：业务化版由 center 接管（view 走 config('web.user.X.view_path')）。
        Route::get('/user', [UserController::class, 'index'])->name('user.index');

        // ★ 账户设置（一页）：资料 + 账户安全（密码 / 邮箱 / 手机，各走弹窗）+ 最近登录；addon 可整页接管，也可只往「账户安全」区追加行 / 弹窗（UserSettingsRegistry）
        Route::get('/user/settings', [UserController::class, 'settings'])->name('user.settings');

        // ⚠️ **没有「个人资料页 / 改密页」两个 GET 入口** —— 两件事都已并入账户设置页（改密 / 换绑用弹窗承载）；addon 要自己的独立页面就自己注册路由

        // 写端点（账户设置页的表单 / 弹窗提交）—— 写侧在 AccountController（读侧在 UserController）。
        Route::post('/user/profile/update', [AccountController::class, 'updateProfile'])->name('user.profile.update');
        Route::post('/user/password/update', [AccountController::class, 'updatePassword'])->name('user.password.update');
        Route::post('/user/email/update', [AccountController::class, 'updateEmail'])->name('user.email.update');
        Route::post('/user/mobile/update', [AccountController::class, 'updateMobile'])->name('user.mobile.update');
        // 换绑邮箱的验证码发码（发到新邮箱 → 证明这个邮箱归你）
        Route::post('/user/email/code/send', [AccountController::class, 'sendBindEmailCode'])->name('user.email.code');

        // 文件上传（JSON）
        Route::post('/upload', [UploadController::class, '__invoke'])->name('upload');

        // 浏览器直传（云存储插件开了「客户端直传」才生效；否则前端不渲染直传参数）
        Route::post('/upload/direct/params', [DirectUploadController::class, 'params'])->name('upload.direct.params');
        Route::post('/upload/direct/complete', [DirectUploadController::class, 'complete'])->name('upload.direct.complete');
        Route::post('/upload/direct/abort', [DirectUploadController::class, 'abort'])->name('upload.direct.abort');

        // 分片上传（服务端中转的大文件；开关在 config/upload.php 的 chunk.enabled）；⚠️ 路由**恒注册** —— 开关只管「服务端收不收」，配置改动不用重挂路由
        Route::post('/upload/chunk/init', [ChunkUploadController::class, 'init'])->name('upload.chunk.init');
        Route::post('/upload/chunk/part', [ChunkUploadController::class, 'part'])->name('upload.chunk.part');
        Route::post('/upload/chunk/complete', [ChunkUploadController::class, 'complete'])->name('upload.chunk.complete');
        Route::post('/upload/chunk/abort', [ChunkUploadController::class, 'abort'])->name('upload.chunk.abort');

    });

    // /logout-all + /logout/confirm 必须在 web.auth 外：confirm 页提交时 web 已被退出，web.auth 会拦到 /login，controller 永远跑不到。
    Route::get('/logout-all', [SessionController::class, 'logoutAll'])->name('logout.all');

    // 登出确认页：web 登出后若对端（admin）仍有同用户登录，重定向到这里；⚠️ 跨端入口：admin 端关闭 → 不注册（controller 的 $shouldConfirm 同步判开关）
    if (EntryGate::enabled('admin')) {
        Route::get('/logout/confirm', [SessionController::class, 'showLogoutConfirm'])->name('logout.confirm');
    }
});
