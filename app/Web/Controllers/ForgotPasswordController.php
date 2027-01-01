<?php

namespace App\Web\Controllers;

use App\Common\Exceptions\EmailCodeException;
use App\Common\Exceptions\MailException;
use App\Common\Http\ApiResponse;
use App\Common\Http\FormResponse;
use App\Common\Models\User;
use App\Common\Services\Auth\PasswordResetService;
use App\Common\Services\Verify\EmailCodeService;
use App\Common\Services\Verify\SmsCodeService;
use App\Common\Support\Auth\VerificationCode;
use App\Web\Support\WebController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use LinkAdmin\AddonEngine\Service\AddonService;

/** Web 端忘记密码（邮箱链接链路）；view 走 `web.auth.password.{forgot,reset}.view` hook，addon 可接管。 */
class ForgotPasswordController extends WebController
{
    public function __construct(
        protected PasswordResetService $service,
        protected EmailCodeService $emailCodes,
    ) {}

    public function showForgot(Request $request)
    {
        $view = (string) app(AddonService::class)->get('web.auth.password.forgot.view');

        return $this->view->make($view, [
            'email' => $request->query('email', ''),
            'site' => config('app.name'),
        ]);
    }

    public function sendLink(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:32']]);

        try {
            $this->service->sendResetLink($data['email']);
        } catch (MailException $e) {
            // ⚠️ 邮件服务没配 / 投递失败 → **如实报错**，别回「已发送」让用户干等
            return FormResponse::fail($request, $e->getMessage(), ['email' => $e->getMessage()], $e->toApiCode());
        }

        return FormResponse::ok($request, __('web.common.reset_link_sent_check_email'));
    }

