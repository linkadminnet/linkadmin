<?php

namespace App\Common\Services\Auth;

use App\Common\Models\User;
use App\Common\Models\UserProfile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

/**
 * **账户四个写动作的共用底座** —— 资料 / 密码 / 换绑邮箱 / 换绑手机；⚠️ 规则与落库只留这一份，两端只保留**自己的文案与响应形态**（i18n 按端分区）；**验证码校验不在这里** —— 两端的失败通道不同。
 */
class AccountWriter
{
    /** 密码强度：6~32 位且必须同时含字母与数字 —— 两端同一份（api 端原先漏了这条）。 */
    public const PASSWORD_REGEX = '/^(?=.*[A-Za-z])(?=.*\d).{6,32}$/';

    /**
     * 资料更新规则（昵称 / 性别 / 头像 / 简介）。
     *
     * @return array<string, array<int, string>>
     */
    public static function profileRules(): array
    {
        return [
            'nickname' => ['nullable', 'string', 'max:128'],
            // 性别 0=保密 / 1=男 / 2=女（与 center SettingsController 同约定）
            'gender' => ['nullable', 'integer', 'in:0,1,2'],
            // 头像：mod 先 POST /upload 拿到 url，再随表单提交
            'avatar_url' => ['nullable', 'string', 'max:512'],
            // 个人简介落在 sys_user_profile（1:1 扩展表），不污染 sys_user 主表
            'bio' => ['nullable', 'string', 'max:200'],
        ];
    }

    /**
     * 改密码规则。
     *
     * @param  bool  $hasPassword  账号已有密码（免密码账号没有旧密码可填 → 不要求 current_password）
     * @return array<string, array<int, string>>
     */
    public static function passwordRules(bool $hasPassword): array
    {
        $rules = [
            'new_password' => ['required', 'string', 'min:6', 'regex:'.self::PASSWORD_REGEX, 'confirmed'],
        ];

        if ($hasPassword) {
            $rules['current_password'] = ['required', 'string'];
            // ⚠️ 新密码不能与旧密码相同；`different` 只在**有旧密码**时挂 —— 免密码账号没有 current_password 字段 → 会恒判失败。
            $rules['new_password'][] = 'different:current_password';
        }

        return $rules;
    }

    /**
     * 换绑邮箱规则（邮箱验证码 scene=bind 由调用方校验）。
     *
     * @return array<string, array<int, mixed>>
     */
    public static function emailRules(User $user): array
    {
        return [
            // ⚠️ 上限 32 —— 与框架其它邮箱规则（注册 / 找回密码 / 后台个人资料）同一口径
            'email' => [
                'required', 'email', 'max:32',
                Rule::unique(User::tableName(), 'email')->ignore($user->id),
            ],
            'code' => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
        ];
    }

    /**
     * 换绑手机规则（短信验证码 scene=bind 由调用方校验）。
     *
     * @return array<string, array<int, mixed>>
     */
    public static function mobileRules(User $user): array
    {
        return [
            'mobile' => [
                'required', 'string', 'max:32',
                'regex:/^[0-9+\- ]+$/',
                Rule::unique(User::tableName(), 'mobile')->ignore($user->id),
            ],
            'code' => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
        ];
    }

    /** 当前密码是否正确（免密码账号的 password 为 NULL → 恒 false，调用方先判 hasPassword）。 */
    public static function currentPasswordMatches(User $user, string $password): bool
    {
        return Hash::check($password, (string) $user->password);
    }

    /** 落库：个人资料（sys_user + sys_user_profile）。 */
    public static function saveProfile(User $user, array $data): void
    {
        $user->nickname = $data['nickname'] ?? $user->nickname;

        if (isset($data['gender'])) {
            $user->gender = (int) $data['gender'];
        }

        // 头像：只接受「完整 URL」或「裸 path」（本站上传端点产出的引用）；⚠️ 这条规则**挡不住外站图床** —— 它只挡「javascript: / data: / 越权路径」这类非法值。
        $avatar = trim((string) ($data['avatar_url'] ?? ''));
        if ($avatar !== '') {
            $isUrl = (bool) preg_match('#^https?://#i', $avatar);
            $isPath = ! str_starts_with($avatar, '/') && ! str_contains($avatar, '..');
            if ($isUrl || $isPath) {
                $user->avatar_url = $avatar;
            }
        }
        $user->save();

        // 个人简介 → sys_user_profile（没有就建一条）
        if (array_key_exists('bio', $data)) {
            // ⚠️ 用 forUser() 直查而不是 `$user->profile` —— 关系可能没预加载，缓存着 null。
            $profile = UserProfile::forUser((int) $user->id) ?: new UserProfile(['user_id' => $user->id]);
            $profile->user_id = $user->id;
            $profile->bio = $data['bio'];
            $profile->save();
        }
    }

    /** 落库：新密码。 */
    public static function savePassword(User $user, string $newPassword): void
    {
        // ⚠️ User 模型**故意**没有 'password' => 'hashed' cast（存量数据已是 hash，再 hash 会双重 hash）→ 必须显式 Hash::make()。
        $user->password = Hash::make($newPassword);
        $user->password_changed_at = now();
        $user->save();
    }

    /** 落库：新邮箱（去首尾空白）。 */
    public static function saveEmail(User $user, string $email): void
    {
        $user->email = trim($email);
        $user->save();
    }

    /** 落库：新手机号（去空白，与校验前的规范化同一口径）。 */
    public static function saveMobile(User $user, string $mobile): void
    {
        $user->mobile = preg_replace('/\s+/', '', $mobile);
        $user->save();
    }
}
