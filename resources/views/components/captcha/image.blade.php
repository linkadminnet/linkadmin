{{-- 框架内置字符图形验证码 widget —— 图片 + 输入框 + 隐藏 key；⚠️ 必须渲染在 form 内。
⚠️ 字段名全框架统一（CaptchaTokenRule 认）：captcha_token（可见输入框）+ captcha_form_token（隐藏字段，服务端真值的 key）⇒ 没有 JS 也能提交。 --}}
<div
    class="captcha-widget form-group"
    data-captcha-provider="{{ $providerName }}"
    data-captcha-form-token="{{ $formToken }}"
    data-captcha-image-url="{{ $imageUrl }}"
    data-captcha-refresh-url="{{ $refreshUrl }}"
>
    {{-- 必填红星：**只 web 端标** —— web 登录/注册页的字段一律带 `*`（la-field 约定）；
         admin 登录页的账号 / 密码都没有星，验证码再带一颗就不一致了（2026-12-05 用户要求）。 --}}
    <label class="mb-2 block text-sm font-medium text-fg" for="captcha-answer-{{ $formToken }}">
        {{ __('common.common.captcha') }}@if(($area ?? 'admin') !== 'admin')<em class="not-italic text-rose-500">*</em>@endif
    </label>

    <div class="flex items-center gap-3">
        {{-- 输入框套一层块级容器 —— 错误列表统一落在**行下方**的槽里，这里只保证输入框能撑满左列、别被图片挤窄。 --}}
        <div class="min-w-0 flex-1">
            <input
                type="text"
                name="captcha_token"
                id="captcha-answer-{{ $formToken }}"
                autocomplete="off"
                autocapitalize="off"
                spellcheck="false"
                maxlength="{{ $answerLength + 2 }}"
                placeholder="{{ __('common.auth.enter_characters_shown_image') }}"
                class="la-input"
                data-captcha-answer
                required
            >
        </div>
        {{-- 图片放**最右**；⚠️ 图高随同行输入框高度走（各页 42px / 46px 不一）→ 写死高度会跟输入框错位；宽 132px = 边框(1px×2) + 位图 130px，一个像素不缩放。 --}}
        <img
            data-captcha-image
            src="{{ $imageUrl }}?key={{ $formToken }}"
            alt="{{ __('common.common.captcha') }}"
            width="130"
            height="40"
            title="{{ __('common.auth.refresh_captcha') }}"
            class="self-stretch w-[132px] shrink-0 cursor-pointer rounded-lg border border-line bg-surface object-contain"
        >
    </div>

    {{-- ★ 错误提示落点：**整行下方**（不是输入框那一列里）—— 错误列表若留在 flex 行内，行会变高 → 图片验证码挤得跟输入框错位。
         `form-group` 是 shared/form/form.js 认的**定位钩子**（无样式）→ Parsley 校验错与服务端 422 都落进这个槽。 --}}
    <div class="parsley-error-slot mt-1"></div>

    <input type="hidden" name="captcha_form_token" value="{{ $formToken }}" data-captcha-form-token-input>

    {{-- ⚠️ 用 isset 兜底 —— widget 可能被渲染在没有 session 错误包的上下文里（如测试 / 非 web 响应） --}}
    @if (isset($errors) && $errors->has('captcha_token'))
        <span class="la-field__error mt-1 block text-xs text-rose-600">{{ $errors->first('captcha_token') }}</span>
    @endif
</div>

