/*!
 * form.js — 跨端公共：表单钩子工厂（admin / web 同实现：Parsley 校验 + AJAX 提交 + 422 回填）
 * ⚠️ data-form 协议的表单归 shared/form/data-form.js 管 → 本文件必须放行，否则两边各发一次 POST。
 */
import { createVendorLoader } from "../core/vendor-loader.js";
import { isInLaModal, notifyModalClosed } from "../core/util.js";
import { __ } from "../core/i18n.js";
// ⚠️ 提交机制层（序列化 / CSRF / fetch / 判信封 / 清错 / 按钮态）与 data-form.js 共用 —— 策略分支留在本文件。
import { sendFormRequest, judgeEnvelope, clearFormErrors, setSubmittingState } from "./submit-core.js";


const DEFAULT_ASSETS = {
    jquery: "/static/ext/jquery/jquery-3.7.1.min.js",
    parsley: "/static/ext/parsley/parsley-2.9.2.min.js",
    /** Parsley 的**多语言文案**文件 —— 按当前站点语言取，见 parsleyI18nUrl()。 */
    parsleyI18n: null,
};

const LOAD_STATE = {
    jquery: null,
    parsley: null,
    parsleyI18n: null,
};

const loader = createVendorLoader("form.js", LOAD_STATE);

/**
 * 当前站点语言 → Parsley 的 locale 名。
 * ⚠️ Parsley 2.x 不从 <html lang> 推断语言（要自己调 Parsley.setLocale()）→ 不做这一步，英文站的校验提示也恒为中文。
 */
function parsleyLocale() {
    if (typeof document === "undefined") return "en";
    const tag = (document.documentElement?.getAttribute("lang") || "").toLowerCase().replace(/_/g, "-");
    return tag || "en";
}

/**
 * 当前语言的 Parsley 文案文件地址。
 * ⚠️ 英文不加载文件 —— Parsley 自带英文文案（Parsley.messages.en），省一次请求，也避免为英文站专门 vendor 一份重复文件。
 */
function parsleyI18nUrl(locale) {
    if (!locale || locale === "en" || locale.startsWith("en-")) return null;
    return `/static/ext/parsley/i18n/${locale.replace(/-/g, "_")}.js`;
}

/**
 * 把 Parsley 切到指定 locale。
 * ⚠️ 不能写 Parsley.options.locale = 'zh-cn' —— Parsley 2.x 根本不读这个配置项。
 */
function applyParsleyLocale(locale) {
    const P = window.Parsley;
    if (!P) return;
    const registry = P._validatorRegistry || P;
    const catalog = registry.catalog || {};
    if (!catalog[locale]) return; // 该语言没有文案文件 → 保持自带英文
    if (typeof P.setLocale === "function") {
        P.setLocale(locale);
    } else {
        registry.locale = locale;
    }
}

/**
 * 确保 jQuery + Parsley + Parsley 的 locale 文案都加载完成（仅 [data-validate="parsley"] 的表单需要）。
 * ⚠️ vendor 必须串行加载，不能并行 —— locale 文件必须排在 Parsley 之后，否则它拿不到 Parsley 而抛错。
 */
async function ensureParsleyDeps(assets) {
    // ⚠️ 原先这里还有个 `window.__laFormAssets` 覆盖钩子 —— **全仓没有任何写入方**（死钩子）→ 已删。
    const a = { ...DEFAULT_ASSETS, ...(assets || {}) };
    await loader.ensureScript("jQuery", a.jquery);
    await loader.ensureScript("Parsley", a.parsley);
    const i18nUrl = a.parsleyI18n || parsleyI18nUrl(parsleyLocale());
    if (i18nUrl) {
        try {
            await loader.ensureScript("ParsleyI18n", i18nUrl);
        } catch (e) {
            console.warn("[form] Parsley 语言包加载失败，回落自带英文文案：", i18nUrl, e && e.message);
        }
    }
    return a;
}


