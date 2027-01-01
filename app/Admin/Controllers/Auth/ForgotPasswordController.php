<?php

namespace App\Admin\Controllers\Auth;

use App\Common\Exceptions\MailException;
use App\Common\Http\FormResponse;
use App\Common\Services\Auth\PasswordResetService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** Admin 忘记密码：GET /admin/password/forgot → 表单，POST → 发邮件。 */
class ForgotPasswordController extends Controller
{
    public function __construct(protected PasswordResetService $service) {}

    public function showForgot(Request $request)
    {
        return view('admin::password.forgot', [
            'email' => $request->query('email', ''),
        ]);
    }

    public function sendLink(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:32'],
        ]);

        // ⚠️ 后台找回密码链接指向**后台**重置页，且走管理员体系（`sys_admin`），不是 web 端那套
        try {
            $this->service->sendAdminResetLink($data['email'], 'admin.password.reset');
        } catch (MailException $e) {
            // ⚠️ 邮件服务没配 / 投递失败 → **如实报错**（页面红字），别回「已发送」让管理员干等
            return FormResponse::fail($request, $e->getMessage(), ['email' => $e->getMessage()], $e->toApiCode());
        }

        return FormResponse::ok($request, __('admin.auth.reset_link_sent_check_email'), route('admin.password.forgot'));
    }

    /**
     * ⚠️ 路由是字面量 `/admin/password/reset`（token 走 query）—— 签名里不能声明 `string $token`，否则 ArgumentCountError（整页 500）；链接里只有 token，账号靠 token 反查（{@see PasswordResetService::resolveToken()}），打开即判有效性。
     */
    public function showReset(Request $request)
    {
        $token = (string) $request->query('token', '');

        $row = $this->service->resolveToken($token, PasswordResetService::GUARD_ADMIN);

        if (! $row) {
            return redirect()->route('admin.password.forgot')
                ->withErrors(['email' => __('common.common.password_reset_link_expired')]);
        }

        return view('admin::password.reset', [
            'email' => (string) $row->email,
            'token' => $token,
        ]);
    }

    public function reset(Request $request)
    {
        $data = $request->validate(
            [
                'token' => ['required', 'string'],
                'password' => ['required', 'string', 'min:6', 'confirmed'],
            ],
            [
                'password.required' => __('common.auth.enter_new_password'),
                'password.min' => __('common.auth.password_min_length', ['min' => 6]),
                'password.confirmed' => __('common.user.two_passwords_match'),
            ]
        );

        // ⚠️ 账号**从 token 反查**，不认表单里的 email（可被改）
        if (! $this->service->adminReset($data['token'], $data['password'])) {
            $message = __('common.common.password_reset_link_expired');

            return FormResponse::fail($request, $message, ['email' => $message]);
        }

        return FormResponse::ok($request, __('admin.auth.password_reset_sign'), route('admin.login'));
    }
}
