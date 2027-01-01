<?php

namespace App\Web\Support;

use App\Common\Models\LoginLog;
use App\Common\Models\User;
use App\Common\Services\Login\LoginLimitService;
use App\Common\Services\Login\LoginPipeline;
use App\Web\Events\UserLoggedIn;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/** web 端登录流程的共享骨架 —— 频次限制守卫 + 登录收尾；⚠️ guardUser() 在写登录日志之前调用 —— 限流计数表首次回填要从登录日志算历史，日志先写会多算一次。 */
final class LoginFlow
{
    /**
     * 来源 IP 频次限制 —— 必须在查账号之前（账号不存在时也要限流）；⚠️ 判定与告警在 {@see LoginPipeline::ipError()}（api / web 共用）。
     *
     * @throws ValidationException 超限
     */
    public static function guardIp(Request $request, string $field = 'login'): void
    {
        $error = LoginPipeline::ipError($request->ip(), 'web');

        if ($error === null) {
            return;
        }

        throw ValidationException::withMessages([$field => $error]);
    }

    /**
     * 账号维度频次限制（判定 + 计数一次做完）；⚠️ 短信登录与账号密码登录同一账号合并计数 —— 否则换个入口就绕过去了；⚠️ 判定 / 记日志 / 告警在 {@see LoginPipeline::userError()}。
     *
     * @throws ValidationException 超限
     */
    public static function guardUser(User $user, string $login, string $field = 'login'): void
    {
        $error = LoginPipeline::userError($user, $login, 'web');

        if ($error === null) {
            return;
        }

        throw ValidationException::withMessages([$field => $error]);
    }

    /**
     * 登录收尾 —— 建会话 + 记成功日志 + 告警 + 派发 `UserLoggedIn`；⚠️ 记日志写在计数之后（计数表首次回填要从日志算历史）。
     *
     * @param  callable|null  $afterLogin  会话建立并记完日志后、派发 `UserLoggedIn` 之前执行的钩子
     * @param  string  $channel  登录方式（`password` / `sms` / `oauth` / `link`）—— 写进 `sys_login_log.channel`
     */
    public static function complete(
        User $user,
        string $login,
        Request $request,
        bool $remember = false,
        ?callable $afterLogin = null,
        string $channel = LoginLog::CHANNEL_PASSWORD,
    ): void {
        // ★ 「记住我」→ Laravel 原生 recaller：token 落 `remember_token` 列 + 下发长效记忆 cookie（改密码即失效；cookie 名按 guard 分 → 两端互不串）
        Auth::guard('web')
            ->setRememberDuration((int) config('session.remember_lifetime', 43200))
            ->login($user, $remember);
        $request->session()->regenerate();

        LoginLog::record($user, $login, null, success: true, channel: $channel);

        // 每日登录次数达阈值 → 发告警邮件（失败不影响登录）；⚠️ **必须排在清零之前** —— 告警读的是当前计数，清了就永远读不到阈值
        LoginLimitService::maybeAlert($user);

        // ★ **登录成功 → 清零该账号的失败计数**（口径 = 连续失败次数）；⚠️ IP 维度**不清** —— 清了就能拿一个有效账号把爆破额度刷回来
        LoginLimitService::resetUserCounts((int) $user->getKey());

        if ($afterLogin !== null) {
            $afterLogin($user);
        }

        UserLoggedIn::dispatch($user, $request);
    }
}
