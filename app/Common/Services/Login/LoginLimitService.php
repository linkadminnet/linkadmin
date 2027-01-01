<?php

namespace App\Common\Services\Login;

use App\Common\Models\Admin;
use App\Common\Models\User;
use App\Common\Services\Config\MailConfigService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/** 账号登录频次限制 —— 账号维度与来源 IP 维度分开放，别混。 */
class LoginLimitService
{
    /**
     * 超限提示文案 —— 按维度区分，但**不出现任何具体数字**。
     * ⚠️ 不能写成 const —— PHP 常量表达式不允许函数调用，调不了 `__()`。
     */
    public static function rateLimitMessage(string $dimension): string
    {
        return match ($dimension) {
            'hourly' => __('common.auth.login_hourly_limit_reached'),
            'daily' => __('common.auth.login_daily_limit_reached'),
            'total' => __('common.auth.login_total_limit_reached'),
            'ip' => __('common.auth.login_ip_hourly_limit_reached'),
            default => '',
        };
    }

    /** 告警「每日次数」的**整体配额键** —— 填了「告警收件邮箱」时用（否则 N 个账号各发 N 封 → 收件箱被刷爆）。 */
    public const ALERT_QUOTA_GLOBAL = 'global';

    /** 告警邮件「每日已发几封」的计数缓存前缀。 */
    private const ALERT_COUNT_PREFIX = 'login-alert-count:v1:';

    /** 告警邮件「本日第几封」的序号锁前缀（同一序号只发一封，并发也只发一封）。 */
    private const ALERT_SEQ_PREFIX = 'login-alert-seq:v1:';

    /**
     * **登录成功 → 清零该用户的失败计数**（账号维度三个窗口全清）。
     * ⚠️ 计数口径 = **连续失败次数** —— 成功一次就归零 ⇒ 正常用户不会被自己的历史失败挡住；**IP 维度不清零**（清了就能无限爆破）。
     */
    public static function resetUserCounts(int $userId): void
    {
        LoginStatService::resetCounts($userId);
    }

    /**
     * **管理员登录成功 → 清零该管理员的失败计数**（账号维度三个窗口全清）。
     * @see resetUserCounts()
     */
    public static function resetAdminCounts(int $adminId): void
    {
        LoginStatService::resetAdminCounts($adminId);
    }

    /**
     * 端标识 → 告警邮件里的「来源入口」名称 —— **区分 admin 端 / user 端**。
     * ⚠️ 插件自建端（staff / student 等）不在框架这张表里 → 原样显示 context。
     */
    public static function endLabel(string $context): string
    {
        $context = trim($context);

        return match ($context) {
            'admin' => __('common.ui.admin_panel'),
            'web' => __('common.auth.front_end_user_portal'),
            'api' => __('common.auth.api_endpoint'),
            default => $context !== '' ? $context : __('common.auth.unknown_entry_point'),
        };
    }

    /** 当前生效的**上限与告警配置**（来自 `sys_setting` group=`security`）。
     * @return array{hourly:int,daily:int,total:int,ip_hourly:int,alert_at:int,alert_max:int,alert_email:string}
     */
    public static function limits(): array
    {
        return [
            'hourly' => (int) setting('login_limit_hourly', 0),
            'daily' => (int) setting('login_limit_daily', 0),
            'total' => (int) setting('login_limit_total', 0),
            // 来源 IP 维度
            'ip_hourly' => (int) setting('login_limit_ip_hourly', 0),
            'alert_at' => (int) setting('login_daily_alert_at', 0),
            'alert_max' => (int) setting('login_daily_alert_max', 1),
            'alert_email' => (string) setting('login_alert_email', ''),
        ];
    }

    /**
     * 该账号此刻是否还能登录 —— **判定 + 计数一次做完**。
     * ⚠️ **计数和判定必须绑在一个方法里** —— 拆成两次调用时顺序写反过一次（判定跑到密码校验之后 → 失败尝试根本不计数）；**计数口径 = 连续失败次数**（成功即清零）。
     *
     * @return string|null 提示语（null = 放行）
     */
    public static function guardUser(int $userId): ?string
    {
        $limits = self::limits();

        // 三个上限都没配 → 仍然计数（以后开了上限能立刻有历史），但不做判定
        $hasLimit = $limits['hourly'] > 0 || $limits['daily'] > 0 || $limits['total'] > 0;

        $message = null;

        if ($hasLimit) {
            $counts = LoginStatService::counts($userId);

            if ($limits['hourly'] > 0 && $counts['hourly'] >= $limits['hourly']) {
                $message = self::rateLimitMessage('hourly');
            } elseif ($limits['daily'] > 0 && $counts['daily'] >= $limits['daily']) {
                $message = self::rateLimitMessage('daily');
            } elseif ($limits['total'] > 0 && $counts['total'] >= $limits['total']) {
                $message = self::rateLimitMessage('total');
            }
        }

        // ★ 本次尝试计入次数（**不论成功还是失败**）
        LoginStatService::recordLogin($userId);

        return $message;
    }

