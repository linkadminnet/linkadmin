/**
 * shared/form/data-form.js · form 提交 + 取消通用 handler
 * ⚠️ 与 shared/form/form.js 互斥 —— form.js 见到 data-form 必须放行，否则两边各发一次 POST。
 */
import { notify } from "../overlay/notify.js";
import { __ } from "../core/i18n.js";
// ⚠️ 提交机制层（序列化 / CSRF / fetch / 判信封 / 清错 / 按钮态）与 form.js 共用 —— 策略分支留在本文件。
import { sendFormRequest, judgeEnvelope, clearFormErrors, setSubmittingState } from "./submit-core.js";
import { isInLaModal, notifyModalClosed } from "../core/util.js";
// ⚠️ 复用 form.js 的 Parsley 装配（vendor 懒加载 + 全局选项 + locale）—— 别再抄一份。
import { form as formModule } from "./form.js";

const FORM_SELECTOR = "form[data-form]";
const CANCEL_SELECTOR = "button[data-cancel], a[data-cancel], [data-cancel]";

/**
 * ⚠️ 把「隐藏容器里的控件」标成 Parsley 排除（不禁用 —— 值还要照常提交）：插件配置页是多页签一个表单 → 未激活页签里的必填项用户根本填不到 → 参与校验就是「一个看不见的错误把提交挡死」。
 * ⚠️ data-parsley-excluded 在校验时才读（校验会按当前属性重建 Field 列表）→ 每次提交前重算一次即可，不用重建实例。
 */
function syncParsleyExclusions(form) {
    form.querySelectorAll("input, textarea, select").forEach((el) => {
        const type = (el.type || "").toLowerCase();
        if (type === "hidden" || type === "submit" || type === "button" || type === "reset") return;

        const owner = formModule.hiddenAncestorOf(el, form);
        // ⚠️ `data-visible` 的容器归 visible.js 管 → 别碰它的标记（清掉会让条件隐藏的必填项重新参与校验 → 提交被挡死）
        if (owner && owner.hasAttribute("data-visible")) return;
        if (owner) {
            el.setAttribute("data-parsley-excluded", "true");
        } else {
            el.removeAttribute("data-parsley-excluded");
        }
    });
}

/**
 * 单 form 提交（可被外部 API 调用）
 * @returns {Promise<{ok: boolean, status: number, data: any, raw: string}>}
 */
