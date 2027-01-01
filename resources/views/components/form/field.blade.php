{{-- x-form-field —— item + 控件的动态组合（支持 constraints 数组）；⚠️ 本文件注释里提到组件一律写 [x-...] 形式。 --}}

@aware(['form' => null])
{{-- layout 从父 x-form 继承（整页横排只写一次）—— 调用方显式传的优先 --}}
@aware(['layout' => 'vertical'])

@props([
    'type'        => 'text',
    'name'        => null,
    // ★ label 默认 null — null 时自动从 FormData::labels() 拿,显式 override 永远赢
    'label'       => null,
    'value'       => null,
    'options'     => [],
    'placeholder' => null,
    'disabled'    => false,
    'readonly'    => false,
    // ★ required 默认 null：null = 调用方没指定（从 constraints 取默认）；true/false = 调用方写死，尊重调用方
    'required'    => null,
    // ★ 条件显示表达式（data-visible 口径）：字段=值 / 字段=值1,值2 / 字段>=23 / a=1&&b=2
    //   —— 不满足时整个字段隐藏，且内部控件 disabled（不参与必填校验、不提交）
    'visible'     => null,
    'rules'       => [],
    'help'        => null,
    'error'       => null,
    'extend'      => [],
    // ★ 字段错误槽位的映射键（如 values.app_name）—— 渲染空的 [data-error-for] 槽位，供 AJAX 的 422 错误按 key 填红字
    'errorFor'    => null,
    // ★ 控件 id —— 不传就按 `f-{name}` 推（多数控件组件都是这个约定）
    'id'          => null,
    // ★ type=upload 专用：单文件上限（MB）；null = 走 constraints / 组件默认
    'maxSize'     => null,
    // ★ type=textarea 专用：行数（extend['rows'] 优先）
    'rows'        => null,
    // ★ type=upload 专用：值语义（id=附件 id 列表 / url=文件路径 / text=文本）；null = 走 constraints['value_type'] 再回落 id
    'valueType'   => null,
    // ★ type=upload 专用：服务端上传策略名（config('upload.scopes')），如 image / cert；null = 走 constraints['scope'] 再回落 default
    'scope'       => null,
    // ★ type=fieldlist 专用：列定义（空数组 = 默认「键 / 值」两列）
    //   每项：['key' => '列名', 'label' => '表头', 'type' => 'text|number|select', 'options' => []]
    'columns'     => [],
    // ★ type=fieldlist 专用：值语义 —— 'map' = JSON 对象 {键: 值}（默认）
    //   'rows' = JSON 数组 [{列名: 值}, …]（自定义多列时自动切到 rows）
    'mode'        => 'map',
    // derivation 入参任选其一(优先级:constraints > form):
    'constraints' => [],
    // form 走 @aware 自动拿父 x-form 的整个 FormData 对象
    // layout:null = 继承父 x-form 的 layout（'vertical' 默认 / 'horizontal' label 与控件同行）
    'layout'      => null,
])

