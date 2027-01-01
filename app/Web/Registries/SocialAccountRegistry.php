<?php

namespace App\Web\Registries;

use App\Common\Models\User;
use App\Web\Contracts\SocialAccount;

/** 第三方账号注册表 —— 收集插件注册的社交账号，按场景输出；⚠️ 与 AuthMethodRegistry 的区别：这里登记第三方账号（含绑定状态），那边登记登录 / 注册的认证方式。 */
final class SocialAccountRegistry
{
    /** @var array<string, SocialAccount> key => account */
    private array $accounts = [];

    /** 注册一个第三方账号（同 key 二次注册 = 覆盖，upgrade-friendly）。 */
    public function register(SocialAccount $account): void
    {
        $this->accounts[$account->key()] = $account;
    }

    /** 当前可用的账号（登录页图标行用）；⚠️ available() 在这里（渲染期）求值 —— boot 期求值会踩插件加载顺序坑。 */
    public function available(): array
    {
        return array_filter(
            $this->accounts,
            static fn (SocialAccount $account): bool => $account->available(),
        );
    }

    /**
     * 当前用户的绑定状态 → `key => ['account' => SocialAccount, 'bound' => ?string]`；⚠️ **只返回「当前可用」的账号**（与 available() 同口径）—— 否则账户设置页会出现「点不动的微信图标」。
     *
     * @return array<string, array{account: SocialAccount, bound: ?string}>
     */
    public function bindings(User $user): array
    {
        $out = [];

        foreach ($this->accounts as $key => $account) {
            if (! $account->available()) {
                continue;
            }

            try {
                $bound = $account->bound($user);
            } catch (\Throwable $e) {
                // 单个 provider 的查询失败 → 跳过它，不让整页挂掉
                continue;
            }

            $out[$key] = ['account' => $account, 'bound' => $bound];
        }

        return $out;
    }
}
