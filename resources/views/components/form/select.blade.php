{{-- x-form.select —— HSSelect 下拉字段（直接 props + extend JSON；懒加载初始化）；⚠️ 书写约定：指令用 @@ 转义、组件写 [x-...]。 --}}

@props([
    'name'      => null,
    'options'   => [],
    'value'     => null,
    'disabled'  => false,
    'readonly'  => false,
    'required'  => false,
    'rules'     => [],
    'extend'    => [],   // string|array —— HSSelect data-hs-select JSON 配置（覆盖全部非 props 项）
    'wrapper'   => '',   // string —— 追加到 preline 生成的 wrapper 上的 class
                            //   （wrapper 宽度/形态由它控制：'la-select-inline' 行内自适应、'la-select-compact' 紧凑；也可直接写 Tailwind 工具类）
])

@php
    // 1. required=true 快捷方式 → 注入 'required' 到 rules
    if ($required && !in_array('required', $rules, true)) {
        $rules = array_merge(['required'], $rules);
    }

    // 2. extend → data-hs-select JSON（核心：组件只暴露极简 props，其余走 extend）
    $extendConfig = [];
    if (is_string($extend)) {
        $decoded = json_decode($extend, true);
        $extendConfig = is_array($decoded) ? $decoded : [];
    } elseif (is_array($extend)) {
        $extendConfig = $extend;
    }

    // ★ **必填 ⇒ 空选项不进候选列表** —— 「— 请选择 —」在必填字段上是个**选了也过不了校验**的项；
    //    ⚠️ **option 仍留在 DOM 里**：值该为空时还是为空（首个 option 不会被浏览器默认选中），required 校验也才报得出字段级红字。
    //    preline 侧对应 `optionAllowEmptyOption: false`（框架默认 true —— 页面自己的 extend 可以覆盖它）。
    if (in_array('required', $rules, true)) {
        $extendConfig['optionAllowEmptyOption'] = false;
    }

    // ⚠️ 必须输出 **JSON 对象**，不能是数组：PHP 空数组会被渲染成 `[]`，select.js 的 mergeCommonClasses 拿到数组后
    //    Object.assign 会把 class 挂成数组的具名属性，JSON.stringify 再把具名属性全丢掉 → 样式整个失效，下拉框渲染成裸 div。
    //    (object) 归一化：空数组 → `{}`；关联数组 → `{"k":"v"}`。
    $hsConfig = (object) $extendConfig;

    // wrapper class（preline 生成的容器）：原生 select 的 class 由调用方传（$attributes），但 preline 会把它
    //   移进一个自己生成的 wrapper —— wrapper 的宽度/形态没人能改，这里把 wrapper prop 追加到 wrapperClasses（库侧会再补上 la-select-wrapper 基类）。
    if (trim((string) $wrapper) !== '') {
        $extendConfig['wrapperClasses'] = trim(
            (isset($extendConfig['wrapperClasses']) ? (string) $extendConfig['wrapperClasses'] . ' ' : '')
            . (string) $wrapper
        );
        $hsConfig = (object) $extendConfig;
    }

    // id：允许调用方覆盖（默认 f-{name}）—— 有些页面的 JS 用 getElementById 取这个 select，原生 id 换成组件后若被覆盖成 f-xxx，JS 就找不到元素了；
    //   ⚠️ 既没有 id 也没有 name 时**不渲染 id** —— 否则会渲染出重复的 id="f-"（同一个表单里有多行同款控件时，getElementById 只会命中第一个）。
    $selectId = $attributes->get('id') ?: ($name ? 'f-' . $name : null);

    // rules → Parsley data-parsley-* attrs（全仓唯一的翻译点）
    //    ⚠️ 别在这里重抄一份 —— min/max 的语义随类型变、integer 不能译成 digits，抄歪一处就是「合法值被前端误拒」。
    $parsleyAttrs = \App\Common\Helpers\ParsleyAttrs::fromRules((array) $rules);
    // 骨架（preline 接管前的占位）：⚠️ **首屏没有 preline 的 toggle** ⇒ 原生 select 是零宽隐藏的
    //   ⇒ 工具条/卡片头里 select 旁边的兄弟元素会在 preline 接管的那一刻**整体位移**；
    //   这里 SSR 一个**与最终 toggle 同款**的骨架 ⇒ 首屏宽度/外观与最终态一致 ⇒ 零位移（接管后由 CSS 自动藏掉）。
    $holderClasses = trim('la-select-wrapper la-select-holder ' . (string) ($extendConfig['wrapperClasses'] ?? ''));

    // 骨架里显示什么 = 当前选中值（多选 = 「已选 N 项」）
    $selectedLabel = '';
    if (! empty($extendConfig['isMultiple'])) {
        $selectedLabel = count((array) $value) > 0 ? '已选 ' . count((array) $value) . ' 项' : '';
    } elseif ($value !== null && $value !== '') {
        foreach ((array) $options as $__k => $__v) {
            if ((string) $__k === (string) $value) {
                $selectedLabel = (string) $__v;
                break;
            }
        }
    }
    if ($selectedLabel === '' && ! empty($extendConfig['placeholder'])) {
        $selectedLabel = (string) $extendConfig['placeholder'];
    }
@endphp


{{-- ⚠️ holder 是**服务端就有的占位容器**：宽度由 wrapper 类决定（与 preline 的 wrapper 同款）⇒ 首屏就占住位置；preline 接管后宽度一致 ⇒ 零位移。 --}}
<div class="{{ $holderClasses }}">
    <div class="la-select-toggle la-select-skeleton" aria-hidden="true">
        <span class="truncate">{{ $selectedLabel }}</span>
    </div>

    <select
    @if ($selectId) id="{{ $selectId }}" @endif
    @if ($name !== null && $name !== '') name="{{ $name }}" @endif
    @disabled($disabled)
    @if ($readonly) readonly @endif
    @if (!empty($extendConfig['isMultiple'])) multiple @endif
    @foreach ($parsleyAttrs as $__k => $__v) {{ $__k }}="{{ $__v }}" @endforeach
    data-hs-select='@json($hsConfig)'
    {{
$attributes->except([
            'name', 'id', 'options', 'value', 'disabled', 'readonly', 'required', 'rules', 'extend', 'wrapper',
        ])->merge(['class' => 'hidden'])
}}
>
    {{-- ⚠️ **多选不渲染占位项** —— 多选没有「空选项」这个概念：那条 value="" 的 option 会被 preline 收进候选列表，
         且「一个都没选」时浏览器默认选中它 ⇒ 看着像「--请选择-- 被选中了」；空态由 toggle 上的占位文案表达。 --}}
    @if (!empty($extendConfig['placeholder']) && empty($extendConfig['isMultiple']))
        <option value="">{{ $extendConfig['placeholder'] }}</option>
    @endif
    @foreach ($options as $k => $v)
        <option value="{{ $k }}" @selected(in_array((string)$k, array_map('strval', (array)$value), true))>
            {{ $v }}
        </option>
    @endforeach
    </select>
</div>
