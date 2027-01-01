{{-- 分组权限列表 — view 只负责结构,列/路由/行为在 mods/user/group.js init({...}) --}}

@extends('admin::layouts.embed', ['title' => __('common.user.user_groups')])

@section('content')
    <x-admin.list-shell :title="__('common.user.user_groups')" :desc="__('admin.user.member_belongs_exactly_one_group')">
        <button
            type="button"
            data-crud-action="add"
            data-crud-url="{{ route('admin.user_group.create') }}"
            data-crud-title="{{ __('admin.user.add_user_group') }}"
            class="la-btn-primary h-9 px-2 text-sm"
        >
            <i class="ti ti-plus"></i>
            {{ __('admin.administrator.add') }}
        </button>

    </x-admin.list-shell>

    @adminModule('user/group', 'index')
@endsection
