/*!
 * shared/form/submit-core.js — 两套表单提交栈（form.js / data-form.js）共用的机制层。
 * ⚠️ 只收口「发请求 + 读响应 + 判信封 + 清错 + 按钮态」；策略分支留在各自调用方（body 编码、错误提示、无 code 键怎么判、字段红字契约、成功后做什么）—— 合并会改行为。
 */
import { csrfHeaders } from "../core/csrf.js";
import { __ } from "../core/i18n.js";

/**
 * 序列化（剔 `_token`）+ CSRF 头 + fetch + 读响应。
 *
 * @param {HTMLFormElement} form
 * @param {Object} o
 * @param {string} o.url
 * @param {string} o.method 大写
 * @param {"formdata"|"urlencoded"} [o.encode] body 编码（缺省 multipart）
 * @param {boolean} [o.sendBody] false = 不发 body（form.js 的 GET）；缺省恒发
 * @param {"follow"|"manual"} [o.redirect] 缺省不传（= fetch 默认 follow）
 * @param {Function} [o.fetchImpl]
 * @returns {Promise<{res: Response, status: number, ok: boolean, contentType: string, json: any, raw: string}>}
 */
export async function sendFormRequest(form, o) {
    const headers = { Accept: "application/json", "X-Requested-With": "XMLHttpRequest", ...csrfHeaders() };
    // body 缺省给 null（不发 body 的 GET 与「显式 null」等价）
    const init = { method: o.method, headers, credentials: "same-origin", body: null };

    if (o.sendBody !== false) {
        let body;
        if (o.encode === "urlencoded") {
            body = new URLSearchParams(new FormData(form));
            headers["Content-Type"] = "application/x-www-form-urlencoded";
        } else {
            body = new FormData(form);
        }
        // ⚠️ 剔掉表单里的 _token 隐藏字段（x-form / @csrf 渲染的那个）—— Laravel 取 CSRF token 的优先级是 input('_token') > X-CSRF-TOKEN 头 > X-XSRF-TOKEN（cookie）；而 _token 是页面渲染那一刻的快照，session token 一轮换就作废，还会把 cookie 里服务端每次响应都刷新过的最新 token 盖掉 → 419（419 响应不下发新 cookie → 重试多少次都是同一个旧 token → 只能刷新页面）
        // ⇒ AJAX 一律改用 cookie 里的最新 token（原生提交路径仍保留 _token，JS 挂了也能降级）
        body.delete("_token");
        init.body = body;
    }
    if (o.redirect) init.redirect = o.redirect;

    const res = await (o.fetchImpl || fetch)(o.url, init);
    const raw = await res.text();
    let json = null;
    try {
        json = JSON.parse(raw);
    } catch {
        json = null;
    }

    return { res, status: res.status, ok: res.ok, contentType: res.headers.get("content-type") || "", json, raw };
}

/**
 * 统一信封（`{code, message, data}`）判定。
 * @param {any} data 解析后的 JSON（`null` = 不是 JSON）
 * @param {{strict?: boolean}} [o] strict = 「没有 `code` 键一律判失败」：
 *        data-form 恒 strict；form.js 只在 admin 端 + JSON 响应时 strict（web 端有「302 跟到 HTML 也算成功」的用法）。
 * @returns {"success"|"no-code"|"error"}
 */
export function judgeEnvelope(data, { strict = false } = {}) {
    const code = data?.code;
    if (strict && typeof code !== "number") return "no-code";
    if (code !== undefined && code !== 0) return "error";

    return "success";
}

/**
 * 清空 form 内的所有错误状态 —— 两套 view 契约一起清：form.js 的服务端红字、data-form 的槽位红字、Parsley 客户端错误。
 */
export function clearFormErrors(form) {
    if (!form) return;
    form.querySelectorAll(".parsley-errors-list, [data-server-error]").forEach((el) => el.remove());
    form.querySelectorAll("[data-error-for]").forEach((el) => {
        el.textContent = "";
        el.removeAttribute("data-show");
    });
    form.querySelectorAll("[data-field-invalid]").forEach((el) => {
        // ⚠️ 只清**自己标的** aria-invalid
        el.removeAttribute("aria-invalid");
        el.removeAttribute("data-field-invalid");
    });
    form.querySelectorAll(".parsley-error").forEach((el) => {
        el.classList.remove("parsley-error", "border-rose-500", "ring-1", "ring-rose-500/30");
    });
}

/**
 * 提交按钮的 submitting 态（防重复点击）。
 * @param {"spinner"|"label"} [o.mode] spinner = 整颗按钮换成转圈（form.js）；label = 只换 `[data-submit-label]` 文案（data-form）
 */
export function setSubmittingState(form, on, { mode = "spinner" } = {}) {
    const btn = form.querySelector('button[type="submit"]');
    if (!btn) return;

    if (mode === "label") {
        const label = btn.querySelector("[data-submit-label]");
        if (label) {
            if (on) {
                if (label.dataset.origLabel === undefined) label.dataset.origLabel = label.textContent;
                label.textContent = __("common.ui.saving");
            } else {
                label.textContent = label.dataset.origLabel ?? __("common.ui.save");
                delete label.dataset.origLabel;
            }
        }
        btn.disabled = on;

        return;
    }

    if (on) {
        if (!btn.dataset.origHtml) btn.dataset.origHtml = btn.innerHTML;
        btn.disabled = true;
        btn.classList.add("opacity-60", "cursor-not-allowed");
        btn.innerHTML =
            '<svg class="inline size-4 animate-spin" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path></svg><span class="ml-1">' +
            __("common.ui.submitting") +
            "</span>";
    } else {
        btn.disabled = false;
        btn.classList.remove("opacity-60", "cursor-not-allowed");
        if (btn.dataset.origHtml) {
            btn.innerHTML = btn.dataset.origHtml;
            delete btn.dataset.origHtml;
        }
    }
}
