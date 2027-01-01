{{-- 附件管理列表 —— 标准后台列表页（la-panel + 搜索 mount + 工具栏 + Tabulator 表格）；数据走 /admin/media?format=json（远程分页）。 --}}

@extends('admin::layouts.embed', ['title' => $title, 'admin' => $admin, 'active' => $active])


@section('content')
    <x-admin.list-shell :title="__('common.common.media_library')" :data-can-delete="$canDelete ? '1' : '0'">
        <x-slot:search>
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
                        name="att_from"
                        data-crud-range-input="from"
                        class="h-9 py-0!"
                        :extend="['dateFormat' => 'YYYY-MM-DD', 'dateLocale' => \App\Common\Support\Locale\LocaleTag::of()]"
                    />
                </div>
                <span class="text-sm text-faint">~</span>
                <div class="inline-block w-32">
                    <x-form.datepicker
                        name="att_to"
                        data-crud-range-input="to"
                        class="h-9 py-0!"
                        :extend="['dateFormat' => 'YYYY-MM-DD', 'dateLocale' => \App\Common\Support\Locale\LocaleTag::of()]"
                    />
                </div>
            </div>

        </x-slot:search>
        {{-- 批量删除：与单条删除同一条规则（admin.media.destroy）—— 同一个端点，载荷换成 { ids: [...] }。 --}}
        @if ($canDelete)
            <x-admin.bulk-menu>
                <button
                    type="button"
                    data-crud-action="bulk-delete"
                    data-crud-url="{{ route('admin.media.destroy') }}"
                    data-crud-confirm="{{ __('admin.attachment.delete_selected_count_attachments_undone') }}"
                    class="flex w-full items-center gap-2 rounded px-3 py-2 text-left text-sm text-red-500 transition hover:bg-surface-2"
                >
                    {{ __('common.administrator.bulk_delete') }}
                </button>
            </x-admin.bulk-menu>
        @endif

        @if ($canUpload)
            {{-- 独立上传区（无表单容器；上传成功后 upload:done 事件触发刷新页面）；工具栏内嵌形态：不要「清空」（清的是待传列表）、不要预览；
             ⚠️ data-crud-upload-toolbar = 工具栏顺序里排在「批量」之后 —— 按钮顺序由 CSS 的 order 统一管，不靠视图里的 DOM 先后。 --}}
            <div class="w-full sm:w-auto" data-crud-upload-toolbar>
                <x-form.upload
                    name="__inline"
                    :multiple="true"
                    :max-files="20"
                    scope="default"
                    compact
                    :picker="false"
                    :preview="false"
                    :pick-label="__('admin.attachment.upload_files')"
                    pick-primary
                    :error-toast="true"
                />
            </div>
        @endif


    </x-admin.list-shell>

    @adminModule('system/media', 'index')
@endsection
