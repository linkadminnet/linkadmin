{{-- 字段级按钮（config.php 字段声明的 buttons 列表，渲染在控件右侧）；action = copy（复制本字段的值）或 post（POST 一个 URL），行为由 static/admin/mods/addon/config.js 接管。
     ⚠️ 只能渲染 button type="button" 不能套表单：字段在分组 form 内部，嵌套 form 会被浏览器丢掉 ⇒ 点了没反应（零报错）。 --}}

@php
    $buttons = (array) ($item['buttons'] ?? []);
@endphp

@if (! empty($buttons))
    <div class="flex shrink-0 items-center gap-2">
        @foreach ($buttons as $btn)
            @php
                $label = trim((string) ($btn['label'] ?? ''));
                $action = (string) ($btn['action'] ?? 'post');
                $icon = trim((string) ($btn['icon'] ?? ''));
                $variant = (string) ($btn['variant'] ?? 'default');
                $variant = in_array($variant, ['primary', 'default', 'danger', 'success', 'info', 'warn'], true) ? $variant : 'default';
                $url = trim((string) ($btn['url'] ?? ''));
                $confirm = trim((string) ($btn['confirm'] ?? ''));
                $confirmTitle = trim((string) ($btn['confirmTitle'] ?? ''));
                $notify = trim((string) ($btn['notify'] ?? ''));
                $perm = trim((string) ($btn['perm'] ?? ''));
            @endphp

            @if ($label !== '')
                <button
                    type="button"
                    class="la-btn-{{ $variant }} la-btn-adjacent"
                    data-config-action="{{ $action }}"
                    @if ($action === 'copy') data-config-copy="{{ $fieldName }}" @endif
                    @if ($url !== '') data-config-url="{{ $url }}" @endif
                    @if ($confirm !== '') data-config-confirm="{{ $confirm }}" @endif
                    @if ($confirmTitle !== '') data-config-confirm-title="{{ $confirmTitle }}" @endif
                    @if ($notify !== '') data-config-notify="{{ $notify }}" @endif
                    {{-- ⚠️ 给了 perm 就渲染 data-perm —— 框架按权限把按钮从 DOM 里摘掉（没权限的人看不到，而不是点了吃 403）。 --}}
                    @if ($perm !== '') data-perm="{{ $perm }}" @endif
                >
                    @if ($icon !== '')<i class="{{ $icon }} mr-1"></i>@endif{{ $label }}
                </button>
            @endif
        @endforeach
    </div>
@endif