export function createForm(opts = {}) {
    // ★ 不要在解构时取 notify —— getter 只跑一次就冻结 null → submitAsync 闭包里 notify 永远 null。改为 lazy 访问
    const _fetch = opts.fetch;
    const getNotify = () => (typeof opts.notify === "function" ? opts.notify() : opts.notify);

    /** Parsley 全局选项（Tailwind 红/绿边框 + 错误落 .parsley-error-slot） */
    const PARSLEY_OPTIONS = {
        errorClass: "border-rose-500 ring-1 ring-rose-500/30",
        successClass: "border-emerald-500",
        errorsWrapper: '<ul class="parsley-errors-list"></ul>',
        errorTemplate: '<li class="text-xs text-rose-600"></li>',

        /** 错误位置由 view 里的 .parsley-error-slot 占位元素决定;⚠️ 选项名是 **errorsContainer**（复数） */
        errorsContainer: function (field) {
            const slot = findErrorSlot(field.$element[0]);
            return slot ? window.jQuery(slot) : undefined;
        },

        trigger: "change",
        triggerAfterFailure: "input",
        trimValue: false,
        // 禁用 Parsley 自动 focus：避免对 hidden required 字段 .focus() 触发浏览器 "not focusable" 警告
        focus: "none",
    };

    /**
 * 找一个字段的「错误落点」（.parsley-error-slot 占位元素）—— ⚠️ 客户端错误与服务端错误必须落同一个位置，否则同一个字段会出现两处红字 ⇒ Parsley 的 errorsContainer 与 renderServerErrors() 共用本函数。
 * 判据：从字段往上找最近的、恰好含一个 slot 的祖先（容器类不统一，靠「恰好一个 slot」定位最省事）；命中多个 slot = 已到「多字段容器」→ 不猜。
 *
 * @returns {Element|null}
 */
    function findErrorSlot(fieldEl) {
        if (!fieldEl) return null;

        let node = fieldEl.parentElement;
        while (node && node !== document.body) {
            const slots = node.querySelectorAll(".parsley-error-slot");
            if (slots.length === 1) {
                // slot 放在输入行之后（提示显示在输入框下方）→ 取「文档序在 field 之后」的那个（复合字段的 slot 是行的兄弟而非 input 的兄弟 → 不能用 prev()/next()）
                const slot = slots[0];
                return fieldEl.compareDocumentPosition(slot) & Node.DOCUMENT_POSITION_FOLLOWING ? slot : null;
            }
            if (slots.length > 1) return null;
            node = node.parentElement;
        }

        return null;
    }

    /** 设置 Parsley 全局选项 + 切换 locale（Parsley 2.x 不从 <html lang> 推断，必须显式指定） */
    function configureParsley() {
        if (window.Parsley && window.Parsley.options) {
            Object.assign(window.Parsley.options, PARSLEY_OPTIONS);
        }
        applyParsleyLocale(parsleyLocale());
    }

    /** 在单个 form 上初始化 Parsley。返回 Parsley 实例或 null（无 jQuery 时）。 */
    function initParsley(form) {
        if (!window.jQuery || !window.Parsley) return null;
        try {
            return window.jQuery(form).parsley();
        } catch (e) {
            console.warn("[Web.form] initParsley failed:", e);
            return null;
        }
    }

    /**
 * 探测 input 是否在隐藏容器里 → 加 disabled + data-parsley-excluded="true"（避免 tab 未切就被校验）；⚠️ input disabled 不参与表单提交 —— 「隐藏但仍有意义」的勾选框（如角色表单权限树）要挂 data-form-keep-enabled 放行。
 * ⚠️ 控件归「最近的那个隐藏祖先」管 —— 隐藏祖先带 data-visible 就不归这里管（那是 visible.js 的地盘，它隐藏时 disabled、显示时恢复原状态）；这里再 disabled 一次就把「恢复」的依据弄丢了 → 条件满足后控件仍是禁用 → 字段值静默丢失。
 */
    function excludeHiddenInputs(form) {
        form.querySelectorAll(
            "input:not([type=hidden]):not([type=submit]):not([type=button]), textarea, select"
        ).forEach((el) => {
            // 「隐藏但仍需提交」的容器（如权限树的折叠分支）—— 不禁用、不排除
            if (el.closest("[data-form-keep-enabled]")) return;
            // ⚠️ preline 下拉面板自己的内部控件（搜索框 / tags 输入框）不是表单字段 —— 下拉未展开时面板带 .hidden，绑表单时它还嵌在 form 里（还没被 select.js 搬到 body）→ 一旦被这里 disabled，打开下拉后搜索框就点不进去、preline 的自动聚焦也失效（表现为「搜索没反应」）
            if (el.closest("[data-hs-select-dropdown]")) return;
            const owner = hiddenAncestorOf(el, form);
            if (!owner) return;
            // ★ 条件显隐（data-visible）的控件归 visible.js —— 别抢（见上方说明）
            if (owner.hasAttribute("data-visible")) return;
            el.setAttribute("data-parsley-excluded", "true");
            el.disabled = true;
        });
    }

    /** 控件的**最近**隐藏祖先（`.hidden` 类 / display:none / visibility:hidden）—— 没有则 null。 */
    function hiddenAncestorOf(el, form) {
        let cur = el.parentElement;
        while (cur && cur !== form) {
            // Tailwind .hidden = display:none;也兜底原生 display:none（部分 view 用 style 隐藏）
            if (cur.classList && cur.classList.contains("hidden")) return cur;
            const style = cur.ownerDocument.defaultView?.getComputedStyle?.(cur);
            if (style && (style.display === "none" || style.visibility === "hidden")) return cur;
            cur = cur.parentElement;
        }
        return null;
    }

    /**
     * 把 Laravel 422 响应里的 errors 渲染到字段下方。
     * @param {HTMLFormElement} form
     * @param {Object} errors  { field: ['msg1', 'msg2'] }
     */
    function renderServerErrors(form, errors) {
        clearFormErrors(form);
        for (const [field, msgs] of Object.entries(errors || {})) {
            const input =
                form.querySelector(`[name="${CSS.escape(field)}"]`) ||
                form.querySelector(`[name="${CSS.escape(field)}[]"]`);
            if (!input) continue;

            input.classList.add("border-rose-500", "ring-1", "ring-rose-500/30", "parsley-error");
            // ⚠️ 与服务端错误同一落点：优先 .parsley-error-slot（与 Parsley 客户端错误同一个位置）→ 同一个字段不会同时出现两处红字；没有 slot 的旧视图才回退到「字段容器末尾」
            const slot = findErrorSlot(input);
            let host = slot;
            if (!host) {
                host = input.closest(".la-field, .form-row, .form-group, .la-form-item");
                if (!host) host = input.parentElement;
            }
            const ul = document.createElement("ul");
            ul.className = "parsley-errors-list mt-1 space-y-1";
            ul.setAttribute("data-server-error", field);
            msgs.forEach((msg) => {
                const li = document.createElement("li");
                li.className = "text-xs text-rose-600";
                li.textContent = msg;
                ul.appendChild(li);
            });
            host.appendChild(ul);
        }
    }

    /**
     * 把「本次提交被服务端判失败」广播给 form 内的组件（冒泡）。
     * ⚠️ 验证码 widget 靠它自动换一题 —— 挑战是一次性的：提交失败后（不论验证码对错）屏幕上那张图都已作废。
     */
    function emitFormError(form, detail) {
        form.dispatchEvent(new CustomEvent("la-form:error", { bubbles: true, detail }));
    }

    /**
     * 异步提交表单（fetch + 422 渲染 + 成功后 reload）。
     * @param {HTMLFormElement} form
     * @param {Object} [opts] successMessage / onSuccess / onError / reload
     */
    async function submitAsync(form, opts = {}) {
        const method = (form.method || "POST").toUpperCase();
        const url = form.action || window.location.href;

        setSubmittingState(form, true);

        // ★ try 块外声明:catch 块 TDZ 会报"is not defined"。notify 走 getNotify() 每次重新读
        const notify = getNotify();
        const _doFetch = _fetch || fetch;

        try {
            const { status, contentType: ct, json } = await sendFormRequest(form, {
                url,
                method,
                // ⚠️ body 用 **FormData**（multipart，能带文件）—— data-form 那条链用 URLSearchParams，不能统一。
                redirect: "follow",
                fetchImpl: _doFetch,
                sendBody: method !== "GET",
            });

            // ★ 约定:admin 端 AJAX 响应统一 HTTP 200,业务结果靠 envelope.code 区分(≠ 0 → 业务错误)
            if (status >= 400) {
                // ★ HTTP 422 特判 —— 兜底分支，框架自己的校验失败走不到这里：框架的 ValidationException 被 JsonErrorRenderer 转成统一信封（HTTP 恒 200 + {code:422, message, data:{errors}}）→ 下面的「信封 code≠0」分支才是主路径
        // 这段只兜「端点没走信封、直接回 Laravel 原生的 {message, errors}」的第三方 / 插件端点
                if (status === 422) {
                    const payload = json ?? {};
                    const errors = (payload && payload.errors) || {};
                    if (Object.keys(errors).length) {
                        renderServerErrors(form, errors);
                        emitFormError(form, { errors, data: payload });
                        const first = Object.values(errors).flat().find(Boolean);
                        const msg = first || payload.message || __("common.ui.check_form_fields");
                        if (notify) notify.error(msg, { duration: 5000 });
                        opts.onError?.(payload);
                        return false;
                    }
                }
                // ★ 419（CSRF 失配）特判 —— 框架的 JSON 信封会把 419 包成 {code:419,message:…} 且 HTTP 恒 200，正常走不到这个分支；这里是兜底（响应不是信封时，例如中间层/代理直接返 419）→ 至少给一句人话，而不是 "Submit failed (HTTP 419)"
                if (status === 419) {
                    const msg = __("common.ui.page_expired");
                    emitFormError(form, { errors: {}, data: null });
                    if (notify) notify.error(msg, { duration: 5000 });
                    opts.onError?.(msg);
                    return false;
                }
                const msg = `${__("common.ui.submit_failed")} (HTTP ${status})`;
                emitFormError(form, { errors: {}, data: null });
                if (notify) notify.error(msg);
                opts.onError?.(msg);
                return false;
            }

            const data = ct.includes("application/json") ? json : {};

            /* ★ 响应是 JSON 却没有 code 键 → 判失败：多半是端点没按 AJAX 分流（回了老协议 / 裸对象 / 非统一信封）。
   ⚠️ HTML 响应（302 跟到页面）不在这里判失败 —— 框架自己的 CRUD 已统一改成「AJAX 回信封」；但插件自建的少数端点仍只回 302，那种情况下 302 本身就是「保存成功」的信号，硬判失败会变成「数据存了却报失败」的假失败；⚠️ 只在 admin 端收紧（!window.Web）—— web 端有「提交后拿 redirect」的用法。 */
            const verdict = judgeEnvelope(data, { strict: !window.Web && ct.includes("application/json") });
            if (verdict === "no-code") {
                emitFormError(form, { errors: {}, data: null });
                if (notify) notify.error(__("common.ui.unexpected_response_format"), { duration: 5000 });
                opts.onError?.({ code: null, message: __("common.ui.unexpected_response_format") });
                return false;
            }

            if (verdict === "error") {
                const errors = (data.data && data.data.errors) || data.errors || {};
                emitFormError(form, { errors, data });
                if (errors && Object.keys(errors).length) {
                    renderServerErrors(form, errors);
                    const first = form.querySelector(".parsley-error, [data-server-error]");
                    if (first) {
                        first.scrollIntoView({ block: "center", behavior: "smooth" });
                        setTimeout(() => first.focus?.(), 100);
                    }
                }
                if (notify)
                    notify.error(opts.errorMessage || data.message || __("common.ui.operation_failed"), {
                        duration: 5000,
                    });
                opts.onError?.(data);
                return false;
            }

            const successText = opts.successMessage || data.message || __("common.ui.saved_successfully");

            /*
             * ★ admin 端：表单在弹窗 iframe 里 → 通知宿主「保存成功」→ 宿主关弹窗 + 刷父表格（父页的 crud-table 监听 pat:table-refresh）。
             * ⚠️ 本页不刷新（刷新会把刚保存的表单重置回编辑态，用户以为没保存成功）。
             */
            if (opts.reload !== false && !window.Web && isInLaModal()) {
                notifyModalClosed(true, data.data ?? null, successText);
                opts.onSuccess?.(data);
                return true;
            }

            /*
             * ★ 要跳页时，提示得「存一份」—— DOM 里的 toast 会随导航一起销毁，用户只看到「页面变了」，不知道保存成功没有。
             *   ⇒ 先照常弹（当场就有反馈），再把文案存进 sessionStorage，落地页加载时由 notify.flushPending() 再播一次。
             */
            if (notify) notify.success(successText, { duration: 5000 });
            opts.onSuccess?.(data);
            if (opts.reload !== false) {
                if (notify && typeof notify.defer === "function") {
                    notify.defer("success", successText, { duration: 5000 });
                }
                // 优先用服务端返回的 redirect URL（如登录后跳首页），否则 reload 当前页;延迟 1.5s 让用户看清 toast
                const targetUrl = data.data && (data.data.redirect || data.data.url);
                setTimeout(() => {
                    if (targetUrl) {
                        window.location.href = targetUrl;
                    } else if (window.Web) {
                        window.Web._reload();
                    } else {
                        // admin 端(无 window.Web)兜底:整页刷新
                        window.location.reload();
                    }
                }, 1500);
            }
            return true;
        } catch (e) {
            if (notify) notify.error(__("common.ui.network_error_again"));
            opts.onError?.(e);
            return false;
        } finally {
            setSubmittingState(form, false);
        }
    }

    /**
     * 拦截单个 form 的 submit：先校验，再异步提交。
     * ⚠️ admin 端带 data-modal-submit 的表单由弹窗自己的提交链处理。
     */
    function bindForm(form) {
        if (form.dataset.formBound === "1") {
            return;
        }

        if (form.hasAttribute("data-modal-submit")) {
            return;
        }
        // ★ 显式要求「原生提交」的表单（语言切换器等）—— 靠浏览器原生 POST + 302 回跳整页刷新
        if (form.hasAttribute("data-form-skip")) {
            return;
        }

        // ★ data-form 协议的表单归 shared/form/data-form.js 管（AJAX + toast + 字段红字）—— 两边都 intercept 会发两次请求：stopPropagation() 拦不住同一元素上的另一个 listener
        if (form.hasAttribute("data-form")) {
            return;
        }

        // ★ GET 表单放行浏览器原生提交（搜索 / 筛选 / 分页 要让 URL 带 ?q= 让 Controller 重新渲染）
        const method = (form.method || "get").toLowerCase();
        if (method === "get") {
            return;
        }

        // ★ 简单 action form（只含 csrf token + submit button）放行浏览器原生 POST —— 拦截会降级成整页刷
        const visibleFields = form.querySelectorAll("input:not([type=hidden]), textarea, select");
        if (visibleFields.length === 0) {
            return;
        }

        form.dataset.formBound = "1";

        // ★ wantsParsley = 业务上想用 Parsley（看 data-validate）；hasParsley = vendor 实际就绪。两者不能耦合 —— vendor 没就绪时也要设 novalidate，否则 hidden required 字段触发浏览器告警
        const wantsParsley = form.dataset.validate === "parsley";
        const hasParsley = !!window.Parsley && !!window.jQuery;

        if (wantsParsley) {
            // ★ 无条件设 novalidate（禁用浏览器原生 HTML5 校验）→ 让 Parsley 全权接管
            form.setAttribute("novalidate", "novalidate");

            // 兜底：hidden 容器里的 input 标 excluded + disabled（bindTabSwitching 是异步的,可能更慢）
            excludeHiddenInputs(form);

            if (hasParsley) {
                initParsley(form);
            } else {
                console.warn(
                    '[Web.form] data-validate="parsley" but vendor not loaded yet; will fall through on submit'
                );
            }
        }

        form.addEventListener("submit", async (e) => {
            // 实时检查 vendor 状态（vendor 可能在 bindForm 后才加载完）
            const hasParsleyNow = !!window.Parsley && !!window.jQuery;

            if (wantsParsley && hasParsleyNow) {
                // ⚠️ Parsley 初始化失败（字段规则里的正则非法）时，.parsley() / .validate() 会抛异常 —— 异常从 async 监听器里抛出去 → e.preventDefault() 永远不执行 → 浏览器原生提交表单 → iframe 整页跳走、宿主收不到「保存成功」信号 → 弹窗不关（数据其实存进去了）
        // 这里兜住：校验层跳过（服务端校验才是权威），提交照常走 AJAX
                let valid = true;
                try {
                    const parsley = window.jQuery(form).parsley();
                    valid = parsley && parsley.validate ? parsley.validate() : true;
                } catch (err) {
                    console.warn("[Web.form] Parsley 校验异常 → 跳过前端校验（以服务端校验为准）:", err);
                }
                if (!valid) {
                    e.preventDefault();
                    e.stopPropagation();
                    // 找第一个**可见**的 .parsley-error（hidden 字段跳过，避免 not focusable 警告）
                    const errors = form.querySelectorAll(".parsley-error");
                    let firstVisible = null;
                    for (const el of errors) {
                        if (el.offsetParent !== null) {
                            firstVisible = el;
                            break;
                        }
                    }
                    const target = firstVisible || errors[0];
                    if (target) {
                        target.scrollIntoView({ block: "center", behavior: "smooth" });
                        if (firstVisible) {
                            try {
                                firstVisible.focus({ preventScroll: true });
                            } catch (_) {
                                /* ignore */
                            }
                        }
                    }
                    return;
                }
            } else if (wantsParsley) {
                // vendor 还没就绪：退到 validateRequired 兜底（直接放行会让客户端校验完全失效）
                const reqOk = validateRequired(form);
                if (!reqOk) {
                    e.preventDefault();
                    e.stopPropagation();
                    return;
                }
            } else {
                const reqOk = validateRequired(form);
                if (!reqOk) {
                    e.preventDefault();
                    e.stopPropagation();
                    return;
                }
            }

            e.preventDefault();
            e.stopPropagation();
            await submitAsync(form);
        });
    }

    /** 全局扫描所有 <form> 绑定拦截（DOMContentLoaded 后调一次）;有 parsley 标记的先懒加载 vendor */
    async function autoBind() {
        const forms = document.querySelectorAll("form");
        if (!forms.length) return;

        const needsParsley = Array.from(forms).some((f) => f.dataset.validate === "parsley");

        if (needsParsley) {
            try {
                await ensureParsleyDeps();
                configureParsley();
            } catch (err) {
                console.error("[Web.form] ensureParsleyDeps failed:", err);
            }
        }

        forms.forEach(bindForm);

        // 监听动态插入的 form（layer 弹窗 / 多 tab iframe 等）
        // ⚠️ 模块级单例 —— autoBind 会被调两遍（import 自启 + web 端 boot），不守卫就是每页两个全文档观察器
        if (window.MutationObserver && !window.__laFormObserver) {
            const obs = new MutationObserver((muts) => {
                for (const m of muts) {
                    m.addedNodes.forEach((node) => {
                        if (node.nodeType !== 1) return;
                        if (node.tagName === "FORM") bindForm(node);
                        else node.querySelectorAll?.("form").forEach(bindForm);
                    });
                }
            });
            obs.observe(document.documentElement, { childList: true, subtree: true });
            window.__laFormObserver = obs;
        }
    }

    function beforeSubmit(selector, cb) {
        const form = typeof selector === "string" ? document.querySelector(selector) : selector;
        if (!form) return;
        form.addEventListener("submit", async function (e) {
            const result = await cb(form, e);
            if (result === false) {
                e.preventDefault();
                e.stopPropagation();
            }
        });
    }

    function validateRequired(form) {
        const fields = form.querySelectorAll('[required], [data-required="true"]');
        let ok = true;
        fields.forEach((el) => {
            const val = (el.value || "").trim();
            if (!val) {
                el.classList.add("border-rose-500");
                ok = false;
            } else el.classList.remove("border-rose-500");
        });
        return ok;
    }

    return {
        beforeSubmit,
        validateRequired,

        // 新增 Parsley 集成（web 端用）
        configureParsley,
        initParsley,
        renderServerErrors,
        clearErrors: clearFormErrors,

        // 隐藏祖先探测（data-form 栈复用：隐藏容器里的控件不参与校验）
        hiddenAncestorOf,

        submitAsync,
        autoBind,
    };
}


