<?php

namespace App\Admin\Forms\admin;

use App\Admin\Support\Crud\AccountFormConcerns;
use App\Admin\Support\Crud\FormAction;
use App\Admin\Support\Crud\HandlesScenario;
use App\Admin\Support\Crud\HasFieldConstraints;
use App\Common\Models\Admin;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 管理员请求 —— 单一 FormRequest，4 场景分支（index / delete / create / update）；管理员是独立账号体系（`sys_admin`）。⚠️ `username` 是登录名（唯一，只用它登录）；`email` / `mobile` 只是登记信息；`roles` 是后台角色（多选，经 `sys_admin_role_assign`）。
 */
class AdminForm extends FormRequest
{
    use AccountFormConcerns;
    use HandlesScenario;
    use HasFieldConstraints;

    public function rules(): array
    {
        if ($this->scenario() === 'index') {
            return [
                'search' => 'nullable|string|max:100',
                'q' => 'nullable|string|max:100',
                'status' => 'nullable|integer|in:0,1',
                // 列表按**角色**筛选（值为角色 id）
                'roles' => 'nullable|integer|min:1',
                'page' => 'sometimes|integer|min:1',
            ];
        }

        if ($this->scenario() === 'delete') {
            return [
                'id' => 'required|integer|min:1',
            ];
        }

        $id = $this->recordId ?? 'NULL';

        // 昵称 / 密码 / 头像 / 登录次数统计（与用户表单同一套）；⚠️ 昵称必填：`sys_admin.nickname` 是 NOT NULL，而空串会被 `ConvertEmptyStringsToNull` 转成 null → 直接入库报 1048。
        $rules = $this->accountFieldRules(64);

        $rules['status'] = 'nullable|integer|in:0,1';
        // **角色** id 列表（一个管理员可挂多个角色）—— 必填，至少一个
        $rules['roles'] = 'required|array|min:1';
        $rules['roles.*'] = 'integer|min:1';
        // ⚠️ 没有 `user_id` —— 绑定前台用户只能在个人资料页做（只能自己绑定自己），这里放开 = 任何能进后台的人都能把管理员绑到别人的账号上。

        if ($this->isUpdate()) {
            $rules['username'] = [
                'sometimes', 'string', 'min:4', 'max:64',
                'regex:/^[A-Za-z0-9_.\-]+$/',
                "unique:sys_admin,username,{$id},id",
            ];
        } else {
            $rules['username'] = [
                'required', 'string', 'min:4', 'max:64',
                'regex:/^[A-Za-z0-9_.\-]+$/',
                'unique:sys_admin,username',
            ];
        }

        // 邮箱 / 手机号：登记信息（不用于登录）→ 允许留空，**不保证唯一**（`sys_admin` 上没有 email / mobile 唯一索引）
        $rules['mobile'] = [
            'nullable', 'string', 'max:32',
            'regex:/^[0-9+\- ]+$/',
        ];
        $rules['email'] = [
            'nullable', 'email', 'max:128',
        ];

        return $rules;
    }

    public function messages(): array
    {
        return [
            'username.required' => __('admin.administrator.fill_username'),
            'username.min' => __('admin.administrator.username_least_4_characters'),
            'username.max' => __('admin.administrator.username_most_64_characters'),
            'username.regex' => __('admin.administrator.username_only_contain_letters_digits'),
            'username.unique' => __('admin.administrator.username'),

            'nickname.required' => __('admin.administrator.fill_nickname'),
            'nickname.max' => __('admin.administrator.nickname_most_64_characters'),

            'mobile.regex' => __('admin.administrator.mobile_number_only_contain_digits_plus'),
            'mobile.max' => __('admin.administrator.mobile_number_most_32_characters'),

            'email.email' => __('common.user.email_address_format_invalid'),
            'email.max' => __('admin.administrator.email_address_most_128_characters'),

            'roles.required' => __('admin.administrator.select_least_one_role'),

            'password.required' => __('admin.administrator.fill_password'),
            'password.min' => __('admin.administrator.password_least_6_characters'),
            'password.max' => __('admin.administrator.password_most_64_characters'),

            'login_count_hourly.integer' => __('admin.administrator.hourly_failed_sign_count_integer'),
            'login_count_hourly.min' => __('admin.administrator.hourly_failed_sign_count_less_0'),
            'login_count_daily.integer' => __('admin.administrator.daily_failed_sign_count_integer'),
            'login_count_daily.min' => __('admin.administrator.daily_failed_sign_count_less_0'),
            'login_count_total.integer' => __('admin.administrator.total_failed_sign_count_integer'),
            'login_count_total.min' => __('admin.administrator.total_failed_sign_count_less_0'),
        ];
    }

    /** 输入归一化（基类 validateScenario 在跑校验前调用）；⚠️ 密码必须在这里 hash —— `Admin` 模型故意去掉了 `'password' => 'hashed'` cast。 */
    public function normalizeInput(array $input, mixed $currentId = null): array
    {
        if (in_array($this->scenario(), [FormAction::Index->value, FormAction::Delete->value], true)) {
            return $input;
        }

        $input = $this->hashPasswordInput($input);

        // 角色统一成数组；⚠️ 没提交也要给 [] —— 浏览器一个 roles[] 都不发时语义是「把该管理员的角色全撤掉」，而不是「本次没碰角色」。
        $roles = $input['roles'] ?? [];
        if (is_string($roles)) {
            $roles = $roles === '' ? [] : explode(',', $roles);
        }
        $input['roles'] = is_array($roles) ? array_values($roles) : [];

        $input = $this->normalizeLoginCountInput($input, ['login_count_hourly', 'login_count_daily', 'login_count_total']);

        return $this->mapAvatarInput($input);
    }

    public function attributes(): array
    {
        return Admin::labels();
    }
}
