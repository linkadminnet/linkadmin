{{-- notice — 纯提示文本，没有值（不参与校验 / 不入表 / 不提交） --}}
@php
    $desc = (string) ($item['hint'] ?? ($item['description'] ?? ''));
    $tone = (string) ($item['tone'] ?? 'info');
    $toneClass = match ($tone) {
        'warn', 'warning' => 'bg-amber-50 dark:bg-amber-500/10 border-amber-200 dark:border-amber-500/30 text-amber-800 dark:text-amber-200',
        'danger', 'error'   => 'bg-rose-50 dark:bg-rose-500/10 border-rose-200 dark:border-rose-500/30 text-rose-800 dark:text-rose-200',
        'success', 'ok'     => 'bg-emerald-50 dark:bg-emerald-500/10 border-emerald-200 dark:border-emerald-500/30 text-emerald-800 dark:text-emerald-200',
        default             => 'bg-primary-soft border-primary/30 text-primary',
    };
@endphp
@if ($desc !== '')
    <div class="rounded border px-3 py-2 text-xs {{ $toneClass }}" data-config-notice="{{ $item['name'] ?? '' }}">
        {{ $desc }}
    </div>
@endif
