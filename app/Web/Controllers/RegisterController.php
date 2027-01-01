<?php

namespace App\Web\Controllers;

use App\Common\Exceptions\EmailCodeException;
use App\Common\Http\ApiResponse;
use App\Common\Http\FormResponse;
use App\Common\Models\User;
use App\Common\Rules\CaptchaTokenRule;
use App\Common\Services\Verify\EmailCodeService;
use App\Common\Services\Verify\SmsCodeService;
use App\Common\Support\Auth\VerificationCode;
use App\Common\Support\Captcha\CaptchaManager;
use App\Web\Events\UserRegistered;
use App\Web\Support\RedirectTarget;
use App\Web\Support\WebController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use LinkAdmin\AddonEngine\Service\AddonService;

/** web 端注册 —— 邮箱注册 + 验证码（邮箱 / 手机二选一）；⚠️ 框架最简注册页不展示验证码字段 → `web.auth.register.require_code` 默认 false。 */
class RegisterController extends WebController
{
    public function __construct(
        protected readonly EmailCodeService $emailCodes,
    ) {}

    public function showRegister(Request $request)
    {
        $view = (string) app(AddonService::class)->get('web.auth.register.view');

        return $this->view->make($view, [
            'site' => config('app.name'),
            // 同登录页：没有显式 ?redirect= 时回退 Referer（注册完也能跳回原来那页）
            'redirect' => app(RedirectTarget::class)->targetFor($request),
        ]);
    }

