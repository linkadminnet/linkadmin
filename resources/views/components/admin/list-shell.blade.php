{{-- x-admin.list-shell —— 后台列表页外壳（标题条 → 搜索 mount → 工具栏 → 表格容器）；默认插槽 = 工具栏里「刷新」之后的按钮，搜索插槽 = 自定义筛选控件（不传就是空 mount），其余属性落到表格容器上。 --}}
@props([
    'title',
    'desc' => null,
    'tableId' => 'la-table',
])
<div class="la-panel">
    <div class="la-panel-heading">
        <div class="la-panel-lead">
            <p class="la-panel-title">{{ $title }}</p>
            @if ($desc)
                <p class="la-panel-desc">{{ $desc }}</p>
            @endif
        </div>
    </div>

    <div class="la-panel-body">
        <div class="la-search-mount flex flex-wrap items-center gap-x-3 gap-y-2 py-3 border-b border-line">{{ $search ?? '' }}</div>

        <div class="flex flex-wrap items-center gap-2 py-2 border-b border-line">
            <x-admin.refresh-btn />
            {{ $slot }}
        </div>

        <div id="{{ $tableId }}" {{ $attributes }}></div>
    </div>
</div>