{{-- 刷新（换一题）—— 纯增强：没有它也能正常提交，只是不能换题；走 POST {refreshUrl} → 信封 {code, data:{form_token}} → 换 key + 换图。 --}}
@once
    <script>
        (function () {
            function newKey() {
                var buf = new Uint8Array(16);
                if (window.crypto && window.crypto.getRandomValues) {
                    window.crypto.getRandomValues(buf);
                } else {
                    for (var i = 0; i < 16; i++) {
                        buf[i] = Math.floor(Math.random() * 256);
                    }
                }
                return Array.prototype.map
                    .call(buf, function (b) {
                        return ("0" + b.toString(16)).slice(-2);
                    })
                    .join("");
            }

            function bindCaptchaWidgets() {
                document.querySelectorAll('.captcha-widget[data-captcha-provider="image"]').forEach(function (w) {
                    if (w.getAttribute("data-captcha-bound") === "1") {
                        return;
                    }
                    w.setAttribute("data-captcha-bound", "1");

                    var img = w.querySelector("[data-captcha-image]");
                    var keyInput = w.querySelector("[data-captcha-form-token-input]");
                    var imageUrl = w.getAttribute("data-captcha-image-url");
                    var refreshUrl = w.getAttribute("data-captcha-refresh-url");
                    if (!img || !keyInput || !imageUrl) {
                        return;
                    }

                    function reload() {
                        // 等新图真的加载完再放行（否则屏幕上还是旧图）
                        return new Promise(function (resolve) {
                            img.onload = img.onerror = function () {
                                img.onload = img.onerror = null;
                                resolve();
                            };
                            img.src = imageUrl + "?key=" + encodeURIComponent(keyInput.value) + "&t=" + Date.now();
                        });
                    }

                    var form = w.closest("form");
                    var answer = w.querySelector("[data-captcha-answer]");
                    var submit = form ? form.querySelector('button[type="submit"], input[type="submit"]') : null;

                    // 换题在途：旧图已作废、新 key 还没到 —— 这期间**锁住提交**，
                    // 否则用户照着屏幕上的旧图再交一次，还是撞「验证码错」（form.js 的 finally 会把按钮恢复，所以延一拍再锁）
                    function setBusy(on) {
                        if (!submit) {
                            return;
                        }
                        submit.disabled = on;
                        submit.classList.toggle("opacity-60", on);
                        submit.classList.toggle("cursor-not-allowed", on);
                    }

                    // 锁住提交直到新图加载完；返回解锁函数（10s 兜底：请求挂住也别把按钮锁死）
                    function lockSubmit() {
                        setTimeout(function () {
                            setBusy(true);
                        }, 0);
                        var timer = setTimeout(function () {
                            setBusy(false);
                        }, 10000);

                        return function unlock() {
                            clearTimeout(timer);
                            setBusy(false);
                        };
                    }

                    function refresh() {
                        var unlock = lockSubmit();

                        if (!refreshUrl) {
                            reload().then(unlock);
                            return;
                        }
                        var xsrf = (document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/) || [])[1] || "";
                        try {
                            xsrf = decodeURIComponent(xsrf);
                        } catch (e) {
                            /* keep raw */
                        }

                        fetch(refreshUrl, {
                            method: "POST",
                            credentials: "same-origin",
                            headers: {
                                Accept: "application/json",
                                "Content-Type": "application/x-www-form-urlencoded;charset=UTF-8",
                                "X-Requested-With": "XMLHttpRequest",
                                "X-XSRF-TOKEN": xsrf,
                            },
                            body: "form_token=" + encodeURIComponent(keyInput.value),
                        })
                            .then(function (r) {
                                return r.json().catch(function () {
                                    return {};
                                });
                            })
                            .then(function (data) {
                                if (data && data.code === 0 && data.data && data.data.form_token) {
                                    keyInput.value = data.data.form_token;
                                    w.setAttribute("data-captcha-form-token", data.data.form_token);
                                } else {
                                    // 接口不可用（未登录态/CSRF 失效等）→ 本地换 key，图片端点会补出题目
                                    keyInput.value = newKey();
                                }
                            })
                            .catch(function () {
                                keyInput.value = newKey();
                            })
                            .then(reload)
                            .then(unlock);
                    }

                    img.addEventListener("click", refresh);

                    // ★ 提交被服务端判失败 → 自动换一题（form.js 广播 la-form:error）——
                    //   挑战是一次性的：验证码答错会被作废，答对（但密码错等）也已消费；
                    //   不换题的话屏幕上那张图已经是死图，用户只能自己点。旧 key 交给 refresh() 作废。
                    if (form) {
                        form.addEventListener("la-form:error", function () {
                            if (answer) {
                                answer.value = "";
                            }
                            refresh();
                        });
                    }
                });
            }

            if (document.readyState === "loading") {
                document.addEventListener("DOMContentLoaded", bindCaptchaWidgets);
            } else {
                bindCaptchaWidgets();
            }
        })();
    </script>
@endonce