    /**
     * 发送邮箱验证码（找回密码链路）；⚠️ 防枚举：无论邮箱是否存在都返成功（EmailCodeService::sendResetCode() 内部静默）。
     * ⚠️ **邮件服务没配**是站点级状态 → 如实报错（码由异常自带：6104 未配置 / 6103 投递失败）。
     */
    public function sendCode(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:32'],
        ]);

        try {
            $this->emailCodes->sendResetCode($data['email'], (string) $request->ip());
        } catch (MailException|EmailCodeException $e) {
            // ⚠️ 邮件服务没配 / 投递失败 → 如实报错（码由异常自带：6104 未配置 / 6103 投递失败）
            return ApiResponse::error($e->getMessage(), $e->toApiCode());
        }

        return ApiResponse::success(null, __('web.common.verification_code_sent_check_email'));
    }

    /** 手机验证码链路：一页重置密码 —— 手机号 + 短信验证码 + 新密码 → 校验 code（幂等，同一 code 不可复用）→ 写新密码 → 强制所有端下线。 */
    public function resetBySms(Request $request, SmsCodeService $sms)
    {
        $data = $request->validate(
            [
                'phone' => ['required', 'string', 'max:32'],
                'sms_code' => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
                'password' => ['required', 'string', 'min:6', 'regex:/^(?=.*[A-Za-z])(?=.*\d).{6,32}$/', 'confirmed'],
            ],
            [
                'phone.required' => __('common.common.enter_phone_number'),
                'sms_code.required' => __('web.common.enter_sms_verification_code'),
                'sms_code.size' => __('common.common.verification_code_6_digits'),
                'sms_code.regex' => __('common.common.verification_code_6_digits'),
                'password.required' => __('common.auth.enter_new_password'),
                'password.min' => __('common.auth.password_min_length'),
                'password.regex' => __('web.auth.6_32_characters_include_letters_digits'),
                'password.confirmed' => __('common.user.two_passwords_match'),
            ]
        );

        $phone = preg_replace('/\s+/', '', $data['phone']);

        // ⚠️ **先验码，再查用户** —— 反过来时攻击者拿任意手机号 + 任意 6 位码就能从三种文案分辨「已注册 / 已禁用 / 验证码错」→ **批量枚举本站手机号**。
        VerificationCode::verifySms($sms, $phone, $data['sms_code'], 'reset', 'sms_code');

        // 验码之后才定位用户；sys_user 没有 deleted_at 列了（硬删）
        $user = User::query()->where('mobile', $phone)->first();
        if (! $user) {
            throw ValidationException::withMessages(['phone' => __('web.common.phone_number_registered_sign_up_first')]);
        }
        if (! $user->isActive()) {
            throw ValidationException::withMessages(['phone' => __('common.common.account_disabled')]);
        }

        $user->password = Hash::make($data['password']);
        $user->password_changed_at = now();
        $user->save();

        // 改密后强制所有端下线
        $this->service->invalidateSessions($request);

        return FormResponse::ok($request, __('web.common.password_reset_sign_new_password'), route('web.login'));
    }

    /** 邮箱验证码链路：一页重置密码 —— 校验走 EmailCodeService（scene=reset，与注册码分开存）：hash 比对 + 一次性消费 + 尝试次数上限。 */
    public function resetByEmail(Request $request)
    {
        $data = $request->validate(
            [
                'email' => ['required', 'email', 'max:32'],
                'code' => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
                'password' => ['required', 'string', 'min:6', 'regex:/^(?=.*[A-Za-z])(?=.*\d).{6,32}$/', 'confirmed'],
            ],
            [
                'email.required' => __('web.common.enter_email_registered'),
                'code.required' => __('common.common.enter_email_verification_code'),
                'code.size' => __('common.common.verification_code_6_digits'),
                'code.regex' => __('common.common.verification_code_6_digits'),
                'password.required' => __('common.auth.enter_new_password'),
                'password.min' => __('common.auth.password_min_length'),
                'password.regex' => __('web.auth.6_32_characters_include_letters_digits'),
                'password.confirmed' => __('common.user.two_passwords_match'),
            ]
        );

        VerificationCode::verifyEmail(
            $this->emailCodes,
            $data['email'],
            $data['code'],
            EmailCodeService::SCENE_RESET,
        );

        $user = User::query()
            ->where('email', $data['email'])
            ->where('status', User::STATUS_PASS)
            ->first();

        if (! $user) {
            $message = __('web.common.account_exist_disabled');

            return FormResponse::fail($request, $message, ['email' => $message]);
        }

        $user->password = Hash::make($data['password']);
        $user->password_changed_at = now();
        $user->save();

        // 改密后强制所有端下线
        $this->service->invalidateSessions($request);

        return FormResponse::ok($request, __('web.common.password_reset_sign_new_password'), route('web.login'));
    }

    /**
     * ⚠️ **链接里只有 token** —— 账号靠 token 反查（{@see PasswordResetService::resolveToken()}）。
     * ⚠️ **打开链接就判有效性** —— 失效 / 不存在 / 过期 → 当场回「重新申请」，别让用户填完新密码才报错。
     */
    public function showReset(Request $request, string $token)
    {
        $view = (string) app(AddonService::class)->get('web.auth.password.reset.view');

        $row = $this->service->resolveToken($token, PasswordResetService::GUARD_WEB);

        if (! $row) {
            return redirect()->route('web.password.forgot')
                ->withErrors(['email' => __('common.common.password_reset_link_expired')]);
        }

        return $this->view->make($view, [
            'email' => (string) $row->email,
            'token' => $token,
            'site' => config('app.name'),
        ]);
    }

    public function reset(Request $request)
    {
        $data = $request->validate(
            [
                'token' => ['required', 'string'],
                'password' => ['required', 'string', 'min:6', 'regex:/^(?=.*[A-Za-z])(?=.*\d).{6,32}$/', 'confirmed'],
            ],
            [
                'password.required' => __('common.auth.enter_new_password'),
                'password.min' => __('common.auth.password_min_length'),
                'password.regex' => __('web.auth.6_32_characters_include_letters_digits'),
                'password.confirmed' => __('common.user.two_passwords_match'),
            ]
        );

        // ⚠️ 账号**从 token 反查**，不认表单里的 email（可被改）
        if (! $this->service->reset($data['token'], $data['password'])) {
            $message = __('common.common.password_reset_link_expired');

            return FormResponse::fail($request, $message, ['email' => $message]);
        }

        return FormResponse::ok($request, __('web.common.password_reset_sign'), route('web.login'));
    }
}
