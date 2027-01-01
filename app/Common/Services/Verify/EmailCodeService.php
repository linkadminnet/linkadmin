<?php

namespace App\Common\Services\Verify;

use App\Common\Exceptions\EmailCodeException;
use App\Common\Exceptions\EmailRateLimitException;
use App\Common\Exceptions\EmailVerifyException;
use App\Common\Exceptions\MailConfigException;
use App\Common\Models\User;
use App\Common\Models\VerifyCode;
use App\Common\Services\Config\MailConfigService;
use Illuminate\Support\Facades\Mail;

/** **邮件验证码**的渠道壳 —— 生成 / 限流 / 落库 / 校验的通用逻辑在 {@see VerifyCodeService}。 */
class EmailCodeService
{
    /** 业务场景 —— 必须与校验时一致。 */
    public const SCENE_REGISTER = 'register';

    public const SCENE_RESET = 'reset';

    /** 绑定 / 换绑邮箱（校验的是**新邮箱**，验证码发到新邮箱 → 证明「这个邮箱归你」）。 */
    public const SCENE_BIND = 'bind';

    /** 通用场景 —— API 端不指定 scene 时的默认值。 */
    public const SCENE_DEFAULT = 'default';

    /** 场景 → 邮件模板 + 标题。
     * ⚠️ **投递的唯一入口是 `deliver()`** —— 新增场景只往这里加一行。
     *
     * @var array<string, array{view: string, subject: string}>
     */
    private const SCENE_MAIL = [
        self::SCENE_REGISTER => ['view' => 'mail.register-code', 'subject' => 'common.auth.registration_captcha'],
        self::SCENE_RESET => ['view' => 'mail.reset-code',    'subject' => 'common.auth.password_reset_captcha'],
        self::SCENE_BIND => ['view' => 'mail.bind-code',     'subject' => 'common.auth.email_binding_captcha'],
        self::SCENE_DEFAULT => ['view' => 'mail.default-code',  'subject' => 'common.common.captcha'],
    ];

    /** 验证码长度（默认 6 位数字）。 */
    public const CODE_LENGTH = VerifyCodeService::CODE_LENGTH;

    public function __construct(
        protected readonly VerifyCodeService $codes = new VerifyCodeService,
    ) {}

    /** 速率限制检查 —— 任意规则触发即抛 EmailRateLimitException。
     * @throws EmailRateLimitException
     */
    public function checkRateLimit(string $email, string $ip): void
    {
        $this->codes->checkRateLimit(VerifyCode::CHANNEL_EMAIL, $email, $ip);
    }

    /** 创建一条验证码记录 + 返回 code 明文（给邮件投递用）。
     * @return array{0: VerifyCode, 1: string} [VerifyCode 行, code 明文]
     */
    public function createCode(
        string $email,
        string $scene,
        string $ip,
        ?int $ttl = null,
        int $length = self::CODE_LENGTH,
    ): array {
        return $this->codes->createCode(
            VerifyCode::CHANNEL_EMAIL,
            $email,
            $scene,
            $ip,
            $ttl,
            $length,
        );
    }

    /** 校验验证码 —— 找 email+scene 下 pending 且未过期的 code，hash 比对 → mark consumed。
     * @throws EmailVerifyException
     */
    public function verify(string $email, string $code, string $scene): VerifyCode
    {
        return $this->codes->verify(VerifyCode::CHANNEL_EMAIL, $email, $code, $scene);
    }

    /** 投递验证码邮件 —— **只发信，不落库**：落库由调用方自己做（`createCode()`），投递失败时才能自己决定要不要回滚那一行。
     * @param  int  $minutes  有效期分钟数（邮件里展示用）
     *
     * @throws MailConfigException 邮件服务未配置（通道是 log / SMTP 关键项缺失）
     * @throws \Throwable 投递失败（由调用方转成 EmailCodeException 6103）
     */
    public function deliver(string $email, string $scene, string $code, int $minutes): void
    {
        // ⚠️ **邮件服务没配 → 当场报错**：log 通道的「投递」只是写日志，用户永远收不到验证码，回一句「验证码已发送」是骗人。
        $this->assertMailConfigured();

        $mail = self::SCENE_MAIL[$scene] ?? self::SCENE_MAIL[self::SCENE_DEFAULT];

        Mail::send($mail['view'], [
            'code' => $code,
            'minutes' => max(1, $minutes),
            'siteName' => (string) config('app.name'),
        ], function ($message) use ($email, $mail) {
            $message->to($email)->subject(__($mail['subject']));
        });
    }

