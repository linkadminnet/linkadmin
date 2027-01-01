{{-- x-admin.bulk-menu —— 列表工具栏的「批量」下拉（勾选了行才能点）；菜单项自己声明 data-crud-action（由 crud-table 接管），被权限摘光时 crud-table 会把整块下拉摘掉。 --}}

@props([
    'label' => null,
])

<div class="hs-dropdown relative inline-flex" data-crud-bulk-menu data-hs-dropdown='{"placement": "bottom-right"}'>
    {{-- ⚠️ 不能用 disabled：preline 的下拉在初始化时遇到 disabled 的触发器会直接跳过（不绑点击事件）→ 置灰用 aria-disabled + crud-table 拦点击。 --}}
    <button type="button" class="hs-dropdown-toggle la-btn-default h-9 px-2 text-sm" data-crud-bulk-toggle aria-disabled="true">
        {{ $label ?? __('common.administrator.bulk') }}<span data-crud-bulk-count></span>
        <svg class="size-3.5 text-faint" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" /></svg>
    </button>
    <div class="hs-dropdown-menu hidden min-w-40 rounded-card border border-line bg-surface p-1.5 shadow-card-lg">
        {{ $slot }}
    </div>
</div>
