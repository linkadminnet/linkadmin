{{-- 操作日志列表 —— 只读，view 只负责结构，列 / 渲染在 mods/system/operation-log.js；列表是标准远程分页列表 + Tabulator 客户端导出。 --}}

@extends('admin::layouts.embed', ['title' => __('common.log.operation_logs')])

@section('content')
    <x-admin.list-shell :title="__('common.log.operation_logs')">
        <x-slot:search>
            {{-- ⚠️ 时间范围筛选的日期控件必须由视图渲染 —— JS 动态造的输入框拿不到框架的日期组件，crud-table 认领后每次请求才会带上 from/to。 --}}
            <div
                data-crud-range-group
                data-crud-range-from="from"
                data-crud-range-to="to"
                data-crud-range-title="{{ __('admin.log.time_range') }}"
                class="inline-flex items-center gap-x-2"
            >
                <label class="text-sm text-fg select-none">{{ __('admin.log.filter_time_range') }}</label>
                <div class="inline-block w-32">
                    <x-form.datepicker
                        name="log_from"
                        data-crud-range-input="from"
                        class="h-9 py-0!"
                        :extend="['dateFormat' => 'YYYY-MM-DD', 'dateLocale' => \App\Common\Support\Locale\LocaleTag::of()]"
                    />
                </div>
                <span class="text-sm text-faint">~</span>
                <div class="inline-block w-32">
                    <x-form.datepicker
                        name="log_to"
                        data-crud-range-input="to"
                        class="h-9 py-0!"
                        :extend="['dateFormat' => 'YYYY-MM-DD', 'dateLocale' => \App\Common\Support\Locale\LocaleTag::of()]"
                    />
                </div>
            </div>

        </x-slot:search>
        @if (admin_can('admin.log.delete'))
            <x-admin.bulk-menu>
                <button
                    type="button"
                    data-crud-action="bulk-delete"
                    data-crud-url="{{ route('admin.log.delete') }}"
                    data-crud-confirm="{{ __('admin.log.delete_selected_count_operation_logs') }}"
                    class="flex w-full items-center gap-2 rounded px-3 py-2 text-left text-sm text-red-500 transition hover:bg-surface-2"
                >
                    {{ __('common.administrator.bulk_delete') }}
                </button>
            </x-admin.bulk-menu>
        @endif


    </x-admin.list-shell>

    @adminModule('system/operation-log', 'index')
@endsection
