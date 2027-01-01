<?php

namespace App\Common\Drivers;

use App\Common\Services\Auth\AccountCache;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * **停用即登出**的用户 provider —— 在 Laravel 的 eloquent provider 上加一道「账号是否启用」的闸。
 * ⚠️ provider driver 名 = 类名砍掉 `UserProvider`（本类 → `guard`），与 `config/auth.php` 的 `guards` 段（认证策略）不是一回事；只过滤 retrieveById / retrieveByToken 两条「凭据找回」路，retrieveByCredentials 不过滤 → 停用账号登录仍报「账号已被禁用」；落在 provider 而非中间件（中间件顺序不可靠），两条路都走 {@see AccountCache}。
 */
class GuardUserProvider extends EloquentUserProvider
{
    /**
     * 登录态 —— 停用账号 = 取不到人 = 当作没登录。
     * ⚠️ 走缓存（原始行 → 重新 hydrated 一个新实例）→ 同一请求内不会拿到「别人改了一半」的模型。
     */
    public function retrieveById($identifier)
    {
        $model = app(AccountCache::class)->rememberModel($this->model, (string) $identifier, function () use ($identifier) {
            return parent::retrieveById($identifier);
        });

        if (! $model instanceof Authenticatable) {
            return null;
        }

        return $this->isActive($model) ? $model : null;
    }

    /**
     * 「记住我」的 recaller cookie —— 同样只认启用账号（否则停用后记忆 cookie 还能把人拉回来）。
     * ⚠️ 按 id 取行走缓存；token 比对必须在缓存之外做，否则「token 不匹配」会被当成「查无此人」一起缓存掉（一次误判 = 这个 id 后面全登不进来）；实时性靠写时失效兜住。
     */
    public function retrieveByToken($identifier, #[\SensitiveParameter] $token)
    {
        if (empty($identifier) || empty($token)) {
            return null;
        }

        $model = app(AccountCache::class)->rememberModel($this->model, (string) $identifier, function () use ($identifier) {
            $m = $this->createModel();

            return $this->newModelQuery($m)->where($m->getAuthIdentifierName(), $identifier)->first();
        });

        if (! $model instanceof Authenticatable) {
            return null;
        }

        // ⚠️ 比对在缓存之外（Laravel 原生口径：hash_equals）
        $rememberToken = $model->getRememberToken();
        if (! $rememberToken || ! hash_equals($rememberToken, $token)) {
            return null;
        }

        return $this->isActive($model) ? $model : null;
    }

    /**
     * 账号是否启用 —— `Admin` / `User` 都有 `isActive()`。
     * ⚠️ 没有这个方法的（插件自建的账号体系）→ 一律视为启用（不替插件做决定）。
     */
    protected function isActive(?Authenticatable $user): bool
    {
        if ($user === null) {
            return false;
        }

        return ! method_exists($user, 'isActive') || $user->isActive();
    }
}
