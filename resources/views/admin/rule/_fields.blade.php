{{-- 权限规则表单字段（新增 / 编辑共用）—— type(menu|file) 是 view-only 字段，RuleForm::normalizeInput() 落库前翻成 is_menu 0/1；表单只暴露「人能维护」的字段。 --}}
@php
    /** @var \App\Admin\Support\Crud\FormData $form */
    $isCreate = $form->entity === null;

    // 条件显隐统一走 data-visible：初始状态服务端算好（避免首屏闪烁），之后的切换由 shared/form/visible.js 接管。
    // ⚠️ 别再手写 data-menu-only 之类自定义协议 —— 控件隐藏时 disabled、显示后不恢复 → 条件满足后字段仍是禁用 → 值静默丢失（保存时压根不提交）。
    $visibleValues = [
        'type' => (string) old('type', $typeValue),
        'parent_id' => (string) old('parent_id', $form->value('parent_id') ?? 0),
    ];
    // 「菜单展示」区（图标 / URL / 展开）**只有菜单节点才需要** —— 纯权限节点塞图标 / URL 没有意义。
    $menuBlockVisible = \App\Admin\Support\VisibleExpression::evaluate('type=menu', $visibleValues);
    // 「展开」只对**顶级菜单节点**有意义 —— 二级 / 三级菜单没有「二级」可平铺 → 不给它们这个设置。
    $expandBlockVisible = \App\Admin\Support\VisibleExpression::evaluate('type=menu&&parent_id=0', $visibleValues);
@endphp

    {{-- 名称在上、Route 在下（与列表列名同一口径） --}}
    <x-form.field name="title" :label="__('common.user.name')" />
    <x-form.field name="name" label="Route"
                  help="{{ __('admin.rbac.path_style_e_g_admin_user_create_plugin') }}" />

    {{-- 节点类型：选「菜单节点」→ 紧跟着出现「菜单展示」区 --}}
    <x-form.field type="select" name="type" :options="$typeOptions" :value="old('type', $typeValue)"  />

    <div data-visible="type=menu" class="border-t border-line pt-5 space-y-5 @if (! $menuBlockVisible) hidden @endif">
        <h3 class="text-sm font-semibold text-fg">{{ __('admin.rbac.menu_display') }}</h3>

        {{-- ⚠️ 图标必须落在框架固定图标集内 —— 清单外的图标字体里没有字形 → 静默渲染成空白；RuleForm 已接 TablerIconRule → 越界在保存时就报错。 --}}
        <x-form.field type="icon" name="menu_icon"
                      help="{{ __('admin.rbac.icons_outside_framework_set_render_blank') }}" />
        <x-form.field name="menu_url"  />

        <div data-visible="type=menu&&parent_id=0" @if (! $expandBlockVisible) class="hidden" @endif>
            <x-form.switch name="is_expand" :value="old('is_expand', $isCreate ? ($isExpandValue ?? 0) : $isExpandValue)"
                           :label="__('common.rbac.expand')"
                           :help="__('admin.rbac.flattens_second_level_menus_into_sidebar')" />
        </div>
    </div>

    {{-- Guard 与「归属」同一行 —— 「归属」存标识、展示名称；改归属 = 改 name 的插件前缀（RuleForm::normalizeInput() 处理）。 --}}
    <div class="grid grid-cols-1 md:grid-cols-2 gap-x-6 gap-y-5">
        <x-form.field type="select" name="guard" :options="$guardOptions" :value="old('guard', $isCreate ? 'admin' : $form->value('guard'))" />
        <x-form.field type="select" name="owner" :options="$ownerOptions" :value="old('owner', $isCreate ? ($ownerValue ?? 'system') : $ownerValue)"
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
