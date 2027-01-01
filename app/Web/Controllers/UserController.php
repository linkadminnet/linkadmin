<?php

namespace App\Web\Controllers;

use App\Common\Models\LoginLog;
use App\Common\Models\UserProfile;
use App\Common\Services\Login\LoginLogPresenter;
use App\Common\Support\Auth\PhoneAuth;
use App\Common\Traits\ForwardsToAddonController;
use App\Web\Registries\UserSettingsRegistry;
use App\Web\Support\WebController;
use Illuminate\Support\Facades\Auth;
use LinkAdmin\AddonEngine\Service\AddonService;

/** 框架 web 端 UserController（读侧）：用户中心首页 / 账户设置页；★ 账户设置是一页（/user/settings）—— 资料 / 修改密码 / 换绑邮箱手机都收在这一页，后三者用弹窗承载。 */
class UserController extends WebController
{
    use ForwardsToAddonController;

    public function __construct()
    {
        $this->middleware('web.auth');
    }

    /** 个人中心首页（GET /user）。 */
    public function index()
    {
        if ($forwarded = $this->forwardIfAddonController('web.user.index.controller', 'index')) {
            return $forwarded;
        }

        $user = Auth::guard('web')->user();

        $view = (string) app(AddonService::class)->get('web.user.index.view');

        return $this->view->make($view, [
            'user' => $user,
            'active' => 'index',
            // 最近登录记录（取最新 5 条）
            'recentLogins' => LoginLogPresenter::rows(
                LoginLog::query()->where('account_id', $user->id)->orderByDesc('id')->limit(5)->get()
            ),
        ]);
    }

    /** 账户设置页（GET /user/settings）—— 资料 + 账户安全 + 最近登录；「账户安全」区的行 = 框架自带三行（密码 / 邮箱 / 手机）+ 插件通过 UserSettingsRegistry 追加的行。 */
    public function settings()
    {
        if ($forwarded = $this->forwardIfAddonController('web.user.settings.controller', 'settings')) {
            return $forwarded;
        }

        $user = Auth::guard('web')->user();
        $view = (string) app(AddonService::class)->get('web.user.settings.view');

        return $this->view->make($view, $this->settingsViewData($user));
    }

    /** 账户设置页的共用 view 数据；⚠️ 没有「个人资料页 / 改密页」两个独立 GET 入口 —— 两件事都已并入本页。 */
    private function settingsViewData($user): array
    {
        $loginLogs = LoginLogPresenter::rows(
            LoginLog::query()->where('account_id', $user->id)->orderByDesc('id')->limit(5)->get()
        );

        $pwdChangedAt = $user->password_changed_at;
        $pwdLabel = $pwdChangedAt ? $pwdChangedAt->format('Y-m-d') : __('web.user.changed');

        $registry = app(UserSettingsRegistry::class);

        // 框架自带的「账户安全」三行 —— 插件可用同名 key 覆盖（见 UserSettingsRegistry）。
        $rows = [
            'password' => [
                'key' => 'password',
                'icon' => 'ti ti-key',
                'title' => __('web.user.login_password'),
                'desc' => __('web.user.last_changed_date_consider_changing_every', ['date' => $pwdLabel]),
                'action' => ['type' => 'modal', 'target' => '#hs-modal-password', 'label' => __('common.user.update')],
            ],
            'email' => [
                'key' => 'email',
                'icon' => 'ti ti-mail',
                'title' => __('web.user.bound_email'),
                'desc' => __('web.user.email_sign_recover_password', ['email' => $user->email ?: __('web.user.storage_not_bound')]),
                'status' => $user->email
                    ? ['text' => __('web.user.bound'), 'tone' => 'green']
                    : ['text' => __('web.user.storage_not_bound'), 'tone' => 'amber'],
                'action' => [
                    'type' => 'modal',
                    'target' => '#hs-modal-email',
                    // 未绑定时按钮叫「绑定」，已绑定时叫「更换」
                    'label' => $user->email ? __('web.user.change_email') : __('web.user.bind'),
                ],
            ],
        ];

        // ⚠️ 绑定手机这一行只在「有短信通道」时才出现 —— 没有通道时验证码发不出去，摆一个换不动的入口纯属误导
        $phoneSupported = PhoneAuth::supported();
        if ($phoneSupported) {
            $rows['mobile'] = [
                'key' => 'mobile',
                'icon' => 'ti ti-phone',
                'title' => __('web.user.bound_phone'),
                'desc' => __('web.user.phone_sign_verification_security_alerts', ['phone' => $user->mobile ?: __('web.user.storage_not_bound')]),
                'status' => $user->mobile
                    ? ['text' => __('web.user.bound'), 'tone' => 'green']
                    : ['text' => __('web.user.storage_not_bound'), 'tone' => 'amber'],
                'action' => [
                    'type' => 'modal',
                    'target' => '#hs-modal-mobile',
                    // 未绑定时按钮叫「绑定」，已绑定时叫「换绑」（与邮箱行同一口径）
                    'label' => $user->mobile ? __('web.user.change_phone') : __('web.user.bind'),
                ],
            ];
        }

        foreach ($registry->rows($user) as $row) {
            $rows[$row['key']] = $row;   // 同名 key → 插件覆盖框架的行
        }

        return [
            'user' => $user,
            'profileRecord' => $user->profile ?: new UserProfile(['user_id' => $user->id]),
            'active' => 'settings',
            'loginLogs' => $loginLogs,
            'passwordChangedLabel' => $pwdLabel,
            // 免密码账号（手机号注册）→ 改密码页改成「设置登录密码」，且不要求旧密码
            'hasPassword' => ! $user->mustResetPassword(),
            // 是否有手机号能力的插件（没有 → 不显示「绑定手机」行与其弹窗）
            'phoneSupported' => $phoneSupported,
            'securityRows' => array_values($rows),
            // 插件追加的弹窗视图（见 UserSettingsRegistry）
            'extraModals' => $registry->modals(),
        ];
    }
}
