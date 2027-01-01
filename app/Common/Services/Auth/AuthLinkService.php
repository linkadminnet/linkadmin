<?php

namespace App\Common\Services\Auth;

use App\Admin\Events\AdminLoggedIn;
use App\Common\Exceptions\AccountDisabledException;
use App\Common\Exceptions\LoginRateLimitException;
use App\Common\Models\Admin;
use App\Common\Models\LoginLog;
use App\Common\Models\User;
use App\Common\Services\Login\LoginLimitService;
use App\Common\Services\Login\LoginStatService;
use App\Web\Events\UserLoggedIn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * 跨 guard 登录态唯一入口。⚠️ 后台与前台是**两个账号体系**（`sys_admin` / `sys_user`），靠 `sys_admin.user_id` **绑定**才能「一键登录」。
 * ⚠️ web → admin 需该用户已绑管理员；admin → web 需该管理员已绑用户；未绑定 → 一键登录不可用（提示去绑定）。
 */
class AuthLinkService
{
    public const GUARD_WEB = 'web';

    public const GUARD_ADMIN = 'admin';

    public const GUARDS = [self::GUARD_WEB, self::GUARD_ADMIN];

    public function webUser(): ?User
    {
        return Auth::guard(self::GUARD_WEB)->user();
    }

    /** 当前后台登录的**管理员**。 */
    public function adminUser(): ?Admin
    {
        return Auth::guard(self::GUARD_ADMIN)->user();
    }

    public function isWebLoggedIn(): bool
    {
        return Auth::guard(self::GUARD_WEB)->check();
    }

    /**
     * 两端登录的是**同一个自然人**（admin 绑定的是当前 web 用户）。
     * 一键登录 / 登出弹窗的同用户校验：避免在共享浏览器场景下把别人的 session 误覆盖。
     */
    public function isSameUserOnBothGuards(): bool
    {
        $webUser = $this->webUser();
        $admin = $this->adminUser();
        if (! $webUser || ! $admin) {
            return false;
        }

        return (int) $admin->user_id === (int) $webUser->getKey();
    }

    /** 给定一端，判断对端是否登录了同一用户。视图 / controller 写「以当前用户视角看对端」用。 */
    public function isSameUserOnOtherSide(string $currentGuard): bool
    {
        if (! in_array($currentGuard, self::GUARDS, true)) {
            return false;
        }

        if ($currentGuard === self::GUARD_ADMIN) {
            $admin = $this->adminUser();
            $webUser = $this->webUser();
            if (! $admin || ! $webUser) {
                return false;
            }

            return (int) $admin->user_id === (int) $webUser->getKey();
        }

        return $this->isSameUserOnBothGuards();
    }

    /**
     * 当前活跃主体：admin 优先 fallback web。
     * ⚠️ **返回类型是 `Model`** —— 两端的主体是**不同模型**（`Admin` / `User`），调用方要自己判类型。
     */
    public function activeUser(): ?Model
    {
        return $this->adminUser() ?? $this->webUser();
    }

    /**
     * 把对端 guard 的身份登录到 $targetGuard（一键登录主流程）。
     * ⚠️ **走绑定关系**：web → admin 需要该用户绑定了管理员账号；admin → web 需要该管理员绑定了用户。
     *
     * @return bool 对端有可用的绑定身份时成功。
     */
    public function loginFromOtherGuard(string $targetGuard, Request $request): bool
    {
        if (! in_array($targetGuard, self::GUARDS, true)) {
            return false;
        }

        $subject = $this->switchTarget($targetGuard);
        if (! $subject) {
            return false;
        }

        // ⚠️ **目标账号停用 → 不给登录态**（与账密登录同口径）—— 一键登录没有密码校验，账号状态是唯一的闸。
        if (! $subject->isActive()) {
            throw new AccountDisabledException(__('common.auth.account_disabled'));
        }

        Auth::guard($targetGuard)->login($subject);
        $request->session()->regenerate(); // session 再生防 fixation

        // ⚠ **一键登录也是一次真登录** —— 必须记登录日志（审计口径与账密登录一致）。
        $this->recordLogin($targetGuard, $subject);

        // 派发对应端的登录成功事件
        $this->dispatchLoginEvent($targetGuard, $subject, $request);

        return true;
    }

    /**
     * 派发登录成功事件 —— 按目标端派**对应的事件类**。
     * ⚠️ admin 与 web 是**两套账号体系** → 两个事件类，不合成一个再靠 payload 猜；监听器抛异常不该把登录带崩 → 整段 try/catch。
     */
    protected function dispatchLoginEvent(string $guard, Model $subject, Request $request): void
    {
        try {
            if ($guard === self::GUARD_ADMIN && $subject instanceof Admin) {
                AdminLoggedIn::dispatch($subject, $request);

                return;
            }

            if ($guard === self::GUARD_WEB && $subject instanceof User) {
                UserLoggedIn::dispatch($subject, $request);
            }
        } catch (\Throwable $e) {
            // 静默：监听方挂了不该把登录带崩
        }
    }

