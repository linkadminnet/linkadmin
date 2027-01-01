<?php

namespace App\Admin\Controllers\Auth;

use App\Admin\Support\AdminController;
use App\Common\Http\ApiResponse;
use App\Common\Models\Admin;
use App\Common\Models\AuditLog;
use App\Common\Models\User;
use App\Common\Services\Attachment\ChunkUploadService;
use App\Common\Services\Attachment\DirectUploadService;
use App\Common\Services\Log\OperationLogLabels;
use App\Common\Services\Log\OperationLogService;
use App\Common\Support\EntryGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * 已登录管理员改个人资料 + 头像（改用户名/邮箱/手机号，不改密码）。
 * ⚠️ 头像没有专用上传端点（前端走 POST /admin/upload，scope=avatar）；后台登录的是管理员（`sys_admin`），绑定前台用户只能绑自己。
 */
class ProfileController extends AdminController
{
    public function edit(Request $request): View
    {
        $admin = $this->user($request);

        // 头像上传的两段客户端配置（直传 / 分片）—— 视图不调 Service；端点不可用就不给这个键。
        $uploadExtra = [];
        try {
            $uploadExtra['direct'] = app(DirectUploadService::class)->clientConfig();
        } catch (\Throwable) { /* 端点不可用 → 只走服务端中转 */ }
        try {
            $uploadExtra['chunk'] = app(ChunkUploadService::class)->clientConfig();
        } catch (\Throwable) { /* 分片关着 → 不传 */ }

        return $this->view->make('admin::profile.edit', [
            'title' => __('common.administrator.profile'),
            'pageTitle' => __('common.administrator.profile'),
            'active' => 'admin.profile',
            'user' => $admin,
            'admin' => $this->adminPayload($request),
            // ⚠️ 「自己」= 当前登录的这个 admin 账号（`$request->user('admin')`），不是「用户名相同就算同一人」；能看 ≠ 能改 → 页面按能力显隐。
            'canUpdate' => admin_can('admin.profile.update'),
            'canBind' => admin_can('admin.profile.bind-user'),
            // ⚠️ 视图只渲染 —— 判定都在控制器里做完；超级管理员账号的用户名不可改（readonly）。
            'isSuperAdmin' => $admin->isSuperAdmin(),
            // 绑定的用户账号（已绑定 = 显示账号 + 解绑；未绑定 = 只留「绑定账号」按钮，表单在弹窗里）
            'linkedUser' => $admin->user_id ? User::query()->find($admin->user_id) : null,
            // 绑定是「两端一键登录」的**前提** → 跨端一键登录关掉时不提供绑定入口（解绑保留，可清理）。
            'canBindUser' => EntryGate::crossLoginBindEnabled(),
            'uploadExtra' => $uploadExtra,
        ]);
    }

    /** 「绑定会员账号」弹窗页 —— `GET /admin/profile/bind-user`；⚠️ 个人资料页只留一个按钮打开本弹窗（账号/密码输入框不占页面宽度）。 */
    public function bindUserForm(Request $request): View
    {
        // ⚠️ **跨端一键登录关掉 → 绑定入口整体不存在**（绑定只是一键登录的前提条件）。
        if (! EntryGate::crossLoginBindEnabled()) {
            abort(404);
        }

        return $this->view->make('admin::profile.bind-user', [
            'title' => __('admin.user.link_account'),
            'pageTitle' => __('admin.user.link_account'),
            'active' => 'admin.profile',
            'user' => $this->user($request),
        ]);
    }

