{{-- 仪表盘饼图（用户统计：性别 / 用户组）
     ⚠️ 图与图例都是 Chart.js 画的：数据在页面级配置里（window.__config.dashboard.pies.*）→ 静态 mod JS 读得到；colors 是色相名（服务端给名字）→ 前端按当前亮/暗模式取对应 hex。 --}}
<div class="flex flex-col">
    <div class="mb-3 flex items-baseline justify-between gap-2">
        <h3 class="truncate text-xs font-medium text-muted">{{ $pie['title'] }}</h3>
        <span class="shrink-0 text-xs text-faint">{{ __('admin.dashboard.total_count', ['count' => $pie['total']]) }}</span>
    </div>

    {{-- ⚠️ 高度写在容器上：Chart.js 画布填满容器，容器无确定高度 → 图画不出来 --}}
    <div id="la-dash-pie-{{ $pieKey }}" class="h-[200px] w-full"></div>
</div>
