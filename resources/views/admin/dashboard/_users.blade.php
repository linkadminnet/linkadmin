{{-- 仪表盘「用户活跃」6 项统计：今日注册 / 今日登陆 / 七日新增 / 月新增 / 七日活跃 / 月活跃 --}}
<div class="grid grid-cols-2 gap-3">
    @foreach ($users as $stat)
        @php
            $tone = $tones[$stat['tone']] ?? $tones['blue'];
        @endphp
        <div class="rounded-card border border-line p-3">
            <div class="flex items-center gap-2">
                <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded {{ $tone['chip'] }}">
                    <i class="{{ $stat['icon'] }} text-sm"></i>
                </span>
                <span class="truncate text-xs text-muted">{{ $stat['label'] }}</span>
            </div>
            <div class="mt-1.5 text-xl font-bold text-fg">{{ $stat['value'] }}</div>
        </div>
    @endforeach
</div>
