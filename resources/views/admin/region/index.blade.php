{{-- 地区列表 — view 只负责结构,列/路由/行为在 mods/system/region.js init({...}) --}}

@extends('admin::layouts.embed', ['title' => __('common.region.region_management')])

@section('content')
    <x-admin.list-shell :title="__('common.region.region_management')" :desc="__('admin.region.also_source_city_field')">
        <x-slot:search>
            <div
                data-crud-cascade-group
                data-crud-cascade-param="region_id"
                data-crud-cascade-auto="0"
                class="inline-flex items-center gap-x-2"
            >
                <label class="text-sm text-fg select-none">{{ __('admin.region.region') }}</label>
                <select
                    data-crud-cascade-input="province"
                    data-hs-select='{"wrapperClasses":"la-select-inline la-select-compact"}'
                    class="la-input h-9 w-auto px-2 text-sm"
                ></select>
                <select
                    data-crud-cascade-input="city"
                    data-hs-select='{"wrapperClasses":"la-select-inline la-select-compact"}'
                    class="la-input h-9 w-auto px-2 text-sm"
                ></select>
                <select
                    data-crud-cascade-input="district"
                    data-hs-select='{"wrapperClasses":"la-select-inline la-select-compact"}'
                    class="la-input h-9 w-auto px-2 text-sm"
                ></select>
            </div>

        </x-slot:search>
        <button
            type="button"
            data-crud-action="add"
            data-crud-url="{{ route('admin.region.create') }}"
            data-crud-title="{{ __('admin.region.add_region') }}"
            class="la-btn-primary h-9 px-2 text-sm"
        >
            <i class="ti ti-plus"></i>
            {{ __('admin.administrator.add') }}
        </button>
        <x-admin.bulk-menu>
            <button
                type="button"
                data-crud-action="bulk-update"
                data-crud-url="{{ route('admin.region.bulk-update') }}"
                data-crud-field="status"
                data-crud-value="1"
                data-crud-confirm="{{ __('admin.region.set_selected_count_regions_enabled') }}"
                class="flex w-full items-center gap-2 rounded px-3 py-2 text-left text-sm text-fg transition hover:bg-surface-2"
            >
                {{ __('admin.rbac.set_enabled') }}
            </button>
            <button
                type="button"
                data-crud-action="bulk-update"
                data-crud-url="{{ route('admin.region.bulk-update') }}"
                data-crud-field="status"
                data-crud-value="0"
                data-crud-confirm="{{ __('admin.region.set_selected_count_regions_disabled') }}"
                class="flex w-full items-center gap-2 rounded px-3 py-2 text-left text-sm text-fg transition hover:bg-surface-2"
            >
                {{ __('admin.administrator.set_disabled') }}
            </button>
            <button
                type="button"
                data-crud-action="bulk-delete"
                data-crud-url="{{ route('admin.region.delete') }}"
                data-crud-confirm="{{ __('admin.region.delete_selected_count_regions_undone') }}"
                class="flex w-full items-center gap-2 rounded px-3 py-2 text-left text-sm text-red-500 transition hover:bg-surface-2"
            >
                {{ __('common.administrator.bulk_delete') }}
            </button>
        </x-admin.bulk-menu>

    </x-admin.list-shell>

    @adminModule('system/region', 'index')
@endsection