@php
    // ★@aware 让 form-field 自动从父表单拿 FormData
    $constraints = (array) $constraints;

    // 优先级 1:FormData(@aware 拿到)按 name 查约束 + value + label（options 不再自动取，显式 :options 或 constraints 兜底）
    if ($form instanceof \App\Admin\Support\Crud\FormData && $name) {
        $f = $form->field($name);
        $constraints = array_merge($constraints, $f['constraints']);
        if ($value === null && $f['value'] !== null) {
            $value = $f['value'];
        }
        if ($label === null) {
            $label = $form->labelFor($name);
        }
    }
    // 优先级 2:显式 :constraints="[...]" 已经最高

    // layout：'vertical'（label 在上）/ 'horizontal'（label 与控件同行）；@aware 已从父 x-form 继承，调用方显式写的优先
    $layout = $layout ?: 'vertical';

    // constraints 作为"缺省源"应用(不覆盖显式 prop)；★ extend 归一化成数组（调用方可能传 JSON 字符串）
    $extend = is_array($extend) ? $extend
        : (is_string($extend) ? (json_decode($extend, true) ?: []) : []);

    if (!empty($constraints) && is_array($constraints)) {
        // 1. required:仅当 $required === null 时,从 constraints 取
        if ($required === null && !empty($constraints['required'])) {
            $required = true;
        }
        // 2. type:仅当 caller 没指定非 text type 时,从 constraints 取
        if (!empty($constraints['type'])
            && $constraints['type'] !== 'text'
            && $type === 'text') {
            $type = $constraints['type'];
        }
        // 3. HTML5 attr(extend):caller 已有值 → 让 caller 赢
        foreach (['maxlength', 'minlength', 'pattern', 'min', 'max', 'step', 'accept'] as $__attr) {
            if (!empty($constraints[$__attr]) && empty($extend[$__attr])) {
                $extend[$__attr] = $constraints[$__attr];
            }
        }
    }

    // 最终 fallback:required 必须是 bool(false 视作"未 required")
    $required = (bool) ($required ?? false);

    // 值归一：标量控件（select / radio）按字符串比对 option key；多选（checkbox）的值是数组
    $cur = is_array($value) ? '' : (string) ($value ?? '');
    $curArr = [];
    if ($type === 'fieldlist') {
        /* ★ fieldlist 的值是「JSON 数组（每行一个对象）」→ 不能按多选语义 strval 一遍（数组元素是对象 → strval 报 "Array to string conversion" → 整页 500） */
        $curArr = [];
    } elseif (is_array($value)) {
        $curArr = array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $value);
    } elseif (is_string($value) && trim($value) !== '' && str_starts_with(trim($value), '[')) {
        $decoded = json_decode($value, true);
        $curArr = is_array($decoded)
            ? array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $decoded)
            : [];
    }

    // ★ switch 自带「左标题 + 说明 / 右开关」→ label 交给 switch 渲染，item 里别再来一份
    $itemLabel = $type === 'switch' ? null : $label;

    // 控件 id：不传就按 `f-{name}` 推（与各控件组件同口径）→ label 的 for 指向它，点击 label 就能聚焦控件。
    $controlId = $id ?: ($name ? 'f-'.$name : null);

    // 圆角默认 4px（对齐 .la-input / .la-select-toggle）；调用方自己写了任意圆角 → 不注入默认值
    //   （Tailwind 同优先级 utility 看样式表顺序，两个都写谁生效取决于编译顺序）。
    $__callerClass = $attributes->get('class', '');
    if (is_array($__callerClass)) {
        $__callerClass = implode(' ', $__callerClass);
    }
    $__hasOwnRadius = (bool) preg_match('/(?:^|[\s:])rounded(?:-[^\s]+)?(?:\s|$)/', (string) $__callerClass);
    $__radiusClass  = $__hasOwnRadius ? '' : 'rounded';

    // 颜色一律走设计 token（与 x-form.input 同一口径）
    $__inputClass = implode(' ', array_filter([
        'w-full', 'px-3', 'py-2', $__radiusClass,
        'border', 'border-line', 'bg-surface', 'text-sm', 'text-fg',
        'placeholder:text-faint', 'focus:border-primary', 'focus:ring-2',
        'focus:ring-primary/20', 'focus:outline-none',
        'disabled:opacity-60', 'disabled:cursor-not-allowed',
    ]));

    $__fileClass = implode(' ', array_filter([
        'block', 'w-full', 'text-sm', 'text-muted', 'file:mr-3',
        $__hasOwnRadius ? '' : 'file:rounded',
        'file:border-0', 'file:bg-primary-soft', 'file:px-3', 'file:py-2',
        'file:text-sm', 'file:font-medium', 'file:text-primary', 'hover:file:bg-primary/20',
    ]));

    // ★ options 优先级:caller 显式 :options → constraints 里派生（FormData 不再持有 options，自动取已移除）
    if ($type === 'select' && empty($options)) {
        if (!empty($constraints['options']) && is_array($constraints['options'])) {
            $options = $constraints['options'];
        }
    }

    // ★ 把原始 Laravel rules 透传给底层 x-input(走 Parsley)
    $derivedRules = is_array($constraints['_rules'] ?? null) ? $constraints['_rules'] : [];

    // ★ select 分支剔除 HTML5 约束属性：constraints 里的 maxlength/minlength/pattern/min/max/step 对 select **毫无意义**，
    //   而 x-select 会把整个 extend 当作 HSSelect 的 JSON 配置透传 → 这些键会混进 data-hs-select 里（表现为 "maxlength":64 这种看不懂的字段）。
    //   select 的长度/必填约束走 Parsley（data-parsley-*），由 rules/derivedRules 提供。
    if ($type === 'select') {
        $extend = array_diff_key(
            is_array($extend) ? $extend : [],
            array_flip(['maxlength', 'minlength', 'pattern', 'min', 'max', 'step', 'accept'])
        );
    }
