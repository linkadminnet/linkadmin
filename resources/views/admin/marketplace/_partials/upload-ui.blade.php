{{-- 离线安装 UI —— 整页与市场页弹窗共用同一份骨架；⚠️ 行为代码只有一份（static/admin/mods/marketplace/upload.js，按 root id 找 DOM）；入参：$variant = page|modal · $maxMb。 --}}

@php
    $isModal = ($variant ?? 'page') === 'modal';
    // 文案桶按场景分开 —— 两边的 needLogin 文案不同（整页让人去「插件管理」页登录）。
    $stringsKey = $isModal ? 'uploadModal' : 'uploadPage';

    \App\Common\Support\PageConfig::instance()->setStrings($stringsKey, [
        'installed'        => __('admin.marketplace.installed_successfully'),
        'failed'           => __('admin.marketplace.installation_failed'),
        'marketplace'      => __('admin.marketplace.marketplace'),
        'localZip'         => __('admin.marketplace.local_zip'),
        'source'           => __('admin.marketplace.source_source'),
        'unknownError'     => __('admin.marketplace.unknown_error'),
        'onlyZip'          => __('admin.marketplace.only_zip_files_supported'),
        'tooLarge'         => __('admin.marketplace.file_exceeds_size_mb_limit'),
        'uploading'        => __('admin.marketplace.uploading_name_size_kb'),
        'checkingDeps'     => __('admin.marketplace.package_uploaded_checking_dependencies'),
        'installTitle'     => __('admin.marketplace.install_name_v_version'),
        'depsDesc'         => __('admin.marketplace.plugin_requires_following_dependency'),
        'confirmInstall'   => __('admin.marketplace.confirm_install'),
        'cancelled'        => __('admin.marketplace.installation_cancelled'),
        'networkError'     => __('admin.marketplace.network_error_message'),
        'installing'       => __('admin.marketplace.installing'),
        'installingName'   => __('admin.marketplace.installing_name'),
        'skipped'          => __('admin.marketplace.skipped'),
        'enabled'          => __('admin.marketplace.plugin_enabled'),
        'installedV'       => __('admin.marketplace.installed_v'),
        'installedWithDeps' => __('admin.marketplace.name_version_following_dependencies'),
        'depsNotReady'     => __('admin.marketplace.dependencies_ready_plugin_enabled_list'),
        'needLogin'        => $isModal
            ? __('admin.marketplace.local_plugin_installation_requires')
            : __('admin.marketplace.local_plugin_installation_requires_2'),
        // ⚠️ 离线装提示 —— 市场不可达时本地安装仍可继续（不校验、不装依赖）→ 要说清代价
        'offlineNotice'    => __('admin.marketplace.marketplace_unavailable_offline_install'),
    ]);

    // 两套外壳的尺寸 / 图标 / 按钮（整页大一号、用 emoji；弹窗用 svg）—— 行为完全一致。
    $choosePaneClass = $isModal
        ? 'border-2 border-dashed border-line rounded-card p-8 text-center'
        : 'bg-surface rounded-card border-2 border-dashed border-line p-12 text-center mb-6';
    $uploadingPaneClass = $isModal
        ? 'hidden p-8 text-center'
        : 'hidden bg-surface rounded-card border border-line p-12 text-center';
    $resultPaneClass = $isModal
        ? 'hidden rounded-card border p-5'
        : 'hidden bg-surface rounded-card border p-6';
    $leadClass = $isModal ? 'text-sm text-fg mb-1' : 'text-base text-fg mb-2';
    $pickBtnClass = $isModal
        ? 'px-4 py-2 bg-primary text-white text-sm font-medium rounded hover:bg-primary/90 cursor-pointer inline-block'
        : 'px-4 py-2 bg-primary text-white text-sm font-medium rounded hover:bg-[color:color-mix(in_oklab,var(--primary)_88%,black)] cursor-pointer inline-block';
    // 结果面板的字号 —— JS 的 setResult() 也会按同一口径重写 title / msg 的 class。
    $resultIconClass = $isModal ? 'text-2xl' : 'text-3xl';
    $resultTitleSize = $isModal ? 'text-sm' : 'text-base';
    $resultMsgSize = $isModal ? 'text-xs' : 'text-sm';
@endphp

