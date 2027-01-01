{{-- 用户规则编辑表单（前台端 web / api · sys_user_rule）—— 字段在 admin::user_rule._fields 里（与新增共用）；
⚠️ 前台端没有「菜单」概念 —— 表单里不出现「节点类型 / 菜单显示 / 权重」：type 固定为 file → is_menu 恒为 0。 --}}

@extends('admin::layouts.embed', [
    'title' => __('admin.rbac.edit_user_rule_id', ['id' => $form->id()]),
])

@section('content')
<x-form :form="$form" :action="$formAction" class="space-y-5">
@include('admin::user_rule._fields')
</x-form>

@adminModule('user/rule', 'update')
@endsection