@endphp

{{-- ★ switch 的**说明文字由 switch 自己渲染**（左标题 + 左说明 / 右开关）→ item 不要再渲染一遍（否则同一句出现两次） --}}
<x-form.item :label="$itemLabel" :name="$name" :for="$controlId" :required="$required" :help="$type === 'switch' ? null : $help" :error="$error" :error-for="$errorFor" :layout="$layout" :data-visible="$visible">
    @if ($type === 'select')
        {{-- ★ 多选（extend.isMultiple）→ name 补 `[]` —— 否则浏览器提交重复名，PHP 只保留最后一个值 → **多选静默只剩一项**。 --}}
        <x-form.select
            :id="$controlId"
            :name="($name && !empty($extend['isMultiple'])) ? $name.'[]' : $name"
            :options="$options"
            :value="$value"
            :disabled="$disabled"
            :required="$required"
            :rules="!empty($rules) ? $rules : $derivedRules"
            :extend="$extend"
        />

    @elseif (in_array($type, ['date', 'datetime', 'time']))
        <x-form.datepicker
            :name="$name"
            :value="$value"
            :disabled="$disabled"
            :readonly="$readonly"
            :required="$required"
            :rules="!empty($rules) ? $rules : $derivedRules"
            :extend="$extend"
        />

    @elseif ($type === 'textarea')
        <textarea
            id="{{ $controlId }}"
            name="{{ $name }}"
            placeholder="{{ $placeholder }}"
            @disabled($disabled)
            @if ($readonly) readonly @endif
            @if ($required) required @endif
            @if (!empty($extend['maxlength'])) maxlength="{{ $extend['maxlength'] }}" @endif
            @if (!empty($extend['minlength'])) minlength="{{ $extend['minlength'] }}" @endif
            rows="{{ (int) ($extend['rows'] ?? $rows ?? 3) }}"
            {{ $attributes->except(['type','name','label','value','options','placeholder','disabled','readonly','required','rules','help','error','extend','constraints','layout','columns','mode','errorFor','maxSize','rows'])->merge(['class' => $__inputClass]) }}>{{ $value }}</textarea>

    @elseif ($type === 'radio')
        {{-- 单选组 —— 候选取 options（键 = 提交值 / 值 = 显示名） --}}
        <div class="flex flex-wrap items-center gap-5 pt-1.5">
            @foreach ((array) $options as $ov => $ol)
                <x-form.radio
                    :name="$name"
                    :value="$ov"
                    :label="$ol"
                    :checked="$cur === (string) $ov"
                    :required="$required"
                    :disabled="$disabled"
                />
            @endforeach
        </div>

    @elseif ($type === 'switch')
        {{-- 开关 = 左右结构（x-form.switch 自带「左标题 + 说明 / 右开关」与 hidden 兜底值 0）—— label 已在 item 外层交给它渲染 --}}
        <x-form.switch
            :name="$name"
            :label="$label"
            :help="$help"
            :value="$cur !== '' ? $cur : 0"
            :disabled="$disabled"
        />

    @elseif ($type === 'checkbox')
        {{-- 多选组 —— 提交的是数组（`name[]`）；值是 JSON 数组文本
             ⚠️ :required 传下去 → 组件给每个框加 data-parsley-required（**不给原生 required**）→ 同名 checkbox 被 Parsley 合成一个 FieldMultiple → 语义是「至少勾一个」 --}}
        <div class="flex flex-wrap items-center gap-5 pt-1.5">
            @foreach ((array) $options as $ov => $ol)
                <x-form.checkbox
                    :name="$name.'[]'"
                    :value="$ov"
                    :label="$ol"
                    :checked="in_array((string) $ov, $curArr, true)"
                    :disabled="$disabled"
                    :required="$required"
                />
            @endforeach
        </div>

    @elseif ($type === 'editor')
        {{-- 富文本 —— 走 x-form.editor（编辑器由前端按需装载） --}}
        <x-form.editor
            :name="$name"
            :value="$value"
            :rows="(int) ($extend['rows'] ?? $rows ?? 10)"
            :disabled="$disabled"
            :readonly="$readonly"
            :required="$required"
        />

    @elseif ($type === 'file')
        {{--file input 统一进 form-field（表单字段件里渲染，不在业务视图里手写） --}}
        <input
            id="{{ $controlId }}"
            type="file"
            name="{{ $name }}"
            @if (!empty($extend['accept'])) accept="{{ $extend['accept'] }}" @endif
            @disabled($disabled)
            @if ($required) required @endif
            {{-- 表单带 novalidate → 浏览器原生必填不生效 → 同时给 Parsley 一份 --}}
            @if ($required) data-parsley-required="true" @endif
            {{ $attributes->except(['type','name','label','value','options','placeholder','disabled','readonly','required','rules','help','error','extend','constraints','layout'])->merge(['class' => $__fileClass]) }}
        >

    @elseif ($type === 'upload')
        {{-- LinkAdmin 自研风格上传控件（文本框 + 预览 + 单/多文件）；⚠️ value-type=url 时提交的是文件路径（不是附件 id）—— 业务表存路径时用。 --}}
        <div data-form-keep-enabled>
            <x-form.upload
                name="{{ $name }}"
                :value="$value"
                :value-type="$valueType ?? ($constraints['value_type'] ?? 'id')"
                :accept="$extend['accept'] ?? ''"
                :multiple="!empty($constraints['multiple'])"
                :max-files="$constraints['max_files'] ?? 10"
                :max-size="$maxSize ?? ($constraints['max_size'] ?? 10)"
                :scope="$scope ?? ($constraints['scope'] ?? 'default')"
                :local="$constraints['local'] ?? false"
                :private="$constraints['private'] ?? false"
                :internal="$constraints['internal'] ?? false"
                :picker="$constraints['picker'] ?? true"
                :preview="$constraints['preview'] ?? true"
                :params="$constraints['params'] ?? []"
            />
        </div>

    @elseif ($type === 'icon')
        {{-- 图标字段：字形图标（网格选择 / 手动填写）；⚠️ 不支持图片 —— 菜单图标是字体图标，值里塞 URL 不会渲染成图片。 --}}
        <x-form.icon
            name="{{ $name }}"
            :value="$value"
            :disabled="$disabled"
            :readonly="$readonly"
            :required="$required"
            :rules="!empty($rules) ? $rules : $derivedRules"
            :extend="$extend"
            :help="$help"
        />

    @elseif ($type === 'fieldlist')
        {{-- ★ 动态字段列表（框架组件 x-fieldlist）：可动态增删行 + 拖拽排序，提交的是隐藏字段里的 JSON 字符串。
        ⚠️ 容器挂 data-form-keep-enabled：form.js 的 excludeHiddenInputs() 会把隐藏字段禁用掉。 --}}
        <div data-form-keep-enabled>
            <x-form.fieldlist
                name="{{ $name }}"
                :value="$value"
                :columns="$columns"
                :mode="$mode"
                :min="$constraints['min_rows'] ?? 0"
                :max="$constraints['max_rows'] ?? 20"
                :placeholder="$placeholder"
                :required="$required"
                :readonly="$readonly"
                :disabled="$disabled"
            />
            {{-- ⚠️ **不要再把 help 传给 fieldlist** —— [x-form.item] 已经渲染了一遍（控件下方那行灰字）→ 两边都渲染 = **同一句帮助文字出现两次**。 --}}
        </div>

    @else
        {{-- 默认 text / number / email / tel / password / url / search / ... --}}
        <x-form.input
            :id="$controlId"
            :type="$type"
            :name="$name"
            :value="$value"
            :placeholder="$placeholder"
            :disabled="$disabled"
            :readonly="$readonly"
            :required="$required"
            :rules="!empty($rules) ? $rules : $derivedRules"
            :extend="$extend"
        />
    @endif
</x-form.item>