    /** 当前用户自己的操作日志（AJAX 分页，右侧栏表格用）；⚠️ 不复用「操作日志」列表页 —— 那个要 `admin.log.index` 权限，普通后台用户没有。 */
    public function logs(Request $request): JsonResponse
    {
        $admin = $this->user($request);

        $page = max(1, (int) $request->query('page', 1));
        $size = min(100, max(5, (int) $request->query('size', 10)));

        try {
            $query = AuditLog::query()
                ->where('account_type', AuditLog::ACCOUNT_ADMIN)
                ->where('user_id', $admin->getKey());

            $total = (clone $query)->count();

            $rows = $query->orderByDesc('id')
                ->forPage($page, $size)
                ->get(['id', 'action', 'resource', 'method_extra', 'target_label', 'path', 'status', 'created_at']);

            $items = $rows->map(function ($r) {
                // ⚠️ method_extra 是 json 列 → 模型上**已 cast 成数组**（直接取，不用再解 json）。
                $extra = $r->method_extra;
                $subAction = (is_array($extra) && is_string($extra['action'] ?? null))
                    ? $extra['action']
                    : null;

                return [
                    'id' => (int) $r->id,
                    'action' => (string) $r->action,
                    // ⚠️ 动作 / 资源的**语义化文字**（原文 → 展示用译名）。
                    'action_label' => OperationLogLabels::actionLabel((string) $r->action, $subAction),
                    'resource' => (string) $r->resource,
                    'resource_label' => OperationLogLabels::resourceLabel((string) $r->resource),
                    'target_label' => (string) $r->target_label,
                    'path' => (string) $r->path,
                    'status' => (int) $r->status,
                    // ⚠️ created_at 是 datetime 列 → 模型上 cast 成 Carbon，取时间戳给前端（裸 DB 字符串 `(int)` 会截成年份）。
                    'created_at' => $r->created_at
                        ? $r->created_at->getTimestamp()
                        : null,
                ];
            })->all();
        } catch (\Throwable $e) {
            // 表还没迁移 / DB 异常 → 空列表，不让整页 500
            $items = [];
            $total = 0;
        }

        return ApiResponse::success([
            'items' => $items,
            'total' => $total,
            'per_page' => $size,
            'current_page' => $page,
            'last_page' => max(1, (int) ceil($total / $size)),
        ]);
    }

    /** 保存 nickname / username / mobile / email + 头像；⚠️ 昵称必填（`sys_admin.nickname` 是 NOT NULL，空串会被转成 null → 1048）；头像为空 = 本次没换 → 不碰 avatar_url。 */
    public function update(Request $request): RedirectResponse|JsonResponse
    {
        $admin = $this->user($request);

        $data = $request->validate([
            'nickname' => ['required', 'string', 'max:64'],
            'username' => [
                'required', 'string', 'max:64',
                'regex:/^[A-Za-z0-9_.\-]+$/',
                Rule::unique(Admin::tableName(), 'username')->ignore($admin->id),
            ],
            'mobile' => [
                'nullable', 'string', 'max:32',
                'regex:/^[0-9+\- ]+$/',
                Rule::unique(Admin::tableName(), 'mobile')->ignore($admin->id),
            ],
            'email' => [
                'nullable', 'email', 'max:32',
                Rule::unique(Admin::tableName(), 'email')->ignore($admin->id),
            ],
            // 头像：通用上传端点交回来的**裸 path**（或完整 URL）→ 落库前逐字不动
            'avatar' => ['nullable', 'string', 'max:255'],
        ], [
            'nickname.required' => __('admin.auth.enter_nickname'),
            'username.required' => __('common.auth.enter_username'),
            'username.regex' => __('common.auth.username_charset_invalid'),
            'username.unique' => __('admin.administrator.username'),
            'mobile.unique' => __('admin.user.mobile_number'),
            'email.unique' => __('admin.user.email_address'),
        ]);

        // ⚠️ 超管账号的用户名不可改（表单里该字段 readonly → 这里只拦**伪造的改名请求**）。
        if ($admin->isSuperAdmin() && (string) ($data['username'] ?? '') !== (string) $admin->username) {
            throw ValidationException::withMessages([
                'username' => __('admin.auth.administrator_account_renamed'),
            ]);
        }

        // 空 = 本次没换头像 → 不碰 avatar_url；上传控件交回的是**裸 path**，逐字入库。
        $avatar = trim((string) ($data['avatar'] ?? ''));

        try {
            $attrs = [
                'nickname' => $data['nickname'],
                'username' => $data['username'],
                'mobile' => $data['mobile'] ?? null,
                'email' => $data['email'] ?? null,
            ];

            if ($avatar !== '') {
                $attrs['avatar_url'] = $avatar;
            }

            $admin->fill($attrs)->save();

            OperationLogService::record('update_profile', 'admin', $admin);

            return $this->ok($request, __('common.user.profile_updated'), [
                'user' => [
                    'nickname' => $admin->nickname,
                    'username' => $admin->username,
                    'mobile' => $admin->mobile,
                    'email' => $admin->email,
                ],
            ], 'admin.profile.update');
        } catch (\Throwable $e) {
            OperationLogService::record('update_profile', 'admin', $admin, [], false, $e->getMessage());
            throw $e;
        }
    }

