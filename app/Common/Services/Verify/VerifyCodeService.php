<?php

namespace App\Common\Services\Verify;

use App\Common\Exceptions\EmailRateLimitException;
use App\Common\Exceptions\EmailVerifyException;
use App\Common\Exceptions\SmsRateLimitException;
use App\Common\Exceptions\SmsVerifyException;
use App\Common\Models\VerifyCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * **验证码的统一引擎**（短信 / 邮件 / 语音共用）。
 * ⚠️ **次数不要写在这里** —— `config/verify.php` 是唯一真源（IP 维度与路由 throttle 也在那儿）。
 */
class VerifyCodeService
{
    /** 验证码长度（默认 6 位数字）。 */
    public const CODE_LENGTH = 6;

    /** 单条 code 最大尝试验证次数（防爆破）。 */
    public const MAX_VERIFY_ATTEMPTS = 5;

    /** 渠道档案的**兜底默认值**（config 缺 key 时才用）。
     * @var array<string, array<string, mixed>>
     */
    public const CHANNEL_PROFILES = [
        VerifyCode::CHANNEL_SMS => [
            'label' => '同手机号',
            'ttl' => 300,          // 5 分钟
            'per_minute' => 1,
            'per_hour' => 5,
            'per_day' => 10,
            'rate_exception' => SmsRateLimitException::class,
            'verify_exception' => SmsVerifyException::class,
            'error_base' => 6000,
        ],
        VerifyCode::CHANNEL_EMAIL => [
            'label' => '同邮箱',
            'ttl' => 600,          // 10 分钟
            'per_minute' => 1,
            'per_hour' => 5,
            'per_day' => 10,
            'rate_exception' => EmailRateLimitException::class,
            'verify_exception' => EmailVerifyException::class,
            'error_base' => 6100,
        ],
        VerifyCode::CHANNEL_VOICE => [
            'label' => '同接收方',
            'ttl' => 300,
            'per_minute' => 1,
            'per_hour' => 5,
            'per_day' => 10,
            'rate_exception' => SmsRateLimitException::class,
            'verify_exception' => SmsVerifyException::class,
            'error_base' => 6000,
        ],
    ];

    public function generate(int $length = self::CODE_LENGTH): string
    {
        if ($length < 4 || $length > 8) {
            $length = self::CODE_LENGTH;
        }
        $min = (int) pow(10, $length - 1);
        $max = (int) pow(10, $length) - 1;

        return (string) random_int($min, $max);
    }

    /** 渠道称呼 → **多语言 key**（`label` 存的是中文兜底，展示前过 `__()`）。
     * @var array<string,string>
     */
    private const LABEL_KEYS = [
        '同手机号' => 'common.auth.same_phone_number',
        '同邮箱' => 'common.auth.same_email_address',
        '同接收方' => 'common.auth.same_recipient',
    ];

    /** 渠道档案（未知渠道回落短信档）+ 叠加 `config('verify.channels.<渠道>')` 的次数。 */
    public function profile(string $channel): array
    {
        $base = self::CHANNEL_PROFILES[$channel] ?? self::CHANNEL_PROFILES[VerifyCode::CHANNEL_SMS];

        $merged = array_merge($base, (array) config('verify.channels.'.$channel, []));

        // 渠道称呼本地化（const 里存的是中文兜底）
        $label = (string) ($merged['label'] ?? '');
        if ($label !== '') {
            $merged['label'] = __(self::LABEL_KEYS[$label] ?? $label);
        }

        return $merged;
    }

    /** 速率限制检查 —— 任意规则触发即抛该渠道的**限流异常**；两个维度，次数**全部来自 `config/verify.php`**（档位 = 0 = 关闭）。 */
    public function checkRateLimit(string $channel, string $receiver, string $ip): void
    {
        $p = $this->profile($channel);
        $label = $p['label'];

        $windows = $this->rateWindows();

        // 接收方维度 —— 三个时间窗**一次查询**算出来（逐窗 COUNT = 3 条查询）。
        $receiverCounts = $this->windowCounts(
            VerifyCode::query()
                ->where('channel', $channel)
                ->where('receiver', $receiver),
            $windows
        );

        foreach ($windows as $i => [$window, $since, $key]) {
            $limit = (int) ($p[$key] ?? 0);
            if ($limit <= 0) {
                continue;
            }
            if ($receiverCounts[$i] >= $limit) {
                $this->throwRate($channel, __('common.auth.most_limit_per_window_label', [
                    'limit' => $limit,
                    'window' => $window,
                    'label' => $label,
                ]));
            }
        }

        // IP 维度 —— ⚠️ **不含 channel 过滤**：一个 IP 发的短信 + 邮件合起来算总量（防「换渠道绕过」）。
        $ipLimits = (array) config('verify.ip', []);
        $ipCounts = $this->windowCounts(
            VerifyCode::query()->where('ip', $ip),
            $windows
        );

        foreach ($windows as $i => [$window, $since, $key]) {
            $limit = (int) ($ipLimits[$key] ?? 0);
            if ($limit <= 0) {
                continue;
            }
            if ($ipCounts[$i] >= $limit) {
                $this->throwRate($channel, __('common.auth.most_limit_per_window_same_ip', [
                    'limit' => $limit,
                    'window' => $window,
                ]));
            }
        }
    }

