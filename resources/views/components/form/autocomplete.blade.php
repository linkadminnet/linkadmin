{{-- x-form.autocomplete —— 自动完成（preline 5 combobox）：静态候选 = 服务端渲染的 DOM（preline 只做前端过滤）；
     远端候选 = extend.apiUrl（按需拉取，候选模板由本组件按 apiFieldsMap 生成）。 --}}

@props([
    'name'        => null,
    'value'       => null,
    'options'     => [],
    'placeholder' => null,
    'disabled'    => false,
    'required'    => false,
    'rules'       => [],
    'extend'      => [],   // string|array —— HSComboBox 的 data-hs-combo-box JSON 配置（远端搜索等）
])

@php
    // 1. options 归一化 → [['label' => ..., 'value' => ...], ...]
    $items = [];
    foreach ((array) $options as $k => $v) {
        if (is_array($v)) {
            $label = (string) ($v['label'] ?? $v['text'] ?? $k);
            $val   = (string) ($v['value'] ?? $label);
        } else {
            $label = (string) $v;
            $val   = (string) $k;
        }
        $items[] = ['label' => $label, 'value' => $val];
    }

    // 2. 当前选中项（回显）
    $currentLabel = '';
    $currentValue = $value === null ? '' : (string) $value;
    foreach ($items as $it) {
        if ($currentValue !== '' && $it['value'] === $currentValue) {
            $currentLabel = $it['label'];
            break;
        }
    }

    // 3. extend → preline 配置（与 x-form.select 同口径）
    //   HTML5 约束属性（maxlength 等）归可见输入框，其余进 data-hs-combo-box 的 JSON。
    $extendConfig = [];
    if (is_string($extend)) {
        $decoded = json_decode($extend, true);
        $extendConfig = is_array($decoded) ? $decoded : [];
    } elseif (is_array($extend)) {
        $extendConfig = $extend;
    }
    $htmlAttrs = array_intersect_key($extendConfig, array_flip(['maxlength', 'minlength', 'pattern']));
    $hsOptions = array_diff_key($extendConfig, array_flip(['maxlength', 'minlength', 'pattern']));

    // 4. 远端模式（apiUrl）→ 补齐 preline 的必需项，缺一个就是「静默搜不到」
    $remote    = !empty($hsOptions['apiUrl']);
    $valueField = 'value';          // 静态候选的 stored-data 键 / 远端行 JSON 的取值字段
    if ($remote) {
        $hsOptions['apiSearchQuery'] = $hsOptions['apiSearchQuery'] ?? 'q';    // 不给 → 请求变成 ?null=xxx
        $hsOptions['apiDataPart']    = $hsOptions['apiDataPart'] ?? 'data';   // 框架信封：数组在 data 里
        $fields    = is_array($hsOptions['apiFieldsMap'] ?? null) ? $hsOptions['apiFieldsMap'] : [];
        $valueField = (string) ($fields['val'] ?? 'id');
        $titleField = (string) ($fields['title'] ?? 'name');

        if (empty($hsOptions['outputItemTemplate'])) {
            // preline 自带模板没有 data-hs-combo-box-value → 点一下就 TypeError；
            // 这里给一份「显示 label + 用 data-autocomplete-item 带值」的候选模板。
            $attrJson = json_encode(
                [['attr' => 'data-autocomplete-item', 'valueFrom' => $valueField]],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            $hsOptions['outputItemTemplate'] = '<div class="cursor-pointer px-3 py-2 text-sm text-fg transition hover:bg-surface-2" data-hs-combo-box-output-item>'
                . '<span data-hs-combo-box-output-item-attr=\'' . $attrJson . '\'>'
                . '<span data-hs-combo-box-output-item-field="' . e($titleField) . '" data-hs-combo-box-search-text data-hs-combo-box-value></span>'
                . '</span></div>';
        }
    }
    // ⚠️ 必须输出 **JSON 对象**（空数组 @json() 会渲染成 `[]` → preline 拿到数组当配置）。
    $hsConfig = (object) $hsOptions;

    // 5. rules → Parsley data-parsley-* attrs（全仓唯一的翻译点）
    if ($required && !in_array('required', $rules, true)) {
        $rules = array_merge(['required'], $rules);
    }
    //    ⚠️ 别在这里重抄一份 —— min/max 的语义随类型变、integer 不能译成 digits，抄歪一处就是「合法值被前端误拒」。
    $parsleyAttrs = \App\Common\Helpers\ParsleyAttrs::fromRules((array) $rules);
@endphp

<div
    class="relative inline-flex w-full"
    data-hs-combo-box='@json($hsConfig)'
    data-autocomplete
    data-autocomplete-value-field="{{ $valueField }}"
>
    <div class="relative w-full">
        <input
            type="text"
            role="combobox"
            aria-expanded="false"
            value="{{ $currentLabel }}"
            placeholder="{{ $placeholder ?? __('common.ui.type_search') }}"
            class="la-input w-full"
            data-hs-combo-box-input
            data-autocomplete-input
            autocomplete="off"
            @disabled($disabled)
            @foreach ($htmlAttrs as $__k => $__v) {{ $__k }}="{{ $__v }}" @endforeach
            {{
$attributes->except([
                   'name', 'value', 'options', 'placeholder', 'disabled', 'required', 'rules', 'extend',
               ])->merge(['class' => ''])
}}
        >
    </div>

    <input
        type="hidden"
        name="{{ $name }}"
        value="{{ $currentValue }}"
        data-autocomplete-value
        @foreach ($parsleyAttrs as $__k => $__v) {{ $__k }}="{{ $__v }}" @endforeach
    >

    {{-- ⚠️ 这里**必须**用内联 display:none（preline 的 combobox 用 style.display 控显隐，
         用 hidden 类的话 preline 把 style.display 置空后元素仍然被 hidden 挡住 → 下拉永远不出现） --}}
    <div
        class="absolute z-50 mt-1 w-full overflow-hidden rounded-md border border-line bg-surface shadow-card-lg"
        style="display: none"
        data-hs-combo-box-output
    >
        @if (!$remote)
            @foreach ($items as $it)
                <div
                    class="cursor-pointer px-3 py-2 text-sm text-fg transition hover:bg-surface-2"
                    tabindex="0"
                    data-hs-combo-box-output-item
                    data-autocomplete-item="{{ $it['value'] }}"
                    data-hs-combo-box-item-stored-data='@json(['value' => $it['value'], 'label' => $it['label']])'
                >
                    <span
                        data-hs-combo-box-search-text="{{ $it['label'] }}"
                        data-hs-combo-box-value>{{ $it['label'] }}</span>
                </div>
            @endforeach
        @endif
    </div>
</div>
