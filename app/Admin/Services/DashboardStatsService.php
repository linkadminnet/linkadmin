<?php

namespace App\Admin\Services;

use App\Common\Models\Admin;
use App\Common\Models\AdminRoleAssign;
use App\Common\Models\LoginLog;
use App\Common\Models\User;
use App\Common\Models\UserGroup;
use App\Common\Support\Rbac\RbacEngine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/** 后台仪表盘统计聚合（框架域 · 只读）—— 【口径】只查**框架自己的表**（`sys_user` / `sys_admin_role` / `sys_admin_rule` 等）。 */
class DashboardStatsService
{
    /** `sys_addon.status`：已安装未启用。 */
    private const ADDON_INSTALLED = 0;

    /** `sys_addon.status`：已启用。 */
    private const ADDON_ENABLED = 1;

    /** `sys_addon.status`：已停用。 */
    private const ADDON_DISABLED = 2;

    /** 注册用户数图表的**可选**天数（白名单 —— 别的值回落默认）。 */
    public const CHART_RANGES = [7, 30];

    /** 注册用户数图表的默认天数（近 7 天）。 */
    public const DEFAULT_CHART_DAYS = 7;

    /** 图表一次查**最宽**的区间（30 天）—— 窄区间是它的切片 → 只查一次库。 */
    public const CHART_MAX_DAYS = 30;

    /** 「月」口径 = 最近 30 天（**滚动窗口**，与「七日」口径保持一致）。 */
    public const MONTH_DAYS = 30;

    /**
     * 饼图分类色的**固定顺序**（色相名）—— 前端按名字取亮/暗两档 hex；⚠️ **固定顺序，绝不循环**：分类色用完就把其余并进「其他」；相邻两色都过了 CVD 校验（相邻最差 ΔE 21.2 protan / 34.4 正常视觉）。
     */
    public const PIE_COLORS = ['emerald', 'purple', 'amber', 'blue', 'rose', 'sky'];

    /**
     * 饼图里的**两个上下文灰** —— 不给分类用：`slate` = 未分组 / 保密 · `slate-dark` = 其他（合并出来的零头）；⚠️ 两灰之间 ΔE 15.6（可分）；**不进分类色序**（灰不是色相，是上下文）。
     */
    public const PIE_NEUTRAL = ['ungrouped' => 'slate', 'other' => 'slate-dark'];

    /** 用户组饼图只画**前 N 名**，其余合并成「其他」。 */
    public const PIE_TOP_N = 6;

    /**
     * 本次渲染内的统计**记忆化** —— `addonCounts()` / `windowCounts()` 在一次渲染里各被调不止一次，避免同一查询跑两遍。
     *
     * @var array<string,mixed>
     */
    private array $memo = [];

    /**
     * 仪表盘顶部 4 张统计卡。⚠️ 顺序：**总用户数 → 管理员数 → 插件总数 → 附件总数**；三张计数卡的角标统一是「近一月新增」（**滚动 30 天**，祖母绿字）—— 与右侧「月新增」面板同口径；插件卡是另一类信息（待启用数 · 琥珀字）。
     *
     * @return array<int, array{key:string,label:string,value:int,icon:string,badge:array{text:string,tone:string}}>
     */
    public function cards(): array
    {
        $addons = $this->addonCounts();
        $monthStart = $this->lastMonthStart();
        $users = $this->windowCounts('sys_user');
        $attachments = $this->windowCounts('sys_attachment');
        $newBadge = fn (int $count) => [
            'text' => __('admin.dashboard.count_new_last_month', ['count' => $count]),
            'tone' => 'emerald',
        ];

        return [
            [
                'key' => 'users',
                'label' => __('admin.dashboard.total_users'),
                'value' => $users['total'],
                'icon' => 'ti ti-users',
                'url' => $this->url('admin.user.index'),
                'title' => __('common.dashboard.user_management'),
                'badge' => $newBadge($users['month']),
            ],
            [
                'key' => 'admins',
                'label' => __('admin.dashboard.admin_users'),
                'value' => $this->countAdmins(),
                'icon' => 'ti ti-shield-check',
                'url' => $this->url('admin.admin.index'),
                'title' => __('common.administrator.administrator'),
                'badge' => $newBadge($this->countAdminsCreatedSince($monthStart)),
            ],
            [
                'key' => 'addons',
                'label' => __('admin.dashboard.total_plugins'),
                'value' => $addons['total'],
                'icon' => 'ti ti-cube',
                'url' => $this->url('admin.marketplace.market.public'),
                'title' => __('common.marketplace.plugin_management'),
                'badge' => $addons['installed'] > 0
                    ? ['text' => __('admin.dashboard.count_waiting_enabled', ['count' => $addons['installed']]), 'tone' => 'amber']
                    : ['text' => __('admin.dashboard.all_enabled'), 'tone' => 'emerald'],
            ],
            [
                'key' => 'attachments',
                'label' => __('admin.dashboard.total_attachments'),
                'value' => $attachments['total'],
                'icon' => 'ti ti-photo',
                'url' => $this->url('admin.media.index'),
                'title' => __('common.common.media_library'),
                'badge' => $newBadge($attachments['month']),
            ],
        ];
    }