    /** 发「注册验证码」邮件 —— 落库 + 投递，投递失败则删掉刚建的记录（不留一个收不到的死码）。
     * @throws EmailRateLimitException
     * @throws EmailCodeException
     */
    public function sendRegisterCode(string $email, string $ip): void
    {
        $this->checkRateLimit($email, $ip);

        $this->sendSceneCode($email, self::SCENE_REGISTER, $ip);
    }

    /** 邮箱是否已被注册（注册发码时用来挡「已注册邮箱」）。 */
    public function emailTaken(string $email): bool
    {
        // sys_user 没有 deleted_at 列了（硬删）
        return User::query()
            ->where('email', $email)
            ->exists();
    }

    /** 该邮箱能否走「找回密码」—— 账号存在且状态正常。 */
    public function userCanReset(string $email): bool
    {
        return User::query()
            ->where('email', $email)
            ->where('status', User::STATUS_PASS)
            ->exists();
    }

    /** 发「绑定 / 换绑邮箱验证码」邮件 —— 落库 + 投递。
     * ⚠️ **不防枚举**：绑定场景下新邮箱通常还没注册，「静默返回」会让用户以为邮件已发出但收不到 → 必须明确报错。
     *
     * @throws EmailRateLimitException
     * @throws EmailCodeException
     */
    public function sendBindCode(string $email, string $ip): void
    {
        $this->checkRateLimit($email, $ip);

        $this->sendSceneCode($email, self::SCENE_BIND, $ip);
    }

    /** 发「找回密码验证码」邮件 —— 落库 + 投递。
     * ⚠️ **防枚举**：邮箱没注册（或账号被禁用）时**静默返回**；**邮件服务没配**是站点级状态 → 早于防枚举判定，如实报错（否则用户只会拿到一句假的「验证码已发送」）。
     *
     * @throws EmailRateLimitException
     * @throws EmailCodeException
     */
    public function sendResetCode(string $email, $ip): void
    {
        $this->assertMailConfigured();

        // ⚠️ **限流先于防枚举判定** —— 反过来时 `userCanReset()` 先查库（email 无索引 = 全表扫描），且接收方维度的限流此刻还没生效 → 攻击者拿它当「邮箱是否存在」的探测口。
        $this->checkRateLimit($email, $ip);

        if (! $this->userCanReset($email)) {
            return;   // 防枚举：邮箱不存在 / 已禁用 → 静默
        }

        $this->sendSceneCode($email, self::SCENE_RESET, $ip);
    }

    /**
     * 邮件服务没配 → 当场报错。
     *
     * @throws MailConfigException 邮件服务未配置
     */
    public function assertMailConfigured(): void
    {
        $mail = app(MailConfigService::class);

        if (! $mail->isConfigured()) {
            throw new MailConfigException((string) $mail->unconfiguredReason());
        }
    }

    /**
     * 发某个场景的验证码邮件 —— 落库 + 投递；投递失败则**删掉刚建的记录**（不留一个收不到的死码）。
     * ⚠️ **限流与防枚举由调用方先判**（两端顺序不同，见 {@see sendResetCode()}）—— 本方法只管「落库 + 投递」。
     *
     * @return array{0: VerifyCode, 1: string} [VerifyCode 行, code 明文]（给调用方拼响应用）
     *
     * @throws EmailCodeException 投递失败（6103）/ 邮件服务未配置（6104）
     */
    public function sendSceneCode(string $email, string $scene, string $ip, int $length = self::CODE_LENGTH): array
    {
        [$row, $code] = $this->createCode($email, $scene, $ip, length: $length);

        try {
            $this->deliver($email, $scene, $code, $this->minutesOf($row));
        } catch (MailConfigException $e) {
            // ⚠️ 「服务没配」有自己的 API 码（6104）→ 保留，别被下面的兜底改成 6103
            $row->delete();

            throw new EmailCodeException($e->getMessage(), $e->toApiCode(), $e);
        } catch (\Throwable $e) {
            $row->delete();

            throw new EmailCodeException(__('common.auth.failed_send_verification_email_message', ['message' => $e->getMessage()]), 6103, $e);
        }

        return [$row, $code];
    }

    /** 验证码行的剩余有效期（分钟，向上取整）。
     * ⚠️ **`expires_at` 是 datetime 列 → 取出来是 Carbon** —— 不能直接 `- time()`（PHP 不支持对象减法 → TypeError）。 */
    private function minutesOf(VerifyCode $row): int
    {
        $expiresAt = $row->expires_at?->getTimestamp() ?? time();

        return max(1, (int) ceil(($expiresAt - time()) / 60));
    }
}
