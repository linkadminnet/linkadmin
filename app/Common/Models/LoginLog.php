<?php

namespace App\Common\Models;

use App\Common\Traits\SerializesDateTimes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/** 用户登录日志 — 由登录链路（LoginFlow）写入，append-only。 */
class LoginLog extends BaseModel
{
    use SerializesDateTimes;

    protected $table = 'sys_login_log';

    public $timestamps = false;

    protected $fillable = [
        'account_id',
        'account_type',
        'account_name',
        'channel',
        'status',
        'reason',
        'ip',
        'user_agent',
        'created_at',
    ];

    protected $casts = [
        'account_id' => 'integer',
        'status' => 'boolean',
        'created_at' => 'datetime',
    ];

    public const ACCOUNT_USER = 'user';

    public const ACCOUNT_ADMIN = 'admin';

    public const CHANNEL_PASSWORD = 'password';

    public const CHANNEL_SMS = 'sms';

    public const CHANNEL_EMAIL = 'email';

    public const CHANNEL_OAUTH = 'oauth';

    /** 登录方式 = 一键登录（绑定账号）。 */
    public const CHANNEL_LINK = 'link';

    public const REASON_USER_NOT_FOUND = 'user_not_found';

    public const REASON_WRONG_PASSWORD = 'wrong_password';

    public const REASON_ACCOUNT_DISABLED = 'account_disabled';

    public const REASON_MUST_RESET = 'must_reset';

    /**
     * 登录频次超限 —— 密码已验证通过，但登录次数已达上限被拒。
     * ⚠️ 这一条不计入频次统计（统计只看 `status = 1` 的成功记录）。
     */
    public const REASON_RATE_LIMITED = 'rate_limited';

    /** 密码正确但不是管理员（没有 admin 角色的账号试图登后台）。 */
    public const REASON_NO_ADMIN = 'no_admin';

    /**
     * 写一条登录日志（web / api / admin 三端共用）；⚠️ 写日志失败必须吞掉异常 —— 登录本身成功却因日志表异常而 500 是更糟的结果。
     *
     * @param  Model|null  $subject  登录主体（`User` / `Admin`）
     * @param  string  $context  端标识（'api' 等），只进日志前缀便于区分来源
     * @param  string  $channel  登录方式（`password` / `sms` / `email` / `oauth` / `link`）
     */
    public static function record(
        ?Model $subject,
        string $login,
        ?string $reason = null,
        bool $success = false,
        string $context = '',
        string $channel = self::CHANNEL_PASSWORD,
    ): void {
        try {
            self::create([
                'account_id' => $subject?->getKey(),
                'account_type' => $subject instanceof Admin ? self::ACCOUNT_ADMIN : self::ACCOUNT_USER,
                'account_name' => $login,
                'channel' => $channel,
                'status' => $success ? 1 : 0,
                'reason' => $success ? null : $reason,
                'ip' => request()->ip(),
                'user_agent' => substr((string) request()->userAgent(), 0, 255),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::channel('stack')->warning(
                ($context !== '' ? $context.' ' : '').'login log write failed: '.$e->getMessage()
            );
        }
    }
}
