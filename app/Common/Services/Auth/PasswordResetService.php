<?php

namespace App\Common\Services\Auth;

use App\Common\Exceptions\MailConfigException;
use App\Common\Exceptions\MailDeliveryException;
use App\Common\Models\Admin;
use App\Common\Models\User;
use App\Common\Services\Config\MailConfigService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * 密码重置（**链接**链路）：提交 email → 生成 token 写 `sys_password_reset` → 发邮件；⚠️ 验证码链路归 `Verify\EmailCodeService`（scene=reset）。
 * ⚠️ 后台是独立的管理员体系 → 另有一套 `sendAdminResetLink` / `adminReset`（主体不同，**token 表共用**）；共用就要能区分 —— `guard` 列（admin / web / api）标出这条凭证属于哪个身份域。
 */
class PasswordResetService
{
    /** token 有效期（分钟）—— `config/auth.php` passwords.users.expire 对齐 */
    public const TOKEN_EXPIRE_MINUTES = 60;

    /** 前台身份域。 */
    public const GUARD_WEB = 'web';

    /** 后台身份域。 */
    public const GUARD_ADMIN = 'admin';

    /**
     * 发起重置：找用户 → 生成 token → 写表 → **发邮件**；⚠️ 邮件**没配 / 发不出去**时抛 {@see MailConfigException} / {@see MailDeliveryException} —— 如实报错，绝不能吞掉后回一句「已发送」。
     *
     * @param  string  $routeName  重置页路由名（web 端 / admin 端各一 —— 别把后台链接发到前台页）
     *
     * @throws MailConfigException 邮件服务未配置
     * @throws MailDeliveryException 邮件投递失败
     */
    public function sendResetLink(string $email, string $routeName = 'web.password.reset'): void
    {
        $this->assertMailConfigured();

        $user = User::query()
            ->where('email', $email)
            ->where('status', User::STATUS_PASS)
            ->first();

        if (! $user) {
            return; // 用户不存在 → 静默，邮件不发（防枚举）
        }

        $this->issueToken($email, $routeName, self::GUARD_WEB);
    }

    /**
     * 管理员的找回密码链接（后台是独立的管理员体系）；⚠️ 管理员的 `email` 只是**登记信息**（登录用用户名）→ 没有邮箱的管理员走不了这条路。
     *
     * @throws MailConfigException 邮件服务未配置
     * @throws MailDeliveryException 邮件投递失败
     */
    public function sendAdminResetLink(string $email, string $routeName = 'admin.password.reset'): void
    {
        $this->assertMailConfigured();

        $admin = Admin::query()
            ->where('email', $email)
            ->where('status', Admin::STATUS_PASS)
            ->first();

        if (! $admin) {
            return; // 不存在 → 静默（防枚举）
        }

        $this->issueToken($email, $routeName, self::GUARD_ADMIN);
    }

    /**
     * 邮件服务没配 → 当场报错；⚠️ **必须早于「账号不存在 → 静默」那一步** —— 邮件配置是**站点级状态**，与「这个邮箱有没有账号」无关；先查配置，才能对任何输入都给出同一个明确答复。
     *
     * @throws MailConfigException 邮件服务未配置
     */
    protected function assertMailConfigured(): void
    {
        $mail = app(MailConfigService::class);

        if (! $mail->isConfigured()) {
            throw new MailConfigException((string) $mail->unconfiguredReason());
        }
    }

