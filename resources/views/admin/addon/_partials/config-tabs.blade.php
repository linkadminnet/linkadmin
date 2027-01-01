{{-- 插件配置 · 页签条 —— 与「系统设置」同一套 nav + preline HSTabs（激活态认 .active）。
⚠️ 面板 DOM id 由分组 key 派生，两处算法必须一致 —— 不一致 = 点页签不换面板（静默）。 --}}
@if (count($groupKeys) > 1)
    <nav
        class="la-nav"
        role="tablist"
        data-hs-tabs='{"eventType":"click"}'
        aria-label="{{ __('admin.addon.configuration_groups') }}"
    >
        @foreach ($groupKeys as $gKey)
            @php $tabId = 'cfg-tab-' . substr(md5((string) $gKey), 0, 12); @endphp
            <button
                type="button"
                class="la-nav-item {{ $activeGroup === $gKey ? 'active' : '' }}"
                data-hs-tab="#{{ $tabId }}"
                id="{{ $tabId }}-tab"
                aria-controls="{{ $tabId }}"
                aria-selected="{{ $activeGroup === $gKey ? 'true' : 'false' }}"
                role="tab"
            >
                {{ $groupLabels[$gKey] ?? $gKey }}
            </button>
        @endforeach
    </nav>
@endif
