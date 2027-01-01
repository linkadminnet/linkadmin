<?php

namespace App\Admin\Support\Crud;

use Illuminate\Support\Facades\Hash;

/** **账号表单**（前台用户 / 后台管理员）的公共关注点 —— 记录 id 注入、密码 hash、登录次数统计的 `_orig` 比对、头像映射、规则拼装；⚠️ 两侧各自独有的语义（用户的性别 / 简介 / 用户组、管理员的 `roles` 数组与 `username` 唯一）留在各自的 Form 里。 */
trait AccountFormConcerns
{
    /** update 场景下要排除自身的账号 id；基类 validateScenario 用 `new ()` 跳过容器，FormRequest 没绑路由 → 靠 setRecordId() 注入。 */
    protected ?int $recordId = null;

    public function setRecordId(?int $id): static
    {
        $this->recordId = $id;

        return $this;
    }

    public function isUpdate(): bool
    {
        return $this->scenario() === 'update';
    }

    /**
     * 公共字段规则：昵称 / 密码 / 头像 / 三个登录次数统计。
     *
     * @param  int  $nicknameMax  昵称长度上限（各自的列宽：用户 128 / 管理员 64）
     * @return array<string, string>
     */
    protected function accountFieldRules(int $nicknameMax): array
    {
        return [
            'nickname' => 'required|string|max:'.$nicknameMax,
            // ⚠️ 密码最短 **6 位**（6 位就行，原来的 8 位太严）；**新建必填**（不再生成临时口令），编辑留空 = 不改
            'password' => ($this->isUpdate() ? 'nullable' : 'required').'|string|min:6|max:64',
            // 头像：上传控件（value-type=url）提交的是**裸 path**（如 uploads/2026/12/x.png），落库字段是 avatar_url（normalizeInput 做映射）；⚠️ avatar_url 也必须写进 rules —— Validator::validate() 只返回「有规则且有值」的字段，没规则的话映射出来的 avatar_url 会被丢掉（静默不落库）。
            'avatar' => 'nullable|string|max:255',
            'avatar_url' => 'nullable|string|max:255',
            // 登录次数**统计**—— 存各自的 login_stat 表（**不是**账号表的列）；改的是**统计值**，改小即可放行被限流挡住的账号
            'login_count_hourly' => 'nullable|integer|min:0|max:1000000',
            'login_count_daily' => 'nullable|integer|min:0|max:1000000',
            'login_count_total' => 'nullable|integer|min:0|max:100000000',
        ];
    }

    /** 密码：空 = 不设置；非空 → 必须在这里 hash（模型故意去掉了 `'password' => 'hashed'` cast）。 */
    protected function hashPasswordInput(array $input): array
    {
        if (array_key_exists('password', $input)) {
            $raw = trim((string) $input['password']);
            if ($raw === '') {
                // 空密码 = 不设置（update 保持原值；create 会被 required 规则拦下 —— 不再生成临时口令）
                unset($input['password']);
            } else {
                $input['password'] = Hash::make($raw);
            }
        }

        return $input;
    }

    /**
     * 登录次数统计**只保留真的改了的字段**（靠 `<field>_orig` 隐藏字段判定）：没改就不写（否则把计数回滚到打开页面那一刻）；这些字段不是账号表的列 → 由模型（`saved` 事件）落库。
     *
     * @param  array<int, string>  $fields  统计字段名列表
     */
    protected function normalizeLoginCountInput(array $input, array $fields): array
    {
        foreach ($fields as $field) {
            $submitted = $input[$field] ?? null;

            if ($submitted === null || $submitted === '') {
                unset($input[$field]);

                continue;
            }

            $orig = $input[$field.'_orig'] ?? null;
            if ($orig !== null && (string) $submitted === (string) $orig) {
                unset($input[$field]);   // 没改 → 不写

                continue;
            }

            $input[$field] = max(0, (int) $submitted);
        }

        return $input;
    }

    /** 头像：表单字段名是 avatar，落库列是 avatar_url；⚠️ 提交的是裸 path（可能是绝对 URL）→ 统一还原成磁盘相对路径，与既有存量同口径。 */
    protected function mapAvatarInput(array $input): array
    {
        if (array_key_exists('avatar', $input)) {
            // 'avatar' 本身保留在 $input 里（不是列，fill() 会忽略它）→ 'avatar' 规则照常校验。
            $input['avatar_url'] = (string) $input['avatar'];
        }

        return $input;
    }
}
