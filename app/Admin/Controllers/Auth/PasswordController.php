<?php

namespace App\Admin\Controllers\Auth;

use App\Admin\Support\AdminController;
use App\Common\Http\ApiResponse;
use App\Common\Models\Admin;
use App\Common\Services\Log\OperationLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * 已登录管理员改自己的密码（自我管理，不需权限规则）。⚠️ 必须显式取 admin guard —— 默认 guard 是 `web`，`$request->user()` 与 `current_password` 都取前台用户 → 后台改密码永远报错。
 */
class PasswordController extends AdminController
{
    public function edit(Request $request)
    {
        return $this->view->make('admin::password.edit', [
            'title' => __('admin.administrator.update_password'),
            'pageTitle' => __('admin.administrator.update_password'),
            'active' => 'admin.password',
            'admin' => $this->adminPayload($request),
        ]);
    }

    public function update(Request $request): RedirectResponse|JsonResponse
    {
        $admin = $this->admin($request);

        $request->validate(
            [
                // ⚠️ **`current_password:admin`** —— 不带 guard 参数就校验默认 guard（web）→ 前台用户的密码。
                'current_password' => ['required', 'current_password:admin'],
                'password' => ['required', 'string', 'min:6', 'confirmed', 'different:current_password'],
            ],
            [
                'current_password.required' => __('common.user.enter_current_password'),
                'current_password.current_password' => __('common.user.current_password_incorrect'),
                'password.required' => __('common.auth.enter_new_password'),
                'password.min' => __('common.auth.password_min_length', ['min' => 6]),
                'password.confirmed' => __('admin.auth.two_new_passwords_match'),
                'password.different' => __('common.user.password_must_differ'),
            ]
        );

        try {
            $admin->password = Hash::make($request->input('password'));
            $admin->password_changed_at = now();
            $admin->save();
            $request->session()->regenerate();

            OperationLogService::record('change_password', 'admin', $admin);

            // ⚠️ AJAX（弹窗里的表单组件）必须返信封 JSON，不能返 redirect —— form.js 拿到 302 跟随后的 HTML 会把字段级错误吞掉、弹窗也不关。
            if ($request->expectsJson()) {
                return ApiResponse::success([], __('admin.auth.password_changed'));
            }

            return redirect()->route('admin.password.edit')->with('status', __('admin.auth.password_changed'));
        } catch (\Throwable $e) {
            OperationLogService::record('change_password', 'admin', $admin, [], false, $e->getMessage());
            throw $e;
        }
    }

    /** 当前已登录管理员（admin guard）；⚠️ 拿不到 → 抛校验异常（admin.auth 本已挡住，这里只是兜底）。 */
    protected function admin(Request $request): Admin
    {
        $admin = $request->user('admin');

        if (! $admin instanceof Admin) {
            throw ValidationException::withMessages(['auth' => __('common.auth.sign_first')]);
        }

        return $admin;
    }
}
