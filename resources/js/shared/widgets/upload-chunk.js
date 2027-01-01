/*!
 * upload-chunk.js — 分片上传（服务端中转的大文件）；流程：init → 逐片 part → complete
 * ⚠️ 逐片串行（并发请求会被 PHP 的 session 锁排队，并行没有收益）；浏览器直传走 upload-direct.js，规则由存储插件自定
 */

import { __ } from "../core/i18n.js";
import { postJson, xhrRequest, ajaxHeaders, abortQuietly } from "./upload-core.js";

/** POST multipart（带文件）到本站端点 → 信封里的 data 段（要上传进度就不能用 fetch）。 */
function postPart(url, formData, onProgress) {
    return xhrRequest("POST", url, {
        headers: ajaxHeaders(),
        body: formData,
        onProgress: (loaded) => onProgress && onProgress(loaded),
    }).then((xhr) => {
        let json = null;
        try {
            json = JSON.parse(xhr.responseText);
        } catch (_) {
            /* 非 JSON */
        }
        if (xhr.status >= 200 && xhr.status < 300 && json && json.code === 0) {
            return json.data || {};
        }
        throw new Error((json && json.message) || __("common.ui.upload_failed") + " (HTTP " + xhr.status + ")");
    });
}

/**
 * 分片上传单个文件 → Promise<data>（`complete` 端点返回的附件 DTO，与一次性上传同形）。
 *
 * @param {File} file
 * @param {{init: string, part: string, complete: string, abort: string, chunk_size?: number}} cfg  服务端渲染进组件的分片端点
 * @param {{scope?: string, policy?: string, accept?: string, params?: object, onProgress?: (pct: number) => void}} [options]
 */
export async function uploadChunk(file, cfg, { scope, policy, accept, params, onProgress } = {}) {
    const init = await postJson(cfg.init, {
        scope,
        policy,
        accept,
        filename: file.name || "file",
        size: file.size,
        /* ⚠️ 前端缩放 / 压缩参数 → 存进分片元数据 → 合并时落进 sys_attachment.params */
        ...(params && Object.keys(params).length ? { params } : {}),
    });

    const chunkSize = Number(init.chunk_size) || Number(cfg.chunk_size) || file.size;
    const total = Number(init.total) || 1;
    let sent = 0;

    try {
        for (let i = 1; i <= total; i++) {
            const start = (i - 1) * chunkSize;
            const end = Math.min(start + chunkSize, file.size);
            const blob = file.slice(start, end);

            const fd = new FormData();
            fd.append("upload_id", init.upload_id);
            fd.append("index", String(i));
            // ⚠️ 文件名带上原名（服务端按它推后缀 / MIME）—— 但**只认后缀**，文件名本身不进磁盘路径。
            fd.append("file", blob, file.name || "chunk-" + i);

            await postPart(cfg.part, fd, (loaded) => {
                onProgress?.(Math.round(((sent + loaded) / file.size) * 100));
            });

            sent += blob.size;
            onProgress?.(Math.min(99, Math.round((sent / file.size) * 100)));
        }
    } catch (e) {
        await abortQuietly(cfg.abort, { upload_id: init.upload_id });
        throw e;
    }

    return postJson(cfg.complete, { upload_id: init.upload_id });
}
