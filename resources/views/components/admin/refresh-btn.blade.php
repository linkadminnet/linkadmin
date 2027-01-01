{{-- x-admin.refresh-btn —— 列表工具栏的「刷新」按钮；转圈图标按 id 找（data-crud-refresh-icon），所以 id 固定且一页只能有一个。 --}}
<button
    type="button"
    data-crud-action="refresh"
    data-crud-refresh-icon="la-table-refresh-icon"
    class="la-btn-default h-9 px-2 text-sm"
>
    <svg id="la-table-refresh-icon" class="size-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0 3.181 3.183a8.25 8.25 0 0 0 13.803-3.7M4.031 9.865a8.25 8.25 0 0 1 13.803-3.7l3.181 3.182m0-4.991v4.99" /></svg>
</button>
