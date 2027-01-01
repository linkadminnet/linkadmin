{{-- 分组权限编辑表单 —— 字段在 admin::group._fields 里（与新增共用）。 --}}
@extends('admin::layouts.embed', [
    'title' => __('admin.user.edit_user_group_id', ['id' => (string) $form->id()]),
])

@section('content')
    <x-form :form="$form" :action="$formAction" class="space-y-5">
        @include('admin::group._fields')
    </x-form>

    @adminModule('user/group', 'update')
@endsection