    /**
     * 用户活跃度 6 项统计（图表右侧面板）——「注册 / 新增」= `sys_user` 里新建的账号（按 created_at 落窗）。
     *
     * @return array<int, array{key:string,label:string,value:int,icon:string,tone:string}>
     */
    public function userStats(): array
    {
        $users = $this->windowCounts('sys_user');
        // ⚠️ **活跃用户的两个窗口一次算完** —— 原来 6 日窗 / 30 日窗各跑一次**完全相同**的 SQL，且把去重账号 id 全拉进 PHP 再 count
        $active = $this->activeUsersSince($this->dayStart(6), $this->dayStart(self::MONTH_DAYS - 1));

        return [
            [
                'key' => 'today_registered',
                'label' => __('admin.dashboard.registered_today'),
                'value' => $users['today'],
                'icon' => 'ti ti-user-plus',
                'tone' => 'blue',
            ],
            [
                'key' => 'today_login',
                'label' => __('admin.dashboard.signed_today'),
                'value' => $this->countLoginsBetween($this->dayStart(0), time() + 1),
                'icon' => 'ti ti-login',
                'tone' => 'emerald',
            ],
            [
                'key' => 'week_new',
                'label' => __('admin.dashboard.new_last_7_days'),
                'value' => $users['week'],
                'icon' => 'ti ti-calendar',
                'tone' => 'amber',
            ],
            [
                'key' => 'month_new',
                'label' => __('admin.dashboard.new_last_30_days'),
                'value' => $users['month'],
                'icon' => 'ti ti-calendar-check',
                'tone' => 'purple',
            ],
            [
                'key' => 'week_active',
                'label' => __('admin.dashboard.active_last_7_days'),
                'value' => $active['week'],
                'icon' => 'ti ti-user-check',
                'tone' => 'emerald',
            ],
            [
                'key' => 'month_active',
                'label' => __('admin.dashboard.active_last_30_days'),
                'value' => $active['month'],
                'icon' => 'ti ti-chart-line',
                'tone' => 'rose',
            ],
        ];
    }

    /**
     * 注册用户数图表的数据 —— **一次查询**给两个区间（7 天 / 30 天）；⚠️ 7 天 = 30 天的最后 7 个点 → 窄区间**不用再查一次库**；说明文案（区间 + 合计）在服务端拼好 → 前端 JS 不用做 i18n。
     *
     * @return array<int, array{labels:array<int,string>,counts:array<int,int>,total:int,desc:string}>
     */
    public function registrationSeries(): array
    {
        $full = $this->registrationTrend(self::CHART_MAX_DAYS);

        $out = [];
        foreach (self::CHART_RANGES as $days) {
            $counts = array_slice($full['counts'], -$days);
            $total = array_sum($counts);
            $out[$days] = [
                'labels' => array_slice($full['labels'], -$days),
                'counts' => $counts,
                'total' => $total,
                'desc' => __('admin.dashboard.total_new_registrations_last_days_days', [
                    'days' => $days,
                    'total' => $total,
                ]),
            ];
        }

        return $out;
    }