    /** AJAX 返 JSON 信封；普通表单 redirect-back + flash。 */
    protected function ok(Request $request, string $msg, ?array $data, string $redirectRoute): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return ApiResponse::success($data, $msg);
        }

        return redirect()->route($redirectRoute)->with('status', $msg);
    }

    /** 当前已登录**管理员**。两 guard 拆开后必须显式拿 admin guard（admin-only 登录时 default = web → null）。 */
    protected function user(Request $request): Admin
    {
        $u = $request->user('admin');
        if (! $u instanceof Admin) {
            throw ValidationException::withMessages(['auth' => __('common.auth.sign_first')]);
        }

        return $u;
    }

    /** 绑定前台用户 —— 输入用户账号（用户名/邮箱/手机号）+ 该用户的密码；⚠️ 只能绑自己（密码校验通过即证明本人）；绑定后 `sys_admin.user_id` 有值 → 一键登录才成立。 */
    public function bindUser(Request $request): RedirectResponse|JsonResponse
    {
        // ⚠️ **接口层同样要挡**（不只是页面隐藏按钮）—— 直连 POST 也进不来。
        if (! EntryGate::crossLoginBindEnabled()) {
            $msg = __('admin.auth.linking_user_account_disabled');

            if ($request->expectsJson()) {
                return ApiResponse::error($msg, 403);
            }

            return redirect()->route('admin.profile.edit')->withErrors(['account' => $msg]);
        }

        $admin = $this->user($request);

        $data = $request->validate([
            'account' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:64'],
        ], [
            'account.required' => __('admin.auth.enter_user_account'),
            'password.required' => __('admin.auth.enter_password'),
        ]);

        $user = User::findByLogin(trim((string) $data['account']));

        // ⚠️ 账号不存在与密码错误**同一句提示** —— 别让探测者区分「账号不存在」
        $fail = ValidationException::withMessages([
            'account' => __('admin.auth.wrong_account_password'),
        ]);

        if (! $user) {
            throw $fail;
        }

        if (! Hash::check((string) $data['password'], (string) $user->password)) {
            throw $fail;
        }

        if (! $user->isActive()) {
            throw ValidationException::withMessages(['account' => __('common.auth.account_disabled')]);
        }

        // ⚠️ **一个用户只能被一个管理员绑定** —— 已被别的管理员绑走 → 拒绝（否则两个管理员共享一个身份）
        $taken = Admin::query()
            ->where('user_id', $user->getKey())
            ->where('id', '!=', $admin->getKey())
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages([
                'account' => __('admin.auth.account_linked_another_administrator'),
            ]);
        }

        $admin->user_id = $user->getKey();
        $admin->save();

        OperationLogService::record('update_profile', 'admin', $admin);

        return $this->ok($request, __('admin.auth.user_account_linked'), [
            'user_id' => (int) $admin->user_id,
            'username' => (string) $user->username,
        ], 'admin.profile.edit');
    }

    /** 解绑前台用户；⚠️ 不受一键登录开关限制 —— 开关关掉后已绑定的关系要留得能清理掉。 */
    public function unbindUser(Request $request): RedirectResponse|JsonResponse
    {
        $admin = $this->user($request);

        $admin->user_id = null;
        $admin->save();

        OperationLogService::record('update_profile', 'admin', $admin);

        return $this->ok($request, __('admin.auth.user_account_unlinked'), null, 'admin.profile.edit');
    }
}
