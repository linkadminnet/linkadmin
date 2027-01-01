<?php

namespace App\Api\Controllers;

use App\Api\Support\ApiController;
use App\Common\Exceptions\EmailVerifyException;
use App\Common\Exceptions\SmsVerifyException;
use App\Common\Models\Admin;
use App\Common\Models\User;
use App\Common\Models\UserProfile;
use App\Common\Services\Auth\AccountWriter;
use App\Common\Services\Auth\UserTokenService;
use App\Common\Services\Verify\EmailCodeService;
use App\Common\Services\Verify\SmsCodeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** API 用户端点 —— 「资料 / 密码 / 换绑」一组写端点；⚠️ **写端点一律挂 `api.auth`** —— 只认 token 身份域，不认 session。 */
class UserController extends ApiController
{
    public function __construct(
        protected readonly UserTokenService $tokens,
    ) {}

    /**
     * POST /api/me —— 当前登录用户信息（**只认 token**）。⚠️ **不挂鉴权中间件** —— 它**不授予任何权限**，只报告身份；⚠️ **不认浏览器 session**：机器客户端没有 `Sec-Fetch-Site` 头 → 挂 `web` 组恒 419；浏览器 session 兜底走 {@see self::showSession()}。
     */
    public function show(): JsonResponse
    {
        $apiUser = Auth::guard('api')->user();
        if ($apiUser instanceof User) {
            return $this->success($this->mePayload($apiUser, 'api'));
        }

        return $this->notLoggedIn();
    }

    /** POST /api/me/session —— 当前登录用户信息（**只认浏览器 session**：admin → web）；⚠️ 挂 `web` 组 —— 要 StartSession 才认得了两个 session guard。 */
    public function showSession(): JsonResponse
    {
        // ⚠️ **admin guard 的模型是 `Admin`（sys_admin），不是 `User`** → 判 `instanceof User` 永远为假。
        $adminUser = Auth::guard('admin')->user();
        if ($adminUser instanceof Admin) {
            return $this->success($this->mePayload($adminUser, 'admin'));
        }

        $webUser = Auth::guard('web')->user();
        if ($webUser instanceof User) {
            return $this->success($this->mePayload($webUser, 'web'));
        }

        return $this->notLoggedIn();
    }

    /** 未登录的统一响应体；⚠️ 必须走标准信封（前端 auth.js 判 `j.code !== 0 || !j.data`），不能裸返 JSON。 */
    private function notLoggedIn(): JsonResponse
    {
        return $this->fail(__('api.user.signed'), 2001, [
            'loggedIn' => false,
            'source' => null,
            'user' => null,
        ]);
    }

    /** POST /api/user —— 当前用户的完整资料。 */
    public function profile(Request $request): JsonResponse
    {
        $user = $this->userModel($request);
        if (! $user) {
            return $this->fail(__('api.user.signed'), 2001);
        }

        return $this->success($this->profilePayload($user));
    }

    /** POST /api/user/update —— 改个人资料（昵称 / 性别 / 头像 / 简介）；⚠️ **邮箱 / 手机 / 用户名不在这里改**，各有独立端点且必须带验证码。 */
    public function updateProfile(Request $request): JsonResponse
    {
        $user = $this->userModel($request);
        if (! $user) {
            return $this->fail(__('api.user.signed'), 2001);
        }

        // ⚠️ 规则与落库共用 AccountWriter（与 web 端同一份）—— 本端点只留自己的文案与响应形态。
        $data = $request->validate(AccountWriter::profileRules(), [
            'gender.in' => __('common.user.invalid_gender_value'),
            'bio.max' => __('common.user.bio_max_length'),
        ]);

        AccountWriter::saveProfile($user, $data);

        return $this->success($this->profilePayload($user), __('common.user.profile_updated'));
    }

    /** POST /api/user/password/update —— 改密码；⚠️ **免密码账号**（手机号注册，`password` 为空）没有旧密码可填 → 不要求 `current_password`。 */
    public function updatePassword(Request $request): JsonResponse
    {
        $user = $this->userModel($request);
        if (! $user) {
            return $this->fail(__('api.user.signed'), 2001);
        }

        $hasPassword = ! $user->mustResetPassword();

        $data = $request->validate(AccountWriter::passwordRules($hasPassword), [
            'current_password.required' => __('common.user.enter_current_password'),
            'new_password.required' => __('common.auth.enter_new_password'),
            'new_password.min' => __('common.auth.password_min_length', ['min' => 6]),
            'new_password.regex' => __('api.auth.6_32_characters_include_letters_digits'),
            'new_password.confirmed' => __('common.user.two_passwords_match'),
            'new_password.different' => __('common.user.password_must_differ'),
        ]);

        if ($hasPassword && ! AccountWriter::currentPasswordMatches($user, (string) $data['current_password'])) {
            return $this->fail(__('common.user.current_password_incorrect'), 1004);
        }

        AccountWriter::savePassword($user, $data['new_password']);

        $revoked = $this->tokens->revokeAllForUser((int) $user->id);

        return $this->success([
            'tokens_revoked' => $revoked,
            'relogin' => true,
        ], __('common.user.password_changed_sign_again'));
    }

