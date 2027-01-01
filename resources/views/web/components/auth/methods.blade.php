{{-- 认证方式 tab 容器 —— 框架默认登录 / 注册 / 找回密码页的挂载点；⚠️ 零插件时 AuthMethodRegistry 为空 → 不渲染 tab 条，只有一个包裹 div。 --}}
@php
    /** @var string $scene        login / register / password */
    /** @var string $defaultLabel 框架默认方式的 tab 名 */
    /** @var string $defaultView  框架默认方式的表单 partial */
    $methods = app(\App\Web\Registries\AuthMethodRegistry::class)->for($scene);
    $hasTabs = count($methods) > 0;
@endphp

<div class="mt-7" data-auth-methods="{{ $scene }}">
    @if ($hasTabs)
        <div class="flex gap-1 rounded-card bg-slate-100 p-1" role="tablist" aria-label="{{ $defaultLabel }}">
            <button
                type="button"
                class="la-tab active"
                role="tab"
                aria-selected="true"
                data-auth-method-tab="#auth-method-{{ $scene }}-default"
            >
                {{ $defaultLabel }}
            </button>
            @foreach ($methods as $methodKey => $method)
                <button
                    type="button"
                    class="la-tab"
                    role="tab"
                    aria-selected="false"
                    data-auth-method-tab="#auth-method-{{ $scene }}-{{ $methodKey }}"
                >
                    {{ $method->label() }}
                </button>
            @endforeach
        </div>
    @endif

    <div id="auth-method-{{ $scene }}-default" data-auth-method-panel="default" class="{{ $hasTabs ? 'mt-5' : '' }}">
        @include($defaultView)
    </div>

    @foreach ($methods as $methodKey => $method)
        <div
            id="auth-method-{{ $scene }}-{{ $methodKey }}"
            data-auth-method-panel="{{ $methodKey }}"
            class="mt-5 hidden"
        >
            @include($method->view())
        </div>
    @endforeach
</div>

@if ($hasTabs)
    <script>
        /* 认证方式 tab 切换。
   ⚠️ 用框架自有标记 data-auth-method-*（不是 center 的 data-auth-tab）—— 两套标记互不干扰，各自的 JS 只会认自己那套。 */
        (function () {
            function initAuthMethodTabs() {
                document.querySelectorAll("[data-auth-methods]").forEach(function (root) {
                    var tabs = root.querySelectorAll("[data-auth-method-tab]");
                    var panels = root.querySelectorAll("[data-auth-method-panel]");
                    if (!tabs.length) return;

                    function activate(selector) {
                        tabs.forEach(function (btn) {
                            var on = btn.getAttribute("data-auth-method-tab") === selector;
                            btn.classList.toggle("active", on);
                            btn.setAttribute("aria-selected", on ? "true" : "false");
                        });
                        panels.forEach(function (panel) {
                            var on = "#" + panel.id === selector;
                            panel.classList.toggle("hidden", !on);
                            /* 非激活 panel 的字段 disabled → 不参与提交（与 auth.js#bindTabSwitching 同策略） */
                            panel
                                .querySelectorAll(
                                    "input:not([type=hidden]):not([type=submit]):not([type=button]), textarea, select"
                                )
                                .forEach(function (el) {
                                    if (on) {
                                        el.removeAttribute("data-parsley-excluded");
                                        el.disabled = false;
                                    } else {
                                        el.setAttribute("data-parsley-excluded", "true");
                                        el.disabled = true;
                                    }
                                });
                        });
                    }

                    tabs.forEach(function (btn) {
                        btn.addEventListener("click", function () {
                            activate(btn.getAttribute("data-auth-method-tab"));
                        });
                    });

                    activate(tabs[0].getAttribute("data-auth-method-tab"));
                });
            }

            if (document.readyState === "loading") {
                document.addEventListener("DOMContentLoaded", initAuthMethodTabs);
            } else {
                initAuthMethodTabs();
            }
        })();
    </script>
@endif