    /** 生成 token → 写表 → 发邮件（用户 / 管理员共用，靠 guard 区分）。 */
    protected function issueToken(string $email, string $routeName, string $guard): void
    {
        $token = Str::random(64);

        // ⚠️ 链接先拼好（配置不对就别写库）—— 域名固定取 `APP_URL`，不跟请求的 Host 走
        $link = $this->resetLink($routeName, $token);

        // `sys_password_reset` 的 email **不再是主键**（id 代理主键 + UNIQUE(guard, email, token)）→ `updateOrInsert(['email' => …])` 不再成立；业务语义仍是「**一个邮箱在一个身份域下只有一条有效凭证**」→ 写新令牌前先清掉该邮箱该 guard 的旧行。
        DB::table('sys_password_reset')->where('email', $email)->where('guard', $guard)->delete();
        DB::table('sys_password_reset')->insert([
            'email' => $email,
            'guard' => $guard,
            // ⚠️ 落库存 **sha256(token)** 而不是 bcrypt —— 链接里**只有 token**，账号要靠 token **反查**出来 → 哈希必须是确定性的（同 `UserTokenService` 的 API token 口径）；sha256 是单向的 → 库被读走也拿不到可用 token（明文只在信里那一次）。
            'token' => $this->hashToken($token),
            // datetime 列 → 直接写 Carbon（Eloquent 负责格式化）
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // ⚠️ 明文 token 落日志必须**显式开启**（APP_LOG_RESET_TOKEN，默认关）—— 否则预发站照样落明文，日志读者能拿它重置该账号密码。
        if (config('app.log_reset_token')) {
            Log::channel('stack')->info("Password reset link for {$email} [{$guard}]: token={$token}");
        } else {
            Log::channel('stack')->info("Password reset link issued for {$email} [{$guard}]");
        }

        try {
            Mail::send('mail.reset-link', [
                'link' => $link,
                'minutes' => self::TOKEN_EXPIRE_MINUTES,
                'siteName' => (string) config('app.name'),
            ], function ($message) use ($email) {
                $message->to($email)->subject(__('common.auth.password_reset_link'));
            });
        } catch (\Throwable $e) {
            // 投递失败 → 删掉刚建的凭证（不留一条用户永远收不到的链接）
            DB::table('sys_password_reset')->where('email', $email)->where('guard', $guard)->delete();

            Log::channel('stack')->warning('Password reset link mail failed: '.$e->getMessage());

            throw new MailDeliveryException(
                __('common.auth.failed_send_email_message', ['message' => $e->getMessage()]),
                0,
                $e,
            );
        }
    }

    /**
     * 密码重置链接 —— **域名固定取 `APP_URL`**（不跟请求的 Host 走）；⚠️ Host 头可伪造 → 直接用 `route()` 拼绝对地址 = 链接域名跟着攻击者走 → 受害者一点，token 就进了攻击者的服务器日志（**账号接管**）；**链接里只有 token，不带 email**。
     *
     * @throws MailConfigException 站点地址（APP_URL）没配 —— 拼不出安全的绝对地址
     */
    protected function resetLink(string $routeName, string $token): string
    {
        $base = rtrim((string) config('app.url'), '/');

        if ($base === '') {
            // ⚠️ 绝不回落成「请求的 Host」—— 那正是投毒面
            throw new MailConfigException(__('common.auth.site_url_not_configured'));
        }

        return $base.'/'.ltrim(route($routeName, ['token' => $token], false), '/');
    }

    /** token → sha256 十六进制（**明文只在信里那一次**；库里不留明文）。 */
    protected function hashToken(string $plain): string
    {
        return hash('sha256', $plain);
    }

    /**
     * 按 token 反查凭证行 —— **链接里只有 token，账号靠它查出来**；⚠️ 落库是 sha256(token) → 查表用 sha256 定位；过期 → 顺手删行；返回 null = 链接无效（不存在 / 过期 / 已用过）→ 页面应当**当场**报错。
     */
    public function resolveToken(string $token, string $guard): ?object
    {
        if ($token === '') {
            return null;
        }

        $row = DB::table('sys_password_reset')
            ->where('token', $this->hashToken($token))
            ->where('guard', $guard)
            ->orderByDesc('id')
            ->first();

        if (! $row) {
            return null;
        }

        if ($row->created_at && $this->expiredAt($row->created_at)) {
            DB::table('sys_password_reset')->where('id', $row->id)->delete();

            return null;
        }

        return $row;
    }

    /** 凭证是否已过期（超过 {@see TOKEN_EXPIRE_MINUTES}）。 */
    protected function expiredAt(mixed $createdAt): bool
    {
        $at = $createdAt instanceof \DateTimeInterface
            ? Carbon::instance($createdAt)
            : Carbon::parse($createdAt);

        return $at->diffInMinutes(now()) > self::TOKEN_EXPIRE_MINUTES;
    }

    /** 重置密码：写 `sys_user.password`，删 token。⚠️ 账号**从 token 反查**（不认表单里的 email）。 */
    public function reset(string $token, string $newPassword): bool
    {
        return $this->resetFor($token, $newPassword, self::GUARD_WEB);
    }

    /**
     * 按 token 重置密码（web / admin 共用，靠 guard 区分身份域）；⚠️ **email 一律从凭证行取** —— 表单里那个 email 字段可被改，作不得数。
     */
    protected function resetFor(string $token, string $newPassword, string $guard): bool
    {
        $row = $this->resolveToken($token, $guard);

        if (! $row) {
            return false;
        }

        $email = (string) $row->email;

        if ($guard === self::GUARD_ADMIN) {
            $admin = Admin::query()
                ->where('email', $email)
                ->where('status', Admin::STATUS_PASS)
                ->first();
            if (! $admin) {
                return false;
            }

            $admin->password = Hash::make($newPassword);
            $admin->password_changed_at = now();
            $admin->save();
        } else {
            $user = User::query()
                ->where('email', $email)
                ->where('status', User::STATUS_PASS)
                ->first();
            if (! $user) {
                return false;
            }

            $user->password = Hash::make($newPassword);
            $user->password_changed_at = now();
            $user->save();
        }

        // 凭证一次性 —— 用掉即删
        DB::table('sys_password_reset')->where('id', $row->id)->delete();

        return true;
    }

    /** 管理员重置密码 —— 写 `sys_admin.password`，删 token。⚠️ 账号**从 token 反查**。 */
    public function adminReset(string $token, string $newPassword): bool
    {
        return $this->resetFor($token, $newPassword, self::GUARD_ADMIN);
    }

    /**
     * 改密后**强制所有端下线**；⚠️ 三步缺一不可：`logout()` 清登录态 + `regenerate()` 换 session id + `regenerateToken()` 换 CSRF token。
     *
     * @param  string  $guard  要下线的 guard（web / admin）
     */
    public function invalidateSessions(Request $request, string $guard = 'web'): void
    {
        Auth::guard($guard)->logout();

        $request->session()->regenerate();
        $request->session()->regenerateToken();
    }
}