/** 默认实例的 notify 从 window.Web.notify / window.Admin.notify 懒取（没传 notify 时通知会静默失败）。 */
const _defaultForm = createForm({
    get notify() {
        // 优先 web 端，admin 端 fallback 到 Admin.notify(让 form.js autoBind 表单在 admin 也走 toast)
        if (typeof window === "undefined") return null;
        if (window.Web?.notify) return window.Web.notify;
        if (window.Admin?.notify) return window.Admin.notify;
        return null;
    },
    get confirm() {
        return typeof window !== "undefined" && window.Web && window.Web.confirm ? window.Web.confirm : null;
    },
    // ★ 不传 fetch —— 让 submitAsync 走全局 fetch（传过非函数对象会让 `_doFetch` 当函数调 → TypeError）。
});

/**
 * 组件 API（默认导出）—— 组件不挂 window：mod 由框架 import(绝对URL) 动态加载（另一套模块图，import 不到框架 lib）⇒ 统一由 Admin.libs.* / Web.libs.* 注入。
 */
export const form = {
    createForm,
    get instance() {
        return _defaultForm;
    },
    ensureDeps: () => ensureParsleyDeps(),
    // ⚠️ Parsley 的方法必须在这里透出 —— data-form.js 走的是模块级 form 对象（import { form as formModule } from "./form.js"），不是实例
        // 少透出 configureParsley → 提交时 formModule.configureParsley() 抛「is not a function」⇒ 配置页点保存直接报错（页面上只有 console 有痕迹）
    configureParsley: () => _defaultForm.configureParsley(),
    /** 隐藏祖先探测（data-form 栈复用） */
    hiddenAncestorOf: (el, scope) => _defaultForm.hiddenAncestorOf(el, scope),
};

// 入口：import 时自 autoBind
_defaultForm.autoBind();

export default _defaultForm;