export async function submit(form) {
    if (!form || form.dataset.laSubmitting === "1") {
        return { ok: false, status: 0, data: null, raw: "" };
    }
    form.dataset.laSubmitting = "1";

    // 1. URL / method 覆盖
    const url = form.dataset.formUrl || form.getAttribute("action") || location.href;
    const method = (form.dataset.formMethod || form.getAttribute("method") || "POST").toUpperCase();
    const inModal = isInLaModal();

    /* ★ 属性默认值 —— 弹窗内 / 弹窗外两套口径：close 弹窗内缺省即关（保存成功的闭环）；refresh 弹窗内缺省即刷父表格；reload 只有显式 "true" 才整页刷新父窗口（与 refresh 分开 → 避免双刷）。
     * 弹窗外 close / refresh 只有显式 "true" 才生效；显式写 "false" 一律覆盖默认值。 */
    const closeAttr = form.dataset.successClose;
    const refreshAttr = form.dataset.successRefresh;
    const shouldClose = closeAttr === "false" ? false : closeAttr === "true" || inModal;
    const shouldRefresh = refreshAttr === "false" ? false : refreshAttr === "true" || inModal;
    const shouldReload = form.dataset.successReload === "true";
    // 弹窗内成功提示由**宿主**弹（子页 toast 会随 iframe 一起销毁）→ 没写文案时给个默认，避免「保存成功但一声不吭」
    const successMsg = form.dataset.successNotify || (inModal ? __("common.ui.saved_successfully") : "");
    const successEvent = form.dataset.successEvent || "";
    const notifyClass = form.dataset.successNotifyClass || "la-toast-success";

    // 2. 校验（parsley 或原生 [required]）
    //    ⚠️ 表单带 novalidate = 声明「客户端不校验，以服务端为准」—— 不这么做，浏览器原生约束（type=email / required / max）会抢在请求之前拦下提交，弹一个浏览器自己的气泡 → 服务端那条中文的字段级红字永远走不到。
    const validateMode = form.dataset.validate;
    if (validateMode === "parsley") {
        // ⚠️ **vendor 是懒加载的** → 首次提交时 jQuery / Parsley 可能还没到 → 先装配再校验（设置页 / 插件配置页此前零前端校验，填错要提交一趟才知道）
        await formModule.ensureDeps();
        formModule.configureParsley();
        // ⚠️ 隐藏容器里的控件不参与校验（未激活页签里的必填项填不到 → 参与校验就是「用户看不见的错误把提交挡死」）；⚠️ 只标 excluded、**不禁用** —— 值还要照常提交
        syncParsleyExclusions(form);
        let ok = true;
        try {
            const parsley = window.jQuery(form).parsley();
            ok = parsley && parsley.validate ? parsley.validate() : true;
        } catch (e) {
            // ⚠️ Parsley 初始化失败（字段规则里的正则非法）→ 跳过前端校验，以服务端为准
            console.warn("[data-form] Parsley 校验异常 → 跳过前端校验:", e);
        }
        if (!ok) {
            form.dataset.laSubmitting = "";
            return { ok: false, status: 0, data: null, raw: "" };
        }
    } else if (!form.hasAttribute("novalidate")) {
        if (!form.checkValidity()) {
            // 原生 [required] 校验失败 → 触发 invalid 事件让浏览器显示提示
            form.reportValidity();
            form.dataset.laSubmitting = "";
            return { ok: false, status: 0, data: null, raw: "" };
        }
    }

    // 3. 提交按钮 loading 态（label 模式：只换 [data-submit-label] 文案）
    setSubmittingState(form, true, { mode: "label" });

    // 4. 发请求 + 读响应 —— ⚠️ body 用 **URLSearchParams**（urlencoded，文件会被压成字符串）；序列化 / 剔 `_token` / CSRF 头见 submit-core.js
    let resp, raw, json, netErr = null;
    try {
        ({ res: resp, raw, json } = await sendFormRequest(form, { url, method, encode: "urlencoded" }));
    } catch (err) {
        netErr = err;
    } finally {
        form.dataset.laSubmitting = "";
        setSubmittingState(form, false, { mode: "label" });
    }
    if (netErr) {
        notify().error(netErr.message || __("common.ui.submit_failed"));
        return { ok: false, status: 0, data: null, raw: "" };
    }

    if (!resp.ok) {
        // 5. 错误处理（HTTP 4xx/5xx 或业务 code != 0）
        renderFieldErrors(form, json?.errors);
        notify().error(extractErrorMessage(json, raw, resp.status));
        return { ok: false, status: resp.status, data: json, raw };
    }

    // 5.1 业务层失败（HTTP 200 但信封里 code != 0）—— 统一信封
    const verdict = judgeEnvelope(json, { strict: true });
    if (verdict === "no-code") {
        /* ⚠️ 不是统一信封 → 多半是端点回了 302，fetch 跟到 HTML：真因会被丢掉却被当成「保存成功」→ 静默假成功；框架口径：没有 code 键一律判失败 */
        notify().error(__("common.ui.unexpected_response_format"));
        return { ok: false, status: resp.status, data: null, raw };
    }
    if (verdict === "error") {
        renderFieldErrors(form, json?.data?.errors ?? json?.errors);
        notify().error(extractErrorMessage(json, raw, resp.status));
        return { ok: false, status: resp.status, data: json, raw };
    }

    clearFormErrors(form); // 5.2 成功 → 清掉上一轮残留的字段红字

    if (successEvent) {
        form.dispatchEvent(new CustomEvent(successEvent, { bubbles: true, detail: { data: json?.data ?? null } }));
    }

    // 6. 成功：通知 + 关弹窗 + 刷新
    if (inModal) {
        if (shouldClose) {
            /* ★ 在**弹窗 iframe**里 → toast 交给宿主弹，关弹窗 + 刷父表格也一并交给宿主（见 util.notifyModalClosed） */
            notifyModalClosed(shouldRefresh, json?.data ?? null, successMsg, shouldReload);
        } else if (successMsg) {
            notify().success(successMsg); // 显式不关弹窗 → iframe 还在，toast 由子页自己弹
        }
    } else {
        if (successMsg) notify().success(successMsg);
        // ⚠️ message 留空 —— 弹窗外这条提示已经由本页面自己弹过了
        if (shouldClose) notifyModalClosed(shouldRefresh, json?.data ?? null, "", shouldReload);
    }
    return { ok: true, status: resp.status, data: json?.data ?? null, raw };
}

