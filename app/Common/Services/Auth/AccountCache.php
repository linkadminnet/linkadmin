<?php

namespace App\Common\Services\Auth;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * **账号行缓存** —— 「读 admin / user 不该每次都查库」；⚠️ **缓存的是原始行（attributes 数组），不是模型实例** —— 命中时重新 hydrated 一个**新实例**，**写时失效**（模型 `saved` / `deleted`）→ 停用 / 改资料**下一个请求就生效**，TTL 只是**兜底**。
 * ⚠️ **一行 = 多个「槽位」（slot）** —— `id` 与模型自己声明的二级槽位列；写时失效时**所有槽位一起清**，**改绑**时连**旧值**那一格也清；**不缓存**登录路与 remember_token 的比对（判定在缓存之外做）。
 */
class AccountCache
{
    /**
     * 请求级 memo —— 缓存 key → 账号行（槽位化后的每一格各占一条）；⚠️ **为什么加这层** —— 共享缓存那层是跨进程的，每次 `rememberSlot()` 都要读一次文件 + unserialize 一整行账号（~0.025ms/次），且**缓存 key 还要现算**。
     *
     * @var array<string, array<string, mixed>>
     */
    protected array $memo = [];

    /**
     * TTL（秒）—— 出厂 60 秒，见 `config/app.php` 的 `cache_ttl.account`；⚠️ **只是兜底**：写时失效（模型 `saved` / `deleted`）才是主力。
     */
    public function ttl(): int
    {
        return (int) config('app.cache_ttl.account', 60);
    }

    /**
     * 取账号行（原始 attributes 数组）；miss 时走 $loader（返回数组或 null）。
     *
     * @param  callable():?array  $loader
     */
    protected function remember(string $modelClass, string $id, callable $loader): ?array
    {
        return $this->rememberSlot($modelClass, 'id', $id, $loader);
    }

    /**
     * 取账号行 —— 按**二级槽位**（列值）取，而不是按主键。
     * 例：`sys_admin` 按 `user_id` 取（前台用户 → 绑定的管理员）。
     *
     * @param  callable():?array  $loader
     */
    protected function rememberBy(string $modelClass, string $column, string $value, callable $loader): ?array
    {
        return $this->rememberSlot($modelClass, $column, $value, $loader);
    }

    /**
     * 取账号**模型实例** —— 命中缓存时用 `setRawAttributes()` 重新 hydrated 一个**新实例**；⚠️ 三端取身份都是「先拿到 id，再取账号行」→ 这一步统一走这里（session 端 provider / api 端 `UserTokenService::resolve()`）。
     *
     * @param  callable():?Model  $loader
     */
    public function rememberModel(string $modelClass, string $id, callable $loader): ?Model
    {
        return $this->hydrate($modelClass, $this->remember($modelClass, $id, fn () => $this->attributesOf($loader())));
    }

    /**
     * 取账号**模型实例** —— 按**二级槽位**取（见 {@see self::rememberBy()}）。
     *
     * @param  callable():?Model  $loader
     */
    public function rememberModelBy(string $modelClass, string $column, string $value, callable $loader): ?Model
    {
        return $this->hydrate($modelClass, $this->rememberBy($modelClass, $column, $value, fn () => $this->attributesOf($loader())));
    }

    /**
     * 失效一个账号的**所有槽位**（主键 + 二级槽位）—— 模型 `saved` / `deleted` 时调；⚠️ **改绑时必须连「旧值」那一格也清** —— `$row->getOriginal()` 在 `saved` 之后已被同步成新值，旧值由模型在 `saving` 阶段抓下来传进来。
     *
     * @param  array<string, mixed>  $aliasesWere  改绑前的二级槽位值（列名 => 旧值）
     */
    public function forgetModel(Model $row, array $aliasesWere = []): void
    {
        $class = $row::class;

        try {
            $idKey = $this->key($class, 'id', (string) $row->getKey());
            Cache::forget($idKey);
            unset($this->memo[$idKey]);

            foreach ($this->aliasColumns($row) as $column) {
                foreach ($this->slotValues($row, $column, $aliasesWere) as $value) {
                    $slotKey = $this->key($class, $column, $value);
                    Cache::forget($slotKey);
                    unset($this->memo[$slotKey]);
                }
            }
        } catch (\Throwable $e) {
            // cache 不可用 — 忽略
        }

        // ⚠️ **请求内的副本也要清** —— 否则写完账号，本请求内仍读到旧行（静默失效）。
    }