    /**
     * 记一次登录（**计数 + 日志**）—— 一键登录与账密登录同口径。
     * ⚠️ **计数先于日志**（计数表首次回填要从日志算历史）；一键登录**不设频次闸**但**计入次数**；**计数口径 = 连续失败次数**（成功即清零）⇒ 这里**清零**而不是 +1。
     */
    private function recordLogin(string $targetGuard, Model $subject): void
    {
        $isAdmin = $subject instanceof Admin;

        if ($isAdmin) {
            LoginStatService::resetAdminCounts((int) $subject->getKey());
        } else {
            LoginStatService::resetCounts((int) $subject->getKey());
        }

        $login = $isAdmin
            ? (string) ($subject->username ?: (string) $subject->getKey())
            : (string) ($subject->username ?: $subject->email ?: $subject->mobile ?: (string) $subject->getKey());

        // ⚠️ `channel = link` —— 一键登录（绑定账号）；`context` = 目标端，便于日志里区分来源。
        LoginLog::record($subject, $login, null, success: true, context: $targetGuard, channel: LoginLog::CHANNEL_LINK);
    }

    /**
     * 「一键登录到 $targetGuard」的**前提**是否满足：**已绑定 + 目标账号未被停用**。
     * ⚠️ **判据收在这一处** —— 横幅与两个 switch controller 共用同一份，否则会出现「横幅显示得出来、点了却没反应」；目标账号被停用 → 横幅**不显示**，但**端点照样拦**（直达 URL 也绕不过去）。
     */
    public function canSwitchTo(string $targetGuard): bool
    {
        $subject = $this->switchTarget($targetGuard);

        return $subject !== null && $subject->isActive();
    }

    /**
     * 「一键登录」的目标主体 —— 按**绑定关系**找对端账号（没有绑定 → null）。
     *
     * @return Model|null 目标端的主体（Admin / User）
     */
    public function switchTarget(string $targetGuard): ?Model
    {
        if ($targetGuard === self::GUARD_ADMIN) {
            $webUser = $this->webUser();
            if (! $webUser) {
                return null;
            }

            // ⚠ 走缓存 —— 「按 user_id 取 admin」= `User::boundAdmin()` 那一格（写时失效：管理员改绑 / 停用都走模型 save()）
            return $webUser->boundAdmin();
        }

        if ($targetGuard === self::GUARD_WEB) {
            $admin = $this->adminUser();
            if (! $admin || ! $admin->user_id) {
                return null;
            }

            // ⚠ 走缓存 —— 「按主键取 user 行」= provider 那一格（同一份 AccountCache，写时失效：用户停用 / 改资料走模型 save()）
            return app(AccountCache::class)->rememberModel(User::class, (string) $admin->user_id, function () use ($admin) {
                return User::query()->find($admin->user_id);
            });
        }

        return null;
    }

    /**
     * 把 $user 直接登录到 web guard（扫码登录 / 第三方授权等"无密码直登"流程）。
     * ★ **登录频次限制同样适用**：扫码 / 第三方授权也是一次真实登录，不受限制的话换个入口就能绕过「每小时 / 每日登录次数上限」。
     */
    public function loginAsWeb(User $user, Request $request, bool $remember = false, string $channel = LoginLog::CHANNEL_LINK): void
    {
        // ★ 来源 IP 频次限制 —— 扫码 / 第三方登录同样计；⚠️ **必须在停用检查之前**（IP 维度是抗爆破闸，每一次尝试都要计入，含打向停用账号的）
        $ipError = LoginLimitService::guardIp($request->ip());
        if ($ipError !== null) {
            // ★ 超限被拒 → 立刻发告警邮件
            LoginLimitService::maybeAlertIp($request->ip(), 'web');

            throw new LoginRateLimitException($ipError);
        }

        // ⚠️ **账号停用 → 不给登录态**（与账密登录同口径）—— 直登路径没有密码校验，状态检查是唯一的闸
        if (! $user->isActive()) {
            throw new AccountDisabledException(__('common.auth.account_disabled'));
        }

        // ★ 账号维度频次限制（判定 + 计数一次做完）—— ⚠️ **必须在写登录日志之前**（计数表首次回填从日志算历史，计数表先写会多算一次）
        $limitError = LoginLimitService::guardUser((int) $user->getKey());

        if ($limitError !== null) {
            // ★ 超限被拒 → 立刻发告警邮件
            LoginLimitService::maybeAlert($user, true, 'web');

            throw new LoginRateLimitException($limitError);
        }

        // ★ 「记住我」→ Laravel 原生 recaller（token 落 remember_token 列 + 长效记忆 cookie）
        Auth::guard(self::GUARD_WEB)
            ->setRememberDuration((int) config('session.remember_lifetime', 43200))
            ->login($user, $remember);
        $request->session()->regenerate();

        LoginLog::record(
            $user,
            (string) ($user->username ?: $user->email ?: $user->mobile ?: (string) $user->getKey()),
            null,
            success: true,
            context: 'web',
            channel: $channel
        );

        LoginLimitService::maybeAlert($user);
    }

    /** 退出单个 guard（保留对端 session 条目 + CSRF token）。 */
    public function logoutGuard(string $guard, Request $request): void
    {
        if (! in_array($guard, self::GUARDS, true)) {
            return;
        }
        Auth::guard($guard)->logout();
        $request->session()->regenerateToken();
    }

    /**
     * 退出两个 guard 并失效 session（丢弃全部 flash / 临时数据）。
     * ⚠️ 先逐个 `logout()` 清 `login_<hash>` 条目，**最后 `invalidate()`** —— 否则中间件终止阶段会重新触发 `web.auth` 覆盖 controller 的 redirect。
     */
    public function logoutAll(Request $request): void
    {
        foreach (self::GUARDS as $g) {
            Auth::guard($g)->logout();
        }
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }
}
