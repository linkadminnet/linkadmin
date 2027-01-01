/*!
 * upload-core.js — 三条上传通道（直传 / 分片 / 一次性中转）共用的底层请求封装
 * ⚠️ 只有「发请求 + 上传进度 + 判信封」这一层；走哪条通道的策略留在 upload.js。
 */

import { csrfHeaders } from "../core/csrf.js";
import { __ } from "../core/i18n.js";

/** 上传请求的 FormData 字段名（服务端约定，别改）。 */
export const PARAM_NAME = "file";

/** 本站端点的 XHR 请求头（AJAX 标记 + CSRF + 要 JSON）。 */
export function ajaxHeaders() {
    return {
        "X-Requested-With": "XMLHttpRequest",
        ...csrfHeaders(),
        Accept: "application/json",
    };
}

/**
 * POST JSON 到本站端点 → 信封里的 data 段（失败 throw）。
 * ⚠️ 统一信封：没有 code 键一律判失败（不看 HTTP 状态码）。
 *
 * @param {string} url
 * @param {object} body
 * @param {(json: object) => Error|null} [onCode] 业务失败（code != 0）时给一个自己的错误；返回 null 走通用文案
 */
export async function postJson(url, body, onCode) {
    const res = await fetch(url, {
        method: "POST",
        headers: {
            ...csrfHeaders(),
            "X-Requested-With": "XMLHttpRequest",
            Accept: "application/json",
            "Content-Type": "application/json",
        },
        credentials: "same-origin",
        body: JSON.stringify(body),
    });

    let json = null;
    try {
        json = await res.json();
    } catch (_) {
        /* 非 JSON（未登录被重定向到登录页等） */
    }

    if (!json || typeof json.code !== "number") {
        throw new Error(__("common.ui.upload_failed") + " (HTTP " + res.status + ")");
    }
    if (json.code !== 0) {
        const custom = onCode ? onCode(json) : null;
        if (custom) throw custom;
        throw new Error(json.message || __("common.ui.upload_failed"));
    }

    return json.data;
}

/** 放弃上传（清掉服务端临时分片 / 云端残留分片）—— 失败无所谓，别盖掉真正的错误。 */
export async function abortQuietly(url, body) {
    try {
        await postJson(url, body);
    } catch (_) {
        /* ignore */
    }
}

/**
 * XHR 发请求（要上传进度就不能用 fetch）→ resolve(xhr)，由调用方判状态码。
 * @param {(loaded: number, total: number) => void} [onProgress] 进度回调（只在上报可计算时调）
 */
export function xhrRequest(method, url, { headers = {}, body, onProgress } = {}) {
    return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest();
        xhr.open(method, url, true);
        Object.entries(headers).forEach(([k, v]) => xhr.setRequestHeader(k, v));

        if (xhr.upload && onProgress) {
            xhr.upload.addEventListener("progress", (e) => {
                if (e.lengthComputable) onProgress(e.loaded, e.total);
            });
        }

        xhr.addEventListener("load", () => resolve(xhr));
        xhr.addEventListener("error", () => reject(new Error(__("common.ui.network_error"))));
        xhr.addEventListener("abort", () => reject(new Error(__("common.ui.cancelled"))));
        xhr.send(body);
    });
}

/**
 * 一次性中转上传（浏览器 → 本站 → 落盘）→ Promise<data>（服务端返回的 data 段）。
 * ⚠️ policy = 落盘标志令牌（local / private），服务端渲染按钮时用 APP_KEY 加密生成，客户端改不了；params = 前端缩放/压缩参数 → 落进 sys_attachment.params。
 */
export function uploadOnce(endpoint, file, { scope, policy, params, onProgress } = {}) {
    const fd = new FormData();
    fd.append(PARAM_NAME, file);
    if (scope && scope !== "default") fd.append("scope", scope);
    if (policy) fd.append("policy", policy);
    /* ⚠️ 前端缩放 / 压缩参数 → JSON 字符串（服务端再解） */
    if (params && Object.keys(params).length) fd.append("params", JSON.stringify(params));

    return xhrRequest("POST", endpoint, {
        headers: ajaxHeaders(),
        body: fd,
        onProgress: (loaded, total) => onProgress && onProgress(Math.round((loaded / total) * 100), file),
    }).then((xhr) => {
        let json = null;
        try {
            json = JSON.parse(xhr.responseText);
        } catch (_) {
            /* 非 JSON */
        }
        if (xhr.status >= 200 && xhr.status < 300 && json && json.code === 0 && json.data) {
            return json.data;
        }
        throw new Error((json && json.message) || __("common.ui.upload_failed") + " (HTTP " + xhr.status + ")");
    });
}
