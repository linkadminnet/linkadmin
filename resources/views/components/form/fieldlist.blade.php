{{-- x-fieldlist —— 动态字段列表（键值对 / 多列行），框架层通用控件；⚠️ 书写约定：注释里的 @ 指令用 @@ 转义、<x-...> 用 [x-...] 写法。 --}}

@props([
    'name'        => null,
    'value'       => null,
    'columns'     => null,
    'mode'        => 'map',
    'min'         => 0,
    'max'         => 20,
    'help'        => null,
    'placeholder' => null,
    'required'    => false,
    'readonly'    => false,
    'disabled'    => false,
    'addLabel'    => null,
    'keyLabel'    => null,
    'valueLabel'  => null,
])

@php
    $name = (string) ($name ?? 'fieldlist');
    $mode = in_array($mode, ['map', 'rows'], true) ? $mode : 'map';

    // value 可能是 JSON 字符串（DB 列没 cast / old() 回填的就是原始字符串）→ 先解出来
    if (is_string($value) && $value !== '') {
        $decoded = json_decode($value, true);
        if (is_array($decoded)) {
            $value = $decoded;
        }
    }

    // ===== 列定义 =====
    $cols = [];
    if (is_array($columns) && $columns !== []) {
        // 自定义多列 → 强制 rows 模式（多列没法用 {键: 值} 表达）
        $mode = 'rows';
        foreach ($columns as $c) {
            if (!is_array($c) || empty($c['key'])) continue;
            $type = (string) ($c['type'] ?? 'text');
            $extend = (array) ($c['extend'] ?? []);

            // ⚠️ **dateMin 默认放行到过去** —— preline 的 HSDatepicker 默认 dateMin = 今天
            //    （datepicker/core.ts：`dateMin ?? today`）→ 过去的日期**根本选不了**
            //    （授权区间 / 补录日期 / 出生日期这类场景直接用不了）。
            //    与 [x-form.datepicker] 同款兜底；调用方自己写了 dateMin 就不动。
            if ($type === 'datepicker' && empty($extend['dateMin'])) {
                $extend['dateMin'] = '1970-01-01';
            }

            $cols[] = [
                'key'         => (string) $c['key'],
                'label'       => (string) ($c['label'] ?? $c['key']),
                'type'        => $type,
                'options'     => (array) ($c['options'] ?? []),
                'placeholder' => $c['placeholder'] ?? null,
                // ★ type=datepicker 专用：HSDatepicker 配置（dateFormat / dateLocale / dateMax …）
                'extend'      => $extend,
            ];
        }
    }
    if ($cols === []) {
        // 默认两列：键 / 值（上游 fieldlist 口径）
        $cols = [
            ['key' => 'key',   'label' => $keyLabel ?? __('common.ui.key'), 'type' => 'text', 'options' => [], 'placeholder' => $placeholder],
            ['key' => 'value', 'label' => $valueLabel ?? __('common.ui.value'), 'type' => 'text', 'options' => [], 'placeholder' => $placeholder],
        ];
    }

    // ===== 初值 → JSON =====
    // map 模式初值两种形态都吃：{键: 值} 映射 或 [{key, value}] 行数组
    if ($mode === 'map') {
        $map = [];
        if (is_array($value) && $value !== []) {
            if (array_is_list($value)) {
                foreach ($value as $r) {
                    if (!is_array($r)) continue;
                    $k = (string) ($r['key'] ?? '');
                    if ($k === '') continue;
                    $map[$k] = is_scalar($r['value'] ?? null) ? (string) $r['value'] : '';
                }
            } else {
                foreach ($value as $k => $v) {
                    $k = (string) $k;
                    if ($k === '') continue;
                    $map[$k] = is_scalar($v)
                        ? (string) $v
                        : (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
            }
        }
        $json = (string) json_encode($map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } else {
        $rows = is_array($value) ? array_values($value) : [];
        $json = (string) json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    // 行模板 id（页面内唯一）
    $tplId = 'fl-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', $name) . '-' . uniqid();

    $addLabel = $addLabel ?? __('common.ui.add_row');
    $inputClass = 'w-full rounded border border-line bg-surface px-3 py-2 text-sm text-fg '
        . 'placeholder:text-faint focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20 '
        . 'disabled:cursor-not-allowed disabled:opacity-60';
    // ★ 日期列（type=datepicker）专用：左侧留出日历图标的位置
    //   ⚠️ 右内边距交给 px-3 就好，**不要再单加一个右侧内边距类** ——
    //      框架产物里没有它，会白编一次 CSS。
    //   ⚠️ 注释里别写任何**类名形态**的词 —— Tailwind 扫的是 blade 原文，
    //      注释里出现的类名照样会被编进产物（框架的老坑）。
    $dateInputClass = 'hs-datepicker w-full rounded border border-line bg-surface px-3 py-2 pl-9 text-sm text-fg '
        . 'placeholder:text-faint focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20 '
        . 'disabled:cursor-not-allowed disabled:opacity-60';
@endphp

<div
    data-fc="fieldlist"
    data-fc-name="{{ $name }}"
    data-fc-template="#{{ $tplId }}"
    data-fc-mode="{{ $mode }}"
    data-fc-min="{{ (int) $min }}"
    data-fc-max="{{ (int) $max }}"
    {{ $attributes->merge(['class' => 'w-full overflow-x-auto rounded-md border border-line']) }}
>
    {{-- ⚠️ table 必须是 root 直接子元素 —— fieldlist.js serialize() 按最近的 tbody 下 tr[data-fc-row] 取行，多包一层 div 就取不到 → hidden 为空。 --}}
    <table class="w-full text-sm">
        <thead class="bg-surface-2 text-xs text-muted">
            <tr>
                @foreach ($cols as $col)
                    <th class="px-3 py-2 text-left font-medium">{{ $col['label'] }}</th>
                @endforeach
                <th class="w-20 px-3 py-2 text-right font-medium">{{ __('common.ui.action') }}</th>
            </tr>
        </thead>
        <tbody>
            {{-- ★ 追加行容器 —— shared/widgets/fieldlist.js 把新行插在它**前面**（class 名不能改） --}}
            <tr class="la-fl-add-row">
                <td colspan="{{ count($cols) + 1 }}" class="px-3 py-2">
                    <button
                        type="button"
                        data-fc-add
                        class="inline-flex items-center gap-1.5 rounded border border-line bg-surface px-3 py-1.5 text-sm font-medium text-fg hover:bg-surface-2 focus:outline-none focus:ring-2 focus:ring-primary/20"
                    >
                        <i class="ti ti-plus align-middle"></i>
                        {{ $addLabel }}
                    </button>
                </td>
            </tr>
        </tbody>
    </table>

    {{-- ★ 行模板（克隆用）：占位符由 shared/widgets/fieldlist.js 的受限 replace 渲染
         （只认 name / index / row.*，不 eval、不拼 HTML） --}}
    <template id="{{ $tplId }}">
        <tr>
            @foreach ($cols as $col)
                <td class="px-3 py-2 align-middle">
                    @if ($col['type'] === 'select')
                        {{-- ★ 下拉列：框架统一的 [x-form.select]（preline HSSelect）。行是克隆进 DOM 的 → select.js 的 MutationObserver 接管；
                        ⚠️ 行内控件不带 name（与其它列一致 —— 只有隐藏字段参与提交）。 --}}
                        <x-form.select
                            data-fc-col="{{ $col['key'] }}"
                            :options="['' => ''] + $col['options']"
                            :disabled="$disabled"
                        />
                    @elseif ($col['type'] === 'datepicker')
                        {{-- ★ 日期列：用框架统一的 HSDatepicker（preline 5 + vanilla-calendar-pro）。
                        ⚠️ 行内 input 不带 name（与其它列一致 —— 只有隐藏字段参与提交，避免 PHP 里「同名数组 + 同名 JSON 字符串」打架）。 --}}
                        <div class="relative">
                            <input
                                type="text"
                                readonly
                                data-fc-col="{{ $col['key'] }}"
                                data-hs-datepicker='@json($col['extend'] ?: ['dateFormat' => 'YYYY-MM-DD'])'
                                value="<%=row.{{ $col['key'] }}%>"
                                placeholder="{{ $col['placeholder'] ?: __('common.ui.select_date') }}"
                                class="{{ $dateInputClass }}"
                                @disabled($disabled)
                            >
                            <svg
                                class="absolute left-1 top-1/2 -translate-y-1/2 size-4 text-faint pointer-events-none shrink-0"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                viewBox="0 0 24 24"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                aria-hidden="true"
                            >
                                <path d="M8 7V3m8 4V3M3 11h18M5 21h14a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2z"></path>
                            </svg>
                        </div>
                    @else
                        <input
                            type="{{ $col['type'] }}"
                            data-fc-col="{{ $col['key'] }}"
                            value="<%=row.{{ $col['key'] }}%>"
                            placeholder="{{ $col['placeholder'] }}"
                            class="{{ $inputClass }}"
                            @readonly($readonly)
                            @disabled($disabled)
                        >
                    @endif
                </td>
            @endforeach
            <td class="px-3 py-2 align-middle">
                <div class="flex items-center justify-end gap-1">
                    {{-- 拖动手柄用**内联 SVG**（图标字体没加载时是零宽高 → 看着像没有手柄） --}}
                    <button
                        type="button"
                        data-fc-drag
                        draggable="true"
                        title="{{ __('common.ui.drag_reorder') }}"
                        class="inline-flex size-7 cursor-grab items-center justify-center rounded border border-line bg-surface text-faint hover:text-muted"
                    >
                        <svg class="size-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
                            <path stroke-linecap="round" d="M9 5h.01M9 12h.01M9 19h.01M15 5h.01M15 12h.01M15 19h.01" />
                        </svg>
                    </button>
                    <button
                        type="button"
                        data-fc-remove
                        title="{{ __('common.ui.remove_row') }}"
                        class="inline-flex size-7 items-center justify-center rounded border border-line bg-surface text-faint hover:border-rose-300 dark:hover:border-rose-500/30 hover:text-rose-600"
                    >
                        <i class="ti ti-x align-middle"></i>
                    </button>
                </div>
            </td>
        </tr>
    </template>

    {{-- ★ 真正提交的字段：JSON 字符串（服务端 json_decode 即可） --}}
    <input type="hidden" name="{{ $name }}" value="{{ $json }}" data-fc-hidden>

    @if ($help)
        <p class="mt-1 text-[11px] text-faint">{{ $help }}</p>
    @endif
</div>
