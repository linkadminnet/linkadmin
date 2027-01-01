/*!
 * fetch.js — fetch 封装 + 业务响应协议 + 钩子链
 * ⚠️ 发 JSON 必须带 Content-Type: application/json —— 漏了字段全丢但接口仍回「成功」。
 */
import { csrfHeaders } from "./csrf.js";
import { __ } from "./i18n.js";

function defaultParse(payload, resp) {
    if (payload && typeof payload === "object" && "code" in payload) {
        if (payload.code === 0) {
            return { ok: true, status: resp.status, data: payload.data ?? null, code: 0, message: payload.message };
        }
        // ⚠️ 业务码随 outcome 带出 —— JSON 恒 200 后状态码不再表达业务语义，「未登录跳登录页」只能看 code。
        return {
            ok: false,
            status: resp.status,
            data: payload.message || `code ${payload.code}`,
            code: payload.code,
            message: payload.message,
        };
    }
    // ⚠️ 无 code 键的响应一律按失败处理 —— JSON 恒 200 后唯一判据是 code。
    if (payload && typeof payload === "object") {
        return {
            ok: false,
            status: resp.status,
            data: payload.message ?? `HTTP ${resp.status}`,
            message: payload.message ?? `HTTP ${resp.status}`,
        };
    }
    if (resp.ok) return { ok: true, status: resp.status, data: payload, message: payload?.message };
    return { ok: false, status: resp.status, data: `HTTP ${resp.status}`, message: payload?.message };
}

export function createFetch() {
    const handlers = { afterResponse: [] };

    async function request(url, opts = {}) {
        const init = {
            method: opts.method || "GET",
            credentials: "same-origin",
            redirect: "manual",
        };
        const headers = {
            Accept: "application/json",
            "X-Requested-With": "XMLHttpRequest",
            // ⚠️ 用 cookie 版的 CSRF 头（永不过期）—— 后台壳是长驻页面，页面快照会随 session 轮换作废 → 419
            ...csrfHeaders(),
            ...(opts.headers || {}),
        };

        if (opts.json !== undefined && opts.json !== null && init.method !== "GET") {
            init.body = JSON.stringify(opts.json);
            headers["Content-Type"] = headers["Content-Type"] || "application/json";
        } else if (opts.body !== undefined) {
            init.body = opts.body;
        }
        init.headers = headers;

        let resp;
        try {
            resp = await fetch(url, init);
        } catch (e) {
            return {
                ok: false,
                status: 0,
                data: __("common.ui.network_error_again") + "：" + (e?.message || e),
            };
        }

        if (resp.status === 0 || (resp.status >= 300 && resp.status < 400)) {
            return { ok: true, status: resp.status || 302, data: null, raw: resp };
        }

        const text = await resp.text();
        let payload = null;
        if (text) {
            try {
                payload = JSON.parse(text);
            } catch (e) {
                if (!resp.ok)
                    return {
                        ok: false,
                        status: resp.status,
                        data: text.slice(0, 500) || `HTTP ${resp.status}`,
                        raw: resp,
                    };
                return { ok: true, status: resp.status, data: text, raw: resp };
            }
        }

        let outcome = defaultParse(payload, resp);
        for (const h of handlers.afterResponse) {
            try {
                const r = h(payload, { url, status: resp.status, redirected: resp.redirected });
                if (r) outcome = r;
            } catch (e) {
                console.warn("[fetch] afterResponse handler threw:", e);
            }
        }

        return outcome.ok
            ? { ok: true, status: outcome.status, data: outcome.data ?? null, code: outcome.code, message: outcome.message, raw: resp }
            : { ok: false, status: outcome.status, data: outcome.data ?? `HTTP ${outcome.status}`, code: outcome.code, message: outcome.message, raw: resp };
    }

    const client = {
        get: (url, opts) => request(url, { ...opts, method: "GET" }),
        post: (url, data, opts) => request(url, { ...opts, method: "POST", json: data }),
        request,
        on(event, fn) {
            if (!handlers[event])
                throw new Error(`fetch.on('${event}') unknown (allowed: ${Object.keys(handlers).join(", ")})`);
            handlers[event].push(fn);
            return () => {
                const i = handlers[event].indexOf(fn);
                if (i >= 0) handlers[event].splice(i, 1);
            };
        },
    };

    return client;
}
