{{-- 统一分页组件（la-pager 风格）；用法：@include('web::components.pagination', ['paginator' => $items]) --}}

@php
    use Illuminate\Pagination\LengthAwarePaginator;

    $align     = $align     ?? 'center';
    $summary   = $summary   ?? null;
    $class     = $class     ?? '';
    $emptyText = $emptyText ?? null;

    // ⚠️ **上间距（mt-8）可关** —— 分页**内嵌在卡片里**时（分页条自带 border-t）
    //   mt-8 会在列表与分页之间留一截空白，看着像「上面空了一大块」。
    //   调用方传 `'topGap' => false` → 不出上间距；默认 true = 保持原样。
    $topGap    = $topGap    ?? true;

    $isReal = $paginator instanceof LengthAwarePaginator;
@endphp

@if ($isReal)
    @php
        $current = $paginator->currentPage();
        $last    = $paginator->lastPage();

        // 页码数组（含 null 表示 ellipsis …）
        $pages = [];
        if ($last <= 7) {
            // 总页够少，全显示
            for ($i = 1; $i <= $last; $i++) {
                $pages[] = $i;
            }
        } else {
            $pages[] = 1;
            if ($current > 4) {
                $pages[] = null; // 左 ellipsis
            }
            $start = max(2, $current - 1);
            $end   = min($last - 1, $current + 1);
            for ($i = $start; $i <= $end; $i++) {
                $pages[] = $i;
            }
            if ($current < $last - 3) {
                $pages[] = null; // 右 ellipsis
            }
            $pages[] = $last;
        }

        // appends() 链式保留 ?category=&tag=&type= 等 query 参数
        $appended = $paginator->appends(request()->query());
    @endphp

    <div class="{{ $topGap ? 'mt-8' : '' }} flex {{ $align === 'between' ? 'items-center justify-between' : 'justify-center' }} {{ $class }}">
        @if ($summary && $align === 'between')
            <span class="text-sm text-slate-400">{!! $summary !!}</span>
        @endif

        <nav class="la-pager" aria-label="{{ __('web.ui.pagination') }}">
            {{-- 上一页 --}}
            @if ($paginator->onFirstPage())
                <span class="la-pager__item cursor-not-allowed opacity-50" aria-disabled="true">‹</span>
            @else
                <a
                    href="{{ $appended->previousPageUrl() }}"
                    class="la-pager__item"
                    rel="prev"
                    aria-label="{{ __('common.ui.previous_page') }}">‹</a>
            @endif

            {{-- 页码 + ellipsis --}}
            @foreach ($pages as $p)
                @if ($p === null)
                    <span class="la-pager__item cursor-default" aria-hidden="true">…</span>
                @elseif ($p === $current)
                    <a
                        href="{{ $appended->url($p) }}"
                        class="la-pager__item la-pager__item--active"
                        data-page="{{ $p }}"
                        aria-current="page">{{ $p }}</a>
                @else
                    <a
                        href="{{ $appended->url($p) }}"
                        class="la-pager__item"
                        data-page="{{ $p }}"
                        aria-label="{{ __('web.ui.page_page', ['page' => $p]) }}">{{ $p }}</a>
                @endif
            @endforeach

            {{-- 下一页 --}}
            @if ($paginator->hasMorePages())
                <a
                    href="{{ $appended->nextPageUrl() }}"
                    class="la-pager__item"
                    rel="next"
                    aria-label="{{ __('common.ui.next_page') }}">›</a>
            @else
                <span class="la-pager__item cursor-not-allowed opacity-50" aria-disabled="true">›</span>
            @endif
        </nav>
    </div>
@elseif ($summary)
    {{-- paginator 无效但给了 summary（favorites / invite 等 Collection 场景）—— 只渲染左侧摘要条 --}}
    <div class="{{ $class }}">
        <span class="text-sm text-slate-400">{!! $summary !!}</span>
    </div>
@elseif ($emptyText)
    {{-- paginator 无效（演示数据）且给了兜底文案 --}}
    <div class="mt-8 flex justify-center text-xs text-slate-400">{{ $emptyText }}</div>
@endif
