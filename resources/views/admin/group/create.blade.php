{{-- 分组权限新增表单 —— 字段在 admin::group._fields 里（与编辑共用）。 --}}
@extends('admin::layouts.embed', [
    'title' => __('admin.user.add_user_group'),
])

@section('content')
    <x-form :form="$form" :action="$formAction" class="space-y-5">
        @include('admin::group._fields')
    </x-form>

    @adminModule('user/group', 'create')
@endsection
