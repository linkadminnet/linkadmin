<?php

namespace App\Web\Controllers;

use App\Common\Http\FormResponse;
use App\Common\Models\LoginLog;
use App\Common\Models\User;
use App\Common\Rules\CaptchaTokenRule;
use App\Common\Services\Auth\PhoneAccountService;
use App\Common\Services\Login\LoginPipeline;
use App\Common\Services\Sms\SmsManager;
use App\Common\Services\Verify\SmsCodeService;
use App\Common\Support\Auth\VerificationCode;
use App\Common\Support\Captcha\CaptchaManager;
use App\Web\Events\UserRegistered;
use App\Web\Support\LoginFlow;
use App\Web\Support\RedirectTarget;
use App\Web\Support\WebController;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use LinkAdmin\AddonEngine\Service\AddonService;

/** web 端登录 —— 账号密码 / 短信验证码两条链路；⚠️ 两条链路共用 LoginFlow 的限流与收尾骨架 —— 频次限制、记日志、派发事件的口径只有一份。 */
class LoginController extends WebController
{
    public function __construct(
        protected readonly PhoneAccountService $phoneAccounts,
    ) {}

    public function showLogin(Request $request)
    {
        $view = (string) app(AddonService::class)->get('web.auth.login.view');

        return $this->view->make($view, [
            'site' => config('app.name'),
            // 登录后跳回的目标：显式 ?redirect=…（「未登录就点收藏 / 立即购买」带过来的），没有显式参数时回退 Referer —— 不回退的话登录成功一律落首页。
            'redirect' => app(RedirectTarget::class)->targetFor($request),
        ]);
    }

    public function login(Request $request)
    {
        $captchaManager = app(CaptchaManager::class);

        $rules = [
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            // 登录后跳回的目标（表单 hidden input；非法值会被 RedirectTarget::sanitize 丢掉）
            'redirect' => ['nullable', 'string', 'max:2048'],
        ];

        // 人机验证（框架内置字符验证码 / 插件 captcha 都走这一条）
        if ($captchaManager->enabledFor('web', 'login')) {
            $rules['captcha_token'] = ['required', 'string', new CaptchaTokenRule('web')];
        }

        $credentials = $request->validate($rules, [
            'captcha_token.required' => __('common.auth.complete_human_verification'),
            'captcha_token.string' => __('common.auth.captcha_param_invalid'),
        ]);

        // ★ 判定链与 api 端共用 {@see LoginPipeline}，本端点只做「建会话」+ 响应形态。
        $result = LoginPipeline::attempt(
            $credentials['login'],
            $credentials['password'],
            $request->ip(),
            'web',
            __('web.auth.first_sign_linkadmin_reset_password_first'),
        );

        if ($result['user'] === null) {
            throw ValidationException::withMessages(['login' => $result['message']]);
        }

        $user = $result['user'];

        LoginFlow::complete($user, $credentials['login'], $request, $request->boolean('remember'));

        // 登录后跳回（显式 redirect 参数 / session url.intended，见 RedirectTarget::resolve）；⚠️ AJAX 分支回**信封**（form.js 判 code）—— 返 302 会被 fetch 跟过去 → 判不出 code → 误判成「保存成功」
        // ⚠️ **不落 flash**（flash: false）—— 登录成功后的落点是「个人中心」，那里再冒一条「登录成功」绿条是**重复提示**
        return FormResponse::ok($request, __('common.auth.signed_successfully'), app(RedirectTarget::class)->resolve($request), flash: false);
    }

    public function smsLogin(Request $request, SmsCodeService $sms)
    {
        $data = $request->validate(
            [
                'phone' => ['required', 'string', 'max:32'],
                'sms_code' => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
            ],
            [
                'phone.required' => __('common.common.enter_phone_number'),
                'sms_code.size' => __('common.common.verification_code_6_digits'),
                'sms_code.regex' => __('common.common.verification_code_6_digits'),
            ]
        );

        $phone = preg_replace('/\s+/', '', $data['phone']);
        $code = (string) $data['sms_code'];

        // ★ **先判短信通道有没有配** —— 否则验码先跑 → 用户看到的是「验证码错误或已过期」，真因却是「站点根本没配短信通道」（口径与 POST /sms/send 一致：6003）。
        if (($configError = app(SmsManager::class)->configError()) !== null) {
            return FormResponse::fail($request, $configError, ['sms_code' => $configError], 6003);
        }

        // ★ IP 频次限制 —— 任何短信登录尝试都计
        LoginFlow::guardIp($request, 'sms_code');

        VerificationCode::verifySms($sms, $phone, $code, 'login', 'sms_code');

        $user = $this->phoneAccounts->findByPhone($phone);

        // 手机号没注册 → 自动建号（免密码账号），随后直接登录
        $autoRegistered = false;
        if (! $user) {
            $user = $this->phoneAccounts->createIfMissing($phone);
            $autoRegistered = true;
        }

        // ★ 账号维度频次限制 —— 与账号密码登录同一账号合并计数（否则换个入口就绕过去了）；短信验证码自身的频率限制在 SmsCodeService
        LoginFlow::guardUser($user, $phone, 'phone');

        if (! $user->isActive()) {
            LoginLog::record($user, $phone, LoginLog::REASON_ACCOUNT_DISABLED, channel: LoginLog::CHANNEL_SMS);
            throw ValidationException::withMessages(['phone' => __('common.common.account_disabled')]);
        }

        LoginFlow::complete(
            $user,
            $phone,
            $request,
            // ★ 默认**不记住** —— 只有显式勾了「记住我」才签发长效记忆 cookie
            $request->boolean('remember'),
            // 自动建号 → 派发 UserRegistered（邀请码绑定等注册副作用要走）；⚠️ 必须排在 UserLoggedIn **之前** —— 监听方可能假设账号已注册完毕
            $autoRegistered
                ? fn (User $u) => UserRegistered::dispatch($u, $request)
                : null,
            // 短信验证码登录 → 登录方式记 `sms`
            channel: LoginLog::CHANNEL_SMS,
        );

        // 与账号密码登录共用同一套「登录后跳回」逻辑（带 open redirect / 死循环防护）；⚠️ **不落 flash** —— 落点是「个人中心」，不该再冒一条「登录成功」绿条
        return FormResponse::ok($request, __('common.auth.signed_successfully'), app(RedirectTarget::class)->resolve($request), flash: false);
    }
}
