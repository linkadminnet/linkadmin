/*!
 * upload-direct.js — 浏览器直传（文件从浏览器直接进云存储，不经过本站）。流程：POST params（服务端校验 + 签名）→ POST / PUT 云端 → POST complete（服务端复核体积 + 落库）
 * ⚠️ 桶必须配好 CORS（放行本站来源 + Access-Control-Expose-Headers: ETag），否则这里会失败。
 */

import { __ } from "../core/i18n.js";
import { postJson, xhrRequest, abortQuietly } from "./upload-core.js";

/** 服务端明确说「这次不该走直传」（开关被关了 / 按钮强制本地）→ 调用方回落服务端中转。 */
export class DirectUnavailableError extends Error {}

/** 「不可用」码 —— 与 DirectUploadService::CODE_UNAVAILABLE 对齐。 */
const CODE_UNAVAILABLE = 4005;

/** 直传自己的失败码处理：4005 = 「这次不该走直传」→ 抛 DirectUnavailableError 让调用方回落中转。 */
const onCode = (json) =>
    json.code === CODE_UNAVAILABLE ? new DirectUnavailableError(json.message || __("common.ui.upload_failed")) : null;

/** 进度换算：core 的 xhrRequest 报 (loaded, total)，直传的两处都要百分比（没回调就不挂监听）。 */
const percentProgress = (onProgress) =>
    onProgress ? (loaded, total) => onProgress(Math.round((loaded / total) * 100)) : undefined;

function cloudRejected(xhr) {
    return new Error(__("common.ui.cloud_storage_rejected_upload") + " (HTTP " + xhr.status + ")");
}

/** 单请求直传：把服务端给的表单字段原样 POST 到桶域名，`file` 必须是最后一个字段。 */
async function postToCloud(file, p, onProgress) {
    const fd = new FormData();
    Object.entries(p.fields || {}).forEach(([k, v]) => fd.append(k, v));
    // ⚠️ FormData 追加 file 时浏览器会带自己的 Content-Type → 用服务端钉死的类型重建 Blob，保证「策略里的 / 表单字段里的 / 实际内容」三处是同一个 MIME（否则桶拒）。
    const mime = (p.fields || {})["Content-Type"] || file.type || "application/octet-stream";
    fd.append("file", new Blob([file], { type: mime }), file.name);

    const xhr = await xhrRequest("POST", p.host, { body: fd, onProgress: percentProgress(onProgress) });
    // ⚠️ 2xx 都算成功 —— OSS 返 200，COS 的 PostObject 默认返 204（没给 success_action_status 时）。
    if (xhr.status < 200 || xhr.status >= 300) {
        throw cloudRejected(xhr);
    }
}

/**
 * 取这一片的块标识（etag）。
 * ⚠️ 默认从 ETag 响应头取（OSS / COS）；七牛分片把它放在响应体 JSON 里 → 插件用 etag_source 指定。
 */
function readEtag(xhr, source) {
    const src = source || { type: "header", name: "ETag" };
    if (src.type === "body") {
        try {
            const parsed = JSON.parse(xhr.responseText || "{}");
            if (parsed && parsed[src.name]) {
                return String(parsed[src.name]).trim();
            }
        } catch (_) {
            /* 非 JSON → 回落响应头 */
        }
    }
    return (xhr.getResponseHeader(src.name || "ETag") || "").replaceAll('"', "").trim();
}

/** 分片直传：逐片 PUT，收集每片的 ETag；单片 403 = 签名过期 → 续签后重试这一片。 */
async function multipartToCloud(file, p, cfg, onProgress) {
    const chunk = Number(p.chunk_size) || file.size;
    let parts = p.parts || [];
    const etags = [];
    let offset = 0;

    const put = (part, blob, base) =>
        xhrRequest("PUT", part.url, {
            // ⚠️ 请求头原样发（一个字节都不能改）—— 插件签的每一片都把这些头算进签名串，改动任何一个 → 签名对不上 → 桶返 403；分片的 Content-Type 是 octet-stream（不是文件的真实类型）：对象的类型在 initiate 那一步就由服务端定死了（签名里也是那个值）。
            headers: part.headers || {},
            body: blob,
            onProgress: (loaded, total) => {
                const pct = Math.round((loaded / total) * 100);
                onProgress?.(Math.round(((base + (blob.size * pct) / 100) / file.size) * 100));
            },
        });

    for (let i = 0; i < parts.length; i++) {
        const end = Math.min(offset + chunk, file.size);
        const blob = file.slice(offset, end);

        let xhr = await put(parts[i], blob, offset);
        if (xhr.status === 403) {
            const fresh = await postJson(cfg.params, { ticket: p.ticket }, onCode);
            parts = fresh.parts || parts;
            xhr = await put(parts[i], blob, offset);
        }
        if (xhr.status < 200 || xhr.status >= 300) {
            throw cloudRejected(xhr);
        }

        const etag = readEtag(xhr, parts[i].etag_source);
        if (!etag) {
            throw new Error(__("common.ui.cloud_storage_rejected_upload") + " (ETag)");
        }

        etags.push({ number: parts[i].number, etag });
        offset = end;
    }

    return etags;
}

/**
 * 直传单个文件 → Promise<data>（`complete` 端点返回的附件 DTO，与中转端点同形）。
 *
 * @param {File} file
 * @param {{params: string, complete: string, abort: string}} cfg  服务端渲染进组件的三个端点
 * @param {{scope?: string, policy?: string, accept?: string, params?: object, onProgress?: (pct: number) => void}} [options]
 */
export async function uploadDirect(file, cfg, { scope, policy, accept, params, onProgress } = {}) {
    const p = await postJson(cfg.params, {
        scope,
        policy,
        accept,
        filename: file.name || "file",
        size: file.size,
        mime: file.type || "",
    }, onCode);

    let parts = null;
    try {
        if (p.mode === "multipart") {
            parts = await multipartToCloud(file, p, cfg, onProgress);
        } else {
            await postToCloud(file, p, onProgress);
        }
    } catch (e) {
        await abortQuietly(cfg.abort, { ticket: p.ticket });
        throw e;
    }

    /* ⚠️ 前端缩放 / 压缩参数 → 随 complete 一起送 → 落进 sys_attachment.params */
    const extra = params && Object.keys(params).length ? { params } : {};

    return postJson(cfg.complete, parts ? { ticket: p.ticket, parts, ...extra } : { ticket: p.ticket, ...extra }, onCode);
}