function extractErrorMessage(json, raw, status) {
    if (json?.message) return json.message;
    if (json?.error) return json.error;
    // ★ 419（CSRF 失配）兜底 —— 正常走信封（code 419 + 中文 message），这里只兜「响应不是信封」的情况。
    if (status === 419) return __("common.ui.page_expired");
    if (raw) {
        const m = raw.match(/<title>([^<]+)<\/title>/i); // 试图提取 Laravel 422 错误
        if (m) return m[1].slice(0, 100);
        if (raw.length < 200) return raw;
    }
    return __("common.ui.save_failed_http_count", status);
}

/**
 * 按「错误 key」找对应的输入控件（Laravel 422 的 errors key 是**点号**形式，而 input 的 name 往往是**中括号**形式 → 两种形态都要试）。
 * @returns {Element|null}
 */
function findInput(form, field) {
    if (!form || !field) return null;

    let el = form.querySelector(`[name="${CSS.escape(field)}"]`); // ① 点号形式
    if (el) return el;

    const bracket = field.replace(/\.(\w+)/g, "[$1]"); // ② 中括号形式（设置页的字段名形态）
    el = form.querySelector(`[name="${CSS.escape(bracket)}"]`);
    if (el) return el;

    return form.querySelector(`[name="${CSS.escape(field)}[]"]`); // ③ 数组形式
}

/**
 * 把 Laravel 422 的 errors 渲染到字段下方的 `[data-error-for="字段路径"]` 槽位 —— 靠槽位做映射，不靠 name 反推。
 * @param {Object|undefined} errors  { field: ['msg1','msg2'] }
 */
function renderFieldErrors(form, errors) {
    if (!form || !errors || typeof errors !== "object") return;

    clearFormErrors(form);

    for (const [field, msgs] of Object.entries(errors)) {
        const list = Array.isArray(msgs) ? msgs : [msgs];
        const msg = list.filter(Boolean).join("；");
        if (!msg) continue;

        form.querySelectorAll(`[data-error-for="${CSS.escape(field)}"]`).forEach((el) => {
            el.textContent = msg;
            el.setAttribute("data-show", "true");
        });

        const input = findInput(form, field); // 输入框描红（.la-input[aria-invalid="true"] 已有样式）
        if (input) {
            input.setAttribute("aria-invalid", "true");
            input.setAttribute("data-field-invalid", "1"); // ★ 标记「是我们标的」—— 清错时只清自己标的
            revealErrorTab(form, input);
        }
    }
}

/**
 * ⚠️ 错误落在**隐藏的面板**里 → 把那个页签切出来：多页签一个表单时服务端校验所有分组，某组没填 → 422 → 红字落在用户看不到的页签里 → 只看到一条 toast。
 * @returns {boolean} 是否切换了页签
 */
function revealErrorTab(form, input) {
    let node = input?.parentElement;
    while (node && node !== form) {
        if (node.classList?.contains("hidden") && node.id) {
            // ⚠️ 页签条**在 form 外面**（插件配置页：页签在 panel-heading，form 在 panel-body）→ 要往 document 找，不能只在 form 里找
            const tab = document.querySelector(`[data-hs-tab="#${CSS.escape(node.id)}"]`);
            if (tab) {
                tab.click();
                return true;
            }
        }
        node = node.parentElement;
    }
    return false;
}

/** cancel 按钮点击（可被外部 API 调用） */
export function cancel(el) {
    if (el?.dataset.cancelHandled === "1") return;
    if (el) el.dataset.cancelHandled = "1";
    notifyModalClosed(false, null, "", false);
}

function bindForm(form) {
    if (form.dataset.laFormBound === "1") return;
    form.dataset.laFormBound = "1";
    form.addEventListener("submit", (e) => {
        if (form.dataset.formNoPrevent === "true") return; // 跳过被 [data-form-no-prevent] 标记的（走默认 GET）
        e.preventDefault();
        submit(form);
    });
}

function bindCancel(el) {
    if (el.dataset.cancelBound === "1") return;
    el.dataset.cancelBound = "1";
    el.addEventListener("click", (e) => {
        e.preventDefault();
        cancel(el);
    });
}

export function mountAll(root = document) {
    root.querySelectorAll(`${FORM_SELECTOR}:not([data-la-form-bound])`).forEach(bindForm);
    root.querySelectorAll(`${CANCEL_SELECTOR}:not([data-cancel-bound])`).forEach(bindCancel);
}

const dataForm = { submit, cancel, mountAll, _bindForm: bindForm, _bindCancel: bindCancel };
export default dataForm;
