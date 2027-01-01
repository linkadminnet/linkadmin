{{-- Administrator 列表 — view 只负责结构,列/路由/行为在 mods/admin/admin.js init({...}) --}}

@extends('admin::layouts.embed', ['title' => __('common.administrator.administrator')])

@section('content')
    <x-admin.list-shell :title="__('common.administrator.administrator')">
        <button
            type="button"
            data-crud-action="add"
            data-crud-url="{{ route('admin.admin.create') }}"
            data-crud-title="{{ __('admin.administrator.add_administrator') }}"
            class="la-btn-primary h-9 px-2 text-sm"
        >
            <i class="ti ti-plus"></i>
            {{ __('admin.administrator.add') }}
        </button>
        {{-- 批量：状态修改走 admin.admin.bulk-update 规则；批量删除与单条删除同一条规则（admin.admin.delete） --}}
        <x-admin.bulk-menu>
            <button
                type="button"
                data-crud-action="bulk-update"
                data-crud-url="{{ route('admin.admin.bulk-update') }}"
                data-crud-field="status"
                data-crud-value="1"
                data-crud-confirm="{{ __('admin.administrator.set_selected_count_administrators_normal') }}"
                class="flex w-full items-center gap-2 rounded px-3 py-2 text-left text-sm text-fg transition hover:bg-surface-2"
            >
                {{ __('admin.administrator.set_normal') }}
            </button>
            <button
                type="button"
                data-crud-action="bulk-update"
                data-crud-url="{{ route('admin.admin.bulk-update') }}"
                data-crud-field="status"
                data-crud-value="0"
                data-crud-confirm="{{ __('admin.administrator.set_selected_count_administrators') }}"
                class="flex w-full items-center gap-2 rounded px-3 py-2 text-left text-sm text-fg transition hover:bg-surface-2"
            >
                {{ __('admin.administrator.set_disabled') }}
            </button>
            <button
                type="button"
                data-crud-action="bulk-delete"
                data-crud-url="{{ route('admin.admin.delete') }}"
                data-crud-confirm="{{ __('admin.administrator.delete_selected_count_administrators') }}"
                class="flex w-full items-center gap-2 rounded px-3 py-2 text-left text-sm text-red-500 transition hover:bg-surface-2"
            >
                {{ __('common.administrator.bulk_delete') }}
            </button>
        </x-admin.bulk-menu>

    </x-admin.list-shell>

    @adminModule('admin/admin', 'index')
@endsection
