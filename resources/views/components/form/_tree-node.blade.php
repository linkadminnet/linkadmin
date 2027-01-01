{{-- x-form.tree 的递归节点 partial（不是组件，别写成 [x-...] 用法）；变量：$nodes = 当前层节点 array<int, array{label, value, children?}>。 --}}
@foreach ($nodes as $node)
    @php
        $nodeValue   = (string) ($node['value'] ?? '');
        $nodeLabel   = (string) ($node['label'] ?? '');
        $nodeNote    = (string) ($node['note'] ?? '');
        $hasChildren = ! empty($node['children']);
        // ⚠️ 节点可标 disabled（业务上不可选的那一项）：
        //    · input disabled → **不参与表单提交**（禁选项不会混进提交值）
        //    · item 加 .disabled 类 → preline tree-view 的级联会**跳过**它（父节点勾选不带上它）
        $isDisabled  = ! empty($node['disabled']);
        // 禁选的节点**一律不显示为勾选**（禁选 = 不该看起来像已授予）
        $isChecked   = ! $isDisabled && in_array($nodeValue, $checked, true);
        // 半选（父节点只勾了部分子项）—— indeterminate 是 **DOM 属性**，HTML 没有对应 attribute
        //   → 服务端只能渲染成 data-indeterminate="1"，由 resources/js/shared/widgets/tree.js 在 bind 时还原
        $isIndet     = ! empty($node['indeterminate']);
        // hidden → 不显示（节点仍在 DOM 里，供 JS 按条件显隐）
        $isHidden    = ! empty($node['hidden']);
        $nodeAttrs   = (array) ($node['attrs'] ?? []);
        $itemJson    = json_encode([
            'value'      => $nodeValue,
            'isDir'      => $hasChildren,
            'isSelected' => $isChecked,
        ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $itemClass   = trim(($isDisabled ? 'disabled' : '') . ' ' . ($isHidden ? 'hidden' : ''));
    @endphp

    <div
        data-hs-tree-view-item='{!! $itemJson !!}'
        class="{{ $itemClass }}"
        @foreach ($nodeAttrs as $__k => $__v) {{ $__k }}="{{ $__v }}" @endforeach
        @if ($hasChildren) role="treeitem" aria-expanded="{{ $depth === 0 && $expanded ? 'true' : 'false' }}" @endif
    >
        <div class="flex w-full items-center gap-1 rounded-md pr-2.5 transition hover:bg-surface-2">
            @if ($hasChildren)
                <button
                    type="button"
                    data-tree-toggle
                    class="flex h-8 w-6 shrink-0 items-center justify-center rounded text-faint"
                    aria-label="{{ __('common.ui.expand_collapse') }}"
                >
                    <svg
                        class="h-3.5 w-3.5 transition-transform"
                        style="transform: rotate(-90deg)"
                        fill="none"
                        viewBox="0 0 24 24"
                        stroke-width="2"
                        stroke="currentColor"
                    >
                        <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5" />
                    </svg>
                </button>
            @else
                <span class="h-8 w-6 shrink-0"></span>
            @endif

            <label class="flex flex-1 cursor-pointer items-center gap-2 py-1.5 text-sm text-fg">
                <input
                    type="checkbox"
                    name="{{ $name }}[]"
                    value="{{ $nodeValue }}"
                    class="h-3.5 w-3.5 rounded border-line text-primary {{ $isDisabled ? 'opacity-40 cursor-not-allowed' : '' }}"
                    @checked($isChecked)
                    @disabled($isDisabled)
                    @if ($isIndet) data-indeterminate="1" @endif
                >
                <span class="truncate {{ $isDisabled ? 'opacity-40' : '' }}">{{ $nodeLabel }}</span>
                @if ($nodeNote !== '')
                    <span class="ml-auto shrink-0 font-mono text-[10px] text-faint">{{ $nodeNote }}</span>
                @endif
            </label>
        </div>

        @if ($hasChildren)
            {{-- ⚠️ 子容器不能用 hidden（display:none）折叠：form.js 的 excludeHiddenInputs() 会把 display:none 祖先里的 input 全部 disabled
            → 折叠分支里勾的项静默丢失。用 h-0 + overflow-hidden（display 仍是 block）+ inert。 --}}
            <div
                class="ms-4 border-s border-line ps-2 h-0 overflow-hidden"
                data-tree-children
                @if (!($depth === 0 && $expanded)) inert @endif
            >
                @include('components.form._tree-node', [
                    'nodes'    => $node['children'],
                    'depth'    => $depth + 1,
                    'name'     => $name,
                    'checked'  => $checked,
                    'expanded' => false,
                ])
            </div>
        @endif
    </div>
@endforeach