    /**
     * 注册用户数图表（**折线图**的数据源）—— 每日新增注册用户。
     *
     * @param  int  $days  天数（白名单 `CHART_RANGES`，别的值回落默认 7 天）
     * @return array{days:int,labels:array<int,string>,counts:array<int,int>,max:int,total:int}
     */
    public function registrationTrend(int $days = self::DEFAULT_CHART_DAYS): array
    {
        $days = in_array($days, self::CHART_RANGES, true) ? $days : self::DEFAULT_CHART_DAYS;

        $labels = [];
        $counts = [];

        $buckets = $this->dailyUserCounts($days);

        for ($i = $days - 1; $i >= 0; $i--) {
            $start = $this->dayStart($i);

            $labels[] = date('m-d', $start);
            $counts[] = $buckets[date('Y-m-d', $start)] ?? 0;
        }

        return [
            'days' => $days,
            'labels' => $labels,
            'counts' => $counts,
            'max' => max(1, max($counts)),
            'total' => array_sum($counts),
        ];
    }

    /**
     * 最近 N 天每天的新增注册用户数。⚠️ `created_at` 是 **datetime**（存的就是应用本地时间）→ `DATE()` 取的就是本地日期，不受 MySQL 会话时区影响。
     *
     * @return array<string,int> 'Y-m-d' => 当天新增数
     */
    private function dailyUserCounts(int $days): array
    {
        $from = $this->dayStart($days - 1);
        $to = $this->dayStart(-1);

        try {
            $rows = User::query()
                ->where('created_at', '>=', self::ts($from))
                ->where('created_at', '<', self::ts($to))
                ->selectRaw('DATE(created_at) AS d, COUNT(*) AS c')
                ->groupBy('d')
                ->get();
        } catch (\Throwable $e) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->d] = (int) $row->c;
        }

        return $out;
    }

    /**
     * 待办事项（右侧栏）—— 每条都要能点进去处理。
     *
     * @return array<int, array{title:string,desc:string,icon:string,tone:string,url:string,badge:?int}>
     */
    public function todos(): array
    {
        $addons = $this->addonCounts();
        $todos = [];

        if ($addons['installed'] > 0) {
            $todos[] = [
                'title' => __('admin.dashboard.count_plugins_installed_enabled', ['count' => $addons['installed']]),
                'desc' => __('admin.dashboard.effect_only_enable_plugin_management'),
                'icon' => 'ti ti-cube',
                'tone' => 'amber',
                'url' => $this->url('admin.marketplace.market.public'),
                'badge' => $addons['installed'],
            ];
        }

        if ($addons['disabled'] > 0) {
            $todos[] = [
                'title' => __('admin.dashboard.count_plugins_disabled', ['count' => $addons['disabled']]),
                'desc' => __('admin.dashboard.disabled_plugins_load_routes_menu_items'),
                'icon' => 'ti ti-alert-triangle',
                'tone' => 'rose',
                'url' => $this->url('admin.marketplace.market.public'),
                'badge' => $addons['disabled'],
            ];
        }

        // ⚠️ **「应用名称未设置」的待办已删** —— 应用名永不为空（`.env` 的 APP_NAME 兜底 + `config('app.name')` 非空保证），那条待办永远不会触发

        if (site_icon() === '') {
            $todos[] = [
                'title' => __('admin.dashboard.site_icon_set'),
                'desc' => __('admin.dashboard.admin_login_page_front_end_top_bar_share'),
                'icon' => 'ti ti-photo',
                'tone' => 'blue',
                'url' => $this->url('admin.setting.index'),
                'badge' => null,
            ];
        }

        if ($this->countAdmins() === 0) {
            $todos[] = [
                'title' => __('admin.dashboard.no_administrator_accounts'),
                'desc' => __('admin.dashboard.only_administrators_enter_admin_panel'),
                'icon' => 'ti ti-shield-check',
                'tone' => 'rose',
                'url' => $this->url('admin.user.index'),
                'badge' => null,
            ];
        }

        if ($todos === []) {
            $todos[] = [
                'title' => __('admin.dashboard.system_status_normal'),
                'desc' => null,
                'icon' => 'ti ti-circle-check',
                'tone' => 'emerald',
                'url' => '',
                'badge' => null,
            ];
        }

        return $todos;
    }

    /**
     * 仪表盘「用户统计」两块饼图：性别分布 + 用户组分布。
     *
     * @return array{gender:array,group:array}
     */
    public function userBreakdown(): array
    {
        // ⚠️ **两张饼图的数据一次查完** —— 原来性别 / 用户组各查一次 `sys_user`。
        $rows = $this->breakdownRows();

        return [
            'gender' => $this->genderBreakdown($rows['gender']),
            'group' => $this->groupBreakdown($rows['group']),
        ];
    }

    /**
     * 性别分布 + 用户组分布 —— **一条 UNION 查询出两张**；⚠️ 两张饼图都是对 `sys_user` 的分组聚合 → 合成一条 `UNION ALL`（一次往返，而不是两次）。
     *
     * @return array{gender: array<int,int>, group: array<int,int>}
     */
    protected function breakdownRows(): array
    {
        $gender = [];
        $group = [];

        try {
            $rows = DB::table('sys_user')
                ->select(DB::raw("'g' AS kind"), DB::raw('COALESCE(gender, 0) AS k'), DB::raw('COUNT(*) AS c'))
                // ⚠️ **按表达式分组，不能按别名** —— 别名在 UNION 的子查询里解析不到（MySQL 报 "Unknown column 'g' in 'group statement'"）
                ->groupBy(DB::raw('COALESCE(gender, 0)'))
                ->unionAll(
                    DB::table('sys_user')
                        ->select(DB::raw("'i' AS kind"), DB::raw('group_id AS k'), DB::raw('COUNT(*) AS c'))
                        ->groupBy('group_id')
                )
                ->get();
        } catch (\Throwable $e) {
            $rows = [];
        }

        foreach ($rows as $row) {
            if ($row->kind === 'g') {
                $gender[(int) $row->k] = (int) $row->c;
            } else {
                $group[(int) $row->k] = (int) $row->c;
            }
        }

        return ['gender' => $gender, 'group' => $group];
    }

    /**
     * 性别分布（饼图）——「保密 / 男 / 女」三档，`gender` 为 NULL 归「保密」。
     *
     * @param  array<int,int>|null  $counts  已查好的计数（省一次查询）
     * @return array{title:string,total:int,slices:array<int,array{label:string,value:int,color:string}>}
     */
    public function genderBreakdown(?array $counts = null): array
    {
        $counts ??= $this->breakdownRows()['gender'];

        // 配色按语义定死（保密=灰 / 男=蓝 / 女=玫瑰）—— 两张图各自独立，不存在「抢色」
        $colors = [
            User::GENDER_UNKNOWN => 'slate',
            User::GENDER_MALE => 'blue',
            User::GENDER_FEMALE => 'rose',
        ];

        $slices = [];
        foreach (User::genderList() as $gender => $label) {
            $slices[] = [
                'label' => $label,
                'value' => $counts[(int) $gender] ?? 0,
                'color' => $colors[(int) $gender] ?? 'slate',
            ];
        }

        return $this->pie(__('common.user.gender'), $slices);
    }

    /**
     * 用户组分布（饼图）—— 未分组（`group_id` 为 NULL）+ 各用户组的用户数；⚠️ 组数可能很多 → 只画**前 6 名**，其余合并成「其他」一块。
     *
     * @param  array<int,int>|null  $counts  已查好的计数（省一次查询）
     * @return array{title:string,total:int,slices:array<int,array{label:string,value:int,color:string}>}
     */
    public function groupBreakdown(?array $counts = null): array
    {
        $counts ??= $this->breakdownRows()['group'];

        $slices = [[
            'label' => __('admin.dashboard.ungrouped'),
            'value' => $counts[0] ?? 0,
            'color' => self::PIE_NEUTRAL['ungrouped'],
        ]];

        // 按人数降序（arsort 保留键）
        $ranked = [];
        foreach ($counts as $groupId => $count) {
            if ($groupId === 0) {
                continue;
            }
            $ranked[$groupId] = $count;
        }
        arsort($ranked);

        // ⚠️ 画出来的组数**不超过分类色个数** —— 色相用完就并进「其他」，绝不循环取色。
        $top = array_slice($ranked, 0, min(self::PIE_TOP_N, count(self::PIE_COLORS)), true);
        $rest = array_slice($ranked, count($top), null, true);

        // ⚠️ 组名**只查要画的那几个** → 组再多也只取这几行（不是全表拉一遍）
        $names = [];
        if ($top !== []) {
            try {
                foreach (UserGroup::query()->whereIn('id', array_keys($top))->get(['id', 'name']) as $group) {
                    $names[(int) $group->id] = (string) $group->name;
                }
            } catch (\Throwable $e) {
                $names = [];
            }
        }

        $i = 0;
        foreach ($top as $groupId => $count) {
            $slices[] = [
                'label' => $names[$groupId] ?? __('admin.dashboard.group_id', ['id' => $groupId]),
                'value' => $count,
                'color' => self::PIE_COLORS[$i++],
            ];
        }

        if ($rest !== []) {
            $slices[] = [
                'label' => __('common.dashboard.other'),
                'value' => array_sum($rest),
                'color' => self::PIE_NEUTRAL['other'],
            ];
        }

        return $this->pie(__('admin.dashboard.user_group'), $slices);
    }

    /**
     * 底部环境信息（版本 / 运行时）。
     *
     * @return array<string,string>
     */
    public function environment(): array
    {
        return [
            'version' => (string) system_version(),
            'php' => PHP_VERSION,
            'laravel' => app()->version(),
            'database' => (string) config('database.default', 'mysql'),
            'locale' => (string) app()->getLocale(),
        ];
    }

    /**
     * 仪表盘用的**色调 class 映射**。
     * ⚠️ **这些类名 Tailwind 扫不到** —— 它只扫 blade / js / css，扫不到 .php 文件 → 动态类名必须加 safelist。
     *
     * @return array<string, array{chip:string,badge:string}>
     */
    public function tones(): array
    {
        return [
            'blue' => [
                'chip' => 'bg-blue-50 text-blue-700',
                'badge' => 'text-blue-700',
            ],
            'emerald' => [
                'chip' => 'bg-emerald-50 text-emerald-700',
                'badge' => 'text-emerald-700',
            ],
            'amber' => [
                'chip' => 'bg-amber-50 text-amber-700',
                'badge' => 'text-amber-700',
            ],
            'purple' => [
                'chip' => 'bg-purple-100 text-purple-700',
                'badge' => 'text-purple-700',
            ],
            'rose' => [
                'chip' => 'bg-rose-50 text-rose-700',
                'badge' => 'text-rose-700',
            ],
            'slate' => [
                'chip' => 'bg-slate-100 text-slate-700',
                'badge' => 'text-slate-700',
            ],
        ];
    }

    /* ---------------- 统计项 ---------------- */

    /** 后台用户总数（`sys_user` 硬删，无 deleted_at 列）。 */
    public function countUsers(): int
    {
        return $this->windowCounts('sys_user')['total'];
    }

    /**
     * 管理员数（后台管理员判定源）—— ⚠️ 口径与 `RbacEngine::countAdmins()` **完全一致**（同一批 admin 端角色 → 同一批 admin_id）；走引擎是为了**只走一遍 RBAC 角色树**。
     */
    public function countAdmins(): int
    {
        // ⚠️ **交给 RBAC 引擎算** —— 原来把**全部管理员 id 拉进 PHP** 再数 → 引擎那边是 `COUNT(DISTINCT admin_id)`（一条 SQL，不进 PHP）。
        try {
            return app(RbacEngine::class)->countAdmins();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * 某时间点之后新建的**管理员**数。⚠️ 口径与 `countAdmins()` 一致 —— 只算**持有 admin 端权限的角色**的账号（新建但还没给角色的账号进不了后台，不算数）。
     */
    public function countAdminsCreatedSince(int $since): int
    {
        return $this->safeCount(function () use ($since) {
            // ⚠️ **子查询代替「把全部管理员 id 拉进 PHP」** —— 原来 `whereIn('id', $ids)` 的 $ids 是**全部**能进后台的管理员 id（进 PHP 再拼 IN 列表）
            $roleIds = app(RbacEngine::class)->adminCapableRoleIds();
            if ($roleIds === []) {
                return 0;
            }

            return Admin::query()
                ->whereIn('id', function ($q) use ($roleIds) {
                    $q->select('admin_id')
                        ->from(AdminRoleAssign::tableName())
                        ->whereIn('role_id', $roleIds);
                })
                ->where('created_at', '>=', self::ts($since))
                ->count();
        });
    }

    /** 附件管理附件数。 */
    public function countAttachments(): int
    {
        return $this->windowCounts('sys_attachment')['total'];
    }

    /**
     * 某张表的**时间窗计数** —— 一条 SQL（条件聚合）算完 4 个口径；⚠️ 仪表盘一次要 5 个口径（总数 / 今日 / 七日 / 月 / 近一月）→ 逐个窗口查就是 5 条 SQL，合成一条是 **1 条**。
     *
     * @param  string  $table  表名（只用内部字面量，不接受外部输入）
     * @return array{total:int,today:int,week:int,month:int}
     */
    private function windowCounts(string $table): array
    {
        if (isset($this->memo['window_counts'][$table])) {
            return $this->memo['window_counts'][$table];
        }

        $row = $this->safeRow(fn () => DB::table($table)
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('COALESCE(SUM(created_at >= ?), 0) AS today', [self::ts($this->dayStart(0))])
            ->selectRaw('COALESCE(SUM(created_at >= ?), 0) AS week', [self::ts($this->dayStart(6))])
            ->selectRaw('COALESCE(SUM(created_at >= ?), 0) AS month', [self::ts($this->dayStart(self::MONTH_DAYS - 1))])
            ->first());

        return $this->memo['window_counts'][$table] = [
            'total' => (int) ($row->total ?? 0),
            'today' => (int) ($row->today ?? 0),
            'week'  => (int) ($row->week ?? 0),
            'month' => (int) ($row->month ?? 0),
        ];
    }

    /**
     * 插件状态汇总（`sys_addon` = addon engine 的本地安装状态表）。
     *
     * @return array{total:int,enabled:int,disabled:int,installed:int}
     */
    public function addonCounts(): array
    {
        if (isset($this->memo['addons'])) {
            return $this->memo['addons'];
        }

        $empty = ['total' => 0, 'enabled' => 0, 'disabled' => 0, 'installed' => 0];

        try {
            $rows = DB::table('sys_addon')
                ->select('status', DB::raw('count(*) as c'))
                ->groupBy('status')
                ->pluck('c', 'status');
        } catch (\Throwable $e) {
            return $this->memo['addons'] = $empty;
        }

        $enabled = (int) ($rows[self::ADDON_ENABLED] ?? 0);
        $disabled = (int) ($rows[self::ADDON_DISABLED] ?? 0);
        $installed = (int) ($rows[self::ADDON_INSTALLED] ?? 0);

        return $this->memo['addons'] = [
            'total' => $enabled + $disabled + $installed,
            'enabled' => $enabled,
            'disabled' => $disabled,
            'installed' => $installed,
        ];
    }

    /** unix 秒 → Carbon（`created_at` 是 datetime 列，比对必须用 Carbon 而不是 unix 秒）。 */
    private static function ts(int $timestamp): Carbon
    {
        // ⚠️ `Carbon::createFromTimestamp($ts)` **不带时区参数时返回 UTC**，而 `now()` 用应用时区 → 区间比较恒为空（零报错）；必须显式给应用时区。
        return Carbon::createFromTimestamp($timestamp, config('app.timezone', 'UTC'));
    }

    /** 某个时间窗口内的**成功**登录次数（`sys_login_log.status=1`）。 */
    public function countLoginsBetween(int $start, int $end): int
    {
        return $this->safeCount(fn () => LoginLog::query()
            ->where('status', 1)
            ->where('created_at', '>=', self::ts($start))
            ->where('created_at', '<', self::ts($end))
            ->count());
    }

    /**
     * 活跃用户数（成功登录过的**去重**账号数）—— **两个窗口一次算完**；⚠️ 原来 6 日窗 / 30 日窗各跑一次**完全相同**的 SQL，且把去重后的账号 id 全拉进 PHP 再 count ⇒ 改成一个查询 + `COUNT(DISTINCT …)` 下推给 SQL（30 日窗包含 6 日窗 → 一个 CASE 表达式就够）。
     *
     * @return array{week:int,month:int}
     */
    public function activeUsersSince(int $weekStart, int $monthStart): array
    {
        try {
            $row = LoginLog::query()
                ->where('status', 1)
                ->where('created_at', '>=', self::ts($monthStart))
                ->whereNotNull('account_id')
                ->selectRaw('COUNT(DISTINCT CASE WHEN created_at >= ? THEN account_id END) AS week', [self::ts($weekStart)])
                ->selectRaw('COUNT(DISTINCT account_id) AS month')
                ->first();

            return [
                'week' => (int) ($row->week ?? 0),
                'month' => (int) ($row->month ?? 0),
            ];
        } catch (\Throwable $e) {
            return ['week' => 0, 'month' => 0];
        }
    }

    /* ---------------- 时间工具 ---------------- */

    /**
     * 某天的 0 点（int unix 秒）。
     *
     * @param  int  $offset  0=今天，1=昨天，2=前天 …
     */
    private function dayStart(int $offset = 0): int
    {
        return mktime(0, 0, 0, (int) date('n'), (int) date('j') - $offset, (int) date('Y'));
    }

    /**
     * 「近一月」的起点（**滚动 30 天**窗口的 0 点，int unix 秒）。
     * ⚠️ 不是「本月 1 号」—— 统计卡副标题说的是「近一月新增」＝ 滚动窗口，与「七日新增」口径一致（`userStats()` 里的「月新增」同源）。
     */
    private function lastMonthStart(): int
    {
        return $this->dayStart(self::MONTH_DAYS - 1);
    }

    /* ---------------- 杂项 ---------------- */

    /**
     * 饼图数据（标题 + 切片 + 合计）。
     *
     * @param  array<int,array{label:string,value:int,color:string}>  $slices
     * @return array{title:string,total:int,slices:array<int,array{label:string,value:int,color:string}>}
     */
    private function pie(string $title, array $slices): array
    {
        return [
            'title' => $title,
            'total' => array_sum(array_column($slices, 'value')),
            'slices' => $slices,
        ];
    }

    /** 路由名 → URL（路由不存在时退化成 `#`，不抛异常）。 */
    private function url(string $routeName): string
    {
        try {
            return Route::has($routeName) ? route($routeName) : '#';
        } catch (\Throwable $e) {
            return '#';
        }
    }

    /** 统计查询的统一容错（表没迁移 / DB 不可用 → 0，不抛）。 */
    private function safeCount(callable $fn): int
    {
        try {
            return (int) $fn();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** 统计查询取**一行**的统一容错（表没迁移 / DB 不可用 → null，不抛）。 */
    private function safeRow(callable $fn): ?object
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
