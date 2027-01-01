<?php

namespace App\Common\Models;

use App\Common\Traits\SerializesDateTimes;

/** `sys_verify_code` —— **验证码统一表**（短信 / 邮件 / 语音共用，按 `channel` 区分）。 */
class VerifyCode extends BaseModel
{
    use SerializesDateTimes;

    protected $table = 'sys_verify_code';

    protected $fillable = [
        'channel',
        'receiver',
        'scene',
        'code_hash',
        'attempts',
        'expires_at',
        'consumed_at',
        'ip',
        'provider_name',
    ];

    public $timestamps = true;

    protected $casts = [
        'attempts' => 'integer',
        'expires_at' => 'datetime',
        'consumed_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /** 渠道：短信。 */
    public const CHANNEL_SMS = 'sms';

    /** 渠道：邮件。 */
    public const CHANNEL_EMAIL = 'email';

    /** 渠道：语音。 */
    public const CHANNEL_VOICE = 'voice';

    public const STATUS_PENDING = 0;

    public const STATUS_CONSUMED = 1;

    public const STATUS_EXPIRED = 2;

    /** 未消费 + 未过期 + 尝试次数 < 上限。 */
    public function isValid(?int $now = null, int $maxAttempts = 5): bool
    {
        $now = $now ?? time();

        return $this->consumed_at === null
            && $this->expires_at !== null
            && $this->expires_at->getTimestamp() > $now
            && $this->attempts < $maxAttempts;
    }

    /** SHA-256 + `app.key` salt。 */
    public static function hashCode(string $code, ?string $salt = null): string
    {
        $salt = $salt ?? (string) config('app.key', 'fallback-salt');

        return hash('sha256', $code.'|'.$salt);
    }
}
