<?php

namespace App\Common\Services\Config;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * 整表快照 —— 「共享缓存（按库分桶 + TTL）+ 请求级 memo」这套机制的**唯一实现**（系统设置 / 插件配置共用）。⚠️ **不做进程级（static）memo** —— 长驻进程会吃不掉跨进程失效；实例属性挂在容器单例的 Reader 上 ⇒ 天然是**请求级**的；**两边必须保留的差异由构造参数表达** —— `$fetch`（回源的列集 / **排序** / 返回形状：丢排序 = 静默取值漂移）与 `$valid`（缓存命中的形状守卫）。
 */
final class TableSnapshot
{
    /** 请求级 memo —— null = 还没取过（空数组是合法值，不能拿它当「没取过」）。 */
    private ?array $memo = null;

    /** memo 所属的**库名** —— 变了就作废（换库了）。 */
    private string $memoBucket = '';

    /**
     * @param  string  $prefix  共享缓存键前缀（按库分桶在内部拼）
     * @param  int  $ttl  共享缓存 TTL（秒）
     * @param  Closure(): array  $fetch  回源读整表（各自的排序 / 列集 / 返回形状）
     * @param  (Closure(mixed): bool)|null  $valid  缓存命中的形状守卫；null = 只要求是数组
     */
    public function __construct(
        private readonly string $prefix,
        private readonly int $ttl,
        private readonly Closure $fetch,
        private readonly ?Closure $valid = null,
    ) {}

    /**
     * 共享缓存读法 —— miss 就回源并写回；**不做任何进程内 memo**。
     *
     * @return array<string, mixed>
     */
    public function shared(): array
    {
        try {
            $snap = Cache::get($this->cacheKey());
        } catch (\Throwable) {
            $snap = null;   // 缓存后端未就绪（全新安装）
        }

        if (! is_array($snap) || ($this->valid !== null && ! ($this->valid)($snap))) {
            $snap = ($this->fetch)();

            try {
                Cache::put($this->cacheKey(), $snap, $this->ttl);
            } catch (\Throwable) {
                // 缓存不可用 — 下次请求重查
            }
        }

        return $snap;
    }

    /**
     * 请求级 memo —— **一次请求内只读一次共享缓存**；换了库就作废重来。
     *
     * @return array<string, mixed>
     */
    public function memo(): array
    {
        $bucket = $this->bucket();

        // ⚠️ **换了库 → 上一份快照不是这个库的数据** → 作废重来（否则读到别的库的值）。
        if ($this->memo !== null && $this->memoBucket !== $bucket) {
            $this->memo = null;
        }

        $this->memoBucket = $bucket;

        return $this->memo ??= $this->shared();
    }

    /** 作废请求内的 memo —— **写侧调**（否则写完库，同请求内仍读到旧值 = 静默失效）。 */
    public function forgetMemo(): void
    {
        $this->memo = null;
    }

    /** 作废共享缓存 —— **写侧调**（谁写谁作废 → 所有进程下一次读即见新值）；缓存后端未就绪不抛。 */
    public function forgetShared(): void
    {
        try {
            Cache::forget($this->cacheKey());
        } catch (\Throwable) {
            // 缓存后端未就绪（全新安装）
        }
    }

    /** 共享缓存键 —— **按库分桶**（file 缓存目录全机共享，不分桶时切库会读到另一个库的值）。 */
    public function cacheKey(): string
    {
        $db = $this->bucket();

        return $this->prefix.':'.($db !== '' ? md5($db) : 'default');
    }

    /** 当前库的**分桶标识** —— 判据 = **库名**（不是连接名：连接名可以不变而库换了）。 */
    private function bucket(): string
    {
        $default = (string) config('database.default', '');

        return (string) config('database.connections.'.$default.'.database', '');
    }
}
