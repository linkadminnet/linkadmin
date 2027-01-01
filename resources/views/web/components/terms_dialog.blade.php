{{-- terms_dialog —— 「服务条款 / 隐私政策」原生 <dialog> 弹窗；⚠️ 使用边界：框架不感知业务。 --}}

@php
    $dialogs = $dialogs ?? [
        [
            'id'    => 'dlg-terms',
            'title' => __('web.ui.terms_service'),
            'items' => [
                __('web.ui.registering_agree_provide_accurate'),
                __('web.ui.terms_credentials_notice'),
                __('web.ui.system_illegal_activity_violators_service'),
                __('web.ui.updates_terms_published_page_continued'),
                __('web.ui.hold_rights_anything_publish_infringe'),
                __('web.ui.abnormal_access_malicious_registration'),
                __('web.ui.any_clause_ruled_invalid_remaining'),
            ],
        ],
        [
            'id'    => 'dlg-privacy',
            'title' => __('web.ui.privacy_policy'),
            'items' => [
                __('web.ui.only_collect_required_registration'),
                __('web.ui.data_profile_account_features_only_shared'),
                __('web.ui.view_edit_own_data_any_time_user_center'),
                __('web.ui.delete_account_data_contact_administrator'),
                __('web.ui.login_credentials_live_only_server_side'),
                __('web.ui.sell_share_personal_information_third'),
                __('web.ui.policy_changes_published_page_material'),
            ],
        ],
    ];
@endphp

@foreach ($dialogs as $dialog)
    <dialog
        id="{{ $dialog['id'] }}"
        class="m-auto w-[min(92vw,560px)] max-h-[85dvh] rounded-card p-0 backdrop:bg-slate-900/60"
    >
        <div class="flex max-h-[85dvh] flex-col p-6">
            <div class="flex shrink-0 items-center justify-between">
                <h3 class="text-lg font-bold">{{ $dialog['title'] }}</h3>
                <button
                    type="button"
                    data-dialog-close
                    aria-label="{{ __('common.administrator.close') }}"
                    class="flex h-8 w-8 items-center justify-center rounded text-slate-400 transition hover:bg-slate-100 hover:text-slate-600"
                >
                    <i class="ti ti-x"></i>
                </button>
            </div>
            <div class="mt-3 flex-1 space-y-2 overflow-y-auto pr-1 text-sm leading-relaxed text-slate-500">
                @foreach ($dialog['items'] as $item)
                    <p>{{ $item }}</p>
                @endforeach
            </div>
            <button type="button" data-dialog-close class="la-btn la-btn--primary la-btn--block mt-5 shrink-0">
                {{ __('web.ui.got_it') }}
            </button>
        </div>
    </dialog>
@endforeach
