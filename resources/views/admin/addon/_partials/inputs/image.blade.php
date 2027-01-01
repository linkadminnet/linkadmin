{{-- ⚠️ scope=image → 服务端只收图片（MIME + 扩展名双限，非图片一律 422）。 --}}
<div data-config-input="{{ $item['name'] ?? '' }}">
    <x-form.upload
        name="{{ $name }}"
        :value="$value"
        value-type="url"
        scope="image"
        accept="image/*"
        :local="$item['local'] ?? false"
        :private="$item['private'] ?? false"
        :internal="$item['internal'] ?? false"
        placeholder="{{ __('admin.addon.no_image_selected') }}"
    />
</div>