    /**
     * 管理员账号维度的告警。
     * ⚠️ 收件人口径与前台用户**同构**：填了「告警收件邮箱」→ 发给运营；没填 → 发给账号自己的邮箱。
     *
     * @param  string  $context  端标识（admin / web / api / 插件自建端）
     */
    public static function maybeAlertAdmin(?Admin $admin, bool $blocked = false, string $context = 'admin'): void
    {
        if ($admin === null) {
            return;
        }

        try {
            $limits = self::limits();
            $adminId = (int) $admin->getKey();
            $counts = LoginStatService::adminCounts($adminId);

            $threshold = (int) $limits['alert_at'];
            $reached = $threshold > 0 && $counts['daily'] >= $threshold;

            // 没达阈值、又不是超限被拒 → 不发（⚠️ **必须先判这个** —— 否则每次管理员登录都会走收件人检查 → 刷日志）
            if (! $blocked && ! $reached) {
                return;
            }

            $to = trim((string) $limits['alert_email']);
            $isOperator = $to !== '';

            // ⚠️ 没配「告警收件邮箱」→ 退回发给**账号自身**（与前台用户同口径）
            if (! $isOperator) {
                $to = trim((string) $admin->email);
            }

            if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
                // ⚠️ 没有有效收件人 → 只记日志（今天的告警预算留着，下次有收件人还能发）
                Log::channel('stack')->warning('admin login alert skipped: no valid recipient for admin '.$adminId);

                return;
            }

            $siteName = (string) config('app.name');
            $account = (string) ($admin->username ?: ('#'.$adminId));

            $lead = $blocked
                ? __('common.auth.admin_account_attempt_rate_limited', ['account' => $account, 'site' => $siteName])
                : __('common.auth.admin_account_daily_attempt_alert', ['account' => $account, 'site' => $siteName]);

            $data = [
                'siteName' => $siteName,
                'lead' => $lead,
                // 提示行按**收件人**分：账号本人看不到「系统设置 → 安全设置」（那是后台页）
                'hint' => $isOperator
                    ? __('common.auth.login_attempt_notice_settings')
                    : __('common.auth.login_attempt_notice_security'),
                'targetLabel' => __('common.auth.administrator_account'),
                'targetValue' => $account,
                'endLabel' => self::endLabel($context),
                'nickname' => (string) $admin->nickname,
                'dailyCount' => (int) $counts['daily'],
                'hourlyCount' => (int) $counts['hourly'],
                'totalCount' => (int) $counts['total'],
                'ip' => (string) request()->ip(),
                'loggedAt' => date('Y-m-d H:i:s'),
            ];

            self::sendAlert(self::alertQuotaKey('admin:'.$adminId), $to, '['.$siteName.'] '.__('common.auth.administrator_sign_attempt_alert'), $data);
        } catch (\Throwable $e) {
            Log::channel('stack')->warning('admin login alert failed: '.$e->getMessage());
        }
    }

    /**
     * 管理员账号维度的守卫 —— **判定 + 计数一次做完**。
     * ⚠️ 管理员是独立体系（`sys_admin`）→ 计数走 `sys_admin_login_stat`，与前台用户的统计表分开（id 空间不共）；**计数口径 = 连续失败次数**。
     *
     * @return string|null 提示语（null = 放行）
     */
    public static function guardAdmin(int $adminId): ?string
    {
        $limits = self::limits();

        $hasLimit = $limits['hourly'] > 0 || $limits['daily'] > 0 || $limits['total'] > 0;

        $message = null;

        if ($hasLimit) {
            $counts = LoginStatService::adminCounts($adminId);

            if ($limits['hourly'] > 0 && $counts['hourly'] >= $limits['hourly']) {
                $message = self::rateLimitMessage('hourly');
            } elseif ($limits['daily'] > 0 && $counts['daily'] >= $limits['daily']) {
                $message = self::rateLimitMessage('daily');
            } elseif ($limits['total'] > 0 && $counts['total'] >= $limits['total']) {
                $message = self::rateLimitMessage('total');
            }
        }

        // ★ 本次尝试计入次数（**不论成功还是失败**）
        LoginStatService::recordAdminLogin($adminId);

        return $message;
    }

    /**
     * 来源 IP 维度的守卫 —— **判定 + 计数一次做完**。
     * ⚠️ **必须在「查账号」之前调用** —— 账号不存在时也要限流（只按账号限流挡不住爆破）；**IP 维度计的是「所有尝试」（含成功），且不因成功清零** —— 若成功也清零 → 持有一个有效账号的人就能把额度清光 → 限流形同虚设。
     *
     * @return string|null 提示语（null = 放行）
     */
    public static function guardIp(?string $ip): ?string
    {
        $ip = trim((string) $ip);

        if ($ip === '') {
            return null;
        }

        $limit = (int) setting('login_limit_ip_hourly', 0);

        $message = null;

        if ($limit > 0) {
            $counts = LoginStatService::ipCounts($ip);

            if ($counts['hourly'] >= $limit) {
                $message = self::rateLimitMessage('ip');
            }
        }

        // ★ 本次尝试计入（成功失败都计）
        LoginStatService::recordIpAttempt($ip);

        return $message;
    }

    /** 账号维度告警。
     * @param  User|null  $user  已登录（或已识别）的账号
     * @param  bool  $blocked  本次是否因超限被拒
     * @param  string  $context  端标识（web / api / 插件自建端）
     */
    public static function maybeAlert(?User $user, bool $blocked = false, string $context = 'web'): void
    {
        if ($user === null) {
            return;
        }

        try {
            $userId = (int) $user->getKey();
            $limits = self::limits();
            $counts = LoginStatService::counts($userId);

            $threshold = (int) $limits['alert_at'];
            $reached = $threshold > 0 && $counts['daily'] >= $threshold;

            // 没达阈值、又不是超限被拒 → 不发
            if (! $blocked && ! $reached) {
                return;
            }

            $to = trim((string) $limits['alert_email']);
            if ($to === '') {
                $to = trim((string) $user->email);   // 没指定 → 发给账号自身
            }

            if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
                // ⚠️ 没有有效收件人 → 只记日志（今天的告警预算留着，下次有收件人还能发）
                Log::channel('stack')->warning('login alert skipped: no valid recipient for user '.$userId);

                return;
            }

            $siteName = (string) config('app.name');
            $account = (string) ($user->username ?: $user->email ?: $user->mobile ?: ('#'.$userId));

            // ⚠️ **称呼统一用客观形式**（「账号 X」/「来源 IP X」）—— 同一套告警邮件发给本人和发给运营时措辞必须一致。
            $lead = $blocked
                ? __('common.auth.account_attempt_rate_limited', ['account' => $account, 'site' => $siteName])
                : __('common.auth.account_daily_attempt_alert', ['account' => $account, 'site' => $siteName]);

            // 提示行按**收件人**分：账号本人看不到「系统设置 → 安全设置」（那是后台页）→ 只能给 ta 能做的事（改密码）。
            $isOperator = trim((string) $limits['alert_email']) !== '';
            $hint = $isOperator
                ? __('common.auth.login_attempt_notice_settings')
                : __('common.auth.login_attempt_notice_security');

            $data = [
                'siteName' => $siteName,
                'lead' => $lead,
                'hint' => $hint,
                'targetLabel' => __('common.administrator.account'),
                'targetValue' => $account,
                'endLabel' => self::endLabel($context),
                'nickname' => (string) $user->nickname,
                'dailyCount' => (int) $counts['daily'],
                'hourlyCount' => (int) $counts['hourly'],
                'totalCount' => (int) $counts['total'],
                'ip' => (string) request()->ip(),
                'loggedAt' => date('Y-m-d H:i:s'),
            ];

            // ★ 每日次数口径：填了「告警收件邮箱」→ 全站整体限次；没填 → 每个账号各限各的。
            $quotaKey = self::alertQuotaKey('user:'.$userId);

            self::sendAlert($quotaKey, $to, '['.$siteName.'] '.__('common.auth.account_sign_attempt_alert'), $data);
        } catch (\Throwable $e) {
            Log::channel('stack')->warning('login alert failed: '.$e->getMessage());
        }
    }

    /**
     * 来源 IP 维度告警（本次尝试因 IP 频次超限被拒）。
     * ⚠️ IP 维度**没有账号可归属** → 收件人只能是全局的「告警收件邮箱」。
     *
     * @param  string  $context  端标识（web / api / admin / 插件自建端）
     */
    public static function maybeAlertIp(?string $ip, string $context = 'web'): void
    {
        $ip = trim((string) $ip);

        if ($ip === '') {
            return;
        }

        try {
            $limits = self::limits();
            $to = trim((string) $limits['alert_email']);

            if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
                Log::channel('stack')->warning('login ip alert skipped: no valid recipient');

                return;
            }

            $siteName = (string) config('app.name');
            $counts = LoginStatService::ipCounts($ip);

            $data = [
                'siteName' => $siteName,
                // ⚠️ 句式与账号维度**保持一致**（同一套告警邮件）
                'lead' => __('common.auth.ip_attempt_rate_limited', ['ip' => $ip, 'site' => $siteName]),
                // IP 维度只有全局收件邮箱能收 → 收件人一定是运营 → 含设置提示
                'hint' => __('common.auth.login_attempt_notice_settings'),
                'targetLabel' => __('common.auth.source_ip'),
                'targetValue' => $ip,
                'endLabel' => self::endLabel($context),
                'nickname' => '',
                'dailyCount' => null,
                'hourlyCount' => (int) $counts['hourly'],
                'totalCount' => null,
                'ip' => $ip,
                'loggedAt' => date('Y-m-d H:i:s'),
            ];

            // IP 维度只有全局收件邮箱能收 → 必然走**整体配额**
            self::sendAlert(self::ALERT_QUOTA_GLOBAL, $to, '['.$siteName.'] '.__('common.auth.source_ip_sign_attempt_alert'), $data);
        } catch (\Throwable $e) {
            Log::channel('stack')->warning('login ip alert failed: '.$e->getMessage());
        }
    }

    /** 告警「每日次数」的配额键 —— 配了全局收件邮箱用整体键，否则用 fallback（否则 N 个账号各发 N 封 → 收件箱被刷爆）。
     * @param  string  $fallbackKey  没配全局收件邮箱时用的键（通常是 `user:<id>`）
     */
    private static function alertQuotaKey(string $fallbackKey): string
    {
        $global = trim((string) setting('login_alert_email', ''));

        return $global !== '' ? self::ALERT_QUOTA_GLOBAL : $fallbackKey;
    }

    /**
     * 发送告警邮件（账号维度 / 来源 IP 维度**共用**一套「每日最多 N 封」机制）。
     * ⚠️ **每日发送次数可配置**（`login_daily_alert_max`，默认 1，0 = 不发）。
     *
     * @param  string  $quotaKey  每日配额键（`global` = 全站整体 / `user:<id>` = 单账号）
     */
    private static function sendAlert(string $quotaKey, string $recipient, string $subject, array $data): void
    {
        $maxPerDay = (int) setting('login_daily_alert_max', 1);

        if ($maxPerDay <= 0) {
            return;   // 0 = 不发告警邮件
        }

        // ⚠️ 邮件服务没配 → 告警邮件**根本发不出去** —— 这时**不消耗每日配额**（否则「以为发了」把配额烧光，真正需要告警时反而发不出）。
        if (! app(MailConfigService::class)->isConfigured()) {
            Log::channel('stack')->warning('login alert skipped: mail service is not configured');

            return;
        }

        $ttl = max(60, strtotime('tomorrow') - time());
        $dayKey = date('Ymd');
        $counter = self::ALERT_COUNT_PREFIX.$quotaKey.'.'.$dayKey;
        $sent = (int) Cache::get($counter, 0);

        if ($sent >= $maxPerDay) {
            return;   // 今日已达发送上限
        }

        // 序号锁：本日第 N 封只发一次（并发也只发一封）
        $seqKey = self::ALERT_SEQ_PREFIX.$quotaKey.'.'.$dayKey.'.'.$sent;
        if (! Cache::add($seqKey, 1, $ttl)) {
            return;
        }

        try {
            // ⚠️ 必须是 `Mail::send($view, $data, $callback)` —— `Mail::to()->send($view)` 会抛 TypeError
            Mail::send('mail.login-alert', $data, function ($message) use ($recipient, $subject) {
                $message->to($recipient)->subject($subject);
            });

            Cache::put($counter, $sent + 1, $ttl);
        } catch (\Throwable $e) {
            // 发失败 → 释放序号锁（下次还能重试），计数不加
            Cache::forget($seqKey);

            Log::channel('stack')->warning('login alert failed: '.$e->getMessage());
        }
    }
}
