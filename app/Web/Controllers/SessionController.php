<?php

namespace App\Web\Controllers;

use App\Common\Exceptions\AccountDisabledException;
use App\Common\Services\Auth\AuthLinkService;
use App\Common\Support\EntryGate;
use App\Web\Support\RedirectTarget;
use App\Web\Support\WebController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** web 端会话 —— 登出 / 跨端登出确认 / 跨端一键登录；⚠️ 跨端入口受 EntryGate 开关约束（admin 端关闭或 CROSS_LOGIN_ENABLED=false 时不注册）。 */
class SessionController extends WebController
{
    /** 一键登录 web：复用 admin 端当前会话身份。 */
    public function switchFromAdmin(Request $request, AuthLinkService $authLink)
    {
        // ⚠️ **开关兜底**：关闭时路由本身不注册，这里再判一次 —— 路由缓存是「关之前」生成的旧快照时仍要挡得住
        if (! EntryGate::crossLoginEnabled()) {
            return redirect()->route('web.login')
                ->withErrors(['login' => __('common.user.one_click_sign_disabled')]);
        }

        if ($authLink->isWebLoggedIn() && ! $authLink->isSameUserOnBothGuards()) {
            return redirect()->route('web.login')
                ->withErrors(['login' => __('web.user.user_center_signed_another_account')]);
        }

        // ⚠️ **绑定前提** —— 管理员没绑用户就登不进用户端；说清楚原因，别只是把人弹回登录页（用户会以为按钮坏了）
        if ($authLink->switchTarget(AuthLinkService::GUARD_WEB) === null) {
            return redirect()->route('web.login')
                ->withErrors(['login' => __('web.user.admin_account_linked_user_account')]);
        }

        try {
            if (! $authLink->loginFromOtherGuard(AuthLinkService::GUARD_WEB, $request)) {
                return redirect()->route('web.login');
            }
        } catch (AccountDisabledException $e) {
            // ⚠️ 绑定的那个用户账号被停用了 → 说清楚原因，别把人弹回登录页（停用判据在服务层，横幅与端点同一份口径）
            return redirect()->route('web.login')
                ->withErrors(['login' => $e->getMessage()]);
        }

        // 与普通登录一样支持跳回原处
        return redirect(app(RedirectTarget::class)->resolve($request));
    }

    public function logout(Request $request, AuthLinkService $authLink)
    {
        // ⚠️ 跨端：确认页路由在 admin 端关闭时**未注册** → 必须同步判开关，否则 redirect 指向不存在的路由 → 500
        $shouldConfirm = EntryGate::enabled('admin')
            && $authLink->isSameUserOnOtherSide(AuthLinkService::GUARD_WEB);

        $authLink->logoutGuard(AuthLinkService::GUARD_WEB, $request);

        return redirect($shouldConfirm ? route('web.logout.confirm') : route('web.home'));
    }

    public function showLogoutConfirm(Request $request)
    {
        $adminUser = auth('admin')->user();

        if (! $adminUser) {
            return redirect()->route('web.home');
        }

        return $this->view->make('web::logout_confirm', [
            'adminUser' => $adminUser,
            'site' => config('app.name'),
        ]);
    }

    /** 两端一起退出（登出确认页的「全部退出」）。 */
    public function logoutAll(Request $request, AuthLinkService $authLink)
    {
        foreach ([AuthLinkService::GUARD_WEB, AuthLinkService::GUARD_ADMIN] as $g) {
            Auth::guard($g)->logout();
        }

        $request->session()->regenerateToken();

        return redirect()->route('web.home');
    }
}
