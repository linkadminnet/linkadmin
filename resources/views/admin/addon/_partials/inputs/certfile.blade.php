{{-- ⚠️ 私钥必须是 PKCS#8（-----BEGIN PRIVATE KEY-----）—— PKCS#1 会被 get_private_cert() 的 wordwrap 分支重组坏掉。 --}}
@php
    $strValue = (string) $value;
    $oldValue = old(str_replace(['[', ']'], ['.', ''], $name));
    if ($oldValue !== null && $oldValue !== '') {
        $strValue = (string) $oldValue;
    }

    // 值里含 PEM 头 → 判定为「内容形态」（存量兼容）；否则是「路径形态」
    $isContent = str_contains($strValue, '-----BEGIN');

    // ⚠️ internal = 只有程序能读（落内部目录，永不上云）；证书永远私有 —— 插件声明的 private 不采纳（internal 优先于 private）
    $isInternal = ! empty($item['internal']);
@endphp
<div data-config-input="{{ $item['name'] ?? '' }}">
    <x-form.upload
        name="{{ $name }}"
        :value="$strValue"
        :value-type="$isContent ? 'text' : 'url'"
        :endpoint="$isContent ? '/admin/upload/cert' : null"
        :response-field="$isContent ? 'content' : 'display_path'"
        scope="cert"
        accept=".pem,.crt,.key,.cer,.p12"
        :local="$item['local'] ?? false"
        :internal="$isInternal"
        :private="true"
        placeholder="{{ __('admin.addon.no_certificate_file_selected_also_enter') }}"
        help="{{ __('admin.addon.text_box_shows_storage_path_private_keys') }}"
    />

    <p class="mt-1 text-xs text-faint">
        {!! __('admin.addon.storage_private_key_warning') !!}
    </p>
</div>