    /** POST /api/user/email/update —— 换绑邮箱；⚠️ **必须带邮箱验证码**（scene=`bind`）：验证码发到**新邮箱** → 证明「这个邮箱归你」。 */
    public function updateEmail(Request $request): JsonResponse
    {
        $user = $this->userModel($request);
        if (! $user) {
            return $this->fail(__('api.user.signed'), 2001);
        }

        $data = $request->validate(AccountWriter::emailRules($user), [
            'email.required' => __('common.user.enter_email_address'),
            'email.email' => __('common.user.email_address_format_invalid'),
            'email.unique' => __('common.user.email_address_registered'),
            'code.required' => __('common.common.enter_email_verification_code'),
            'code.size' => __('common.common.verification_code_6_digits'),
        ]);

        $email = trim((string) $data['email']);

        try {
            app(EmailCodeService::class)->verify($email, (string) $data['code'], EmailCodeService::SCENE_BIND);
        } catch (EmailVerifyException $e) {
            return $this->fail($e->getMessage(), $e->toApiCode());
        } catch (\Throwable $e) {
            return $this->fail(__('api.user.failed_verify_verification_code_msg', ['msg' => $e->getMessage()]), 6100);
        }

        AccountWriter::saveEmail($user, $email);

        return $this->success($this->profilePayload($user), __('common.user.bound_email_updated'));
    }

    /** POST /api/user/mobile/update —— 换绑手机；⚠️ **必须带短信验证码**（scene=`bind`）：验证码发到**新手机号** → 证明「这个号归你」。 */
    public function updateMobile(Request $request): JsonResponse
    {
        $user = $this->userModel($request);
        if (! $user) {
            return $this->fail(__('api.user.signed'), 2001);
        }

        $data = $request->validate(AccountWriter::mobileRules($user), [
            'mobile.required' => __('common.user.enter_phone_number'),
            'mobile.regex' => __('common.auth.phone_number_format_invalid'),
            'mobile.unique' => __('common.user.phone_number_registered'),
            'code.required' => __('api.user.enter_sms_verification_code'),
            'code.size' => __('common.common.verification_code_6_digits'),
        ]);

        $mobile = preg_replace('/\s+/', '', (string) $data['mobile']);

        try {
            app(SmsCodeService::class)->verify((string) $mobile, (string) $data['code'], 'bind');
        } catch (SmsVerifyException $e) {
            return $this->fail($e->getMessage(), $e->toApiCode());
        } catch (\Throwable $e) {
            return $this->fail(__('api.user.failed_verify_verification_code_msg', ['msg' => $e->getMessage()]), 6000);
        }

        AccountWriter::saveMobile($user, $mobile);

        return $this->success($this->profilePayload($user), __('common.user.bound_phone_number_updated'));
    }

    /**
     * 组装 me 数据体；⚠️ 两种主体：前台用户（`User`）与后台管理员（`Admin`）—— 载荷字段两边都有。
     *
     * @return array{loggedIn: bool, source: string, user: array}
     */
    private function mePayload(User|Admin $user, string $source): array
    {
        return [
            'loggedIn' => true,
            'source' => $source,
            'user' => [
                'id' => $user->id,
                'nickname' => $user->nickname,
                'username' => $user->username,
                'email' => $user->email,
                'isAdmin' => $user->isAdmin(),
            ],
        ];
    }

    /** 组装资料数据体（`POST /api/user` 的返回）。 */
    private function profilePayload(User $user): array
    {
        $profile = UserProfile::forUser((int) $user->id);

        return [
            'id' => (int) $user->id,
            'username' => $user->username,
            'nickname' => $user->nickname,
            'email' => $user->email,
            'mobile' => $user->mobile,
            'avatar_url' => $user->avatar_url,
            'gender' => (int) $user->gender,
            'bio' => $profile?->bio,
            'is_admin' => $user->isAdmin(),
            'status' => (int) $user->status,
            'has_password' => ! $user->mustResetPassword(),
            'password_changed_at' => $user->password_changed_at
                ? $user->password_changed_at->format('Y-m-d H:i:s')
                : null,
            'created_at' => $user->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $user->updated_at?->format('Y-m-d H:i:s'),
        ];
    }
}