    /** 限流档位的时间窗（窗口名 / 起始时刻 / 配置键）。
     * @return array<int, array{0:string, 1:Carbon, 2:string}>
     */
    private function rateWindows(): array
    {
        return [
            [__('common.auth.1_minute'), now()->subSeconds(60), 'per_minute'],
            [__('common.auth.1_hour'), now()->subHour(), 'per_hour'],
            [__('common.auth.1_day'), now()->subDay(), 'per_day'],
        ];
    }

    /** 一次查询算出「各时间窗内的条数」（条件聚合）。
     * ⚠️ 三个窗口是**嵌套**的（1 分 ⊂ 1 时 ⊂ 1 天），用 `SUM(created_at >= ?)` 条件聚合一次查完。
     *
     * @param  Builder  $query  已带过滤条件的查询
     * @return array<int,int> 窗口下标 → 条数
     */
    private function windowCounts(Builder $query, array $windows): array
    {
        $since = array_map(fn ($w) => $w[1], $windows);

        try {
            $row = $query
                ->selectRaw(
                    'SUM(created_at >= ?) as m, SUM(created_at >= ?) as h, SUM(created_at >= ?) as d',
                    [$since[0], $since[1], $since[2]]
                )
                ->first();
        } catch (\Throwable $e) {
            return array_fill(0, count($windows), 0);
        }

        return [
            (int) ($row->m ?? 0),
            (int) ($row->h ?? 0),
            (int) ($row->d ?? 0),
        ];
    }

    /** 创建一条验证码记录 + 返回 code 明文（给渠道投递用）。
     * @return array{0: VerifyCode, 1: string} [VerifyCode 行, code 明文]
     */
    public function createCode(
        string $channel,
        string $receiver,
        string $scene,
        string $ip,
        ?int $ttl = null,
        int $length = self::CODE_LENGTH,
        ?string $providerName = null,
    ): array {
        $now = time();
        $ttl = $ttl ?? $this->profile($channel)['ttl'];
        $code = $this->generate($length);

        $row = new VerifyCode;
        $row->channel = $channel;
        $row->receiver = $receiver;
        $row->scene = $scene;
        $row->code_hash = VerifyCode::hashCode($code);
        $row->attempts = 0;
        $row->expires_at = $this->at($now + $ttl);
        $row->consumed_at = null;
        $row->ip = $ip;
        $row->provider_name = $providerName;
        $row->created_at = now();
        $row->updated_at = now();
        $row->save();

        return [$row, $code];
    }

    /** 校验验证码 —— 找 receiver+channel+scene 下 pending 且未过期的 code，hash 比对 → mark consumed。
     * @throws \RuntimeException 该渠道的校验异常（`SmsVerifyException` / `EmailVerifyException`）
     */
    public function verify(string $channel, string $receiver, string $code, string $scene): VerifyCode
    {
        $now = time();
        $hash = VerifyCode::hashCode($code);

        $row = VerifyCode::query()
            ->where('channel', $channel)
            ->where('receiver', $receiver)
            ->where('scene', $scene)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', $this->at($now))
            ->where('attempts', '<', self::MAX_VERIFY_ATTEMPTS)
            ->orderByDesc('id')
            ->first();

        if (! $row) {
            $this->throwVerify($channel, __('common.auth.verify_code_expired'));
        }

        if (! hash_equals((string) $row->code_hash, (string) $hash)) {
            // 尝试次数 +1（达上限该码作废）
            VerifyCode::query()
                ->where('id', $row->id)
                ->update([
                    'attempts' => DB::raw('attempts + 1'),
                    'updated_at' => now(),
                ]);

            $this->throwVerify($channel, __('common.auth.verification_code_wrong'));
        }

        $row->consumed_at = $this->at($now);
        $row->updated_at = now();
        $row->save();

        return $row;
    }

    /**
     * 过期清理 —— 删掉 `expires_at` 已过期的行（可挂定时任务）。
     * ⚠️ **只删已过期的**：已消费但未到期的行**保留** —— 这样「这个码被用掉了」在有效期内仍可追溯。
     */
    public function purgeExpired(): int
    {
        return VerifyCode::query()
            ->where('expires_at', '<', $this->at(time()))
            ->delete();
    }

    /**
     * unix 秒 → **应用时区**的 Carbon。
     * ⚠️ **`Carbon::createFromTimestamp()` 不带时区参数时返回 UTC** —— 而 `now()` 用应用时区 → 同一个 datetime 列里两种口径 → 读回来剩余时间恒为负、`isValid()` 恒 false。
     */
    private function at(int $timestamp): Carbon
    {
        return Carbon::createFromTimestamp($timestamp, config('app.timezone', 'UTC'));
    }

    private function throwRate(string $channel, string $message): void
    {
        $p = $this->profile($channel);
        $class = $p['rate_exception'];

        throw new $class($message, $p['error_base'] + 1);
    }

    private function throwVerify(string $channel, string $message): void
    {
        $p = $this->profile($channel);
        $class = $p['verify_exception'];

        throw new $class($message, $p['error_base'] + 2);
    }
}
