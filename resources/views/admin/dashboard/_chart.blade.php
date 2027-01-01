{{-- 注册用户数图表（近 N 天每日新增注册用户）—— Chart.js 折线/面积图
     ⚠️ 图是 JS 画的：数据由 controller 写进页面级配置（window.__config.dashboard.chart）→ 静态 mod JS 读得到；7 天 / 30 天两个区间一次性下发 → 切换在前端做。 --}}
@php
    $default = \App\Admin\Services\DashboardStatsService::DEFAULT_CHART_DAYS;
@endphp

<div class="mb-4 flex flex-wrap items-center justify-between gap-2">
    <div>
        <h2 class="text-sm font-semibold text-fg">{{ __('admin.dashboard.registered_users') }}</h2>
        <p id="la-dash-chart-desc" class="mt-0.5 text-xs text-faint">{{ $chart[$default]['desc'] }}</p>
    </div>
    <div class="inline-flex items-center gap-1 rounded border border-line p-0.5">
        @foreach (\App\Admin\Services\DashboardStatsService::CHART_RANGES as $range)
            <button
                type="button"
                data-chart-days="{{ $range }}"
                class="rounded-md px-2 py-1 text-xs font-medium transition {{ $range === $default ? 'bg-primary text-white' : 'text-muted hover:text-fg' }}"
            >
                {{ __('admin.dashboard.days_days', ['days' => $range]) }}
            </button>
        @endforeach
    </div>
</div>

{{-- ⚠️ 高度写在容器上：Chart.js 是 responsive + maintainAspectRatio:false → 画布填满容器；容器没有确定高度 → 画布高度为 0，整张图看不见（零报错）。 --}}
<div class="flex min-h-28 flex-1 items-center">
    <div id="la-dash-chart" data-days="{{ $default }}" class="h-[240px] w-full"></div>
</div>
