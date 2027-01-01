{{-- 权限规则列表（后台端 · sys_admin_rule）—— ⚠️ 与「用户规则」完全分开：本页只管后台端规则。
列 / 路由 / 行为在 mods/rbac/rule.js init({...}) —— 别在这里写 script 或表格标记。 --}}

@extends('admin::layouts.embed', ['title' => __('common.administrator.permission_rules')])

@section('content')
    <x-admin.list-shell :title="__('common.administrator.permission_rules')" :desc="__('admin.rbac.drag_handle_reorder_level')" table-id="la-rule-table">
        <button
            type="button"
            data-crud-action="add"
            data-crud-url="{{ route('admin.rule.create') }}"
            data-crud-title="{{ __('admin.rbac.add_permission_rule') }}"
            class="la-btn-primary h-9 px-2 text-sm"
        >
            <i class="ti ti-plus"></i>
            {{ __('admin.administrator.add') }}
        </button>
        {{-- 批量：状态修改走 admin.rule.bulk-update 规则；批量删除与单条删除同一条规则（admin.rule.delete） --}}
        <x-admin.bulk-menu>
            <button
                type="button"
                data-crud-action="bulk-update"
                data-crud-url="{{ route('admin.rule.bulk-update') }}"
                data-crud-field="status"
                data-crud-value="1"
                data-crud-confirm="{{ __('admin.rbac.set_selected_count_rules_enabled') }}"
                class="flex w-full items-center gap-2 rounded px-3 py-2 text-left text-sm text-fg transition hover:bg-surface-2"
            >
                {{ __('admin.rbac.set_enabled') }}
            </button>
            <button
                type="button"
                data-crud-action="bulk-update"
                data-crud-url="{{ route('admin.rule.bulk-update') }}"
                data-crud-field="status"
                data-crud-value="0"
                data-crud-confirm="{{ __('admin.rbac.set_selected_count_rules_disabled') }}"
                class="flex w-full items-center gap-2 rounded px-3 py-2 text-left text-sm text-fg transition hover:bg-surface-2"
            >
                {{ __('admin.administrator.set_disabled') }}
            </button>
            <button
                type="button"
                data-crud-action="bulk-delete"
                data-crud-url="{{ route('admin.rule.delete') }}"
                data-crud-confirm="{{ __('admin.rbac.delete_selected_count_rules_undone') }}"
                class="flex w-full items-center gap-2 rounded px-3 py-2 text-left text-sm text-red-500 transition hover:bg-surface-2"
            >
                {{ __('common.administrator.bulk_delete') }}
            </button>
        </x-admin.bulk-menu>

    </x-admin.list-shell>

    @adminModule('rbac/rule', 'index')
@endsection
