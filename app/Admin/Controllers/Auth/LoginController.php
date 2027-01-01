<?php

namespace App\Admin\Controllers\Auth;

use App\Admin\Events\AdminLoggedIn;
use App\Admin\Support\AdminController;
use App\Common\Http\ApiResponse;
use App\Common\Models\Admin;
use App\Common\Models\LoginLog;
use App\Common\Rules\CaptchaTokenRule;
use App\Common\Services\Auth\AuthLinkService;
use App\Common\Services\Login\LoginLimitService;
use App\Common\Support\Captcha\CaptchaManager;
use App\Common\Support\EntryGate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use LinkAdmin\AddonEngine\Service\AddonService;

/** Admin 登录 / 退出；`config('admin.login.view_path')` 供 addon 整页替换登录视图。⚠️ 后台是独立的管理员体系（`sys_admin`），**只支持用户名登录**（邮箱 / 手机号只是登记信息）。 */
class LoginController extends AdminController
{
    public function showLoginForm()
    {
        $customController = app(AddonService::class)->get('admin.login.controller');
        if ($customController && $customController !== self::class) {
            return app($customController)->showLoginForm();
        }

        if (Auth::guard('admin')->check()) {
            return redirect()->route('admin.console');
        }

        $view = (string) app(AddonService::class)->get('admin.login.view');

        return $this->view->make($view);
    }

    public function login(Request $request)
    {
        $customController = app(AddonService::class)->get('admin.login.controller');
        if ($customController && $customController !== self::class) {
            return app($customController)->login($request);
        }

        // 不能用 $request->validate()：默认 ValidationException 返 422 + {message, errors}，绕开 envelope，form.js 看不到字段级错误。
        $captchaManager = app(CaptchaManager::class);
        $rules = [
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
        ];
        if ($captchaManager->enabledFor('admin', 'login')) {
            // 'required' 拦截空值给中文提示；CaptchaTokenRule 非 implicit 不接空值。
            $rules['captcha_token'] = ['required', 'string', new CaptchaTokenRule('admin')];
        }

        $messages = [
            'login.required' => __('admin.auth.enter_account'),
            'login.string' => __('admin.auth.account_format_invalid'),
            'login.max' => __('admin.auth.account_long_most_255_characters'),
            'password.required' => __('admin.auth.enter_password_2'),
            'password.string' => __('admin.auth.password_format_invalid'),
            'captcha_token.required' => __('common.auth.complete_human_verification'),
            'captcha_token.string' => __('common.auth.captcha_param_invalid'),
        ];

        $validator = Validator::make($request->all(), $rules, $messages);
        if ($validator->fails()) {
            return ApiResponse::validationError(
                $validator->errors()->toArray(),
                $validator->errors()->first()
            );
        }
        $credentials = $validator->validated();

        // ★ 来源 IP 频次限制 —— 必须在**查账号之前**：账号不存在时也要限流（爆破常用「一个账号试一次」的写法）。
        $ipError = LoginLimitService::guardIp($request->ip());
        if ($ipError !== null) {
            // ★ 超限被拒 → 立刻发告警邮件（别直接 return，否则一封都不发）
            LoginLimitService::maybeAlertIp($request->ip(), 'admin');

            return ApiResponse::error($ipError, 422);
        }

        // ⚠️ **只按用户名查** —— 邮箱 / 手机号只是登记信息，不参与登录匹配。
        $admin = Admin::query()->where('username', $credentials['login'])->first();

        if (! $admin) {
            LoginLog::record(null, $credentials['login'], LoginLog::REASON_USER_NOT_FOUND, context: 'admin');

            return ApiResponse::error(__('admin.auth.wrong_account_password_no_admin'), 422);
        }

        // ★ 频次限制：判定用**本次尝试之前**的计数（上限 10 = 允许第 1~10 次）且必须在密码校验**之前**（失败也计数，放后面等于没限）；⚠️ 账号维度计数必须在写登录日志**之前**（否则回填多算一次）。
        $limitError = LoginLimitService::guardAdmin((int) $admin->getKey());

        if ($limitError !== null) {
            LoginLog::record($admin, $credentials['login'], LoginLog::REASON_RATE_LIMITED, context: 'admin');

            // ★ 超限被拒 → 立刻发告警邮件（blocked=true → 强制发，不看每日阈值）
            LoginLimitService::maybeAlertAdmin($admin, true, 'admin');

            return ApiResponse::error($limitError, 422);
        }

        // v2 切 linkcenter 后老用户密码被清空，必须走 forgot password 重置
        if ($admin->mustResetPassword()) {
            LoginLog::record($admin, $credentials['login'], LoginLog::REASON_MUST_RESET, context: 'admin');

            // ⚠️ **不带 email 参数** —— Location 头会原样回给请求方 ⇒ 只提交用户名就能读到该账号的**注册邮箱明文**（PII 泄露）。
            return redirect()->route('admin.password.forgot')
                ->with('warning', __('admin.auth.first_login_linkadmin_requires_resetting'));
        }

        if (! Hash::check($credentials['password'], (string) $admin->password)) {
            LoginLog::record($admin, $credentials['login'], LoginLog::REASON_WRONG_PASSWORD, context: 'admin');

            return ApiResponse::error(__('admin.auth.wrong_account_password_no_admin'), 422);
        }

        if (! $admin->isActive()) {
            LoginLog::record($admin, $credentials['login'], LoginLog::REASON_ACCOUNT_DISABLED, context: 'admin');

            return ApiResponse::error(__('common.auth.account_disabled'), 422);
        }

        if (! $admin->isAdmin()) {
            LoginLog::record($admin, $credentials['login'], LoginLog::REASON_NO_ADMIN, context: 'admin');

            return ApiResponse::error(__('admin.auth.wrong_account_password_no_admin'), 422);
        }

        // admin guard 走**管理员体系**（`sys_admin`），session 条目与 web 端独立；★ 「记住我」→ Laravel 原生 recaller：token 落 `remember_token` 列 + 长效记忆 cookie（改密码即失效；cookie 名按 guard 分 → 两端互不串）
        Auth::guard('admin')
            ->setRememberDuration((int) config('session.remember_lifetime', 43200))
            ->login($admin, $request->boolean('remember'));
        $request->session()->regenerate();

        // ⚠️ 登录日志（后台也要写，频次统计与安全审计靠它）必须排在计数**之后** —— 计数表的首次回填从日志算历史，日志先写会多算一次
        LoginLog::record($admin, $credentials['login'], null, success: true, context: 'admin');

        // ⚠️ 每日登录次数达阈值 → 发告警邮件（失败不影响登录）；**必须排在清零之前** —— 清了就永远读不到阈值
        LoginLimitService::maybeAlertAdmin($admin);

        // ★ **登录成功 → 清零该管理员的失败计数**（口径 = 连续失败次数）；⚠️ IP 维度**不清** —— 清了就能拿一个有效账号把爆破额度刷回来
        LoginLimitService::resetAdminCounts((int) $admin->getKey());

        Log::channel('stack')->info('Admin login success: '.$credentials['login']);

        // 后台登录成功事件 —— 插件据此做登录返佣 / 踢下线通知 / 登录提醒；⚠️ 排在会话建立 + 登录日志 + 失败计数清零**之后** → 监听方看到的是「登录已完全落地」的状态。
        AdminLoggedIn::dispatch($admin, $request);

        // ApiResponse 信封 {code:0, data:{redirect}}；form.js submitAsync 拿 data.data.redirect 跳
        $returnUrl = $this->safeRedirectUrl($request->input('return_url', $request->query('return_url')));
        $fallback = route('admin.console');

        return ApiResponse::success([
            'redirect' => $returnUrl ?? $fallback,
        ], __('common.auth.signed_successfully'));
    }

