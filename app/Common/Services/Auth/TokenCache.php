<?php

namespace App\Common\Services\Auth;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * **token 行缓存** —— 「读 token 不该每次都查库」；⚠️ **缓存的是原始行（attributes 数组），不是模型实例** —— 命中时重新 hydrated 一个**新实例**（与 {@see AccountCache} 同一口径），**有效性判定在缓存之外**（拿当前值判 `revoked_at` / `expires_at`）。
 * ⚠️ **写时失效**（模型 `saved` / `deleted`）→ **吊销立刻生效**；TTL 只兜**绕过模型的裸 SQL 写入**；**批量吊销要显式清缓存**（批量 `update()` 不触发模型事件）；**`touch()` 不清缓存**（只写审计列，清了等于缓存白做）。
 */
class TokenCache
{
    /**
     * TTL（秒）—— 出厂 60 秒，见 `config/app.php` 的 `cache_ttl.token`。
     * ⚠️ **只是兜底**：写时失效（模型 `saved` / `deleted`）才是主力。
     */
    public function ttl(): int
    {
        return (int) config('app.cache_ttl.token', 60);
    }

    /**
     * 取 token 行（原始 attributes 数组）；miss 时走 $loader（返回数组或 null）。
     *
     * ⚠️ **身份域进键** —— 同一个 token 明文在不同域各自成行（`sys_user_token.guard`）→ 不共用一格。
     *
     * @param  callable():?array  $loader
     */
    public function remember(string $modelClass, string $guard, string $tokenHash, callable $loader): ?array
    {
        $key = $this->key($modelClass, $guard, $tokenHash);

        try {
            $cached = Cache::get($key);
        } catch (\Throwable $e) {
            // cache 不可用（CI / fresh install）— 实时算
            return $loader();
        }

        if (is_array($cached)) {
            // ⚠️ 空数组 = 「没这枚 token」也要缓存 → 乱猜的 token 不会每请求都白查一次库
            return $cached === [] ? null : $cached;
        }

        $row = $loader();
        if (! is_array($row)) {
            $row = [];
        }

        try {
            Cache::put($key, $row, $this->ttl());
        } catch (\Throwable $e) {
        }

        return $row === [] ? null : $row;
    }

    /**
     * 取 token **模型实例** —— 命中缓存时用 `setRawAttributes()` 重新 hydrated 一个**新实例**。
     *
     * @param  callable():?Model  $loader
     */
    public function rememberModel(string $modelClass, string $guard, string $tokenHash, callable $loader): ?Model
    {
        $row = $this->remember($modelClass, $guard, $tokenHash, function () use ($loader) {
            $model = $loader();

            return $model instanceof Model ? $model->getAttributes() : null;
        });

        if ($row === null) {
            return null;
        }

        /** @var Model $model */
        $model = new $modelClass;
        $model->setRawAttributes($row, true);
        $model->exists = true;

        return $model;
    }

    /** 失效一枚 token（模型保存 / 删除后调）。 */
    public function forget(string $modelClass, string $guard, string $tokenHash): void
    {
        try {
            Cache::forget($this->key($modelClass, $guard, $tokenHash));
        } catch (\Throwable $e) {
            // cache 不可用 — 忽略
        }
    }

    /**
     * 写回一行（缓存里的副本替换成最新的 attributes）。
     * ⚠️ **给「只改了审计列」的写路径用**（{@see UserTokenService::touch()}）—— 那条路走批量 `update()`（不触发模型事件 → 缓存不失效），但**缓存里的副本必须跟上**；不走 `forget()`（那会让下一个请求回查一次库）。
     */
    public function put(string $modelClass, string $guard, string $tokenHash, array $row): void
    {
        $key = $this->key($modelClass, $guard, $tokenHash);

        try {
            Cache::put($key, $row, $this->ttl());
        } catch (\Throwable $e) {
            // cache 不可用 — 忽略（这一请求仍然拿到了数据）
        }
    }

    /**
     * 缓存键 —— **按表名 + 库标识 + 身份域 + token 哈希**。
     * 表名 / 库标识 → 与 {@see AccountCache} 同一口径；身份域 → 不同域的 token 互不串用；哈希本身再哈希一次 → 键里不出现可直接使用的凭据。
     */
    protected function key(string $modelClass, string $guard, string $tokenHash): string
    {
        /** @var Model $model */
        $model = new $modelClass;

        $table = $model->getTable();
        $db = $model->getConnection()->getName().'@'.$model->getConnection()->getDatabaseName();

        return 'auth:token:'.sha1($table.'|'.$db).':'.$guard.':'.sha1($tokenHash);
    }
}
