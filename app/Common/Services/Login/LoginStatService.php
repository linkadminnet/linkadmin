<?php

namespace App\Common\Services\Login;

use App\Common\Models\AdminLoginStat;
use App\Common\Models\LoginIpStat;
use App\Common\Models\LoginLog;
use App\Common\Models\UserLoginStat;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 账号登录**尝试次数**统计；首次访问时从 `sys_login_log` **回填历史**（存量站点的老账号也有真实次数）。
 * ⚠️ **计数表原来零缓存**：一次成功登录要对**同一行** `sys_user_login_stat` 查 3 次 + 写 2 次 → 单次登录 12 条 SQL；⇒ **写侧合并成一条原子 UPDATE**（记录 +1 / 清零），**回填合并成一条条件聚合** → 同样的口径，SQL 少一半。
 */
class LoginStatService
{
    /** IP 计数行清理的「今天已清过」标记。 */
    private const IP_PRUNE_LOCK = 'login-ip-stats-prune:v1';

    /** IP 计数行保留多少小时（够覆盖任何小时窗口；其余删掉防表膨胀）。 */
    private const IP_KEEP_HOURS = 72;


    /**
     * 取某账号的登录**尝试**次数统计（含失败）。
     * @return array{hourly:int,daily:int,total:int}
     */
    public static function counts(int $userId): array
    {
        $empty = ['hourly' => 0, 'daily' => 0, 'total' => 0];

        if ($userId <= 0) {
            return $empty;
        }

        $row = self::row($userId);

        if ($row === null) {
            // 第一次见这个账号 → 从日志回填历史（之后就走计数表了）
            // ⚠️ **回填直接把它建出来的那一行交回来** —— 原来回填完再查一次（首次命中要查 3 次同一行）。
            $row = self::backfill($userId);

            if ($row === null) {
                return $empty;
            }
        }

        $now = time();
        $dayBucket = UserLoginStat::dayBucket($now);
        $hourBucket = UserLoginStat::hourBucket($now);

        return [
            // 桶对不上 = 跨天 / 跨小时了 → 该计数已归零
            'hourly' => ((int) $row->hourly_bucket === $hourBucket) ? (int) $row->hourly_count : 0,
            'daily' => ((int) $row->daily_bucket === $dayBucket) ? (int) $row->daily_count : 0,
            'total' => (int) $row->total_count,
        ];
    }

    /**
     * **登录成功 → 清零该账号的失败计数**（三个窗口全清）。
     * ⚠️ 计数口径 = **连续失败次数** —— 成功一次就归零；桶也一起刷成当前（否则后台看到的桶是旧的）。
     */
    public static function resetCounts(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }

        try {
            $now = time();

            // ⚠️ **一条 UPDATE 清零**（原来要先 SELECT 再 save = 2 次往返）—— 行不存在时影响 0 行，效果与「读不到就跳过」一致。
            UserLoginStat::query()
                ->where('user_id', $userId)
                ->update([
                    'total_count' => 0,
                    'daily_count' => 0,
                    'daily_bucket' => UserLoginStat::dayBucket($now),
                    'hourly_count' => 0,
                    'hourly_bucket' => UserLoginStat::hourBucket($now),
                    'updated_at' => now(),
                ]);

        } catch (\Throwable $e) {
            // ⚠️ 清零失败**不许影响登录** —— 顶多下次还会被计数挡一次
            Log::channel('stack')->warning('login stat reset failed: '.$e->getMessage());
        }
    }

    /**
     * 记一次**登录尝试** → 计数 +1（不论成功还是失败）。
     * ⚠️ 调用顺序：**先调这里，再写 `sys_login_log`** —— 首次要先从日志回填历史，日志先写会被回填算进去再 +1；**成功登录走 {@see resetCounts()}**（清零），成功的尝试不占额度。
     */
    public static function recordLogin(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }

        try {
            $now = time();
            $dayBucket = UserLoginStat::dayBucket($now);
            $hourBucket = UserLoginStat::hourBucket($now);

            DB::transaction(function () use ($userId, $dayBucket, $hourBucket) {
                // ⚠️ **一条原子 UPDATE 加一**（原来 SELECT ... FOR UPDATE + save = 2 次往返）—— 桶对不上就归零重算，交给 SQL 里的 CASE 表达。
                $affected = self::bumpUserRow($userId, $dayBucket, $hourBucket);

                if ($affected === 0) {
                    // 首次：先从日志回填历史（**此刻日志还没写本次** → 回填不含本次），再 +1
                    if (self::backfill($userId, $now) !== null) {
                        self::bumpUserRow($userId, $dayBucket, $hourBucket);
                    }
                }
            });

        } catch (\Throwable $e) {
            // ⚠️ 计数失败**不许影响登录** —— 登录本身已经成功了（或本来就该失败）
            Log::channel('stack')->warning('login stat record failed: '.$e->getMessage());
        }
    }

    /**
     * 管理员**改写**统计值（后台「用户管理 → 编辑用户」）。
     * ⚠️ 计数 = 登录**尝试**次数（成功 + 失败）—— 改小它等于把之前的尝试记录抹掉。
     *
     * @param  array<string, int>  $values  列名 → 值（只写传进来的列）
     */
    public static function setCounts(int $userId, array $values): void
    {
        if ($userId <= 0) {
            return;
        }

        $now = time();
        $attrs = [];

        foreach (['total_count', 'daily_count', 'hourly_count'] as $col) {
            if (array_key_exists($col, $values)) {
                $attrs[$col] = max(0, (int) $values[$col]);
            }
        }

        if ($attrs === []) {
            return;
        }

        $row = self::row($userId);

        if ($row !== null) {
            // ⚠️ **改了哪个窗口，就把这个窗口的时间桶刷成当前** —— 桶对不上时 `counts()` 按 0 算，管理员改的数会**静默不生效**；只刷**被改的那个**窗口。
            if (array_key_exists('daily_count', $attrs)) {
                $attrs['daily_bucket'] = UserLoginStat::dayBucket($now);
            }
            if (array_key_exists('hourly_count', $attrs)) {
                $attrs['hourly_bucket'] = UserLoginStat::hourBucket($now);
            }

            $row->forceFill($attrs + ['updated_at' => now()])->save();


            return;
        }

        UserLoginStat::query()->create([
            'user_id' => $userId,
            'total_count' => $attrs['total_count'] ?? 0,
            'daily_count' => $attrs['daily_count'] ?? 0,
            'daily_bucket' => UserLoginStat::dayBucket($now),
            'hourly_count' => $attrs['hourly_count'] ?? 0,
            'hourly_bucket' => UserLoginStat::hourBucket($now),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * 计数行加一（**一条原子 UPDATE**）。
     * ⚠️ **桶对不上就归零重算**（原来是在 PHP 里判桶再写绝对值；这里交给 SQL 的 CASE）；**不需要先读行** —— 单条 UPDATE 本身就带行锁。
     *
     * @return int 影响行数（0 = 该账号还没有计数行）
     */
    protected static function bumpUserRow(int $userId, int $dayBucket, int $hourBucket): int
    {
        // ⚠️ **桶值直接内联**（不是绑定）—— `DB::raw()` 只收一个表达式，多的绑定会被**静默丢弃** → SQL 里留着 `?` 却没有绑定 → 计数根本没加。
        return UserLoginStat::query()
            ->where('user_id', $userId)
            ->update([
                'total_count' => DB::raw('total_count + 1'),
                'daily_count' => DB::raw("CASE WHEN daily_bucket = {$dayBucket} THEN daily_count + 1 ELSE 1 END"),
                'daily_bucket' => $dayBucket,
                'hourly_count' => DB::raw("CASE WHEN hourly_bucket = {$hourBucket} THEN hourly_count + 1 ELSE 1 END"),
                'hourly_bucket' => $hourBucket,
                'updated_at' => now(),
            ]);
    }

    /**
     * 首次回填：从 `sys_login_log` 算历史**失败**次数。
     * ⚠️ **只数失败**（`status = 0`）—— 计数口径是「连续失败次数」。
     *
     * @return UserLoginStat|null 回填后的行（失败返 null）
     */
    protected static function backfill(int $userId, ?int $now = null): ?UserLoginStat
    {
        $now ??= time();

        try {
            $dayStart = now()->startOfDay();

            // ⚠️ **一条条件聚合算三个窗口**（原来 3 条 COUNT 把同一份数据扫 3 遍）
            $agg = LoginLog::query()
                ->where('account_type', LoginLog::ACCOUNT_USER)
                ->where('account_id', $userId)
                ->where('status', 0)
                ->selectRaw('COUNT(*) AS total')
                ->selectRaw('SUM(created_at >= ?) AS daily', [$dayStart])
                ->selectRaw('SUM(created_at >= ?) AS hourly', [now()->subHour()])
                ->first();

            $total = (int) ($agg->total ?? 0);
            $daily = (int) ($agg->daily ?? 0);
            $hourly = (int) ($agg->hourly ?? 0);

            $row = UserLoginStat::query()->where('user_id', $userId)->first();

            if ($row !== null) {
                $row->forceFill([
                    'total_count' => $total,
                    'daily_count' => $daily,
                    'daily_bucket' => UserLoginStat::dayBucket($now),
                    'hourly_count' => $hourly,
                    'hourly_bucket' => UserLoginStat::hourBucket($now),
                    'updated_at' => now(),
                ])->save();

                return $row;
            }

            return UserLoginStat::query()->create([
                'user_id' => $userId,
                'total_count' => $total,
                'daily_count' => $daily,
                'daily_bucket' => UserLoginStat::dayBucket($now),
                'hourly_count' => $hourly,
                'hourly_bucket' => UserLoginStat::hourBucket($now),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::channel('stack')->warning('login stat backfill failed: '.$e->getMessage());

            return null;
        }
    }

    // 管理员侧 —— 独立一张统计表，id 空间与前台用户不共

    /**
     * 取某个**管理员**的登录尝试次数统计（含失败）。
     * @return array{hourly:int,daily:int,total:int}
     */
    public static function adminCounts(int $adminId): array
    {
        $empty = ['hourly' => 0, 'daily' => 0, 'total' => 0];

        if ($adminId <= 0) {
            return $empty;
        }

        $row = self::adminRow($adminId);

        if ($row === null) {
            // 第一次见这个管理员 → 从日志回填历史（之后就走计数表了）
            self::adminBackfill($adminId);
            $row = self::adminRow($adminId);

            if ($row === null) {
                return $empty;
            }
        }

        $now = time();
        $dayBucket = AdminLoginStat::dayBucket($now);
        $hourBucket = AdminLoginStat::hourBucket($now);

        return [
            // 桶对不上 = 跨天 / 跨小时了 → 该计数已归零
            'hourly' => ((int) $row->hourly_bucket === $hourBucket) ? (int) $row->hourly_count : 0,
            'daily' => ((int) $row->daily_bucket === $dayBucket) ? (int) $row->daily_count : 0,
            'total' => (int) $row->total_count,
        ];
    }

    /**
     * **管理员登录成功 → 清零该账号的失败计数**（三个窗口全清）。
     * @see resetCounts()  前台用户侧的同一个口径
     */
    public static function resetAdminCounts(int $adminId): void
    {
        if ($adminId <= 0) {
            return;
        }

        try {
            $now = time();

            AdminLoginStat::query()
                ->where('admin_id', $adminId)
                ->update([
                    'total_count' => 0,
                    'daily_count' => 0,
                    'daily_bucket' => AdminLoginStat::dayBucket($now),
                    'hourly_count' => 0,
                    'hourly_bucket' => AdminLoginStat::hourBucket($now),
                    'updated_at' => now(),
                ]);

        } catch (\Throwable $e) {
            // ⚠️ 清零失败**不许影响登录**
            Log::channel('stack')->warning('admin login stat reset failed: '.$e->getMessage());
        }
    }

    /**
     * 记一次管理员**登录尝试** → 计数 +1（不论成功还是失败）。
     * ⚠️ 调用顺序：**先调这里，再写 `sys_login_log`**；**成功登录走 {@see resetAdminCounts()}**（清零），成功的尝试不占额度。
     */
    public static function recordAdminLogin(int $adminId): void
    {
        if ($adminId <= 0) {
            return;
        }

        try {
            $now = time();
            $dayBucket = AdminLoginStat::dayBucket($now);
            $hourBucket = AdminLoginStat::hourBucket($now);

            DB::transaction(function () use ($adminId, $dayBucket, $hourBucket) {
                $affected = self::bumpAdminRow($adminId, $dayBucket, $hourBucket);

                if ($affected === 0) {
                    if (self::adminBackfill($adminId, $now) !== null) {
                        self::bumpAdminRow($adminId, $dayBucket, $hourBucket);
                    }
                }
            });

        } catch (\Throwable $e) {
            // ⚠️ 计数失败**不许影响登录**
            Log::channel('stack')->warning('admin login stat record failed: '.$e->getMessage());
        }
    }

    /**
     * 管理员**改写**统计值（后台「管理员管理 → 编辑管理员」）。
     * @param  array<string, int>  $values  列名 → 值（只写传进来的列）
     */
    public static function setAdminCounts(int $adminId, array $values): void
    {
        if ($adminId <= 0) {
            return;
        }

        $now = time();
        $attrs = [];

        foreach (['total_count', 'daily_count', 'hourly_count'] as $col) {
            if (array_key_exists($col, $values)) {
                $attrs[$col] = max(0, (int) $values[$col]);
            }
        }

        if ($attrs === []) {
            return;
        }

        $row = self::adminRow($adminId);

        if ($row !== null) {
            // ⚠️ **改了哪个窗口，就把这个窗口的时间桶刷成当前** —— 否则改的值读出来是 0。
            if (array_key_exists('daily_count', $attrs)) {
                $attrs['daily_bucket'] = AdminLoginStat::dayBucket($now);
            }
            if (array_key_exists('hourly_count', $attrs)) {
                $attrs['hourly_bucket'] = AdminLoginStat::hourBucket($now);
            }

            $row->forceFill($attrs + ['updated_at' => now()])->save();


            return;
        }

        AdminLoginStat::query()->create([
            'admin_id' => $adminId,
            'total_count' => $attrs['total_count'] ?? 0,
            'daily_count' => $attrs['daily_count'] ?? 0,
            'daily_bucket' => AdminLoginStat::dayBucket($now),
            'hourly_count' => $attrs['hourly_count'] ?? 0,
            'hourly_bucket' => AdminLoginStat::hourBucket($now),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** 管理员计数行加一（一条原子 UPDATE；返回影响行数）。 */
    protected static function bumpAdminRow(int $adminId, int $dayBucket, int $hourBucket): int
    {
        // ⚠️ 桶值内联（理由同 {@see bumpUserRow()}）—— `DB::raw()` 的绑定会被静默丢弃。
        return AdminLoginStat::query()
            ->where('admin_id', $adminId)
            ->update([
                'total_count' => DB::raw('total_count + 1'),
                'daily_count' => DB::raw("CASE WHEN daily_bucket = {$dayBucket} THEN daily_count + 1 ELSE 1 END"),
                'daily_bucket' => $dayBucket,
                'hourly_count' => DB::raw("CASE WHEN hourly_bucket = {$hourBucket} THEN hourly_count + 1 ELSE 1 END"),
                'hourly_bucket' => $hourBucket,
                'updated_at' => now(),
            ]);
    }

    /** 管理员首次回填：从 `sys_login_log`（`account_type = admin`）算历史尝试次数。 */
    protected static function adminBackfill(int $adminId, ?int $now = null): ?AdminLoginStat
    {
        $now ??= time();

        try {
            $dayStart = now()->startOfDay();

            // ⚠️ **一条条件聚合算三个窗口**（原来 3 条 COUNT）
            $agg = LoginLog::query()
                ->where('account_type', LoginLog::ACCOUNT_ADMIN)
                ->where('account_id', $adminId)
                ->where('status', 0)
                ->selectRaw('COUNT(*) AS total')
                ->selectRaw('SUM(created_at >= ?) AS daily', [$dayStart])
                ->selectRaw('SUM(created_at >= ?) AS hourly', [now()->subHour()])
                ->first();

            $total = (int) ($agg->total ?? 0);
            $daily = (int) ($agg->daily ?? 0);
            $hourly = (int) ($agg->hourly ?? 0);

            $row = AdminLoginStat::query()->where('admin_id', $adminId)->first();

            if ($row !== null) {
                $row->forceFill([
                    'total_count' => $total,
                    'daily_count' => $daily,
                    'daily_bucket' => AdminLoginStat::dayBucket($now),
                    'hourly_count' => $hourly,
                    'hourly_bucket' => AdminLoginStat::hourBucket($now),
                    'updated_at' => now(),
                ])->save();

                return $row;
            }

            return AdminLoginStat::query()->create([
                'admin_id' => $adminId,
                'total_count' => $total,
                'daily_count' => $daily,
                'daily_bucket' => AdminLoginStat::dayBucket($now),
                'hourly_count' => $hourly,
                'hourly_bucket' => AdminLoginStat::hourBucket($now),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::channel('stack')->warning('admin login stat backfill failed: '.$e->getMessage());

            return null;
        }
    }

    /** 某管理员的计数行（读不到就 null）。 */
    protected static function adminRow(int $adminId): ?AdminLoginStat
    {
        try {
            return AdminLoginStat::query()->where('admin_id', $adminId)->first();
        } catch (\Throwable $e) {
            Log::channel('stack')->warning('admin login stat row unavailable: '.$e->getMessage());

            return null;
        }
    }

    /**
     * 取某个来源 IP 的**登录尝试次数**统计。
     * @return array{hourly:int}
     */
    public static function ipCounts(string $ip): array
    {
        $ip = trim($ip);

        if ($ip === '') {
            return ['hourly' => 0];
        }

        try {
            $row = LoginIpStat::query()->where('ip', $ip)->first();

            if ($row === null) {
                return ['hourly' => 0];
            }

            // 桶对不上 = 跨小时了 → 计数已归零
            return ['hourly' => ((int) $row->hourly_bucket === LoginIpStat::hourBucket())
                ? (int) $row->hourly_count
                : 0];
        } catch (\Throwable $e) {
            Log::channel('stack')->warning('login ip stat read failed: '.$e->getMessage());

            return ['hourly' => 0];
        }
    }

    /**
     * 记一次**来源 IP 的登录尝试** → 计数 +1（成功失败都计）。
     * ⚠️ 计数失败**不许影响登录**。
     */
    public static function recordIpAttempt(string $ip): void
    {
        $ip = trim($ip);

        if ($ip === '') {
            return;
        }

        try {
            $now = time();
            $hourBucket = LoginIpStat::hourBucket($now);

            DB::transaction(function () use ($ip, $hourBucket) {
                // ⚠️ **一条原子 UPDATE 加一**（原来 SELECT ... FOR UPDATE + save = 2 次往返）
                $affected = LoginIpStat::query()
                    ->where('ip', $ip)
                    ->update([
                        // ⚠️ 桶值内联（理由同 {@see bumpUserRow()}）—— `DB::raw()` 的绑定会被静默丢弃。
                        'hourly_count' => DB::raw("CASE WHEN hourly_bucket = {$hourBucket} THEN hourly_count + 1 ELSE 1 END"),
                        'hourly_bucket' => $hourBucket,
                        'updated_at' => now(),
                    ]);

                if ($affected === 0) {
                    LoginIpStat::query()->create([
                        'ip' => $ip,
                        'hourly_count' => 1,
                        'hourly_bucket' => $hourBucket,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });


            self::pruneIpStats();
        } catch (\Throwable $e) {
            Log::channel('stack')->warning('login ip stat record failed: '.$e->getMessage());
        }
    }

    /**
     * 清理**过期**的 IP 计数行（跨小时且很久没用过的）。
     * ⚠️ **最多一天一次** —— 否则每次登录都跑一次 DELETE 太重。
     */
    public static function pruneIpStats(): void
    {
        if (! Cache::add(self::IP_PRUNE_LOCK, 1, 86400)) {
            return;   // 今天已经清过了
        }

        try {
            $deadline = LoginIpStat::hourBucket() - self::IP_KEEP_HOURS;

            LoginIpStat::query()->where('hourly_bucket', '<', $deadline)->delete();
        } catch (\Throwable $e) {
            Log::channel('stack')->warning('login ip stat prune failed: '.$e->getMessage());
        }
    }

    /** 某用户的计数行（读不到就 null）。 */
    protected static function row(int $userId): ?UserLoginStat
    {
        try {
            return UserLoginStat::query()->where('user_id', $userId)->first();
        } catch (\Throwable $e) {
            Log::channel('stack')->warning('login stat row unavailable: '.$e->getMessage());

            return null;
        }
    }
}
