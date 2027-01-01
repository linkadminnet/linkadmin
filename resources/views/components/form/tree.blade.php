{{-- x-form.tree —— 树形选择（preline 5 tree-view + 框架折叠交互）；⚠️ 提交的是复选框 name[]（每节点一个，value = 节点 value），不需要额外隐藏域。 --}}

@props([
    'name'     => null,
    'nodes'    => [],
    'checked'  => [],
    'expanded' => false,   // 根节点是否默认展开
])

@php
    $checkedList = array_map('strval', (array) $checked);
    // preline tree-view 配置：checkbox 级联 + 勾目录自动带上子节点
    $treeCfg = json_encode(
        ['controlBy' => 'checkbox', 'autoSelectChildren' => true],
        JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    );
@endphp

<div
    class="text-sm {{ $attributes->get('class') }}"
    data-hs-tree-view='{!! $treeCfg !!}'
    data-tree
    data-form-keep-enabled
    {{ $attributes->except('class') }}
>
    @include('components.form._tree-node', [
        'nodes'    => (array) $nodes,
        'depth'    => 0,
        'name'     => $name,
        'checked'  => $checkedList,
        'expanded' => (bool) $expanded,
    ])
</div>
