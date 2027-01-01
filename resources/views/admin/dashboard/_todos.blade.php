{{-- 仪表盘待办事项 —— 每条都能点进去处理（url 为空 = 只是提示，不可点） --}}
@forelse ($todos as $todo)
    @php
        $tone = $tones[$todo['tone']] ?? $tones['blue'];
        $link = $todo['url'] !== '';
    @endphp
    <a
        href="{{ $todo['url'] ?: '#' }}"
        @if ($link) data-tab-open="{{ $todo['url'] }}" data-tab-title="{{ $todo['title'] }}" @endif
        class="flex items-center gap-3 rounded-card border border-line p-3 transition {{ $link ? 'hover:border-primary/30 hover:bg-primary-soft' : 'pointer-events-none opacity-70' }}"
    >
        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded {{ $tone['chip'] }}">
            <i class="{{ $todo['icon'] }}"></i>
        </span>
        <div class="min-w-0 flex-1">
            <p class="truncate text-xs font-medium text-fg">{{ $todo['title'] }}</p>
            @if (!empty($todo['desc']))
                <p class="mt-0.5 truncate text-xs text-faint">{{ $todo['desc'] }}</p>
            @endif
        </div>
        @if (!empty($todo['badge']))
            <span
                class="shrink-0 rounded-full px-2 py-0.5 text-xs font-semibold {{ $tone['badge'] }}">{{ $todo['badge'] }}</span>
        @endif
    </a>
@empty
    <p class="text-xs text-faint">{{ __('admin.dashboard.no_dos') }}</p>
@endforelse
