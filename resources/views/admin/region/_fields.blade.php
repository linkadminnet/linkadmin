{{-- 地区表单字段（新增 / 编辑共用）。 --}}
        <div class="grid grid-cols-1 md:grid-cols-2 gap-x-6 gap-y-5">
            <x-form.field name="code" :help="__('admin.region.region_number_unique_e_g_110000_110100')" />
            <x-form.field name="name" />
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-x-6 gap-y-5">
            {{-- 父级（支持搜索）—— ⚠️ preline 构造时快照了 options，别在 JS 里动态重建 option；父级选「无」= 顶级 → 等级只能是「省」；必须包一层 [x-form.item]（父级组件只出控件，不自带 label）。 --}}
            <x-form.item :label="__('common.region.parent')" name="parent_id">
                <x-form.parent-select
                    :options="$parentIdOptions ?? []"
                    :value="$form->value('parent_id') ?? 0"
                    :top-label="__('admin.rbac.none')"
                />
            </x-form.item>

            {{-- 等级 —— 选项由 JS 按父级联动重建（父级的下一级；无父级 = 省）；下拉项自带「省 (province)」→ 不再另写说明。 --}}
            <x-form.field type="select" name="level" :options="$levelOptions" />
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-x-6 gap-y-5">
            <x-form.field type="number" name="weight" :help="__('admin.region.larger_number_earlier_appears')" />
            <x-form.field type="select" name="status" :options="$statusOptions" />
        </div>
