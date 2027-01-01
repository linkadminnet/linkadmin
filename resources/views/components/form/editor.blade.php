{{-- editor —— 富文本编辑器字段：只加 class="editor"，具体用哪个编辑器由 sys_setting.editor.active 决定（业务零改动）；preset / options 由各 addon 自己解释。
⚠️ 外层 .editor-field 是稳定锚点：编辑器接管后会替换掉 textarea，业务按场景写 CSS 就锚在这一层。 --}}
@props([
    'name' => 'content',
    'value' => '',
    'hint' => null,
    'rows' => 10,
    'editor' => null,
    'preset' => null,
    'options' => null,
    'disabled' => false,
    'readonly' => false,
    'required' => false,
])

@php
    $editorClass = $editor ? trim($editor) : '';
@endphp

<div class="editor-field"
    @if ($preset) data-editor-preset="{{ $preset }}" @endif
    @if ($options !== null) data-editor-options='@json($options)' @endif>
    <textarea
        id="f-{{ $name }}"
        name="{{ $name }}"
        rows="{{ $rows }}"
        {{ $attributes->merge(['class' => 'editor ' . $editorClass . ' w-full rounded border border-line bg-surface px-3 py-2 text-sm text-fg placeholder:text-muted focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20 disabled:opacity-60 disabled:cursor-not-allowed']) }}
        @if ($editor) data-editor="{{ trim($editor) }}" @endif
        @if ($hint) placeholder="{{ $hint }}" @endif
        @if ($required) required @endif
        {{-- ⚠️ **别给 data-parsley-required** —— 富文本编辑器的值是在**提交那一刻**才 sync 回 textarea 的（冒泡监听挂在 document 上），
             而 form.js 的校验挂在 **form 元素**上 ⇒ 校验时 textarea 还是空的 → **必填的富文本字段永远提交不了**；required 由编辑器自己接管。 --}}
        @disabled($disabled)
        @if ($readonly) readonly @endif>{{ $value }}</textarea>
</div>

@error($name)
    <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
@enderror