    /** 发送「注册验证码」邮件（注册页「获取验证码」按钮）—— 路由 POST /register/email-code/send（web 组 → 带 session + CSRF）。 */
    public function sendRegisterEmailCode(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:32'],
        ], [
            'email.required' => __('common.user.enter_email_address'),
            'email.email' => __('common.user.email_address_valid'),
        ]);

        $email = trim((string) $data['email']);

        // 已注册的邮箱不必再发码（省一次邮件投递）
        if ($this->emailCodes->emailTaken($email)) {
            return ApiResponse::error(__('common.user.email_address_registered'), 1);
        }

        try {
            $this->emailCodes->sendRegisterCode($email, (string) $request->ip());
        } catch (EmailCodeException $e) {
            return ApiResponse::error($e->getMessage(), 1);
        }

        return ApiResponse::success(null, __('web.common.verification_code_sent_check_email'));
    }

    public function register(Request $request, SmsCodeService $sms)
    {
        $rules = [
            'nickname' => ['nullable', 'string', 'max:128'],
            'username' => [
                'required', 'string', 'max:64',
                'regex:/^[A-Za-z0-9_.\-]+$/',
                'unique:sys_user,username',
            ],
            'phone' => [
                'nullable', 'string', 'max:32',
                'regex:/^[0-9+\- ]+$/',
                'unique:sys_user,mobile',
            ],
            'email' => [
                // ⚠️ **必填** —— 此前这里是 nullable → **直接 POST 绕过去就能注册无邮箱账号**，且 `unique` 对 NULL 不生效 → 可批量注册
                'required', 'email', 'max:32',
                'unique:sys_user,email',
            ],
            // ⚠️ 强度口径与其它「设密码」入口一致（6-32 位 + 字母 + 数字）—— 前端 pattern 同款，两端一致
            'password' => ['required', 'string', 'min:6', 'regex:/^(?=.*[A-Za-z])(?=.*\d).{6,32}$/', 'confirmed'],
            // 验证码：邮箱 code / 手机 sms_code，二选一。框架最简注册页不展示验证码字段 → nullable；业务注册页（require_code=true）必须带其一
            'code' => ['nullable', 'string', 'size:6', 'regex:/^\d{6}$/'],
            'sms_code' => ['nullable', 'string', 'size:6', 'regex:/^\d{6}$/'],
        ];

        // ★ 协议勾选 —— **服务端也兜一道**；⚠️ 客户端只有 Parsley 拦 → 直接 POST 不带 agree 照样注册成功。
        // ⚠️ **生效口径 = show_agreement && require_agreement** —— 否则「页面没有勾选框却要求 agree」→ 注册全被拦
        if ((bool) config('web.auth.register.show_agreement', false)
            && (bool) config('web.auth.register.require_agreement', true)) {
            $rules['agree'] = ['accepted'];
        }

        $messages = [
            'username.required' => __('common.auth.enter_username'),
            'username.regex' => __('common.auth.username_charset_invalid'),
            'username.unique' => __('web.auth.username'),
            'phone.unique' => __('common.user.phone_number_registered'),
            'phone.regex' => __('web.auth.phone_number_format_invalid_digits_plus'),
            'email.unique' => __('common.user.email_address_registered'),
            'email.required' => __('common.user.enter_email_address'),
            'email.max' => __('web.auth.email_address_exceed_32_characters'),
            'password.confirmed' => __('common.user.two_passwords_match'),
            'password.min' => __('common.auth.password_min_length'),
            'password.regex' => __('web.auth.6_32_characters_include_letters_digits'),
            'code.size' => __('common.common.verification_code_6_digits'),
            'code.regex' => __('common.common.verification_code_6_digits'),
            'sms_code.size' => __('web.auth.sms_verification_code_6_digits'),
            'sms_code.regex' => __('web.auth.sms_verification_code_6_digits'),
            'agree.accepted' => __('web.auth.agree_terms_service_privacy_policy'),
        ];

        // 人机验证（框架内置字符验证码 / 插件 captcha 都走这一条）
        if (app(CaptchaManager::class)->enabledFor('web', 'register')) {
            $rules['captcha_token'] = ['required', 'string', new CaptchaTokenRule('web')];
            $messages['captcha_token.required'] = __('common.auth.complete_human_verification');
            $messages['captcha_token.string'] = __('common.auth.captcha_param_invalid');
        }

        $data = $request->validate($rules, $messages);

        $code = (string) ($data['code'] ?? '');
        $smsCode = (string) ($data['sms_code'] ?? '');
        // ⚠️ 手机号**归一化后再用**（与短信侧 / 换绑侧同口径）—— 落库若带空格 → 短信登录按归一化后的号查不到 → **自动另建一个免密码账号**
        $phone = preg_replace('/\s+/', '', (string) ($data['phone'] ?? ''));
        $email = trim((string) ($data['email'] ?? ''));

        $this->verifyRegisterCode($sms, $code, $smsCode, $phone, $email);

        $user = new User;
        $user->nickname = $data['nickname'] ?? $data['username'];
        $user->username = $data['username'];
        $user->mobile = $phone !== '' ? $phone : null;
        $user->email = $email !== '' ? $email : null;
        $user->password = Hash::make($data['password']);
        $user->status = User::STATUS_PASS;
        $user->save();

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        UserRegistered::dispatch($user, $request);

        // 注册完也支持跳回原处（未登录点收藏/购买 → 注册 → 回到原页）；⚠️ AJAX 分支回**信封**（form.js 判 code）—— 返 302 会被 fetch 跟过去 → 判不出 code → 误判成「保存成功」
        // ⚠️ **不落 flash**（与登录同口径）—— 页面自己有 toast，再落一条 session flash 会在落地页多出一条重复的绿条
        return FormResponse::ok($request, __('web.auth.registered_successfully'), app(RedirectTarget::class)->resolve($request), flash: false);
    }

    /** 注册验证码校验 —— 邮箱 `code` / 手机 `sms_code` 二选一；⚠️ 两个都为空时是否放行，取决于 `web.auth.register.require_code`。 */
    protected function verifyRegisterCode(
        SmsCodeService $sms,
        string $code,
        string $smsCode,
        string $phone,
        string $email,
    ): void {
        if ($smsCode !== '' && $code !== '') {
            throw ValidationException::withMessages(['code' => __('web.auth.either_email_sms_verification_code_both')]);
        }

        // —— 手机验证码 ——
        if ($smsCode !== '') {
            if ($phone === '') {
                throw ValidationException::withMessages(['phone' => __('common.common.enter_phone_number')]);
            }
            VerificationCode::verifySms($sms, $phone, $smsCode, 'register', 'sms_code');

            return;
        }

        // —— 邮箱验证码 ——
        if ($code !== '') {
            if ($email === '') {
                throw ValidationException::withMessages(['email' => __('common.user.enter_email_address')]);
            }
            VerificationCode::verifyEmail($this->emailCodes, $email, $code, EmailCodeService::SCENE_REGISTER);

            return;
        }

        // —— 都没填 ——
        if ((bool) config('web.auth.register.require_code', false)) {
            throw ValidationException::withMessages(['code' => __('web.auth.request_verification_code_first')]);
        }
    }
}
