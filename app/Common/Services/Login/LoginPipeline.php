<?php

namespace App\Common\Services\Login;

use App\Common\Models\LoginLog;
use App\Common\Models\User;
use Illuminate\Support\Facades\Hash;

/**
 * **账密登录的判定链** —— api 端与 web 端共用同一份；⚠️ 六步顺序是**安全口径**，别调换：① 来源 IP 限流（必须在查账号之前）→ ② 查账号 → ③ 账号维度限流（判定 + 计数一次做完，且必须在写登录日志之前）→ ④ mustReset → ⑤ 验密 → ⑥ isActive；**成功后的收尾不在这里**（api 发 token、web 建会话并派 `UserLoggedIn`，两端各自保留）。
 */
final class LoginPipeline
{
    public const FAIL_IP_LIMITED = 'ip_limited';

    public const FAIL_USER_NOT_FOUND = 'user_not_found';

    public const FAIL_RATE_LIMITED = 'rate_limited';

    public const FAIL_MUST_RESET = 'must_reset';

    public const FAIL_WRONG_PASSWORD = 'wrong_password';

    public const FAIL_ACCOUNT_DISABLED = 'account_disabled';

    /**
     * 来源 IP 频次限制（判定 + 计数 + 超限告警）。
     *
     * @return string|null 提示语（null = 放行）
     */
    public static function ipError(?string $ip, string $context): ?string
    {
        $error = LoginLimitService::guardIp($ip);

        if ($error !== null) {
            // 超限被拒 → 立刻发告警邮件
            LoginLimitService::maybeAlertIp($ip, $context);
        }

        return $error;
    }

    /**
     * 账号维度频次限制（判定 + 计数 + 记日志 + 超限告警）。
     *
     * @return string|null 提示语（null = 放行）
     */
    public static function userError(User $user, string $login, string $context, string $logContext = ''): ?string
    {
        $error = LoginLimitService::guardUser((int) $user->getKey());

        if ($error !== null) {
            LoginLog::record($user, $login, LoginLog::REASON_RATE_LIMITED, context: $logContext);
            LoginLimitService::maybeAlert($user, true, $context);
        }

        return $error;
    }

    /**
     * 跑完六步判定链。
     *
     * @param  string  $context  告警邮件里的「来源入口」（`web` / `api`）
     * @param  string  $mustResetMessage  mustReset 那一步的文案（**按端分区**，i18n 不共享）
     * @param  string  $logContext  登录日志写失败时的告警前缀（保持两端原样：api=`api`、web=空串）
     * @return array{user: User|null, reason: string|null, message: string} 失败时 `user` 为 null
     */
    public static function attempt(
        string $login,
        string $password,
        ?string $ip,
        string $context,
        string $mustResetMessage,
        string $logContext = '',
    ): array {
        if (($error = self::ipError($ip, $context)) !== null) {
            return self::fail(self::FAIL_IP_LIMITED, $error);
        }

        $user = User::findByLogin($login);

        if (! $user) {
            LoginLog::record(null, $login, LoginLog::REASON_USER_NOT_FOUND, context: $logContext);

            return self::fail(self::FAIL_USER_NOT_FOUND, __('common.auth.invalid_username_password'));
        }

        if (($error = self::userError($user, $login, $context, $logContext)) !== null) {
            return self::fail(self::FAIL_RATE_LIMITED, $error);
        }

        // 存量用户密码被清空 → 必须走 forgot password
        if ($user->mustResetPassword()) {
            LoginLog::record($user, $login, LoginLog::REASON_MUST_RESET, context: $logContext);

            return self::fail(self::FAIL_MUST_RESET, $mustResetMessage);
        }

        if (! Hash::check($password, (string) $user->password)) {
            LoginLog::record($user, $login, LoginLog::REASON_WRONG_PASSWORD, context: $logContext);

            return self::fail(self::FAIL_WRONG_PASSWORD, __('common.auth.invalid_username_password'));
        }

        if (! $user->isActive()) {
            LoginLog::record($user, $login, LoginLog::REASON_ACCOUNT_DISABLED, context: $logContext);

            return self::fail(self::FAIL_ACCOUNT_DISABLED, __('common.common.account_disabled'));
        }

        return ['user' => $user, 'reason' => null, 'message' => ''];
    }

    /** @return array{user: null, reason: string, message: string} */
    private static function fail(string $reason, string $message): array
    {
        return ['user' => null, 'reason' => $reason, 'message' => $message];
    }
}
