{{-- 仪表盘统计卡（4 张）—— 数据来自 DashboardStatsService（框架域 · 只读）
     ⚠️ 右上角图标不上色（不做彩色底、不做彩色字形）→ 靠中性灰区分；图标可点 → 进对应列表页（用壳的 data-tab-open 开新标签，不顶掉仪表盘）。 --}}
@foreach ($cards as $card)
    @php
        // 角标只带字色、不带底色
        $badgeTone = $tones[$card['badge']['tone']] ?? $tones['blue'];
        $linkable = ($card['url'] ?? '') !== '' && ($card['url'] ?? '') !== '#';
    @endphp
    <div class="rounded-card border border-line bg-surface p-5">
        <div class="flex items-center justify-between">
            <span class="text-xs font-medium text-muted">{{ $card['label'] }}</span>
            @if ($linkable)
                <a
                    href="{{ $card['url'] }}"
                    data-tab-open="{{ $card['url'] }}"
                    data-tab-title="{{ $card['title'] }}"
                    title="{{ $card['title'] }}"
                    class="flex h-8 w-8 cursor-pointer items-center justify-center rounded transition hover:bg-surface-2"
                >
                    <i class="{{ $card['icon'] }} text-lg text-muted"></i>
                </a>
            @else
                <span class="flex h-8 w-8 items-center justify-center">
                    <i class="{{ $card['icon'] }} text-lg text-muted"></i>
                </span>
            @endif
        </div>
        <div class="mt-2 text-2xl font-bold text-fg">{{ $card['value'] }}</div>
        <div class="mt-1.5 flex flex-wrap items-center gap-1.5">
            <span
                class="inline-flex items-center rounded-full px-1.5 py-0.5 text-xs font-semibold {{ $badgeTone['badge'] }}">{{ $card['badge']['text'] }}</span>
        </div>
    </div>
@endforeach
