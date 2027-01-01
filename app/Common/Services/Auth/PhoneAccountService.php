<?php

namespace App\Common\Services\Auth;

use App\Common\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PhoneAccountService —— 「手机号即账号」的免密码账号：查找与自动创建。
 * ⚠️ `sys_user.mobile` **没有唯一索引** → 唯一性靠应用层：落库前用 `lockForUpdate()` 把同号行串行化，避免并发双开。
 */
class PhoneAccountService
{
    /** 自动生成的用户名前缀（生成的 username 必须落在框架注册规则的字符集内：`^[A-Za-z0-9_.\-]+$`）。 */
    public const USERNAME_PREFIX = 'u';

    public function normalize(string $phone): string
    {
        return (string) preg_replace('/\s+/', '', trim($phone));
    }

    /** 按手机号找账号（已注册 → 返回；未注册 → null）。 */
    public function findByPhone(string $phone): ?User
    {
        $phone = $this->normalize($phone);
        if ($phone === '') {
            return null;
        }

        // sys_user 没有 deleted_at 列了（硬删）
        return User::query()
            ->where('mobile', $phone)
            ->first();
    }

    /**
     * 查找或自动创建 —— 短信登录时手机号没注册就建号。
     * 免密码账号（`password = null`）→ 框架的 `mustResetPassword()` 会把密码登录引导到「重置密码」。
     *
     * @param  string|null  $usernamePrefix  用户名前缀（插件可传自己的配置；null = 框架默认）
     */
    public function findOrCreate(string $phone, ?string $usernamePrefix = null): User
    {
        $phone = $this->normalize($phone);
        if ($phone === '') {
            throw ValidationException::withMessages(['phone' => __('common.common.enter_phone_number')]);
        }

        $user = $this->findByPhone($phone);
        if ($user) {
            return $user;
        }

        return $this->create($phone, $usernamePrefix);
    }

    /**
     * 创建一个免密码手机号账号 —— 手机号已存在则抛「已注册」。
     * 「注册」语义（已存在要报错）与「登录时自动建号」（已存在就复用）是两回事 → 拆成两个入口。
     */
    public function create(string $phone, ?string $usernamePrefix = null): User
    {
        $phone = $this->normalize($phone);
        if ($phone === '') {
            throw ValidationException::withMessages(['phone' => __('common.common.enter_phone_number')]);
        }

        return DB::transaction(function () use ($phone, $usernamePrefix) {
            // 事务内再查一次并锁行 —— 并发同号注册串行化
            $exists = User::query()
                ->where('mobile', $phone)
                ->lockForUpdate()
                ->first();

            if ($exists) {
                throw ValidationException::withMessages(['phone' => __('common.auth.phone_already_registered')]);
            }

            return $this->insertPasswordlessUser($phone, $usernamePrefix);
        });
    }

    /**
     * 建号（**已存在就复用**）—— 登录侧自己已经查过一次 `findByPhone()` 时用，省掉 `findOrCreate()` 里那次重复查询。
     * ⚠️ 与 `create()` 的差别只在并发那一格：另一个请求刚建了同号账号 → 复用它，**不**抛「已注册」（登录路径不该报错）。
     */
    public function createIfMissing(string $phone, ?string $usernamePrefix = null): User
    {
        $phone = $this->normalize($phone);
        if ($phone === '') {
            throw ValidationException::withMessages(['phone' => __('common.common.enter_phone_number')]);
        }

        return DB::transaction(function () use ($phone, $usernamePrefix) {
            // 事务内锁行再查一次 —— 并发同号建号串行化
            $exists = User::query()
                ->where('mobile', $phone)
                ->lockForUpdate()
                ->first();

            return $exists ?? $this->insertPasswordlessUser($phone, $usernamePrefix);
        });
    }

    /** 落一条免密码账号（昵称 / 用户名 / `password = null` / 默认状态）—— 两个建号入口共用。 */
    protected function insertPasswordlessUser(string $phone, ?string $usernamePrefix): User
    {
        $user = new User;
        $user->nickname = $this->defaultNickname($phone);
        $user->username = $this->generateUsername($phone, $usernamePrefix);
        $user->mobile = $phone;
        $user->password = null;   // 免密码账号
        $user->status = User::STATUS_PASS;
        $user->save();

        return $user;
    }

    /** 默认昵称：`用户138****8888`（脱敏展示手机号）。 */
    public function defaultNickname(string $phone): string
    {
        $phone = $this->normalize($phone);

        if (strlen($phone) >= 7) {
            return __('common.auth.user').substr($phone, 0, 3).'****'.substr($phone, -4);
        }

        return __('common.auth.user').substr($phone, 0, 3);
    }

    /**
     * 生成不冲突的用户名 —— 必须落在框架注册规则 `^[A-Za-z0-9_.\-]+$` 且 ≤64 的集合内。
     *
     * @param  string|null  $usernamePrefix  用户名前缀（null = 框架默认 `u`）
     */
    public function generateUsername(string $phone, ?string $usernamePrefix = null): string
    {
        $phone = $this->normalize($phone);
        $prefix = ($usernamePrefix !== null && $usernamePrefix !== '')
            ? $usernamePrefix
            : self::USERNAME_PREFIX;

        for ($i = 0; $i < 8; $i++) {
            $candidate = $prefix.substr($phone, -4).'_'.strtolower(bin2hex(random_bytes(3)));

            if (! User::query()->where('username', $candidate)->exists()) {
                return $candidate;
            }
        }

        // 8 次都撞上（小概率）→ 换更长的随机串
        return $prefix.substr($phone, -4).'_'.strtolower(bin2hex(random_bytes(6)));
    }
}