    /** 校验 `return_url` 是否是安全的"站内相对路径"（防开放重定向）。 */
    protected function safeRedirectUrl(mixed $candidate): ?string
    {
        if (! is_string($candidate) || $candidate === '') {
            return null;
        }
        if (! str_starts_with($candidate, '/') || str_starts_with($candidate, '//')) {
            return null;
        }
        if (preg_match('#^[a-z][a-z0-9+\-.]*://#i', $candidate)) {
            return null;
        }

        return $candidate;
    }

    /** 一键登录 admin：复用 web 端当前会话的 user 身份；⚠️ 走绑定关系 —— 该前台用户必须已绑定管理员账号（`sys_admin.user_id`）。 */
    public function switchFromWeb(Request $request, AuthLinkService $authLink)
    {
        // ⚠️ **开关兜底**：关闭时路由本身不注册（见 Admin/Routes/admin.php），这里再判一次 —— 路由缓存是「关之前」生成的旧快照时仍要挡得住
        if (! EntryGate::crossLoginEnabled()) {
            return redirect()->route('admin.login')
                ->withErrors(['login' => __('common.user.one_click_sign_disabled')]);
        }

        $webUser = $authLink->webUser();
        if (! $webUser) {
            return redirect()->route('admin.login');
        }

        // ⚠️ **绑定前提** —— 目标主体由 AuthLinkService 按绑定关系给出（判据只有一份）。
        $admin = $authLink->switchTarget(AuthLinkService::GUARD_ADMIN);
        if (! $admin instanceof Admin) {
            return redirect()->route('admin.login')
                ->withErrors(['email' => __('admin.auth.account_linked_administrator_account_bind')]);
        }

        if (! $admin->isActive()) {
            return back()->withErrors(['email' => __('common.auth.account_disabled')]);
        }

        // ⚠️ **登录动作交给服务层** —— 一键登录的**计数 + 日志**都写在那里（`loginFromOtherGuard`）；自己 `Auth::guard('admin')->login()` 的话，审计日志里查不到一键登录的痕迹（两个方向口径必须一样）
        $authLink->loginFromOtherGuard(AuthLinkService::GUARD_ADMIN, $request);

        return redirect()->route('admin.console');
    }

    public function logout(Request $request, AuthLinkService $authLink)
    {
        // ⚠️ **跨端**：确认页存在的理由是「对端(web)还有同账号登录」。web 端关闭时那个路由**没有注册** → 必须同步判开关，否则 redirect 指向不存在的路由 → 500
        $shouldConfirm = EntryGate::enabled('web')
            && $authLink->isSameUserOnOtherSide(AuthLinkService::GUARD_ADMIN);

        $authLink->logoutGuard(AuthLinkService::GUARD_ADMIN, $request);

        return redirect($shouldConfirm ? route('admin.logout.confirm') : route('admin.login'));
    }

    public function showLogoutConfirm(Request $request)
    {
        $webUser = auth('web')->user();
        if (! $webUser) {
            return redirect()->route('admin.login');
        }

        return $this->view->make('admin::logout_confirm', ['webUser' => $webUser]);
    }

    public function logoutAll(Request $request, AuthLinkService $authLink)
    {
        $authLink->logoutAll($request);

        return redirect('/');
    }
}
