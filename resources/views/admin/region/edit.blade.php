{{-- 地区编辑表单 —— 字段在 admin::region._fields 里（与新增共用）；level / parent_id / status 的下拉选项由 RegionController 注入。
     ⚠️ 父级候选（$parentIdOptions）带 level → 前端据此把「等级」锁成父级的下一级（见 mods/system/region.js）。 --}}

@extends('admin::layouts.embed', [
    'title' => __('admin.region.edit_region_id', ['id' => (string) $form->id()]),
])

@section('content')
    <x-form :form="$form" :action="$formAction" class="space-y-5">
        @include('admin::region._fields')
    </x-form>

    @adminModule('system/region', 'update')
@endsection
