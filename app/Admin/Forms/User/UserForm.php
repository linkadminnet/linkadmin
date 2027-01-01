<?php

namespace App\Admin\Forms\User;

use App\Admin\Support\Crud\AccountFormConcerns;
use App\Admin\Support\Crud\FormAction;
use App\Admin\Support\Crud\HandlesScenario;
use App\Admin\Support\Crud\HasFieldConstraints;
use App\Common\Models\User;
use App\Common\Models\UserLoginStat;
use Illuminate\Foundation\Http\FormRequest;

/** User 请求 —— 单一 FormRequest，4 场景分支（index / delete / create / update）；场景识别优先级：setScenario() 显式注入 > URL 里 {id} 存在与否。 */
class UserForm extends FormRequest
{
    use AccountFormConcerns;
    use HandlesScenario;
    use HasFieldConstraints;

    // ── 校验规则（场景化）──

    public function rules(): array
    {
        // ① index 场景：列表 search/filter。q 是 Tabulator wrapper 发的 LinkAdmin 自研风格 search param，
        //   CrudController::index() 会归一化到 $data['search']。
        if ($this->scenario() === 'index') {
            return [
                'search' => 'nullable|string|max:100',
                'q' => 'nullable|string|max:100',
                'status' => 'nullable|integer|in:1,2',
                // 列表按用户组筛选；⚠️ 参数名 = 列字段名 `group`（crud-table 的 searchList 按 col.field 发参数）；前台用户一个只挂一个组。
                'group' => 'nullable|integer|min:1',
                // 列表按性别筛选（0 保密 / 1 男 / 2 女）—— 参数名 = 列字段名 `gender`
                'gender' => 'nullable|integer|in:0,1,2',
                'page' => 'sometimes|integer|min:1',
            ];
        }

        // ③ delete 场景：id 必填
        if ($this->scenario() === 'delete') {
            return [
                'id' => 'required|integer|min:1',
            ];
        }

        // ④ create + update 共享规则：update 时 username / mobile / email 加 sometimes
        //   （partial PATCH）；unique 用「排除自身」语法，$id 由 setRecordId() 注入
        $id = $this->recordId ?? 'NULL';

        // 昵称 / 密码 / 头像 / 登录次数统计（与管理员表单同一套）
        $rules = $this->accountFieldRules(128);

        // 状态：1=正常 2=屏蔽（用户列表要显示并支持修改状态）
        $rules['status'] = 'nullable|integer|in:1,2';
        // 性别：0 保密 / 1 男 / 2 女（与前台账户设置同一套取值）
        $rules['gender'] = 'nullable|integer|in:0,1,2';
        // 个人简介：存在 `sys_user_profile.bio`（**不是** sys_user 的列）→ 由 `App\Admin\Models\User` 的 `saved` 事件落库
        $rules['bio'] = 'nullable|string|max:500';
        // **用户组**（前台侧的授权单元）—— 一个用户只挂一个组
        // ⚠️ 需求 26113080：不再有 roles[]（后台角色是管理员的事）
        $rules['group_id'] = 'nullable|integer|min:1';
        // ⚠️ 没有 `is_admin` —— 管理员是**另一套体系**（`sys_admin`），
        //    前台用户通过 `sys_admin.user_id` 与管理员账号绑定（需求 26113080）。

        if ($this->isUpdate()) {
            $rules['username'] = [
                'sometimes', 'string', 'min:4', 'max:64',
                'regex:/^[A-Za-z0-9_.\-]+$/',
                "unique:sys_user,username,{$id},id",
            ];
            $rules['mobile'] = [
                'sometimes', 'nullable', 'string', 'max:32',
                'regex:/^[0-9+\- ]+$/',
                "unique:sys_user,mobile,{$id},id",
            ];
            $rules['email'] = [
                'sometimes', 'nullable', 'email', 'max:32',
                "unique:sys_user,email,{$id},id",
            ];
        } else {
            // create 必填 username
            $rules['username'] = [
                'required', 'string', 'min:4', 'max:64',
                'regex:/^[A-Za-z0-9_.\-]+$/',
                'unique:sys_user,username',
            ];
            $rules['mobile'] = [
                'nullable', 'string', 'max:32',
                'regex:/^[0-9+\- ]+$/',
                'unique:sys_user,mobile',
            ];
            $rules['email'] = [
                'nullable', 'email', 'max:32',
                'unique:sys_user,email',
            ];
        }

        return $rules;
    }

    // ── 错误提示 ──

    public function messages(): array
    {
        return [
            'username.required' => __('admin.administrator.fill_username'),
            'username.min' => __('admin.administrator.username_least_4_characters'),
            'username.max' => __('admin.administrator.username_most_64_characters'),
            'username.regex' => __('admin.administrator.username_only_contain_letters_digits'),
            'username.unique' => __('admin.administrator.username'),

            'nickname.required' => __('admin.administrator.fill_nickname'),
            'nickname.max' => __('admin.user.nickname_most_128_characters'),

            'gender.in' => __('common.user.invalid_gender_value'),
            'bio.max' => __('admin.user.personal_bio_most_500_characters'),

            'mobile.regex' => __('admin.administrator.mobile_number_only_contain_digits_plus'),
            'mobile.max' => __('admin.administrator.mobile_number_most_32_characters'),
            'mobile.unique' => __('admin.user.mobile_number'),

            'email.email' => __('common.user.email_address_format_invalid'),
            'email.max' => __('admin.user.email_address_most_32_characters'),
            'email.unique' => __('admin.user.email_address'),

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

    // ── 输入归一化 ──

    /** 输入归一化（基类 validateScenario 在跑校验前调用）；⚠️ 密码必须在这里 hash —— `User` 模型故意去掉了 `'password' => 'hashed'` cast。 */
    public function normalizeInput(array $input, mixed $currentId = null): array
    {
        if (in_array($this->scenario(), [FormAction::Index->value, FormAction::Delete->value], true)) {
            return $input;
        }

        $input = $this->hashPasswordInput($input);

        // 性别：下拉恒有值（空串按「保密」处理）
        if (array_key_exists('gender', $input)) {
            $input['gender'] = $input['gender'] === '' || $input['gender'] === null ? 0 : (int) $input['gender'];
        }

        // 个人简介：去首尾空白；空串照常交给 afterSave（落成 null）
        if (array_key_exists('bio', $input) && is_string($input['bio'])) {
            $input['bio'] = trim($input['bio']);
        }

        // **用户组**：单选，空 = 摘掉组。
        if (array_key_exists('group_id', $input)) {
            $input['group_id'] = ($input['group_id'] === '' || $input['group_id'] === null)
                ? null
                : (int) $input['group_id'];
        }

        $input = $this->normalizeLoginCountInput($input, array_keys(UserLoginStat::FIELD_MAP));

        return $this->mapAvatarInput($input);
    }

    // ── 中文标签 ──

    public function attributes(): array
    {
        return User::labels();
    }
}
