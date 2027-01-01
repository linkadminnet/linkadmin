{{-- 用户规则表单字段（新增 / 编辑共用）。 --}}
@php
    /** @var \App\Admin\Support\Crud\FormData $form */
    $isCreate = $form->entity === null;

    // 新增：Guard 取第一项、归属默认「系统」；编辑：回填库里的值（Guard 为空才回落第一项）。
    $guardValue = $isCreate ? array_key_first($guardOptions) : ($form->value('guard') ?: array_key_first($guardOptions));
    $ownerDefault = $isCreate ? ($ownerValue ?? 'system') : $ownerValue;
@endphp

    {{-- ⚠️ type 是 view-only 字段（表里没有这一列）—— 前台端恒为「权限节点」。 --}}
    <input type="hidden" name="type" value="file">

    {{-- 名称在上、Route 在下（与列表列名同一口径） --}}
    <x-form.field name="title" :label="__('common.user.name')" />
    <x-form.field name="name" label="Route"
                  help="{{ __('admin.rbac.path_style_e_g_web_user_profile_update') }}" />

    {{-- Guard 与「归属」同一行 —— Guard 必选（无「全部」项），默认第一项；「归属」存标识、展示名称，改归属 = 改 name 的插件前缀（RuleForm::normalizeInput() 处理）。 --}}
    <div class="grid grid-cols-1 md:grid-cols-2 gap-x-6 gap-y-5">
        <x-form.field type="select" name="guard" :options="$guardOptions" :value="old('guard', $guardValue)" />
        <x-form.field type="select" name="owner" :options="$ownerOptions" :value="old('owner', $ownerDefault)"
                      help="{{ __('admin.rbac.system_enabled_local_plugin') }}" />
    </div>

    {{-- 父节点默认「无」（不显示「顶级（无父节点）」） --}}
    <x-form.item label="{{ __('common.rbac.parent_node') }}" name="parent_id"
                 help="{{ __('admin.rbac.list_follows_selected_guard') }}">
        <x-form.parent-select :options="$parentOptions ?? []" :value="$form->value('parent_id') ?? 0" :top-label="__('admin.rbac.none')" />
    </x-form.item>

    {{-- 备注 —— 排序值不在表单里（排序值 = 建行 id，列表拖动排序时交换） --}}
    <x-form.field name="note" />

    <div class="border-t border-line pt-5">
        <x-form.field type="select" name="status" :options="$statusOptions"  />
    </div>