@if ($isModal)
    <div id="addons-upload-modal"
         data-max-mb="{{ (int) $maxMb }}"
         class="hs-overlay hidden fixed top-0 left-0 w-full h-full z-50 bg-slate-900/50 backdrop-blur-sm"
         role="dialog"
         tabindex="-1"
         aria-labelledby="addons-upload-modal-title">

        <div class="hs-overlay-open:mt-7 hs-overlay-open:opacity-100 hs-overlay-open:duration-500 mt-14 opacity-0 ease-out transition-all sm:max-w-lg sm:w-full m-3 sm:mx-auto">

            <div class="bg-surface rounded-md shadow-xl border border-line overflow-hidden">

                <div class="flex items-center justify-between px-5 py-3 border-b border-line">
                    <h3 id="addons-upload-modal-title" class="text-base font-semibold text-fg">
                        <svg class="size-5 inline-block align-middle" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 21V9" /><path d="m5 12 7-7 7 7" /><path d="M5 21h14" /></svg>
                        {{ __('common.marketplace.local_install') }}
                    </h3>
                    <button type="button" data-upload-close
                            class="size-8 inline-flex justify-center items-center rounded text-muted hover:bg-surface-2">
                        <span class="sr-only">{{ __('common.administrator.close') }}</span>
                        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18" /><path d="m6 6 12 12" /></svg>
                    </button>
                </div>

                <div class="p-5">
@else
    <div id="addons-upload-page" data-max-mb="{{ (int) $maxMb }}">
@endif

                    <div data-pane="choose" class="{{ $choosePaneClass }}">
                        @if ($isModal)
                            <svg class="size-10 inline-block mb-3 text-faint" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z" /></svg>
                        @else
                            <div class="text-5xl mb-4">📁</div>
                        @endif
                        <p class="{{ $leadClass }}">{{ __('admin.marketplace.drag_zip_click_choose_file') }}</p>
                        <p class="text-xs text-muted mb-4">{{ __('admin.marketplace.limit_size_mb_zip_only_contain_addon_json', ['size' => (int) $maxMb]) }}</p>
                        <label class="inline-block">
                            <input type="file" accept=".zip,application/zip" data-file class="hidden">
                            <span class="{{ $pickBtnClass }}">
                                {{ __('admin.marketplace.select_file') }}
                            </span>
                        </label>
                    </div>

                    <div data-pane="uploading" class="{{ $uploadingPaneClass }}">
                        @if ($isModal)
                            <svg class="size-8 inline-block mb-3 animate-spin text-primary" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3a9 9 0 1 0 9 9" /></svg>
                        @else
                            <div class="text-3xl mb-4">⏳</div>
                        @endif
                        <p class="{{ $leadClass }}">{{ __('admin.marketplace.uploading_installing') }}</p>
                        <p class="text-xs text-muted" data-status></p>
                    </div>

                    <div data-pane="result" class="{{ $resultPaneClass }}">
                        <div class="flex items-start gap-3">
                            <div data-result-icon class="{{ $resultIconClass }}"></div>
                            <div class="flex-1">
                                <h3 data-result-title class="{{ $resultTitleSize }} font-semibold mb-1"></h3>
                                <p data-result-msg class="{{ $resultMsgSize }}"></p>
                                <div class="mt-4 flex items-center gap-2">
                                    @if ($isModal)
                                        <button type="button" data-upload-close-after
                                                class="px-3 py-1.5 bg-primary text-white text-sm rounded hover:bg-primary/90">
                                            {{ __('admin.marketplace.done') }}
                                        </button>
                                    @else
                                        <a data-result-back href="{{ route('admin.marketplace.market.public') }}"
                                           class="hidden px-3 py-1.5 bg-primary text-white text-sm rounded hover:bg-[color:color-mix(in_oklab,var(--primary)_88%,black)]">
                                            {{ __('admin.marketplace.back_plugin_management') }}
                                        </a>
                                    @endif
                                    <button data-reset type="button"
                                            class="px-3 py-1.5 border border-line text-fg text-sm rounded hover:bg-surface-2">
                                        {{ __('admin.marketplace.install_another') }}
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

@if ($isModal)
                </div>
            </div>
        </div>
    </div>
@else
    </div>
@endif

{{-- 行为代码在独立文件里（type=module → defer 到解析完再跑，DOM 骨架此时已在文档里）；?v= 带资产版本号，改了文件版本号就变。 --}}
<script type="module" src="{{ asset('static/admin/mods/marketplace/upload.js') }}?v=@assetVersion"></script>
