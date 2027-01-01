<?php

namespace App\Web\Controllers;

use App\Common\Exceptions\EmailCodeException;
use App\Common\Exceptions\EmailRateLimitException;
use App\Common\Http\ApiResponse;
use App\Common\Http\FormResponse;
use App\Common\Services\Auth\AccountWriter;
use App\Common\Services\Auth\PasswordResetService;
use App\Common\Services\Verify\EmailCodeService;
use App\Common\Services\Verify\SmsCodeService;
use App\Common\Support\Auth\VerificationCode;
use App\Common\Traits\ForwardsToAddonController;
use App\Web\Support\WebController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** 框架 web 端账户设置的写侧 —— 资料 / 密码 / 换绑邮箱 / 换绑手机；⚠️ 每个写动作都可被插件整段接管（`web.user.{profile,password,email,mobile}.controller_class`）。 */
class AccountController extends WebController
{
    use ForwardsToAddonController;

    public function __construct()
    {
        $this->middleware('web.auth');
    }

    /** 资料更新（POST /user/profile/update）—— 头像 / 昵称 / 性别 / 简介。 */
    public function updateProfile(Request $request)
    {
        if ($forwarded = $this->forwardIfAddonController('web.user.profile.controller', 'updateProfile')) {
            return $forwarded;
        }

        $user = Auth::guard('web')->user();

        // ⚠️ 规则与落库共用 AccountWriter（与 api 端同一份）—— 本端点只留自己的文案与响应形态。
        $data = $request->validate(AccountWriter::profileRules(), [
            'gender.in' => __('common.user.invalid_gender_value'),
            'bio.max' => __('common.user.bio_max_length'),
        ]);

        AccountWriter::saveProfile($user, $data);

        // ⚠️ **不落 flash**（用户要求）：账户设置页自己有 toast，整页刷新后再冒一条「个人资料已更新」绿条是重复提示。
        return FormResponse::ok($request, __('common.user.profile_updated'), route('web.user.settings'), flash: false);
    }

    /** 修改密码（POST /user/password/update）—— 账户设置页的「修改密码」弹窗提交；⚠️ 免密码账号（手机号注册，password 为 NULL）没有旧密码可填 → 不要求 current_password。 */
    public function updatePassword(Request $request)
    {
        if ($forwarded = $this->forwardIfAddonController('web.user.password.controller', 'updatePassword')) {
            return $forwarded;
        }

        $user = Auth::guard('web')->user();
        $hasPassword = ! $user->mustResetPassword();

        $data = $request->validate(AccountWriter::passwordRules($hasPassword), [
            'new_password.min' => __('common.auth.password_min_length'),
            'new_password.regex' => __('web.auth.6_32_characters_include_letters_digits'),
            'new_password.confirmed' => __('common.user.two_passwords_match'),
            'new_password.different' => __('common.user.password_must_differ'),
        ]);

        if ($hasPassword && ! AccountWriter::currentPasswordMatches($user, (string) $data['current_password'])) {
            $message = __('common.user.current_password_incorrect');

            return FormResponse::fail($request, $message, ['current_password' => $message]);
        }

        AccountWriter::savePassword($user, $data['new_password']);

        app(PasswordResetService::class)->invalidateSessions($request);

        // ⚠️ **这里保留 flash**（与资料 / 换绑不同）：改完密码会被踢去登录页，那条「密码已修改，请重新登录」是给用户解释「为什么被登出」的。
        return FormResponse::ok($request, __('common.user.password_changed_sign_again'), route('web.login'));
    }

    /** 更换绑定邮箱（POST /user/email/update）—— 账户设置页的「更换邮箱」弹窗提交；⚠️ 必须带邮箱验证码（scene=bind）：验证码发到新邮箱 → 证明「这个邮箱归你」。 */
    public function updateEmail(Request $request)
    {
        if ($forwarded = $this->forwardIfAddonController('web.user.email.controller', 'updateEmail')) {
            return $forwarded;
        }

        $user = Auth::guard('web')->user();
        $data = $request->validate(AccountWriter::emailRules($user), [
            'email.required' => __('common.user.enter_email_address'),
            'email.unique' => __('common.user.email_address_registered'),
            'code.required' => __('common.common.enter_email_verification_code'),
            'code.size' => __('common.common.verification_code_6_digits'),
        ]);

        VerificationCode::verifyEmail(
            app(EmailCodeService::class),
            $data['email'],
            (string) $data['code'],
            EmailCodeService::SCENE_BIND,
        );

        AccountWriter::saveEmail($user, $data['email']);

        // ⚠️ 同 updateProfile：不落 flash（换绑成功由 toast 提示即可）。
        return FormResponse::ok($request, __('common.user.bound_email_updated'), route('web.user.settings'), flash: false);
    }

    /** 换绑手机（POST /user/mobile/update）—— 账户设置页的「换绑手机」弹窗提交；⚠️ 必须带短信验证码（scene=bind）：验证码发到新手机号 → 证明「这个号归你」。 */
    public function updateMobile(Request $request)
    {
        if ($forwarded = $this->forwardIfAddonController('web.user.mobile.controller', 'updateMobile')) {
            return $forwarded;
        }

        $user = Auth::guard('web')->user();
        $data = $request->validate(AccountWriter::mobileRules($user), [
            'mobile.required' => __('common.common.enter_phone_number'),
            'mobile.regex' => __('common.auth.phone_number_format_invalid'),
            'mobile.unique' => __('common.user.phone_number_registered'),
            'code.required' => __('web.common.enter_sms_verification_code'),
            'code.size' => __('common.common.verification_code_6_digits'),
        ]);

        $mobile = preg_replace('/\s+/', '', $data['mobile']);

        VerificationCode::verifySms(
            app(SmsCodeService::class),
            $mobile,
            (string) $data['code'],
            'bind',
        );

        AccountWriter::saveMobile($user, $mobile);

        return FormResponse::ok($request, __('common.user.bound_phone_number_updated'), route('web.user.settings'), flash: false);
    }

    /** 发「绑定 / 换绑邮箱」验证码（POST /user/email/code/send）—— 账户设置页的「获取验证码」按钮；⚠️ 发到新邮箱（请求里的 email），不是当前已绑定的邮箱。 */
    public function sendBindEmailCode(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:32'],
        ], [
            'email.required' => __('common.user.enter_email_address'),
            'email.email' => __('common.user.email_address_valid'),
        ]);

        $email = trim($data['email']);

        try {
            app(EmailCodeService::class)->sendBindCode($email, (string) $request->ip());
        } catch (EmailRateLimitException|EmailCodeException $e) {
            return ApiResponse::error($e->getMessage(), 1);
        }

        return ApiResponse::success(null, __('web.common.verification_code_sent_check_email'));
    }
}