    /**
     * 一个槽位要清的值 = **当前值** + **改绑前的旧值**。
     *
     * @param  array<string, mixed>  $aliasesWere
     * @return array<int, string>
     */
    protected function slotValues(Model $row, string $column, array $aliasesWere): array
    {
        $values = [];

        foreach ([$row->getAttribute($column), $aliasesWere[$column] ?? null] as $value) {
            if ($value !== null && $value !== '') {
                $values[] = (string) $value;
            }
        }

        return array_values(array_unique($values));
    }

    /**
     * 模型的**二级槽位**列 —— 模型自己声明（`public static function accountCacheAliases(): array`）；⚠️ 没声明就没有二级槽位（只有 `id` 一格）。
     *
     * @return array<int, string>
     */
    protected function aliasColumns(Model $row): array
    {
        if (! method_exists($row, 'accountCacheAliases')) {
            return [];
        }

        return array_values(array_filter((array) $row::accountCacheAliases(), 'is_string'));
    }

    /**
     * 一个槽位的缓存读写（`id` 与二级槽位共用这一条链）。
     *
     * @param  callable():?array  $loader
     */
    protected function rememberSlot(string $modelClass, string $slot, string $value, callable $loader): ?array
    {
        $key = $this->key($modelClass, $slot, $value);

        // ⚠️ **请求级 memo** —— 命中共享缓存也要再读一次文件 + 反序列化。
        if (array_key_exists($key, $this->memo)) {
            return $this->memo[$key] === [] ? null : $this->memo[$key];
        }

        try {
            $cached = Cache::get($key);
        } catch (\Throwable $e) {
            // cache 不可用（CI / fresh install）— 实时算
            return $loader();
        }

        if (is_array($cached)) {
            // ⚠️ 空数组 = 「查无此人」也要缓存 → 已删除账号不会每请求都白查一次库
            $this->memo[$key] = $cached;

            return $cached === [] ? null : $cached;
        }

        $row = $loader();
        if (! is_array($row)) {
            $row = [];
        }

        try {
            Cache::put($key, $row, $this->ttl());
        } catch (\Throwable $e) {
            // cache 不可用 — 忽略（这一请求仍然拿到了数据）
        }

        $this->memo[$key] = $row;

        return $row === [] ? null : $row;
    }

    /** loader 的返回值 → 原始 attributes 数组。 */
    protected function attributesOf(?Model $model): ?array
    {
        return $model instanceof Model ? $model->getAttributes() : null;
    }

    /** 原始 attributes 数组 → 重新 hydrated 一个**新实例**。 */
    protected function hydrate(string $modelClass, ?array $row): ?Model
    {
        if ($row === null) {
            return null;
        }

        /** @var Model $model */
        $model = new $modelClass;
        $model->setRawAttributes($row, true);
        $model->exists = true;

        return $model;
    }

    /**
     * 缓存键 —— **按表名 + 库标识**，不按类名（`App\Admin\Models\Admin` 与 `App\Common\Models\Admin` 是**同一行** → 必须共用一个键）；带上库标识 → 不同库不会共用一份账号缓存；带上槽位 → 同一行的多个入口各占一格。
     */
    protected function key(string $modelClass, string $slot, string $value): string
    {
        /** @var Model $model */
        $model = new $modelClass;

        $table = $model->getTable();
        $db = $model->getConnection()->getName().'@'.$model->getConnection()->getDatabaseName();

        return 'auth:account:'.sha1($table.'|'.$db).':'.$slot.'='.$value;
    }
}
